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

use Exception;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Log;
use Jiannei\LaravelRabbitMQ\Queue\Jobs\RabbitMQJob;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use Jiannei\LaravelRabbitMQ\Tests\Jobs\ExampleJob;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Exception\AMQPConnectionBlockedException;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use stdClass;

class RabbitMQQueueTest extends TestCase
{
    public function testSizeUsesOneFreshProbeAndForgetsQueuesThatDisappear(): void
    {
        $ready = $this->channel();
        $missing = $this->channel();
        $check = $this->channel();
        $queue = $this->queue($this->connection($ready, $missing, $check));
        $ready->expects($this->once())->method('queue_declare')->with('orders', true)->willReturn(['orders', 7, 2]);
        $ready->expects($this->once())->method('close');
        foreach ([$missing, $check] as $channel) {
            $channel->expects($this->once())->method('queue_declare')->with('orders', true)
                ->willThrowException(new AMQPProtocolChannelException(404, 'missing', [50, 10]));
        }

        $this->assertSame(7, $queue->size('orders'));
        $this->assertSame(0, $queue->size('orders'));
        $this->assertFalse($queue->isQueueExists('orders'));
    }

    public function testQueueProbeDoesNotTreatPermissionFailuresAsEmptyQueues(): void
    {
        $probe = $this->channel();
        $probe->method('queue_declare')->willThrowException(new AMQPProtocolChannelException(403, 'forbidden', [50, 10]));
        $probe->expects($this->once())->method('close');

        $this->expectException(AMQPProtocolChannelException::class);
        $this->expectExceptionCode(403);
        $this->queue($this->connection($probe))->size();
    }

    public function testTimedOutGetCannotDeliverALateResponseToTheNextQueue(): void
    {
        $expired = $this->channel();
        $fresh = $this->channel();
        $queue = $this->queue($this->connection($expired, $fresh));
        $expired->expects($this->once())->method('basic_get')->with('billing')
            ->willThrowException(new AMQPTimeoutException('get timed out'));
        $expired->expects($this->once())->method('close');
        $fresh->expects($this->once())->method('basic_get')->with('shipping');

        try {
            $queue->pop('billing');
            $this->fail('The timeout must be reported to the worker.');
        } catch (AMQPTimeoutException $exception) {
            $this->assertNull($queue->pop('shipping'));
        }
    }

    public function testFailedChildDeclarationDoesNotCloseTheParentDeliveryChannel(): void
    {
        $delivery = $this->channel();
        $publisher = $this->channel();
        $probe = $this->channel();
        $declaration = $this->channel();
        $queue = $this->queue($this->connection($delivery, $publisher, $probe, $declaration));
        $queue->setConnectionName('rabbitmq');
        $queue->setContainer($this->app);
        $message = new AMQPMessage('{"id":"parent"}');
        $delivery->method('basic_get')->willReturn($message->setChannel($delivery)->setDeliveryInfo(5, false, '', 'parent'));
        $delivery->expects($this->never())->method('queue_declare');
        $delivery->expects($this->once())->method('basic_ack')->with(5, false);
        $probe->method('queue_declare')->willThrowException(new AMQPProtocolChannelException(404, 'missing', [50, 10]));
        $declaration->expects($this->once())->method('queue_declare')->with('child', false)
            ->willThrowException(new AMQPProtocolChannelException(406, 'incompatible', [50, 10]));
        $publisher->expects($this->never())->method('basic_publish');

        $parent = $queue->pop('parent');
        try {
            $queue->push(new ExampleJob('child'), '', 'child');
            $this->fail('Incompatible queue arguments must fail the child dispatch.');
        } catch (AMQPRuntimeException $exception) {
            $this->assertSame(406, $exception->getCode());
            $parent->delete();
        }
    }

    public function testConnectionIsLazyAndReusedUntilClosed(): void
    {
        $queue = new RabbitMQQueue([], ['lazy' => true]);
        $queue->close();
        $connection = $queue->getConnection();
        $this->assertFalse($connection->isConnected());
        $this->assertSame($connection, $queue->getConnection());
        $queue->close();
        $this->assertNotSame($connection, $queue->getConnection());
        $this->assertSame('0', $queue->getQueue('0'));
    }

