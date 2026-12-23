<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Tests\Recovery;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Jiannei\LaravelRabbitMQ\Tests\Jobs\ExampleJob;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use Symfony\Component\Process\Process;

class RecoveryTest extends TestCase
{
    use ChecksQuorumMessages;

    private $cachePath;
    private $queue;
    private $workers = [];

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $this->cachePath = sys_get_temp_dir().'/rabbitmq-worker-'.bin2hex(random_bytes(12));
        $app['config']->set('cache.default', 'file');
        $app['config']->set('cache.stores.file.path', $this->cachePath);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! getenv('RABBITMQ_RECOVERY_HOST')) {
            $this->markTestSkipped('Run composer test:recovery to provision a disposable broker.');
        }

        mkdir($this->cachePath, 0700);
        config(['queue.connections.recovery' => require __DIR__.'/connection.php']);
        $this->queue = Queue::connection('recovery');
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->workers as $worker) {
                $worker->stop(0);
            }
            if ($this->queue) {
                $this->queue->close();
            }
        } finally {
            File::deleteDirectory($this->cachePath);
            parent::tearDown();
        }
    }

    /** @dataProvider queueTypes */
    public function testKilledWorkerReturnsItsUnacknowledgedJob(string $type, int $attempts): void
    {
        $name = $this->declareQueue($type);
        $id = $this->queue->push(new RecoveryJob(), '', $name);
        $worker = $this->worker($name);
        $this->waitForOutput($worker, "handling {$id} 1 0");
        $this->assertSame(0, $this->queue->size($name));

        $worker->signal(SIGKILL)->wait();
        $this->assertSame(SIGKILL, $worker->getTermSignal());
        $this->waitForQueuedJob($name);

        Cache::forever('resume', true);
        $replacement = $this->worker($name);
        $this->assertSame([$id], $this->completed($replacement));
        $this->assertStringContainsString("handling {$id} {$attempts} 1", $replacement->getOutput());
        $this->assertNull($this->queue->pop($name));
    }

    public function queueTypes(): array
    {
        return ['classic' => ['classic', 1], 'quorum' => ['quorum', 2]];
    }

    public function testRestartFinishesTheCurrentJobAndLeavesTheNextForANewWorker(): void
    {
        $name = $this->declareQueue();
        $first = $this->queue->push(new RecoveryJob(), '', $name);
        $second = $this->queue->push(new RecoveryJob(), '', $name);
        $worker = $this->worker($name, false);
        $this->waitForOutput($worker, "handling {$first} 1 0");

        $this->assertSame(0, Artisan::call('queue:restart'));
        $this->assertTrue($worker->isRunning());
        Cache::forever('resume', true);
        $this->assertSame([$first], $this->completed($worker));
        $this->assertSame(1, $this->queue->size($name));
        $this->assertSame([$second], $this->completed($this->worker($name)));
        $this->assertNull($this->queue->pop($name));
    }

    public function testConcurrentWorkersDrainDistinctDeliveries(): void
    {
        $name = $this->declareQueue();
        $expected = [];
        for ($i = 0; $i < 20; $i++) {
            $expected[] = $this->queue->push(new RecoveryJob(), '', $name);
        }

        $first = $this->worker($name);
        $second = $this->worker($name);
        $this->waitForOutput($first, 'handling ');
        $this->waitForOutput($second, 'handling ');
        $this->assertSame(18, $this->queue->size($name));
        Cache::forever('resume', true);

        $processed = array_merge($this->completed($first), $this->completed($second));
        sort($expected);
        sort($processed);
        $this->assertSame($expected, $processed);
        $this->assertNull($this->queue->pop($name));
    }

    public function testLostPublisherConfirmTimesOutWithoutReplayingTheAcceptedJob(): void
    {
        $name = $this->declareQueue();
        $connection = config('queue.connections.recovery.connection');
        $publisher = new DropsFirstConfirm(['publish_confirm_timeout' => 1], $connection + ['lazy' => false]);

        try {
            try {
                $publisher->push(new ExampleJob('unknown outcome'), '', $name);
                $this->fail('Missing publisher confirm must not be treated as success.');
            } catch (AMQPTimeoutException $exception) {
                $this->assertSame(1, $publisher->faultChannel->dropped);
                $this->assertFalse($publisher->faultChannel->is_open());
            }
            $this->assertSame(1, $this->queue->size($name));
            $next = $publisher->push(new ExampleJob('next'), '', $name);
            $first = $this->queue->pop($name);
            $this->assertNotSame($next, $first->getJobId());
            $first->delete();
            $second = $this->queue->pop($name);
            $this->assertSame($next, $second->getJobId());
            $second->delete();
            $this->assertNull($this->queue->pop($name));
        } finally {
            $publisher->close();
        }
    }

    public function testPredeclaredQueuesSurviveBrokerCrashAndTheStaleWorkerExits(): void
    {
        $names = [$this->declareQueue(), $this->declareQueue('quorum')];
        // Establish the topology on disk, but publish both jobs only after the clean restart.
        $this->restartBroker('graceful');
        foreach ($names as $name) {
            $this->assertTrue($this->queue->queueExists($name), "Missing predeclared queue {$name}.");
        }

        $idle = $this->declareQueue();
        Cache::forever('resume', true);
        $id = $this->queue->push(new RecoveryJob(), '', $idle);
        $worker = $this->worker($idle, false);
        $this->waitForOutput($worker, "processed {$id}");

        $jobs = [];
        foreach ($names as $name) {
            $jobs[$name] = $this->queue->push(new RecoveryJob(), '', $name);
            $this->assertSame(1, $this->queue->size($name), "Missing confirmed job in {$name} before crash.");
        }

        $this->assertTrue($worker->isRunning());
        $this->restartBroker('crash');
        $this->assertSame([$id], $this->completed($worker));
        foreach ($jobs as $name => $expected) {
            $this->waitForQueuedJob($name);
            $this->assertSame([$expected], $this->completed($this->worker($name)));
            $this->assertNull($this->queue->pop($name));
        }
    }

    /** @group fresh-quorum */
    public function testFreshQuorumQueueRetainsBothConfirmedLaravelAndRawMessagesAfterCrash(): void
    {
        $classic = $this->declareQueue();
        $classicId = $this->queue->push(new RecoveryJob(), '', $classic);
        $name = $this->declareQueue('quorum');
        $expected = $this->publishConfirmedPair($this->queue, $name);
        $this->assertSame(1, $this->queue->size($classic));
        $this->restartBroker('crash');

        Cache::forever('resume', true);
        $this->waitForQueuedJob($classic);
        $this->assertSame([$classicId], $this->completed($this->worker($classic)));
        $this->assertNull($this->queue->pop($classic));

        $this->assertPairRecovered($this->queue, $name, $expected);
    }

    private function restartBroker(string $mode): void
    {
        $this->queue->close();
        fwrite(STDERR, "\nRECOVERY: {$mode} restart\n");
        $read = [STDIN];
        $write = $except = [];
        $this->assertSame(1, stream_select($read, $write, $except, 65));
        $this->assertSame("restarted\n", fgets(STDIN));
    }

    private function declareQueue(string $type = 'classic'): string
    {
        $name = 'test.'.$type.'.'.Str::random(24);
        $this->queue->declareQueue($name, true, false, ['x-queue-type' => $type]);

        return $name;
    }

    private function worker(string $queue, bool $drain = true): Process
    {
        $worker = new Process([
            PHP_BINARY, __DIR__.'/worker.php', $queue, $this->cachePath, $drain ? 'drain' : 'daemon',
        ], null, null, null, 25);
        $this->workers[] = $worker;
        $worker->start();

        return $worker;
    }

    private function waitForOutput(Process $worker, string $text): void
    {
        $deadline = microtime(true) + 6;
        while (strpos($worker->getOutput(), $text) === false && $worker->isRunning() && microtime(true) < $deadline) {
            usleep(20000);
        }
        $this->assertStringContainsString($text, $worker->getOutput(), $worker->getErrorOutput());
    }

    private function completed(Process $worker): array
    {
        $status = $worker->wait();
        $this->assertSame(0, $status, $worker->getErrorOutput());
        preg_match_all('/^processed (\w+)$/m', $worker->getOutput(), $matches);

        return $matches[1];
    }

    private function waitForQueuedJob(string $name): void
    {
        $deadline = microtime(true) + 5;
        while ($this->queue->size($name) === 0 && microtime(true) < $deadline) {
            usleep(50000);
        }
        $this->assertSame(1, $this->queue->size($name), "Expected one recovered job in {$name}.");
    }
}
