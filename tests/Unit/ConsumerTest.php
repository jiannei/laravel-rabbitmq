<?php

namespace Jiannei\LaravelRabbitMQ\Tests\Unit;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Queue\WorkerOptions as LaravelWorkerOptions;
use InvalidArgumentException;
use Jiannei\LaravelRabbitMQ\Console\Commands\ConsumeCommand;
use Jiannei\LaravelRabbitMQ\Queue\Consumer;
use Jiannei\LaravelRabbitMQ\Queue\Jobs\RabbitMQJob;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use Jiannei\LaravelRabbitMQ\Queue\WorkerOptions;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;
use LogicException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

class ConsumerTest extends TestCase
{
    public function testCommandAcceptsAConsumerTagAndPassesNumericOptions()
    {
        $defaults = $this->commandOptions();
        $this->assertNull($defaults->consumerTag);
        $this->assertNull($defaults->xPriority);
        $this->assertSame(10, $defaults->prefetchCount);
        $this->assertSame(10, (new WorkerOptions())->prefetchCount);

        $options = $this->commandOptions([
            '--consumer-tag' => 'worker', '--x-priority' => '-2',
            '--prefetch-size' => '1024', '--prefetch-count' => '0',
            '--delay' => '1', '--memory' => '256', '--timeout' => '30',
            '--sleep' => '2', '--tries' => '5', '--force' => true, '--stop-when-empty' => true,
        ]);

        $this->assertSame('worker', $options->consumerTag);
        $this->assertSame([-2, 1024, 0], [$options->xPriority, $options->prefetchSize, $options->prefetchCount]);
        $this->assertSame([1, 256, 30, 2, 5], [
            $options->delay, $options->memory, $options->timeout, $options->sleep, $options->maxTries,
        ]);
        $this->assertTrue($options->force);
        $this->assertTrue($options->stopWhenEmpty);
    }