    public function testInvalidJobClassRaisesAnActionableException(): void
    {
        $queue = new RabbitMQQueue(['job' => stdClass::class], []);
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Class stdClass must extend: '.RabbitMQJob::class);
        $queue->getJobClass();
    }

    public function testPayloadHooksReceiveTheResolvedQueueForAllDispatchMethods(): void
    {
        $channel = $this->channel();
        $queue = $this->queue($this->connection($channel, $this->channel()));
        $names = [];
        Queue::createPayloadUsing(static function ($connection, $name) use (&$names) {
            $names[] = $name;

            return [];
        });

        try {
            $queue->push(new ExampleJob('now'));
            $queue->later(5, new ExampleJob('later'));
            $queue->bulk([new ExampleJob('batch')]);
        } finally {
            Queue::createPayloadUsing(null);
        }

        $this->assertSame(['default', 'default', 'default'], $names);
    }

    public function testPriorityIsPreservedWithoutRestoringTheCommand(): void
    {
        $channel = $this->channel();
        $queue = $this->queue($this->connection($channel, $this->channel()), ['prioritize_delayed' => true]);
        $messages = [];
        $channel->expects($this->exactly(4))->method('basic_publish')
            ->willReturnCallback(static function (AMQPMessage $message) use (&$messages) {
                $messages[] = $message;
            });

        $job = new stdClass();
        $job->priority = '7';
        $id = $queue->push($job);
        $payload = $messages[0]->getBody();
        $this->assertSame(7, json_decode($payload, true)['rabbitmq_priority']);
        $this->assertSame($id, $queue->pushRaw($payload));
        $this->assertSame($id, $queue->laterRaw(5, $payload, null, 2));
        $job->priority = 0;
        $queue->later(5, $job);

        $this->assertSame([7, 7, 7, 0], array_map(static function (AMQPMessage $message) {
            return $message->get('priority');
        }, $messages));
    }

    public function testInvalidPrioritiesAreIgnoredAndAttemptsStayWithinTheAmqpPriorityRange(): void
    {
        $channel = $this->channel();
        $queue = $this->queue($this->connection($channel, $this->channel()), ['prioritize_delayed' => true]);
        $channel->expects($this->exactly(3))->method('basic_publish')
            ->willReturnCallback(static function (AMQPMessage $message) use (&$messages) {
                $messages[] = $message;
            });

        $queue->push((object) ['priority' => 256]);
        $queue->laterRaw(0, '{"rabbitmq_priority":-1}', null, 300);
        $queue->laterRaw(0, '{"rabbitmq_priority":true}', null, -1);

        $this->assertArrayNotHasKey('rabbitmq_priority', json_decode($messages[0]->getBody(), true));
        $this->assertSame(0, $messages[0]->get('priority'));
        $this->assertSame(255, $messages[1]->get('priority'));
        $this->assertSame(0, $messages[2]->get('priority'));
    }

    public function testRawCommandsAreOpaqueAndLegacyPayloadsKeepAttemptBasedPriority(): void
    {
        $channel = $this->channel();
        $queue = $this->queue($this->connection($channel, $this->channel()), ['prioritize_delayed' => true]);
        $payload = '{"id":"legacy","data":{"command":"opaque"}}';
        $channel->expects($this->once())->method('basic_publish')
            ->willReturnCallback(function (AMQPMessage $message) use ($payload) {
                $this->assertSame($payload, $message->getBody());
                $this->assertSame(2, $message->get('priority'));
            });

        $queue->laterRaw(0, $payload, null, 2);
    }

    public function testInitialPublishUsesTheConfiguredExchangeAndWaitsForConfirmationByDefault(): void
    {
        $publisher = $this->channel();
        $queue = $this->queue($this->connection($publisher, $this->channel()), [
            'exchange' => 'events', 'exchange_type' => 'topic', 'exchange_routing_key' => 'jobs.%s',
        ]);
        $publisher->expects($this->once())->method('confirm_select');
        $publisher->expects($this->once())->method('basic_publish')
            ->with($this->isInstanceOf(AMQPMessage::class), 'events', 'jobs.mail', true);
        $publisher->expects($this->once())->method('wait_for_pending_acks_returns')->with(2.0);

        $queue->push(new ExampleJob('hello'), '', 'mail');
    }

