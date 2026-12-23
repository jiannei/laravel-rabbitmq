<?php

namespace Jiannei\LaravelRabbitMQ\Tests\Unit;

use Exception;
use Illuminate\Support\Facades\Log;
use Jiannei\LaravelRabbitMQ\Queue\Jobs\RabbitMQJob;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use Jiannei\LaravelRabbitMQ\Tests\Jobs\ExampleJob;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Exception\AMQPConnectionBlockedException;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use stdClass;

class RabbitMQQueueTest extends TestCase
{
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

    public function testReconnectReusesConnectionAndRechecksDestinationWithoutLoggingThePayload(): void
    {
        $old = $this->channel();
        $new = $this->channel();
        $probe = $this->channel();
        $probe->expects($this->exactly(2))->method('queue_declare')->with('events', true);
        $connection = $this->connection($old, $probe, $new, $probe);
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
        $this->assertSame('item-1', $queue->pushRaw('{"id":"item-1","data":"private"}', 'events'));
        $this->assertSame($new, $queue->getChannel());
        $queue->close();
        $queue->close();
    }

    public function testDelayedMessageUsesTheDelayQueueAndRoutesBackToTheOriginalQueue(): void
    {
        $channel = $this->channel();
        $connection = $this->connection($channel, $this->channel());
        $channel->expects($this->once())->method('queue_declare')
            ->willReturnCallback(function ($name, $passive, $durable, $exclusive, $autoDelete, $nowait, $arguments) {
                $this->assertSame('orders.delay.5000', $name);
                $this->assertSame([
                    'x-dead-letter-exchange' => '',
                    'x-dead-letter-routing-key' => 'orders',
                    'x-message-ttl' => 5000,
                    'x-expires' => 10000,
                ], $arguments->getNativeData());
            });
        $channel->expects($this->once())->method('basic_publish')
            ->with($this->isInstanceOf(AMQPMessage::class), '', 'orders.delay.5000', true);

        $this->assertSame('delayed', $this->queue($connection)->laterRaw(5, '{"id":"delayed"}', 'orders'));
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

    public function testBlockedPublishDoesNotReconnect(): void
    {
        $channel = $this->channel();
        $connection = $this->connection($channel, $this->channel());
        $connection->expects($this->never())->method('reconnect');
        $channel->expects($this->once())->method('basic_publish')->willThrowException(new AMQPConnectionBlockedException());

        $this->expectException(AMQPConnectionBlockedException::class);
        $this->queue($connection)->pushRaw('{}');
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
        $connection = $this->connection($old, $this->channel(), $new);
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
        $this->job($queue, $delivery, 2)->markAsFailed();
        $this->job($queue, $delivery, 3)->release();
    }

    public function testReleaseWaitsForConfirmationBeforeAck(): void
    {
        $delivery = $this->channel();
        $publisher = $this->channel();
        $connection = $this->connection($publisher, $this->channel());
        $queue = $this->queue($connection, ['publish_confirm_timeout' => 2]);
        $confirmed = false;
        $publisher->expects($this->once())->method('basic_publish')->willReturnCallback(function (AMQPMessage $message) {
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
        return new class($connection, $config) extends RabbitMQQueue {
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