    public function testPrefetchCountCannotOverflowTheAmqpShort()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->commandOptions(['--prefetch-count' => '65536']);
    }

    public function testSubscribesOncePerQueueAndDispatchesToTheMatchingQueue()
    {
        $channel = $this->createMock(AMQPChannel::class);
        $channel->method('is_open')->willReturn(true);
        $channel->method('is_consuming')->willReturnOnConsecutiveCalls(true, true, false);
        $channel->expects($this->once())->method('basic_qos')->with(0, 10, false);
        $priority = ['x-priority' => ['I', 0]];
        $callbacks = [];
        $channel->expects($this->exactly(2))->method('basic_consume')->withConsecutive(
            ['orders', 'worker_orders', false, false, false, false, $this->isType('callable'), null, $priority],
            ['0', 'worker_0', false, false, false, false, $this->isType('callable'), null, $priority]
        )->willReturnCallback(function (...$args) use (&$callbacks) {
            $callbacks[] = $args[6];

            return $args[1];
        });
        $channel->expects($this->exactly(2))->method('wait')->willReturnCallback(function () use (&$callbacks) {
            $callback = array_shift($callbacks);
            $callback(new AMQPMessage('{}'));
        });

        $consumer = $this->consumer($channel);
        $options = $this->commandOptions(['--consumer-tag' => 'worker', '--x-priority' => '0']);
        $this->assertSame(0, $options->xPriority);
        $this->assertSame(0, $consumer->daemon('rabbitmq', ' orders, ,0, orders,0,', $options));
        $this->assertSame(['orders', '0'], $consumer->queues);
    }

    public function testEmptyEntriesDoNotCreateSubscriptionsOrChangeASingleTag()
    {
        $channel = $this->createMock(AMQPChannel::class);
        $channel->method('is_open')->willReturn(true);
        $channel->method('is_consuming')->willReturn(false);
        $channel->expects($this->once())->method('basic_consume')
            ->with('0', '0', false, false, false, false, $this->isType('callable'), null, []);
        $consumer = $this->consumer($channel);
        $options = $this->commandOptions(['--consumer-tag' => '0']);

        $this->assertSame(0, $consumer->daemon('rabbitmq', ' , , ', $options));
        $this->assertSame(0, $consumer->daemon('rabbitmq', '0, ,0', $options));
    }

    public function testLongTagsAreDistinctAndFitAnAmqpShortString()
    {
        $channel = $this->createMock(AMQPChannel::class);
        $channel->method('is_open')->willReturn(true);
        $channel->method('is_consuming')->willReturn(false);
        $tags = [];
        $channel->expects($this->exactly(2))->method('basic_consume')->willReturnCallback(function ($queue, $tag) use (&$tags) {
            $this->assertLessThanOrEqual(255, strlen($tag));
            $this->assertTrue(mb_check_encoding($tag, 'UTF-8'));
            $tags[] = $tag;

            return $tag;
        });

        $options = new WorkerOptions();
        $options->consumerTag = 'x'.str_repeat('队', 90);
        $this->consumer($channel)->daemon('rabbitmq', 'a,b', $options);
        $this->assertNotSame($tags[0], $tags[1]);
    }

    public function testStopWhenEmptyCancelsTheTagsReturnedByTheBroker()
    {
        $channel = $this->createMock(AMQPChannel::class);
        $channel->method('is_open')->willReturn(true);
        $channel->method('is_consuming')->willReturnOnConsecutiveCalls(true, true, true, false);
        $channel->method('basic_consume')->willReturnOnConsecutiveCalls('first', 'second');
        $channel->expects($this->exactly(2))->method('basic_cancel')->withConsecutive(
            ['first', false, true], ['second', false, true]
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Worker stopped');
        $this->expectExceptionCode(Consumer::EXIT_SUCCESS);
        $options = $this->commandOptions(['--sleep' => '0', '--stop-when-empty' => true]);
        $this->consumer($channel)->daemon('rabbitmq', 'a,b', $options);
    }

    public function testClosedChannelStopsWithoutWaitingAgainOrCancelling()
    {
        $open = true;
        $channel = $this->createMock(AMQPChannel::class);
        $channel->method('is_open')->willReturnCallback(function () use (&$open) {
            return $open;
        });
        $channel->method('is_consuming')->willReturnOnConsecutiveCalls(true, true, false);
        $channel->method('basic_consume')->willReturn('tag');
        $channel->expects($this->once())->method('wait')->willReturnCallback(function () use (&$open) {
            $open = false;
        });
        $channel->expects($this->never())->method('basic_cancel');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Worker stopped');
        $this->expectExceptionCode(Consumer::EXIT_ERROR);
        $options = $this->commandOptions(['--sleep' => '0', '--stop-when-empty' => true]);
        $this->consumer($channel)->daemon('rabbitmq', 'a', $options);
    }

    private function commandOptions(array $input = []): WorkerOptions
    {
        $worker = $this->createMock(Consumer::class);
        $worker->method('daemon')->with('rabbitmq', $this->identicalTo('0'), $this->isInstanceOf(WorkerOptions::class))
            ->willReturnCallback(function ($connection, $queue, $options) use (&$result) {
                $result = $options;

                return 0;
            });
        $command = new ConsumeCommand($worker, $this->app['cache.store']);
        $command->setLaravel($this->app);
        (new CommandTester($command))->execute(['--queue' => '0'] + $input);

        return $result;
    }

    private function consumer(AMQPChannel $channel): Consumer
    {
        $queue = $this->createMock(RabbitMQQueue::class);
        $queue->method('getChannel')->willReturn($channel);
        $queue->method('getJobClass')->willReturn(RabbitMQJob::class);
        $manager = $this->createMock(Factory::class);
        $manager->method('connection')->with('rabbitmq')->willReturn($queue);

        return new class($manager, $this->app['events'], $this->createMock(ExceptionHandler::class), static function () {
            return false;
        }) extends Consumer {
            public $queues = [];

            protected function supportsAsyncSignals()
            {
                return false;
            }

            protected function runJob($job, $connectionName, LaravelWorkerOptions $options)
            {
                $this->queues[] = $job->getQueue();
            }

            public function stop($status = 0)
            {
                $this->cancelConsumers();
                throw new RuntimeException('Worker stopped', $status);
            }

            public function kill($status = 0)
            {
                throw new LogicException('Unexpected worker kill', $status);
            }
        };
    }
}