    public function testExplicitlyDisabledConfirmsDoNotAffectRetryOrWaitOnAnIdleConfirmChannel(): void
    {
        $publisher = $this->channel();
        $plain = $this->channel();
        $queue = $this->queue($this->connection($publisher, $plain, $this->channel()), ['publish_confirm_timeout' => 0]);
        $publisher->expects($this->once())->method('confirm_select');
        $publisher->expects($this->once())->method('wait_for_pending_acks_returns')->with(2.0);
        $publisher->expects($this->once())->method('basic_publish')->with($this->anything(), '', '.mail', true);
        $plain->expects($this->never())->method('confirm_select');
        $plain->expects($this->never())->method('wait_for_pending_acks_returns');
        $plain->expects($this->once())->method('basic_publish')->with($this->anything(), '', '.mail', true);

        $queue->pushRaw('{}', '.mail');
        $queue->push(new ExampleJob('hello'), '', '.mail');
    }

    public function testReconnectReusesConnectionAndRechecksDestinationWithoutLoggingThePayload(): void
    {
        $old = $this->channel();
        $new = $this->channel();
        $probe = $this->channel();
        $probe->expects($this->exactly(2))->method('queue_declare')->with('events', true);
        $consumer = $this->channel();
        $connection = $this->connection($old, $probe, $new, $probe, $consumer);
        $connection->expects($this->once())->method('reconnect');
        $connection->expects($this->once())->method('close');
        $old->expects($this->once())->method('basic_publish')->willReturnCallback(function ($message) use (&$sent) {
            $sent = $message;
            throw new AMQPConnectionClosedException('sensitive transport detail');
        });
        $new->expects($this->once())->method('basic_publish')->willReturnCallback(function ($message) use (&$sent) {
            $this->assertSame($sent, $message);
        });
        Log::shouldReceive('warning')->once()->with('RabbitMQ publish interrupted; retrying once.', [
            'id' => 'item-1', 'queue' => 'events', 'exchange' => '', 'destination' => 'events',
            'exception' => AMQPConnectionClosedException::class,
        ]);

        $queue = $this->queue($connection);
        $this->assertSame('item-1', $queue->pushRaw('{"id":"item-1","data":"private"}', 'events', ['exchange' => '']));
        $this->assertSame($consumer, $queue->getChannel());
        $queue->close();
        $queue->close();
    }

    public function testDelayedMessageUsesTheDelayQueueAndRoutesBackToTheOriginalQueue(): void
    {
        $channel = $this->channel();
        $connection = $this->connection($channel, $this->channel());
        $channel->expects($this->once())->method('queue_declare')
            ->willReturnCallback(function ($name, $passive, $durable, $exclusive, $autoDelete, $nowait, $arguments) {
                $this->assertStringStartsWith('laravel.delay.5000.', $name);
                $this->assertEquals([
                    'x-queue-type' => 'classic',
                    'x-dead-letter-exchange' => '',
                    'x-dead-letter-routing-key' => 'orders',
                    'x-message-ttl' => 5000,
                    'x-expires' => 10000,
                ], $arguments->getNativeData());
            });
        $channel->expects($this->once())->method('basic_publish')
            ->with($this->isInstanceOf(AMQPMessage::class), '', $this->stringStartsWith('laravel.delay.5000.'), true);

        $this->assertSame('delayed', $this->queue($connection)->laterRaw(5, '{"id":"delayed"}', 'orders'));
    }

