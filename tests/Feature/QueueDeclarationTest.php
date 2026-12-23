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

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Jiannei\LaravelRabbitMQ\Queue\Connectors\RabbitMQConnector;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use Jiannei\LaravelRabbitMQ\Tests\Jobs\ExampleJob;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use RuntimeException;

class QueueDeclarationTest extends TestCase
{
    /** @dataProvider queueTypes */
    public function testCommandAndFirstPublishUseTheSameQueueArguments(bool $quorum, array $expected): void
    {
        $channel = $this->registerQueue($quorum);
        $declarations = [];
        $channel->expects($this->exactly(2))->method('queue_declare')->willReturnCallback(
            static function ($name, $passive, $durable, $exclusive, $autoDelete, $nowait, $arguments) use (&$declarations) {
                $declarations[] = $arguments->getNativeData();
            }
        );

        $this->assertSame(0, Artisan::call('rabbitmq:queue-declare', ['name' => 'invoices']));
        Queue::pushOn('invoices', new ExampleJob('invoice'));

        $expected += ['x-dead-letter-exchange' => 'failed', 'x-dead-letter-routing-key' => 'dead.invoices'];
        $this->assertEquals([$expected, $expected], $declarations);
    }

    public function queueTypes(): array
    {
        return [
            'classic' => [false, ['x-max-priority' => 8]],
            'quorum' => [true, ['x-queue-type' => 'quorum']],
        ];
    }

    public function testOnlyExplicitCommandOptionsOverrideQueueSettings(): void
    {
        $channel = $this->registerQueue(true);
        $channel->expects($this->exactly(2))->method('queue_declare')->willReturnCallback(
            function ($name, $passive, $durable, $exclusive, $autoDelete, $nowait, $arguments) {
                $args = $arguments->getNativeData();
                $this->assertSame('failed', $args['x-dead-letter-exchange']);
                $this->assertSame('dead.'.$name, $args['x-dead-letter-routing-key']);
                $this->assertSame('classic', $args['x-queue-type']);
                $this->assertSame($name === 'urgent' ? 4 : null, $args['x-max-priority'] ?? null);
            }
        );

        foreach (['urgent' => '4', 'normal' => '0'] as $name => $priority) {
            $this->assertSame(0, Artisan::call('rabbitmq:queue-declare', [
                'name' => $name, '--quorum' => '0', '--max-priority' => $priority,
            ]));
        }
    }

    public function testConflictingDeclarationsAreReportedWithoutDeletingTheExistingQueue(): void
    {
        $channel = $this->registerQueue(false, true);
        $channel->expects($this->never())->method('queue_delete');
        $channel->expects($this->once())->method('queue_declare')
            ->willThrowException(new AMQPProtocolChannelException(406, 'inequivalent arg', [50, 10]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('invoices');
        Artisan::call('rabbitmq:queue-declare', ['name' => 'invoices']);
    }

    private function registerQueue(bool $quorum, bool $exists = false): AMQPChannel
    {
        $channel = $this->createMock(AMQPChannel::class);
        $channel->method('is_open')->willReturn(true);
        $queue = $this->getMockBuilder(RabbitMQQueue::class)->setConstructorArgs([[
            'quorum' => $quorum, 'prioritize_delayed' => true, 'max_priority' => 8,
            'reroute_failed' => true, 'failed_exchange' => 'failed', 'failed_routing_key' => 'dead.%s',
            'publish_confirm_timeout' => 0,
        ], []])->onlyMethods(['createChannel', 'queueExists'])->getMock();
        $queue->method('createChannel')->willReturn($channel);
        $queue->method('queueExists')->willReturn($exists);
        $connector = $this->createMock(RabbitMQConnector::class);
        $connector->method('connect')->willReturn($queue);
        Queue::addConnector('rabbitmq', static function () use ($connector) {
            return $connector;
        });

        return $channel;
    }
}
