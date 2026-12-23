<?php

namespace Jiannei\LaravelRabbitMQ\Tests\Unit;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Jiannei\LaravelRabbitMQ\Queue\Connectors\RabbitMQConnector;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use Jiannei\LaravelRabbitMQ\Tests\Jobs\ExampleJob;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;

class ExampleTest extends TestCase
{
    public function testPackageRegistersItsConnectionAndConsumer(): void
    {
        $this->assertSame('rabbitmq', config('queue.default'));
        $this->assertInstanceOf(RabbitMQQueue::class, Queue::connection());
        $this->assertArrayHasKey('rabbitmq:consume', Artisan::all());
    }

    public function testDispatchAndConsumeOnceThroughLaravel(): void
    {
        $channel = $this->createMock(AMQPChannel::class);
        $channel->expects($this->once())->method('basic_publish')
            ->willReturnCallback(function (AMQPMessage $message) use (&$sent) {
                $sent = $message;
            });
        $channel->expects($this->once())->method('basic_get')->with('events')
            ->willReturnCallback(function () use (&$sent, $channel) {
                return $sent->setChannel($channel)->setDeliveryInfo(42, false, '', 'events');
            });
        $channel->method('is_open')->willReturn(true);
        $channel->expects($this->once())->method('basic_ack')->with(42, false);

        $queue = $this->getMockBuilder(RabbitMQQueue::class)->setConstructorArgs([[], []])
            ->onlyMethods(['getChannel', 'isQueueExists'])->getMock();
        $queue->method('getChannel')->willReturn($channel);
        $queue->method('isQueueExists')->willReturn(true);
        $connector = $this->createMock(RabbitMQConnector::class);
        $connector->method('connect')->willReturn($queue);
        Queue::addConnector('rabbitmq', static function () use ($connector) {
            return $connector;
        });
        Log::shouldReceive('info')->once()->with('test publish');

        ExampleJob::dispatch('test publish')->onQueue('events');
        $this->assertSame(0, Artisan::call('rabbitmq:consume', ['--once' => true, '--queue' => 'events', '--sleep' => 0]));
    }
}