    public function testDelayQueuesAreScopedToTheFinalRouteAndRedeclaredEvenAfterExpiration(): void
    {
        $names = [];
        $target = str_repeat('a', 250);
        foreach (['first', 'second', 'first'] as $exchange) {
            $publisher = $this->channel();
            $queue = $this->queue($this->connection($publisher, $this->channel()), [
                'exchange' => $exchange, 'exchange_type' => 'topic', 'exchange_routing_key' => 'src.%s',
            ]);
            $publisher->expects($this->exactly(2))->method('queue_declare')->willReturnCallback(
                function ($name, $passive, $durable, $exclusive, $autoDelete, $nowait, $arguments) use (&$names, $exchange, $target) {
                    $this->assertLessThanOrEqual(255, strlen($name));
                    $this->assertSame($exchange, $arguments->getNativeData()['x-dead-letter-exchange']);
                    $this->assertSame('src.'.$target, $arguments->getNativeData()['x-dead-letter-routing-key']);
                    $names[] = $name;
                }
            );
            $queue->later(10, new ExampleJob('first'), '', $target);
            $queue->later(10, new ExampleJob('next'), '', $target);
        }

        $this->assertSame($names[0], $names[1]);
        $this->assertNotSame($names[0], $names[2]);
        $this->assertSame($names[0], $names[4]);
    }

    public function testDelayedReleaseUsesTheActualQueueInsteadOfTheFanoutExchange(): void
    {
        $delivery = $this->channel();
        $publisher = $this->channel();
        $queue = $this->queue($this->connection($publisher), [
            'exchange' => 'orders', 'exchange_type' => 'fanout', 'exchange_routing_key' => 'jobs.%s',
            'quorum_delay_queues' => true, 'publish_confirm_timeout' => 0,
        ]);
        $publisher->expects($this->exactly(2))->method('queue_declare')->withConsecutive(
            ['billing', true],
            [$this->stringStartsWith('laravel.delay.3000.'), false, true, false, false, false, $this->callback(function (AMQPTable $args) {
                $arguments = $args->getNativeData();
                $this->assertSame('', $arguments['x-dead-letter-exchange']);
                $this->assertSame('billing', $arguments['x-dead-letter-routing-key']);
                $this->assertSame('quorum', $arguments['x-queue-type']);
                $this->assertSame('at-least-once', $arguments['x-dead-letter-strategy']);
                $this->assertSame('reject-publish', $arguments['x-overflow']);
                $this->assertArrayNotHasKey('x-expires', $arguments);

                return true;
            })]
        );
        $publisher->expects($this->once())->method('basic_publish')->with($this->callback(function (AMQPMessage $message) {
            $this->assertSame('{"id":"test"}', $message->getBody());
            $this->assertSame(['laravel' => ['attempts' => 6]], $message->get('application_headers')->getNativeData());

            return true;
        }), '', $this->stringStartsWith('laravel.delay.3000.'), true);
        $publisher->expects($this->once())->method('wait_for_pending_acks_returns')->with(2.0);
        $delivery->expects($this->once())->method('basic_ack')->with(11, false);

        $message = new AMQPMessage('{"id":"test"}', ['application_headers' => new AMQPTable([
            'laravel' => ['attempts' => 2], 'x-delivery-count' => 3,
        ])]);
        $message->setChannel($delivery)->setDeliveryInfo(11, true, 'orders', 'jobs.placed');
        (new RabbitMQJob($this->app, $queue, $message, 'rabbitmq', 'billing'))->release(3);
    }

    public function testMissingDelayTargetDoesNotCreateAReplacementOrAcknowledgeTheOriginal(): void
    {
        $delivery = $this->channel();
        $publisher = $this->channel();
        $publisher->expects($this->once())->method('queue_declare')->with('default', true)
            ->willThrowException(new AMQPProtocolChannelException(404, 'missing queue', [50, 10]));
        $publisher->expects($this->never())->method('basic_publish');
        $delivery->expects($this->never())->method('basic_ack');
        $delivery->expects($this->once())->method('basic_reject')->with(13, true);

        $this->expectException(AMQPProtocolChannelException::class);
        $this->job($this->queue($this->connection($publisher)), $delivery, 13)->release(5);
    }

