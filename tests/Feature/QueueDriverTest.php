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

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Jiannei\LaravelRabbitMQ\Queue\Connectors\RabbitMQConnector;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use Jiannei\LaravelRabbitMQ\Tests\Jobs\ExampleJob;
use Jiannei\LaravelRabbitMQ\Tests\Jobs\ProcessUser;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;

class QueueDriverTest extends TestCase
{
    public function testPackageRegistersItsConnectionAndConsumer(): void
    {
        $this->assertSame('rabbitmq', config('queue.default'));
        $this->assertInstanceOf(RabbitMQQueue::class, Queue::connection());
        $this->assertArrayHasKey('rabbitmq:consume', Artisan::all());
    }

    /** @dataProvider workerCommands */
    public function testDispatchAndConsumeOnceThroughLaravel(string $command): void
    {
        $channel = $this->mockChannel();
        $channel->expects($this->once())->method('basic_publish')
            ->willReturnCallback(function (AMQPMessage $message) use (&$sent) {
                $sent = $message;
            });
        $channel->expects($this->exactly(2))->method('basic_get')->withConsecutive(['high'], ['events'])
            ->willReturnCallback(function ($queue) use (&$sent, $channel) {
                return $queue === 'high' ? null : $sent->setChannel($channel)->setDeliveryInfo(42, false, '', 'events');
            });
        $channel->expects($this->once())->method('basic_ack')->with(42, false);
        Log::shouldReceive('info')->once()->with('test publish');

        ExampleJob::dispatch('test publish')->onQueue('events');
        $this->assertSame(0, Artisan::call($command, ['--once' => true, '--queue' => 'high,events', '--sleep' => 0]));
    }

    public function workerCommands(): array
    {
        return [['queue:work'], ['rabbitmq:consume']];
    }

    /** @requires extension pdo_sqlite */
    public function testOnlyTheWorkerRestoresModelsAndHandlesMissingRecords(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $user = new User();
        $user->timestamps = false;
        $user->save();

        $channel = $this->mockChannel();
        $channel->expects($this->exactly(2))->method('basic_publish')
            ->willReturnCallback(function (AMQPMessage $message) use (&$sent) {
                $sent = $message;
            });
        $channel->expects($this->once())->method('basic_get')->with('default')
            ->willReturnCallback(function () use (&$sent, $channel) {
                return $sent->setChannel($channel)->setDeliveryInfo(7, false, '', 'default');
            });
        $channel->expects($this->once())->method('basic_ack')->with(7, false);
        $channel->expects($this->never())->method('basic_reject');

        DB::enableQueryLog();
        $id = Queue::push(new ProcessUser($user));
        $this->assertSame([], DB::getQueryLog());
        $user->delete();
        DB::flushQueryLog();
        $this->assertSame($id, Queue::pushRaw($sent->getBody()));
        $this->assertSame([], DB::getQueryLog());

        $this->assertSame(0, Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]));
        $this->assertCount(1, DB::getQueryLog());
    }

    private function mockChannel(): AMQPChannel
    {
        $channel = $this->createMock(AMQPChannel::class);
        $channel->method('is_open')->willReturn(true);

        $queue = $this->getMockBuilder(RabbitMQQueue::class)->setConstructorArgs([[], []])
            ->onlyMethods(['getChannel', 'createChannel', 'queueExists'])->getMock();
        $queue->method('getChannel')->willReturn($channel);
        $queue->method('createChannel')->willReturn($channel);
        $queue->method('queueExists')->willReturn(true);
        $connector = $this->createMock(RabbitMQConnector::class);
        $connector->method('connect')->willReturn($queue);
        Queue::addConnector('rabbitmq', static function () use ($connector) {
            return $connector;
        });

        return $channel;
    }
}
