<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Tests\Unit;

use Illuminate\Support\Facades\Log;
use Jiannei\LaravelRabbitMQ\Queue\Connection\Failover;
use Jiannei\LaravelRabbitMQ\Queue\PublishOutcomeUnknownException;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use Jiannei\LaravelRabbitMQ\Tests\Jobs\ExampleJob;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Exception\AMQPConnectionBlockedException;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPIOException;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;

class FailoverTest extends TestCase
{
    public function testNestedPreparationHasOneAttemptPerHostAndLeavesTheNextOperationUsable(): void
    {
        $config = ['hosts' => [' a ', ['host' => 'b', 'port' => 5673], 'c'], 'failover_backoff' => 0];
        $disconnections = 0;
        $failover = new Failover($config, static function () use (&$disconnections) {
            $disconnections++;
        });
        $attempts = [];
        $failure = new AMQPIOException('secret');
        Log::shouldReceive('warning')->twice()->with('RabbitMQ endpoint unavailable; trying the next host.', [
            'exception' => AMQPIOException::class, 'backoff_ms' => 0,
        ]);
        try {
            $failover->run(static function () use ($failover, $failure, &$attempts) {
                $failover->run(static function () use ($failover, $failure, &$attempts) {
                    $host = $failover->current();
                    $attempts[] = $host['host'].':'.$host['port'];
                    throw $failure;
                });
            });
            $this->fail('An exhausted host list must stop the native worker.');
        } catch (AMQPRuntimeException $exception) {
            $this->assertStringContainsString('Lost connection', $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
        }
        $this->assertSame(['a:5672', 'b:5673', 'c:5672'], $attempts);
        $this->assertSame(3, $disconnections);
        $this->assertSame('a', $failover->current()['host']);
        $this->assertSame(3.0, $failover->current()['channel_rpc_timeout']);
    }

    /** @dataProvider permanentFailures */
    public function testNonTransportFailuresNeverRotateHosts(Throwable $failure): void
    {
        $failover = new Failover(['hosts' => ['a', 'b']], function () {
            $this->fail('The next host must not be tried.');
        });
        $this->expectExceptionObject($failure);
        $failover->run(static function () use ($failure) {
            throw $failure;
        });
    }

    public function permanentFailures(): array
    {
        return [
            'blocked' => [new AMQPConnectionBlockedException()],
            'login' => [new AMQPConnectionClosedException('ACCESS_REFUSED', 403)],
            'vhost' => [new AMQPConnectionClosedException('NOT_ALLOWED', 530)],
            'permissions' => [new AMQPProtocolChannelException(403, 'denied', [50, 10])],
            'missing' => [new AMQPProtocolChannelException(404, 'absent', [50, 10])],
            'incompatible' => [new AMQPProtocolChannelException(406, 'arguments', [50, 10])],
            'returned' => [new AMQPRuntimeException('unroutable', 312)],
        ];
    }

    public function testLazyConnectionCanFailOnChannelOpenAndReuseTheSecondHost(): void
    {
        $first = $this->createMock(AbstractConnection::class);
        $first->expects($this->once())->method('channel')->willThrowException(new AMQPIOException('refused'));
        $first->expects($this->once())->method('close')->willThrowException(new AMQPIOException('cleanup'));
        $channel = $this->channel();
        $second = $this->connection($channel);
        $channel->expects($this->exactly(2))->method('basic_get')->with('orders');
        $queue = $this->queue([$first, $second]);
        $this->assertSame($first, $queue->getConnection());
        $this->assertNull($queue->pop('orders'));
        $this->assertNull($queue->pop('orders'));
        $this->assertSame($second, $queue->getConnection());
    }

    public function testEagerConnectionFailureCanSwitchBeforeTheFirstChannelIsRequested(): void
    {
        $second = $this->createMock(AbstractConnection::class);
        $config = ['hosts' => ['a', 'b'], 'lazy' => false, 'failover_backoff' => 0];
        $queue = $this->getMockBuilder(RabbitMQQueue::class)->setConstructorArgs([[], $config])
            ->onlyMethods(['createConnection'])->getMock();
        $queue->expects($this->exactly(2))->method('createConnection')->willReturnOnConsecutiveCalls(
            $this->throwException(new AMQPIOException('connect failed')), $second
        );
        $this->assertSame($second, $queue->getConnection());
        $this->assertSame($second, $queue->getConnection());
    }

    public function testADeadCachedProbeRestartsPreparationWithNewConfirmAndConsumerChannels(): void
    {
        $oldWriter = $this->channel();
        $oldProbe = $this->channel();
        $oldConsumer = $this->channel();
        $oldWriter->expects($this->once())->method('basic_publish');
        $oldProbe->expects($this->exactly(2))->method('queue_declare')->with('orders', true)
            ->willReturnOnConsecutiveCalls(['orders', 0], $this->throwException(new AMQPConnectionClosedException('shutdown', 320)));
        $old = $this->connection($oldWriter, $oldProbe, $oldConsumer);
        $newWriter = $this->channel();
        $newProbe = $this->channel();
        $newConsumer = $this->channel();
        $newWriter->expects($this->once())->method('confirm_select');
        $newWriter->expects($this->once())->method('basic_publish')->with($this->callback(static function ($message) {
            return $message->get('correlation_id') === 'second';
        }));
        $newWriter->expects($this->once())->method('wait_for_pending_acks_returns');
        $newProbe->expects($this->once())->method('queue_declare')->with('orders', true);
        $queue = $this->queue([$old, $this->connection($newWriter, $newProbe, $newConsumer)]);
        $queue->pushRaw('{"id":"first"}', 'orders', ['exchange' => '']);
        $this->assertSame($oldConsumer, $queue->getChannel());
        $this->assertSame('second', $queue->pushRaw('{"id":"second"}', 'orders', ['exchange' => '']));
        $this->assertSame($newConsumer, $queue->getChannel());
    }

    /** @dataProvider interruptedPublishes */
    public function testOnlyANewPublishCanUseTheNextHostAfterAnAmbiguousOutcome(string $method, string $phase): void
    {
        $old = $this->channel();
        $failure = $phase === 'confirm' ? new AMQPTimeoutException('timeout') : new AMQPIOException('write');
        $old->expects($this->once())->method($method)->willThrowException($failure);
        if ($phase === 'confirm') {
            $old->expects($this->once())->method('basic_publish');
        } else {
            $old->expects($this->never())->method('wait_for_pending_acks_returns');
        }
        $new = $this->channel();
        $new->expects($this->never())->method('publish_batch');
        $new->expects($this->once())->method('basic_publish')->with($this->callback(static function ($message) {
            return $message->get('correlation_id') === 'next';
        }));
        $queue = $this->queue([$this->connection($old, $this->channel()), $this->connection($new, $this->channel())]);
        try {
            if ($method === 'publish_batch') {
                $queue->bulk([new ExampleJob('first'), new ExampleJob('second')]);
            } else {
                $queue->push(new ExampleJob('first'));
            }
            $this->fail('An interrupted publish cannot be reported as successful.');
        } catch (PublishOutcomeUnknownException $exception) {
            $this->assertSame($phase, $exception->getPhase());
            $this->assertSame($failure, $exception->getPrevious());
        }
        $this->assertSame('next', $queue->pushRaw('{"id":"next"}', null, ['exchange' => '']));
    }

    public function interruptedPublishes(): array
    {
        return [
            ['basic_publish', 'write'],
            ['publish_batch', 'write'],
            ['wait_for_pending_acks_returns', 'confirm'],
        ];
    }

    public function testInterruptedStreamWriteWithConfirmsDisabledIsStillAmbiguous(): void
    {
        $channel = $this->channel();
        $channel->expects($this->never())->method('confirm_select');
        $channel->expects($this->once())->method('basic_publish')->willThrowException(new AMQPRuntimeException('Error sending data'));
        $queue = $this->queue([$this->connection($channel, $this->channel())], ['publish_confirm_timeout' => 0]);
        $this->expectException(PublishOutcomeUnknownException::class);
        $this->expectExceptionMessage('during write');
        $queue->push(new ExampleJob('invoice'));
    }

    public function testAnUnsettledDeliveryCannotMoveToTheNextHostDuringRelease(): void
    {
        $consumer = $this->channel();
        $writer = $this->channel();
        $old = $this->connection($consumer, $writer);
        $consumer->method('getConnection')->willReturn($old);
        $message = new AMQPMessage('{"id":"original"}');
        $message->setChannel($consumer)->setDeliveryInfo(42, false, '', 'orders');
        $consumer->expects($this->once())->method('basic_get')->willReturn($message);
        $consumer->expects($this->never())->method('basic_ack');
        $consumer->expects($this->never())->method('basic_reject');
        $writer->expects($this->once())->method('confirm_select')->willThrowException(new AMQPIOException('dead'));
        $writer->expects($this->never())->method('basic_publish');
        $new = $this->channel();
        $new->expects($this->never())->method('basic_publish');
        $new->expects($this->never())->method('basic_ack');
        $new->expects($this->never())->method('basic_reject');
        $queue = $this->queue([$old, $this->connection($new)]);
        $job = $queue->pop('orders');
        try {
            $job->release(5);
            $this->fail('A live release must not retry preparation after a disconnect.');
        } catch (AMQPIOException $exception) {
            $this->assertSame('dead', $exception->getMessage());
        }
        $this->assertSame($new, $queue->getChannel());
        $queue->ack($job);
        $queue->reject($job);
    }

    public function testNativeRetryCanFailOverBeforeWritingAndStillRequiresConfirmation(): void
    {
        $old = $this->channel();
        $old->expects($this->once())->method('queue_declare')->with('orders', true)
            ->willThrowException(new AMQPTimeoutException('probe timeout'));
        $old->expects($this->never())->method('basic_publish');
        $new = $this->channel();
        $new->expects($this->once())->method('queue_declare')->with('orders', true);
        $new->expects($this->once())->method('basic_publish')->with($this->anything(), '', 'orders', true);
        $new->expects($this->once())->method('wait_for_pending_acks_returns')->with(2.0);
        $queue = $this->queue([$this->connection($old), $this->connection($new)], ['publish_confirm_timeout' => 0]);
        $this->assertSame('retry', $queue->pushRaw('{"id":"retry"}', 'orders'));
    }

    public function testStrictPublishDoesNotCreateAMissingExchangeOrDelayQueue(): void
    {
        $writer = $this->channel();
        $writer->expects($this->never())->method('queue_declare');
        $writer->expects($this->never())->method('basic_publish');
        $probe = $this->channel();
        $probe->expects($this->once())->method('exchange_declare')->with('events', '', true)
            ->willThrowException(new AMQPProtocolChannelException(404, 'missing', [40, 10]));
        $queue = $this->queue([$this->connection($writer, $probe)], ['require_predeclared' => true, 'exchange' => 'events']);
        $this->expectException(AMQPRuntimeException::class);
        $this->expectExceptionCode(404);
        $this->expectExceptionMessage('exchange [events] must be predeclared');
        $queue->later(5, new ExampleJob('first'));
    }

    private function channel(): AMQPChannel
    {
        $channel = $this->createMock(AMQPChannel::class);
        $channel->method('is_open')->willReturn(true);

        return $channel;
    }

    private function connection(AMQPChannel ...$channels): AbstractConnection
    {
        $connection = $this->createMock(AbstractConnection::class);
        $connection->expects($this->never())->method('reconnect');
        $connection->expects($this->exactly(count($channels)))->method('channel')->willReturnOnConsecutiveCalls(...$channels);

        return $connection;
    }

    private function queue(array $connections, array $options = []): RabbitMQQueue
    {
        $config = ['hosts' => ['first', 'second'], 'failover_backoff' => 0];
        $queue = $this->getMockBuilder(RabbitMQQueue::class)->setConstructorArgs([$options, $config])
            ->onlyMethods(['createConnection'])->getMock();
        $queue->setContainer($this->app);
        $queue->setConnectionName('rabbitmq');
        $queue->expects($this->exactly(count($connections)))->method('createConnection')
            ->willReturnCallback(function ($endpoint) use (&$connections, $config) {
                $index = key($connections);
                $this->assertSame($config['hosts'][$index], $endpoint['host']);
                $connection = current($connections);
                next($connections);

                return $connection;
            });

        return $queue;
    }
}