    public function testLargeBatchesOnlyRetryTheUnconfirmedChunk(): void
    {
        $first = $this->channel();
        $second = $this->channel();
        $connection = $this->connection($first, $this->channel(), $second, $this->channel());
        $connection->expects($this->once())->method('reconnect');
        $first->expects($this->exactly(101))->method('batch_basic_publish');
        $first->expects($this->exactly(2))->method('publish_batch')
            ->willReturnOnConsecutiveCalls(null, $this->throwException(new AMQPConnectionClosedException()));
        $first->expects($this->once())->method('wait_for_pending_acks_returns');
        $second->expects($this->once())->method('batch_basic_publish');
        $second->expects($this->once())->method('publish_batch');
        $second->expects($this->once())->method('wait_for_pending_acks_returns');
        Log::shouldReceive('warning')->once();

        $this->queue($connection)->bulk(array_fill(0, 101, new ExampleJob('invoice')));
    }

    public function testBatchRetryDoesNotRewindGeneratorOrRegenerateIds(): void
    {
        $old = $this->channel();
        $new = $this->channel();
        $connection = $this->connection($old, $this->channel(), $new, $this->channel());
        $connection->expects($this->once())->method('reconnect');
        Log::shouldReceive('warning')->once()->with('RabbitMQ publish interrupted; retrying once.', [
            'count' => 2, 'exchange' => '', 'destination' => 'default', 'exception' => AMQPConnectionClosedException::class,
        ]);
        $ids = [];
        foreach ([$old, $new] as $index => $channel) {
            $channel->expects($this->exactly(2))->method('batch_basic_publish')
                ->willReturnCallback(function (AMQPMessage $message) use (&$ids, $index) {
                    $ids[$index][] = $message->get('correlation_id');
                });
        }
        $old->expects($this->once())->method('publish_batch')->willThrowException(new AMQPConnectionClosedException());
        $new->expects($this->once())->method('publish_batch');
        $jobs = static function () {
            yield new ExampleJob('first');
            yield new ExampleJob('second');
        };

        $this->queue($connection)->bulk($jobs());
        $this->assertNotSame($ids[0][0], $ids[0][1]);
        $this->assertSame($ids[0], $ids[1]);
    }

    public function testRetryDoesNotReplayAnInterruptedWriteEvenWhenAttemptsStartAtZero(): void
    {
        $publisher = $this->channel();
        $connection = $this->connection($publisher);
        $connection->expects($this->never())->method('reconnect');
        $publisher->expects($this->once())->method('basic_publish')
            ->willThrowException(new AMQPConnectionClosedException('write interrupted'));

        $this->expectException(AMQPConnectionClosedException::class);
        $this->queue($connection)->pushRaw('{"id":"failed-job"}', 'invoices');
    }

    public function testBlockedPublishDoesNotReconnect(): void
    {
        $channel = $this->channel();
        $connection = $this->connection($channel, $this->channel());
        $connection->expects($this->never())->method('reconnect');
        $channel->expects($this->once())->method('basic_publish')->willThrowException(new AMQPConnectionBlockedException());

        $this->expectException(AMQPConnectionBlockedException::class);
        $this->queue($connection)->pushRaw('{}');
    }

    public function testLaravelBulkCannotFlushAnUnrelatedLegacyRawBuffer(): void
    {
        $legacy = $this->channel();
        $batch = $this->channel();
        $queue = $this->queue($this->connection($this->channel(), $legacy, $batch), ['publish_confirm_timeout' => 0]);
        $legacy->expects($this->once())->method('batch_basic_publish');
        $legacy->expects($this->never())->method('publish_batch');
        $batch->expects($this->once())->method('batch_basic_publish');
        $batch->expects($this->once())->method('publish_batch');

        $queue->bulkRaw('{"id":"legacy"}');
        $queue->bulk([new ExampleJob('laravel')]);
    }

    public function testFailedBatchIsNotFlushedByTheNextPublish(): void
    {
        $failed = $this->channel();
        $next = $this->channel();
        $connection = $this->connection($failed, $this->channel(), $next);
        $connection->expects($this->never())->method('reconnect');
        $failed->expects($this->once())->method('publish_batch')->willThrowException(new AMQPConnectionBlockedException());
        $failed->expects($this->once())->method('close');
        $next->expects($this->once())->method('batch_basic_publish');
        $next->expects($this->once())->method('publish_batch');

        $queue = $this->queue($connection);
        try {
            $queue->bulk([new ExampleJob('failed')]);
            $this->fail('The failed batch must not be treated as published.');
        } catch (AMQPConnectionBlockedException $exception) {
            $queue->bulk([new ExampleJob('next')]);
        }
    }

