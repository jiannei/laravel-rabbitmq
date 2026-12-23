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

use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Jiannei\LaravelRabbitMQ\Queue\Connectors\RabbitMQConnector;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;

class TopologyCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.connections.orders' => ['driver' => 'rabbitmq'],
            'queue.connections.other' => ['driver' => 'redis', 'connection' => 'default'],
        ]);

        $connector = $this->createMock(RabbitMQConnector::class);
        $connector->expects($this->never())->method('connect');
        $this->app->instance(RabbitMQConnector::class, $connector);
        Queue::addConnector('rabbitmq', static function () use ($connector) {
            return $connector;
        });
    }

    /** @dataProvider commands */
    public function testRejectsOtherDriversBeforeResolvingThem(string $command, array $arguments): void
    {
        $this->assertSame(1, Artisan::call($command, $arguments + ['connection' => 'other']));
        $this->assertStringContainsString('other', Artisan::output());
        $this->assertFalse(Queue::connected('other'));
    }

    public function commands(): array
    {
        return [
            ['rabbitmq:queue-declare', ['name' => 'invoices']],
            ['rabbitmq:exchange-declare', ['name' => 'events']],
            ['rabbitmq:queue-bind', ['queue' => 'invoices', 'exchange' => 'events']],
            ['rabbitmq:queue-delete', ['name' => 'invoices', '--force' => true]],
            ['rabbitmq:exchange-delete', ['name' => 'events', '--force' => true]],
            ['rabbitmq:queue-purge', ['queue' => 'invoices', '--force' => true]],
        ];
    }

    public function testZeroConnectionNameCannotFallBackToTheDefaultConnection(): void
    {
        config(['queue.connections.0' => ['driver' => 'rabbitmq']]);

        $this->assertSame(1, Artisan::call('rabbitmq:queue-purge', [
            'queue' => 'invoices', 'connection' => '0', '--force' => true,
        ]));
        $this->assertFalse(Queue::connected(config('queue.default')));
    }

    public function testRejectsMissingConnectionsAndUnexpectedQueueInstances(): void
    {
        $arguments = ['name' => 'invoices', '--force' => true];
        $this->assertSame(1, Artisan::call('rabbitmq:queue-delete', $arguments + ['connection' => 'missing']));
        $this->assertStringContainsString('missing', Artisan::output());

        $this->registerQueue(new NullQueue());
        $this->assertSame(1, Artisan::call('rabbitmq:queue-delete', $arguments + ['connection' => 'orders']));
        $this->assertStringContainsString('orders', Artisan::output());
    }

    /** @dataProvider destructiveCommands */
    public function testProductionRequiresConfirmationUnlessForced(string $command, array $arguments, string $method): void
    {
        $this->app->instance('env', 'production');
        $queue = $this->createMock(RabbitMQQueue::class);
        $queue->expects($this->once())->method('setConnectionName')->with('orders')->willReturnSelf();
        $queue->method('queueExists')->willReturn(true);
        $queue->method('exchangeExists')->willReturn(true);
        $queue->expects($this->once())->method($method)->with('invoices');
        $this->registerQueue($queue);

        $arguments += ['connection' => 'orders', '--no-interaction' => true];
        $this->assertSame(1, Artisan::call($command, $arguments));
        $this->assertFalse(Queue::connected('orders'));
        $this->assertSame(0, Artisan::call($command, $arguments + ['--force' => true]));
        $this->assertSame($queue, Queue::connection('orders'));
    }

    public function destructiveCommands(): array
    {
        return [
            ['rabbitmq:queue-delete', ['name' => 'invoices'], 'deleteQueue'],
            ['rabbitmq:exchange-delete', ['name' => 'invoices'], 'deleteExchange'],
            ['rabbitmq:queue-purge', ['queue' => 'invoices'], 'purge'],
        ];
    }

    private function registerQueue($queue): void
    {
        $connector = $this->createMock(RabbitMQConnector::class);
        $connector->expects($this->once())->method('connect')->willReturn($queue);
        Queue::addConnector('rabbitmq', static function () use ($connector) {
            return $connector;
        });
    }
}
