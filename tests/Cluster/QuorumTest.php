<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Tests\Cluster;

use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Jiannei\LaravelRabbitMQ\Queue\PublishOutcomeUnknownException;
use Jiannei\LaravelRabbitMQ\Tests\Jobs\ExampleJob;
use Jiannei\LaravelRabbitMQ\Tests\Recovery\ChecksQuorumMessages;
use Jiannei\LaravelRabbitMQ\Tests\Recovery\DropsFirstConfirm;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use Symfony\Component\Process\Process;

class QuorumTest extends TestCase
{
    use ChecksQuorumMessages;

    private $config;
    private $queue;
    private $worker;
    private $cachePath;

    protected function setUp(): void
    {
        parent::setUp();

        if (! getenv('RABBITMQ_RECOVERY_HOST')) {
            $this->markTestSkipped('Use composer test:cluster to start three disposable brokers.');
        }
        config(['queue.connections.automatic' => require __DIR__.'/connection.php']);
        $this->config = require __DIR__.'/../Recovery/connection.php';
        $this->config['options'] = ['quorum' => true, 'quorum_delay_queues' => true];
        $this->connect($this->config['connection']['host']);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->worker) {
                $this->worker->stop(2);
                File::deleteDirectory($this->cachePath);
            }
            if (Queue::connected('automatic')) {
                Queue::connection('automatic')->close();
            }
            if ($this->queue) {
                $this->queue->close();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testLeaderLossAndRejoiningReplicaPreserveConfirmedJobs(): void
    {
        $name = 'cluster.failover';
        $this->queue->declareQueue($name);
        $expected = $this->publishConfirmedPair($this->queue, $name);
        $this->transition('kill leader');
        $this->assertPairRecovered($this->queue, $name, $expected);

        $id = $this->queue->push(new ExampleJob('during outage'), '', $name);
        $this->transition('rotate leader');
        $processed = [];
        Queue::after(static function (JobProcessed $event) use (&$processed) {
            $processed[] = $event->job->getJobId();
        });
        Log::shouldReceive('info')->once()->with('during outage');
        $this->assertSame(0, Artisan::call('queue:work', [
            'connection' => $this->queue->getConnectionName(), '--queue' => $name, '--once' => true, '--sleep' => 0,
        ]));
        $this->assertSame([$id], $processed);
        $this->assertNull($this->queue->pop($name));
        $this->transition('restore leader');
    }

    public function testPublishingWithoutAMajorityNeverReportsSuccess(): void
    {
        $name = 'cluster.majority';
        $before = $this->queue->push(new ExampleJob('before'), '', $name);

        // Keep the existing AMQP connection to the surviving member, not a dead TCP endpoint.
        $this->transition('lose majority', false);
        try {
            $this->queue->push(new ExampleJob('uncertain'), '', $name);
            $this->fail('A minority replica must not confirm a publish.');
        } catch (AMQPTimeoutException|AMQPRuntimeException $exception) {
            fwrite(STDERR, 'Minority publish: '.get_class($exception)."\n");
            $this->assertTrue($exception instanceof AMQPTimeoutException || $exception->getMessage() === 'RabbitMQ rejected a published message.');
        } finally {
            $this->transition('restore majority', false);
        }

        $after = $this->queue->push(new ExampleJob('after'), '', $name);
        $ids = [];
        while (count($ids) < 4 && ($job = $this->queue->pop($name))) {
            $ids[] = $job->getJobId();
            $job->delete();
        }
        // A confirm timeout is ambiguous: the pending entry may commit once a majority returns.
        $this->assertSame($before, reset($ids));
        $this->assertSame($after, end($ids));
        $this->assertLessThanOrEqual(3, count($ids));
        $this->assertSame($ids, array_unique($ids));
        fwrite(STDERR, 'Messages recovered after minority publish: '.count($ids)."\n");
    }

    public function testDelayedJobExpiresAndRoutesWhileItsLeaderIsDown(): void
    {
        $name = 'cluster.delayed';
        $start = microtime(true);
        $id = $this->queue->later(10, new ExampleJob('delayed'), '', $name);
        $this->assertNull($this->queue->pop($name));
        $source = $this->transition('kill delay leader');
        $this->assertLessThan(10, microtime(true) - $start, 'The failover must occur before expiry.');

        $deadline = $start + 25;
        do {
            $job = $this->queue->pop($name);
            if ($job) {
                break;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        $this->assertNotNull($job, 'The delay queue did not forward the message while its leader was down.');
        $this->assertSame($id, $job->getJobId());
        $this->assertSame(1, $job->attempts());
        $death = $job->getRabbitMQMessage()->get('application_headers')->getNativeData()['x-death'][0];
        $this->assertSame($source, $death['queue']);
        $this->assertSame('expired', $death['reason']);
        $job->delete();
        $this->transition('restore delay leader');
        $this->assertNull($this->queue->pop($name));
    }

    public function testLostConfirmIsNotReplayedOnTheNextEndpoint(): void
    {
        $name = 'cluster.confirm';
        $this->queue->declareQueue($name);
        $config = config('queue.connections.automatic');
        $publisher = new DropsFirstConfirm(['publish_confirm_timeout' => 1] + $config['options'], ['lazy' => false] + $config['connection']);
        try {
            try {
                $publisher->pushRaw('{"id":"uncertain"}', $name, ['exchange' => '']);
                $this->fail('A dropped confirm must be reported to the publisher.');
            } catch (PublishOutcomeUnknownException $exception) {
                $this->assertSame('confirm', $exception->getPhase());
                $this->assertInstanceOf(AMQPTimeoutException::class, $exception->getPrevious());
                $this->assertSame(1, $publisher->faultChannel->dropped);
            }
            $this->assertSame(1, $this->queue->size($name));
            $next = $publisher->push(new ExampleJob('next'), '', $name);
            $endpoint = stream_socket_get_name($publisher->getConnection()->getIO()->getSocket(), true);
            $this->assertSame(gethostbyname($config['connection']['hosts'][1]).':5672', $endpoint);
            foreach (['uncertain', $next] as $expected) {
                $job = $this->queue->pop($name);
                $this->assertSame($expected, $job->getJobId());
                $job->delete();
            }
            $this->assertNull($this->queue->pop($name));
        } finally {
            $publisher->close();
        }
    }

    public function testPublisherAndRunningNativeWorkerMoveOffTheDeadClientEndpoint(): void
    {
        $hosts = config('queue.connections.automatic.connection.hosts');
        $queue = Queue::connection('automatic');
        $name = 'cluster.client';
        $queue->declareQueue($name);
        $queue->declareQueue('cluster.worker');
        $queue->declareQueue('cluster.inflight');
        $before = $queue->push(new ExampleJob('before'), '', $name);
        $reserved = $queue->push(new ExampleJob('reserved'), '', 'cluster.inflight');
        $inFlight = $queue->pop('cluster.inflight');
        $this->assertSame($reserved, $inFlight->getJobId());
        $connection = $queue->getConnection();
        $this->assertSame(gethostbyname($hosts[0]).':5672', stream_socket_get_name($connection->getIO()->getSocket(), true));
        $this->startWorker('cluster.worker');
        $this->assertProcessed($queue->push(new ExampleJob('warm'), '', 'cluster.worker'), $hosts[0]);
        $pid = $this->worker->getPid();

        // No close(), address replacement or retry by the test between these two sends.
        $this->barrier('kill client endpoint');
        $after = $queue->push(new ExampleJob('after'), '', $name);
        $this->assertNotSame($connection, $queue->getConnection());
        // The original delivery will be requeued by RabbitMQ, not republished by this stale job.
        $inFlight->release();
        $survivor = $queue->getConnection();
        $this->assertSame(gethostbyname($hosts[1]).':5672', stream_socket_get_name($survivor->getIO()->getSocket(), true));
        $this->assertProcessed($queue->push(new ExampleJob('live'), '', 'cluster.worker'), $hosts[1]);
        $this->assertSame($pid, $this->worker->getPid());

        config(['queue.connections.cold' => config('queue.connections.automatic')]);
        $cold = Queue::connection('cold');
        try {
            $this->assertSame(2, $cold->size($name));
            $this->assertSame(gethostbyname($hosts[1]).':5672', stream_socket_get_name($cold->getConnection()->getIO()->getSocket(), true));
        } finally {
            $cold->close();
        }
        foreach ([$before, $after] as $expected) {
            $job = $queue->pop($name);
            $this->assertSame($expected, $job->getJobId());
            $job->delete();
        }
        $this->assertNull($queue->pop($name));

        // Quorum may retain an unacknowledged basic.get while its node is unreachable.
        $redelivery = $this->awaitRedelivery();
        fwrite(STDERR, 'In-flight job available before rejoin: '.($redelivery ? 'yes' : 'no')."\n");
        $this->barrier('restore client endpoint');
        $redelivery = $redelivery ?: $this->awaitRedelivery();
        $this->assertNotNull($redelivery, 'The unacknowledged delivery did not return even after the node rejoined.');
        $this->assertSame($reserved, $redelivery->getJobId());
        $this->assertTrue($redelivery->getRabbitMQMessage()->isRedelivered());
        $redelivery->delete();
        $this->assertNull($queue->pop('cluster.inflight'));
        $this->assertSame(0, $queue->size($name));
        $this->assertSame($survivor, $queue->getConnection());
        $this->assertSame(0, $queue->size('cluster.worker'));
    }

    /** @group whole-cluster */
    public function testEstablishedAndFreshQuorumQueuesSurviveAllThreeNodesCrashing(): void
    {
        $established = 'cluster.established';
        $this->queue->declareQueue($established);
        $this->assertWorkerExitsDuringOutage($established);
        $this->assertTrue($this->queue->queueExists($established));

        // Neither pair was present during the clean restart; only the topology differs.
        $baseline = $this->publishConfirmedPair($this->queue, $established);
        $fresh = 'cluster.fresh';
        $this->queue->declareQueue($fresh);
        $expected = $this->publishConfirmedPair($this->queue, $fresh);
        $this->transition('crash all');

        $this->assertPairRecovered($this->queue, $established, $baseline);
        $this->assertPairRecovered($this->queue, $fresh, $expected);
    }

    private function awaitRedelivery()
    {
        $queue = Queue::connection('automatic');
        $deadline = microtime(true) + 10;
        do {
            if ($job = $queue->pop('cluster.inflight')) {
                return $job;
            }
            usleep(100000);
        } while (microtime(true) < $deadline);

        return null;
    }

    private function assertWorkerExitsDuringOutage(string $name): void
    {
        $queue = Queue::connection('automatic');
        $this->startWorker($name);
        $this->assertProcessed($queue->push(new ExampleJob('before shutdown'), '', $name), $this->config['connection']['host']);
        $this->queue->close();
        $this->barrier('stop all');
        try {
            $queue->push(new ExampleJob('offline'), '', $name);
            $this->fail('A publish must not succeed with all endpoints down.');
        } catch (AMQPRuntimeException $exception) {
            $this->assertStringContainsString('Lost connection: all RabbitMQ endpoints failed.', $exception->getMessage());
        }
        $this->assertSame(0, $this->worker->wait(), $this->worker->getErrorOutput());
        $this->assertStringContainsString('Lost connection: all RabbitMQ endpoints failed.', $this->worker->getErrorOutput());
        $this->barrier('restore all');
        $this->assertNull($queue->pop($name));
    }

    private function startWorker(string $name): void
    {
        $this->cachePath = sys_get_temp_dir().'/rabbitmq-cluster-'.bin2hex(random_bytes(12));
        mkdir($this->cachePath, 0700);
        $this->worker = new Process([
            PHP_BINARY, __DIR__.'/../Recovery/worker.php', $name, $this->cachePath, 'cluster',
        ], null, null, null, 50);
        $this->worker->start();
    }

    private function assertProcessed(string $id, string $host): void
    {
        $expected = 'endpoint '.gethostbyname($host).":5672\nprocessed {$id}\n";
        $deadline = microtime(true) + 12;
        while (strpos($this->worker->getOutput(), $expected) === false && $this->worker->isRunning() && microtime(true) < $deadline) {
            usleep(20000);
        }
        $this->assertStringContainsString($expected, $this->worker->getOutput(), $this->worker->getErrorOutput());
    }

    private function connect(string $host): void
    {
        if (! preg_match('/^rabbitmq-recovery-[a-f0-9]{16}$/D', $host)) {
            $this->fail('Expected a disposable cluster member.');
        }
        $this->config['connection']['host'] = $host;
        config(['queue.connections.'.$host => $this->config]);
        $this->queue = Queue::connection($host);
    }

    private function transition(string $phase, bool $reconnect = true): string
    {
        if ($reconnect) {
            $this->queue->close();
        }
        $state = $this->barrier($phase);
        if ($reconnect) {
            $this->connect($state['host']);
        } else {
            $this->assertSame($this->queue->getConnectionName(), $state['host']);
        }

        return $state['queue'];
    }

    private function barrier(string $phase): array
    {
        fwrite(STDERR, "\nRECOVERY: {$phase}\n");
        $read = [STDIN];
        $write = $except = [];
        $this->assertSame(1, stream_select($read, $write, $except, 75));
        $state = json_decode(fgets(STDIN), true);
        $this->assertSame($phase, $state['phase']);

        return $state;
    }
}