    public function testConfirmTimeoutIsNotRetriedAndDoesNotReusePendingConfirms(): void
    {
        $old = $this->channel();
        $new = $this->channel();
        $connection = $this->connection($old, $new, $this->channel());
        $connection->expects($this->never())->method('reconnect');
        $old->expects($this->once())->method('confirm_select');
        $old->expects($this->once())->method('basic_publish');
        $old->expects($this->once())->method('wait_for_pending_acks_returns')->with(1.5)
            ->willThrowException(new AMQPTimeoutException('confirm timeout'));
        $old->expects($this->once())->method('close');
        $new->expects($this->once())->method('confirm_select');
        $new->expects($this->once())->method('publish_batch');
        $new->expects($this->once())->method('wait_for_pending_acks_returns')->with(1.5);

        $queue = $this->queue($connection, ['publish_confirm_timeout' => '1.5']);
        try {
            $queue->pushRaw('{}');
            $this->fail('An ambiguous publish must be reported to the caller.');
        } catch (AMQPTimeoutException $exception) {
            $this->assertSame('confirm timeout', $exception->getMessage());
        }
        $queue->bulk([new ExampleJob('next')]);
    }

    /** @dataProvider rejectedPublishes */
    public function testPublisherReportsRejectedMessages(string $listener, string $error): void
    {
        $channel = $this->channel();
        $connection = $this->connection($channel, $this->channel());
        $connection->expects($this->never())->method('reconnect');
        $channel->method($listener)->willReturnCallback(function ($callback) use (&$respond) {
            $respond = $callback;
        });
        $channel->method('wait_for_pending_acks_returns')->willReturnCallback(function () use (&$respond) {
            $respond(312);
        });

        $this->expectException(AMQPRuntimeException::class);
        $this->expectExceptionMessage($error);
        $this->queue($connection, ['publish_confirm_timeout' => 1])->pushRaw('{}');
    }

    public function rejectedPublishes(): array
    {
        return [
            ['set_nack_handler', 'rejected'],
            ['set_return_listener', 'unroutable'],
        ];
    }

    public function testDeliveryIsSettledOnceOnItsOriginalChannel(): void
    {
        $delivery = $this->channel();
        $current = $this->channel();
        $queue = $this->queue($this->connection($current));
        $queue->getChannel();
        $current->expects($this->never())->method('basic_ack');
        $current->expects($this->never())->method('basic_reject');
        $delivery->expects($this->once())->method('basic_ack')->with(11, false);
        $delivery->expects($this->once())->method('basic_reject')->with(12, false);

        $handled = $this->job($queue, $delivery, 11);
        $handled->delete();
        $handled->delete();
        $failed = $this->job($queue, $delivery, 12);
        $failed->markAsFailed();
        $failed->delete();
    }

    public function testCloseRequeuesAnUnfinishedJobBeforeClosingItsConnection(): void
    {
        $channel = $this->channel();
        $message = new AMQPMessage('{"id":"pending"}');
        $message->setChannel($channel)->setDeliveryInfo(19, false, '', 'default');
        $channel->method('basic_get')->willReturn($message);
        $channel->expects($this->once())->method('basic_reject')->with(19, true);
        $connection = $this->connection($channel);
        $connection->expects($this->once())->method('close');
        $queue = $this->queue($connection);
        $queue->setConnectionName('rabbitmq');
        $queue->setContainer($this->app);

        $this->assertSame('pending', $queue->pop()->getJobId());
        $queue->close();
        $queue->close();
    }

