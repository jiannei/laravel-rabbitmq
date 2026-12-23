<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Tests\Integration;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Jiannei\LaravelRabbitMQ\Queue\Consumer;
use Jiannei\LaravelRabbitMQ\Queue\Jobs\RabbitMQJob;
use Jiannei\LaravelRabbitMQ\Queue\WorkerOptions;
use Jiannei\LaravelRabbitMQ\Tests\Jobs\ExampleJob;
use Jiannei\LaravelRabbitMQ\Tests\Jobs\FailingJob;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;
use PhpAmqpLib\Exception\AMQPRuntimeException;

class RabbitMQTest extends TestCase
{
    private $queue;
    private $queues = [];
    private $exchange;

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('RABBITMQ_TEST_VHOST') !== 'laravel_rabbitmq_test') {
            $this->markTestSkipped('Use a dedicated laravel_rabbitmq_test vhost to run RabbitMQ integration tests.');
        }
    }

    protected function tearDown(): void
    {
        try {
            if ($this->queue) {
                foreach ($this->queues as $name) {
                    $this->queue->deleteQueue($name);
                }
                if ($this->exchange) {
                    $this->queue->deleteExchange($this->exchange);
                }
            }
        } finally {
            if ($this->queue) {
                $this->queue->close();
            }
            parent::tearDown();
        }
    }

    public function testNativeWorkerHandlesADispatchedJobAfterPollingAMissingQueue(): void
    {
        $this->connect([]);
        $name = 'test.'.Str::random(24);
        $this->queues[] = $name;
        Log::shouldReceive('info')->once()->with('invoice');

        ExampleJob::dispatch('invoice')->onConnection('integration')->onQueue($name);
        $this->assertSame(1, $this->queue->size($name));
        $this->assertSame(0, Artisan::call('queue:work', [
            'connection' => 'integration', '--queue' => $name.'.missing,'.$name, '--once' => true, '--sleep' => 0,
        ]));

        // Closing the channel returns an unacknowledged job to the queue.
        $this->queue->getChannel()->close();
        $this->assertSame(0, $this->queue->size($name));
    }

    public function testSubscriptionReceivesAMessageAfterAnIdleWait(): void
    {
        $this->connect([]);
        $name = $this->declareQueue();
        $loops = 0;
        Queue::looping(function () use (&$loops, $name) {
            $this->assertLessThan(5, ++$loops, 'The subscription did not consume the job in time.');
            if ($loops === 2) {
                ExampleJob::dispatch('subscription')->onConnection('integration')->onQueue($name);
            }
        });
        Log::shouldReceive('info')->once()->with('subscription');
        Queue::after(function (JobProcessed $event) use ($name) {
            $this->assertSame('integration', $event->job->getConnectionName());
            $this->assertSame($name, $event->job->getQueue());
            $delivery = $event->job->getRabbitMQMessage();
            $delivery->getChannel()->basic_cancel($delivery->getConsumerTag());
        });

        // Laravel's stop() and kill() terminate the entire PHP process, including PHPUnit.
        $worker = $this->getMockBuilder(Consumer::class)->setConstructorArgs([
            $this->app['queue'], $this->app['events'], $this->app[ExceptionHandler::class], static function () {
                return false;
            },
        ])->onlyMethods(['stop', 'kill', 'supportsAsyncSignals'])->getMock();
        $worker->expects($this->never())->method('stop');
        $worker->expects($this->never())->method('kill');
        $this->assertSame(0, $worker->daemon('integration', $name, new WorkerOptions()));
        $this->assertSame(0, $this->queue->size($name));
    }

    public function testImmediateAndDelayedReleaseDoNotBroadcastToOtherSubscribers(): void
    {
        $this->connectToExchange();
        $billing = $this->declareBoundQueue();
        $shipping = $this->declareBoundQueue();

        $id = $this->queue->push(new ExampleJob('order'), '', 'placed');
        $this->nextJob($shipping)->delete();
        $this->nextJob($billing)->release();
        $retry = $this->nextJob($billing);
        $this->assertSame($id, $retry->getJobId());
        $this->assertSame(2, $retry->attempts());
        $retry->release(1);

        $delayed = $this->nextJob($billing);
        $this->assertSame($id, $delayed->getJobId());
        $this->assertSame(3, $delayed->attempts());
        $delayed->delete();
        $this->assertNull($this->queue->pop($shipping));
    }

    /** @requires extension pdo_sqlite */
    public function testNativeRetryKeepsTheFailureUntilTheSubscriberQueueIsRestored(): void
    {
        $this->setUpFailedJobs();
        $this->connectToExchange();
        $billing = $this->declareBoundQueue();
        $shipping = $this->declareBoundQueue();

        $id = $this->queue->push(new FailingJob(), '', 'placed');
        $this->nextJob($shipping)->delete();
        $this->nextJob($billing)->release();
        $this->assertSame(0, Artisan::call('queue:work', [
            'connection' => 'integration', '--queue' => $billing, '--once' => true, '--tries' => 2, '--sleep' => 0,
        ]));
        $this->queue->getChannel()->close();
        $this->assertNull($this->queue->pop($billing));
        $this->assertSame(0, Artisan::call('queue:failed'));
        $this->assertStringContainsString($billing, Artisan::output());

        $failer = $this->app['queue.failer'];
        $failures = $failer->all();
        $this->assertCount(1, $failures);
        $failed = $failures[0];
        $this->assertSame('integration', $failed->connection);
        $this->assertSame($billing, $failed->queue);
        $arguments = ['id' => [$failed->id]];

        $this->queue->deleteQueue($billing);
        try {
            Artisan::call('queue:retry', $arguments);
            $this->fail('Retrying a missing subscriber queue must fail.');
        } catch (AMQPRuntimeException $exception) {
            $this->assertSame(312, $exception->getCode());
        }
        $this->assertEquals($failed, $failer->find($failed->id));

        $this->queue->declareQueue($billing);
        $this->queue->bindQueue($billing, $this->exchange);
        $this->assertSame(0, Artisan::call('queue:retry', $arguments));
        $this->assertNull($failer->find($failed->id));
        $retried = $this->nextJob($billing);
        $this->assertSame($id, $retried->getJobId());
        $this->assertSame(1, $retried->attempts());
        $retried->delete();
        $this->assertNull($this->queue->pop($billing));
        $this->assertNull($this->queue->pop($shipping));
    }

    public function testUnroutablePublishIsReportedAndTheNextPublishCanSucceed(): void
    {
        $this->connectToExchange();
        try {
            $this->queue->push(new ExampleJob('unroutable'));
            $this->fail('An exchange without bindings must return the mandatory publication.');
        } catch (AMQPRuntimeException $exception) {
            $this->assertSame(312, $exception->getCode());
        }

        $name = $this->declareBoundQueue();
        $id = $this->queue->push(new ExampleJob('routed'));
        $job = $this->nextJob($name);
        $this->assertSame($id, $job->getJobId());
        $job->delete();
    }

    public function testPredeclaredQueuesRequireDeploymentAndRejectIncompatibleRedeclarations(): void
    {
        $this->connect(['require_predeclared' => true]);
        $name = 'test.'.Str::random(24);
        $this->queues[] = $name;
        try {
            $this->queue->later(1, new ExampleJob('missing'), '', $name);
            $this->fail('A missing destination must fail before creating a delay queue.');
        } catch (AMQPRuntimeException $exception) {
            $this->assertSame(404, $exception->getCode());
            $this->assertFalse($this->queue->queueExists($name));
        }

        $arguments = ['name' => $name, 'connection' => 'integration', '--quorum' => '0'];
        $this->assertSame(0, Artisan::call('rabbitmq:queue-declare', $arguments));
        $this->assertSame(0, Artisan::call('rabbitmq:queue-declare', $arguments));
        $id = $this->queue->push(new ExampleJob('ready'), '', $name);
        try {
            Artisan::call('rabbitmq:queue-declare', $arguments + ['--max-priority' => '8']);
            $this->fail('An incompatible deployment must not replace the existing queue.');
        } catch (AMQPRuntimeException $exception) {
            $this->assertSame(406, $exception->getCode());
            $this->assertStringContainsString($name, $exception->getMessage());
        }
        $job = $this->nextJob($name);
        $this->assertSame($id, $job->getJobId());
        $job->delete();
        $this->queue->deleteQueue($name);
        $this->expectException(AMQPRuntimeException::class);
        $this->expectExceptionCode(404);
        $this->queue->bulk([new ExampleJob('removed')], '', $name);
    }

    public function testQuorumDelayQueueForwardsTheOriginalJobWithoutCountingTtlAsARetry(): void
    {
        $this->connect(['quorum_delay_queues' => true]);
        $name = $this->declareQueue();
        $id = $this->queue->later(1, new ExampleJob('delayed'), '', $name);
        $job = $this->nextJob($name);
        $this->assertSame($id, $job->getJobId());
        $headers = $job->getRabbitMQMessage()->get('application_headers')->getNativeData();
        $source = $headers['x-death'][0]['queue'];
        $this->assertStringStartsWith('laravel.delay.1000.', $source);
        $this->queues[] = $source;
        $this->assertSame('expired', $headers['x-death'][0]['reason']);
        $this->assertSame(1, $job->attempts());
        $job->delete();
    }

    public function testQuorumRedeliverySurvivesAChannelCloseAndASubsequentRelease(): void
    {
        $this->connect(['quorum' => true]);
        $name = $this->declareQueue();
        $id = $this->queue->push(new ExampleJob('quorum'), '', $name);
        $this->assertSame(1, $this->nextJob($name)->attempts());
        $this->queue->getChannel()->close();

        $redelivered = $this->nextJob($name);
        $this->assertSame(2, $redelivered->attempts());
        $redelivered->release();
        $released = $this->nextJob($name);
        $this->assertSame($id, $released->getJobId());
        $this->assertSame(3, $released->attempts());
        $released->delete();
    }

    private function connectToExchange(): void
    {
        $this->exchange = 'test.'.Str::random(24);
        $this->connect(['exchange' => $this->exchange, 'exchange_type' => 'fanout', 'exchange_routing_key' => 'orders.%s']);
        $this->queue->declareExchange($this->exchange, 'fanout');
    }

    private function connect(array $options): void
    {
        config(['queue.connections.integration' => [
            'driver' => 'rabbitmq',
            'options' => $options,
            'connection' => [
                'host' => getenv('RABBITMQ_TEST_HOST') ?: '127.0.0.1',
                'port' => getenv('RABBITMQ_TEST_PORT') ?: 5672,
                'vhost' => 'laravel_rabbitmq_test',
                'user' => getenv('RABBITMQ_TEST_USER') ?: 'guest',
                'password' => getenv('RABBITMQ_TEST_PASSWORD') ?: 'guest',
                'connection_timeout' => 3, 'channel_rpc_timeout' => 3,
            ],
        ]]);
        $this->queue = Queue::connection('integration');
    }

    private function declareQueue(): string
    {
        $name = 'test.'.Str::random(24);
        $this->queue->declareQueue($name);
        $this->queues[] = $name;

        return $name;
    }

    private function declareBoundQueue(): string
    {
        $name = $this->declareQueue();
        $this->queue->bindQueue($name, $this->exchange);

        return $name;
    }

    private function nextJob(string $name): RabbitMQJob
    {
        $deadline = microtime(true) + 5;
        do {
            if ($job = $this->queue->pop($name)) {
                return $job;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        $this->fail("Timed out waiting for queue [{$name}].");
    }
}
