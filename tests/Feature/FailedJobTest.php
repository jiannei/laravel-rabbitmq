<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Jiannei\LaravelRabbitMQ\Queue\Connectors\RabbitMQConnector;
use Jiannei\LaravelRabbitMQ\Queue\Jobs\RabbitMQJob;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use Jiannei\LaravelRabbitMQ\Tests\Jobs\FailingJob;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

/** @requires extension pdo_sqlite */
class FailedJobTest extends TestCase
{
    private $message;

    private $onConfirm;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(ExceptionHandler::class, $this->createMock(ExceptionHandler::class));
        config(['queue.default' => 'rabbitmq']);
        $this->setUpFailedJobs();
    }

    public function testWorkerPreservesTheOriginalFailureWhenRejectThrows(): void
    {
        $channel = $this->registerQueue('topic');
        $channel->expects($this->once())->method('basic_reject')->with(42, false)
            ->willThrowException(new AMQPRuntimeException('Reject failed.'));
        $channel->expects($this->never())->method('basic_ack');

        $callbacks = $events = [];
        Event::listen('order.failed', static function ($exception) use (&$callbacks) {
            $callbacks[] = $exception;
        });
        Queue::failing(static function (JobFailed $event) use (&$events) {
            $events[] = $event;
        });

        $this->workOnce();

        $this->assertCount(1, $events);
        $exception = $events[0]->exception;
        $this->assertSame('Order processing failed.', $exception->getMessage());
        $this->assertSame([$exception], $callbacks);
        $failed = DB::table('failed_jobs')->get();
        $this->assertCount(1, $failed);
        $this->assertSame((string) $exception, $failed->first()->exception);
    }

    public function testWorkerDoesNotFailAJobAlreadyReturnedToTheBrokerByAReleaseError(): void
    {
        $queue = $this->createMock(RabbitMQQueue::class);
        $queue->method('canRespond')->willReturn(true);
        $queue->expects($this->once())->method('laterRaw')->willThrowException(new AMQPRuntimeException('Release failed.'));
        $queue->expects($this->once())->method('reject')->with($this->anything(), true);
        $queue->expects($this->never())->method('ack');
        $this->app->instance('release-handler', new class
        {
            public function fire($job): void
            {
                $job->release(5);
            }
        });
        $message = new AMQPMessage('{"job":"release-handler@fire","data":[],"maxTries":1}');
        $job = new RabbitMQJob($this->app, $queue, $message, 'rabbitmq', 'billing');
        $failures = 0;
        Queue::failing(static function () use (&$failures) {
            $failures++;
        });

        try {
            $this->app['queue.worker']->process('rabbitmq', $job, new WorkerOptions());
            $this->fail('The worker must report the publication error.');
        } catch (AMQPRuntimeException $exception) {
            $this->assertSame('Release failed.', $exception->getMessage());
            $this->assertTrue($job->isReleased());
            $this->assertSame(0, $failures);
        }
    }

    /** @dataProvider exchangeTypes */
    public function testRetryOnlyForgetsTheJobAfterConfirmedDeliveryToItsActualQueue(string $type): void
    {
        $consumer = $this->registerQueue($type);
        $this->workOnce();
        $failed = DB::table('failed_jobs')->first();
        $this->assertNotNull($failed);
        $arguments = ['id' => [$failed->id]];

        $waits = 0;
        $this->onConfirm = function ($publisher, $message, $onReturn) use ($consumer, $failed, &$waits) {
            $this->assertNotSame($consumer, $publisher);
            $this->assertNotNull(DB::table('failed_jobs')->find($failed->id));
            if (++$waits === 1) {
                $onReturn(312, 'NO_ROUTE', '', 'billing', $message);
            }
        };

        try {
            Artisan::call('queue:retry', $arguments);
            $this->fail('A mandatory return must fail queue:retry.');
        } catch (AMQPRuntimeException $exception) {
            $this->assertSame(1, $waits);
            $this->assertNotNull(DB::table('failed_jobs')->find($failed->id));
        }

        $this->assertSame(0, Artisan::call('queue:retry', $arguments));
        $this->assertSame(2, $waits);
        $this->assertNull(DB::table('failed_jobs')->find($failed->id));
        $retried = Queue::pop('billing');
        $this->assertSame(json_decode($failed->payload, true)['id'], $retried->getJobId());
        $this->assertSame(1, $retried->attempts());
    }

    public function exchangeTypes(): array
    {
        return [['fanout'], ['topic']];
    }

    private function registerQueue(string $type): AMQPChannel
    {
        $options = [
            'exchange' => 'orders',
            'exchange_type' => $type,
            'exchange_routing_key' => 'orders.%s',
            'publish_confirm_timeout' => 0,
        ];
        $queue = $this->getMockBuilder(RabbitMQQueue::class)->setConstructorArgs([$options, []])
            ->onlyMethods(['createChannel'])->getMock();
        $queue->method('createChannel')->willReturnCallback(function () {
            return $this->channel();
        });
        $connector = $this->createMock(RabbitMQConnector::class);
        $connector->method('connect')->willReturn($queue);
        Queue::addConnector('rabbitmq', static function () use ($connector) {
            return $connector;
        });

        return Queue::connection()->getChannel();
    }

    private function channel(): AMQPChannel
    {
        $channel = $this->createMock(AMQPChannel::class);
        $channel->method('is_open')->willReturn(true);
        $channel->method('basic_get')->with('billing')->willReturnCallback(function () use ($channel) {
            return $this->message->setChannel($channel);
        });

        // Confirm mode, pending publishes and the return listener belong to one channel.
        $confirming = false;
        $channel->method('confirm_select')->willReturnCallback(static function () use (&$confirming) {
            $confirming = true;
        });
        $channel->method('set_return_listener')->willReturnCallback(static function ($callback) use (&$onReturn) {
            $onReturn = $callback;
        });
        $channel->method('basic_publish')->willReturnCallback(
            function (AMQPMessage $message, $exchange, $key, $mandatory) use (&$confirming, &$pending) {
                $this->message = (clone $message)->setDeliveryInfo(42, false, $exchange, $key);
                if ($this->onConfirm) {
                    $this->assertSame(['', 'billing', true], [$exchange, $key, $mandatory]);
                    $this->assertTrue($confirming, 'Retry must enable publisher confirms before publishing.');
                    $pending = $message;
                }
            }
        );
        $channel->method('wait_for_pending_acks_returns')->willReturnCallback(function () use ($channel, &$pending, &$onReturn) {
            if ($pending) {
                $message = $pending;
                $pending = null;
                ($this->onConfirm)($channel, $message, $onReturn);
            }
        });

        return $channel;
    }

    private function workOnce(): void
    {
        Queue::pushOn('placed', new FailingJob());

        // The subscriber consumes a different queue from the original routing key, on its last attempt.
        $this->message->set('application_headers', new AMQPTable(['laravel' => ['attempts' => 2]]));
        Artisan::call('queue:work', ['--once' => true, '--queue' => 'billing', '--tries' => 3, '--sleep' => 0]);
    }
}