    public function testClosedChannelDoesNotSendDeliveryTagsToAnotherChannel(): void
    {
        $delivery = $this->createMock(AMQPChannel::class);
        Log::shouldReceive('warning')->times(3)->with('RabbitMQ delivery channel closed before settlement.', ['id' => 'test']);
        $delivery->method('is_open')->willReturn(false);
        $delivery->expects($this->never())->method('basic_ack');
        $delivery->expects($this->never())->method('basic_reject');
        $connection = $this->createMock(AbstractConnection::class);
        $connection->expects($this->never())->method('channel');
        $queue = $this->queue($connection);

        $this->job($queue, $delivery, 1)->delete();
        $failed = $this->job($queue, $delivery, 2);
        $failed->markAsFailed();
        $failed->delete();
        $this->job($queue, $delivery, 3)->release();
    }

    public function testReleaseWaitsForConfirmationBeforeAck(): void
    {
        $delivery = $this->channel();
        $publisher = $this->channel();
        $connection = $this->connection($publisher, $this->channel());
        $queue = $this->queue($connection, [
            'exchange' => 'orders', 'exchange_type' => 'fanout', 'exchange_routing_key' => 'jobs.%s',
            'publish_confirm_timeout' => 0,
        ]);
        $confirmed = false;
        $publisher->expects($this->once())->method('basic_publish')->willReturnCallback(function (AMQPMessage $message, $exchange, $key, $mandatory) {
            $this->assertSame(['', 'default', true], [$exchange, $key, $mandatory]);
            $this->assertSame('test', $message->get('correlation_id'));
            $this->assertSame(1, $message->get('application_headers')->getNativeData()['laravel']['attempts']);
        });
        $publisher->method('wait_for_pending_acks_returns')->willReturnCallback(function () use (&$confirmed) {
            $confirmed = true;
        });
        $delivery->expects($this->once())->method('basic_ack')->willReturnCallback(function () use (&$confirmed) {
            $this->assertTrue($confirmed);
        });

        $this->job($queue, $delivery, 1)->release();
    }

    /** @dataProvider rejectedPublishes */
    public function testFailedConfirmationRequeuesTheOriginalWithoutAck(string $listener, string $error): void
    {
        $delivery = $this->channel();
        $publisher = $this->channel();
        $queue = $this->queue($this->connection($publisher), ['publish_confirm_timeout' => 0]);
        $publisher->method($listener)->willReturnCallback(static function ($callback) use (&$respond) {
            $respond = $callback;
        });
        $publisher->expects($this->once())->method('wait_for_pending_acks_returns')->willReturnCallback(static function () use (&$respond) {
            $respond(312);
        });
        $delivery->expects($this->never())->method('basic_ack');
        $delivery->expects($this->once())->method('basic_reject')->with(42, true);
        $publisher->expects($this->once())->method('close');

        $this->expectException(AMQPRuntimeException::class);
        $this->expectExceptionMessage($error);
        $this->job($queue, $delivery, 42)->release();
    }

    public function testFailedReleaseRequeuesTheOriginalInsteadOfRepublishingAfterReconnect(): void
    {
        $channel = $this->channel();
        $connection = $this->connection($channel, $this->channel());
        $connection->expects($this->never())->method('reconnect');
        $channel->expects($this->once())->method('basic_publish')->willThrowException(new AMQPConnectionClosedException());
        $channel->expects($this->never())->method('basic_ack');
        $channel->expects($this->once())->method('basic_reject')->with(42, true);

        $this->expectException(AMQPConnectionClosedException::class);
        $this->job($this->queue($connection), $channel, 42)->release();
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
        $connection->method('channel')->willReturnOnConsecutiveCalls(...$channels);

        return $connection;
    }

    private function queue(AbstractConnection $connection, array $config = []): RabbitMQQueue
    {
        return new class($connection, $config) extends RabbitMQQueue
        {
            public function __construct(AbstractConnection $connection, array $config)
            {
                parent::__construct($config, []);
                $this->connection = $connection;
            }
        };
    }

    private function job(RabbitMQQueue $queue, AMQPChannel $channel, int $tag): RabbitMQJob
    {
        $message = new AMQPMessage('{"id":"test"}');
        $message->setChannel($channel)->setDeliveryInfo($tag, false, '', 'default');

        return new RabbitMQJob($this->app, $queue, $message, 'rabbitmq', 'default');
    }
}
