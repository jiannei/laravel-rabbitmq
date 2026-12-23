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

use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Jiannei\LaravelRabbitMQ\Queue\Connectors\RabbitMQConnector;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use Jiannei\LaravelRabbitMQ\Tests\Jobs\ExampleJob;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;

class QueueLifecycleTest extends TestCase
{
    private $calls = [];

    public function testWorkerDispatchesTheNextJobAfterMiddlewareAndBeforeAcknowledgingTheOriginal(): void
    {
        config(['queue.default' => 'sync', 'queue.connections.orders' => ['driver' => 'rabbitmq']]);
        $this->registerRabbitMQ();

        Queue::before(function (JobProcessing $event) {
            $this->calls[] = 'processing:'.$event->job->getConnectionName().':'.$event->job->getQueue();
        });
        Queue::after(function () {
            $this->calls[] = 'processed';
        });
        $this->app->instance('trace.middleware', function (ExampleJob $job, $next) {
            $this->calls[] = 'middleware:before';
            $next($job);
            $this->calls[] = 'middleware:after';
        });
        Log::shouldReceive('info')->twice()->andReturnUsing(function ($message) {
            $this->calls[] = 'handle:'.$message;
        });

        dispatch((new ExampleJob('invoice'))->through('trace.middleware'))
            ->onConnection('orders')->onQueue('invoices')
            ->chain([(new ExampleJob('receipt'))->onConnection('orders')->onQueue('receipts')]);

        $this->assertSame(['publish:invoices'], $this->calls);
        $options = ['connection' => 'orders', '--once' => true, '--sleep' => 0];
        $this->assertSame(0, Artisan::call('queue:work', $options + ['--queue' => 'invoices']));
        $this->assertSame([
            'publish:invoices', 'processing:orders:invoices',
            'middleware:before', 'handle:invoice', 'middleware:after',
            'publish:receipts', 'ack:1', 'processed',
        ], $this->calls);

        $this->calls = [];
        $this->assertSame(0, Artisan::call('queue:work', $options + ['--queue' => 'receipts']));
        $this->assertSame(['processing:orders:receipts', 'handle:receipt', 'ack:2', 'processed'], $this->calls);
    }

    private function registerRabbitMQ(): void
    {
        $channel = $this->createMock(AMQPChannel::class);
        $channel->method('is_open')->willReturn(true);
        $pending = collect();
        $deliveryTag = 0;
        $channel->expects($this->exactly(2))->method('basic_publish')->with($this->anything(), '')
            ->willReturnCallback(function (AMQPMessage $message, $exchange, $key) use ($pending) {
                $this->calls[] = 'publish:'.$key;
                $pending->put($key, $message);
            });
        $channel->expects($this->exactly(2))->method('basic_get')
            ->willReturnCallback(static function ($queue) use ($pending, $channel, &$deliveryTag) {
                $message = $pending->pull($queue);

                return $message ? $message->setChannel($channel)->setDeliveryInfo(++$deliveryTag, false, '', $queue) : null;
            });
        $channel->expects($this->exactly(2))->method('basic_ack')->with($this->anything(), false)
            ->willReturnCallback(function ($tag) {
                $this->calls[] = 'ack:'.$tag;
            });
        $channel->expects($this->never())->method('basic_reject');

        $queue = $this->getMockBuilder(RabbitMQQueue::class)->setConstructorArgs([[], []])
            ->onlyMethods(['createChannel'])->getMock();
        $queue->method('createChannel')->willReturn($channel);
        $connector = $this->createMock(RabbitMQConnector::class);
        $connector->expects($this->once())->method('connect')->with(config('queue.connections.orders'))->willReturn($queue);
        Queue::addConnector('rabbitmq', static function () use ($connector) {
            return $connector;
        });
    }
}
