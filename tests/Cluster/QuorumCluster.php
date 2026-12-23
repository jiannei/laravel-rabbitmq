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

use Jiannei\LaravelRabbitMQ\Tests\Recovery\LaradockBrokers;
use RuntimeException;

final class QuorumCluster
{
    private const VHOST = 'laravel_rabbitmq_recovery';

    private $brokers;
    private $hosts;
    private $offline = [];
    private $queue;

    public function __construct(LaradockBrokers $brokers)
    {
        $this->brokers = $brokers;
        $this->hosts = $brokers->provision(3);
        foreach (array_slice($this->hosts, 1) as $host) {
            $brokers->exec($host, ['rabbitmqctl', '-q', 'join_cluster', 'rabbit@'.$this->hosts[0]]);
        }
        $this->awaitCluster();
    }

    public function failLeader(string $name): void
    {
        $before = $this->awaitQueue($name);
        $this->queue = $before['name'];
        $this->offline = [substr($before['leader'], strlen('rabbit@'))];
        $this->brokers->stop($this->offline);
        $after = $this->awaitQueue($this->queue);
        echo $this->queue.': '.$before['leader'].' -> '.$after['leader']." (2/3 online)\n";
    }

    public function rotateLeader(): void
    {
        $this->restore();
        $this->awaitReplication();
        // The rejoined node must now participate in the surviving majority.
        $this->failLeader($this->queue);
    }

    public function loseMajority(): void
    {
        $this->queue = 'cluster.majority';
        $this->awaitQueue($this->queue);
        $this->offline = array_slice($this->hosts, 1);
        $this->brokers->stop($this->offline);
    }

    public function failClientEndpoint(): void
    {
        $this->queue = 'cluster.inflight';
        $this->awaitQueue($this->queue);
        $this->awaitQueue('cluster.client');
        $this->awaitQueue('cluster.worker');
        // Target the verified client endpoint, regardless of which node leads either queue.
        $this->offline = [$this->hosts[0]];
        $this->brokers->stop($this->offline);
        $this->awaitQueue($this->queue);
        $this->awaitQueue('cluster.client');
        $this->awaitQueue('cluster.worker');
    }

    public function stopAll(): void
    {
        $this->queue = 'cluster.established';
        $this->awaitQueue($this->queue);
        $this->offline = $this->hosts;
        $this->brokers->stop($this->offline, true);
    }

    public function crashAll(): void
    {
        // Do not insert a CLI probe between the publisher confirms and the crash.
        $this->queue = 'cluster.fresh';
        $this->offline = $this->hosts;
        $this->brokers->stop($this->offline);
        $this->restore();
        $this->awaitQueue('cluster.established');
    }

    public function restore(): void
    {
        if ($this->queue === 'cluster.inflight') {
            $this->awaitQueue($this->queue);
        }
        $this->brokers->start($this->offline);
        $this->offline = [];
        $this->awaitCluster();
        $this->awaitQueue($this->queue);
    }

    public function state(): array
    {
        return ['host' => $this->online()[0] ?? null, 'queue' => $this->queue];
    }

    private function awaitCluster(): void
    {
        $host = $this->hosts[0];
        $this->brokers->exec($host, ['rabbitmqctl', '-q', 'await_online_nodes', '3', '--timeout', '20']);
        $status = $this->json($host, ['rabbitmqctl', '-q', 'cluster_status']);
        if (! empty($status['partitions']) || ! $this->sameNodes($this->hosts, $status['running_nodes'])) {
            throw new RuntimeException('Expected exactly three connected disposable nodes.');
        }
    }

    private function awaitQueue(string $name): array
    {
        $online = $this->online();
        $deadline = microtime(true) + 20;
        do {
            $queues = $this->json($online[0], [
                'rabbitmqctl', '-q', '--timeout', '5', 'list_queues', '-p', self::VHOST,
                'name', 'type', 'leader', 'members', 'online', 'messages_ready', 'messages_unacknowledged',
            ]);
            foreach ($queues as $queue) {
                if ($queue['name'] !== $name && ! ($name === 'laravel.delay.' && strpos($queue['name'], $name) === 0)) {
                    continue;
                }
                if ($queue['type'] === 'quorum' && $this->sameNodes($this->hosts, $queue['members'])
                    && $this->sameNodes($online, $queue['online']) && in_array($queue['leader'], $queue['online'], true)) {
                    if ($name === 'cluster.inflight') {
                        printf("%s: leader %s, %d ready, %d unacknowledged (%d/3 online)\n", $name, $queue['leader'],
                            $queue['messages_ready'], $queue['messages_unacknowledged'], count($online));
                    }

                    return $queue;
                }
            }
            usleep(250000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException("Expected an elected leader and the correct replicas for {$name}: ".json_encode($queues));
    }

    private function awaitReplication(): void
    {
        $deadline = microtime(true) + 15;
        do {
            $replicas = $this->json($this->hosts[0], [
                'rabbitmq-queues', '-q', 'quorum_status', '-p', self::VHOST, $this->queue,
            ]);
            $leaders = array_filter($replicas, static function ($replica) {
                return $replica['Raft State'] === 'leader';
            });
            $commit = count($leaders) === 1 ? reset($leaders)['Commit Index'] : 0;
            $synced = array_filter($replicas, static function ($replica) use ($commit) {
                return $replica['Membership'] === 'voter' && $replica['Last Applied'] >= $commit
                    && $replica['Last Written'] >= $commit;
            });
            if ($commit > 0 && $this->sameNodes($this->hosts, array_column($synced, 'Node Name'))) {
                echo "All three voters wrote and applied commit {$commit}.\n";

                return;
            }
            usleep(250000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException('The returning voter did not catch up: '.json_encode($replicas));
    }

    private function online(): array
    {
        return array_values(array_diff($this->hosts, $this->offline));
    }

    private function sameNodes(array $hosts, array $nodes): bool
    {
        $expected = array_map(static function ($host) {
            return 'rabbit@'.$host;
        }, $hosts);
        sort($expected);
        sort($nodes);

        return $expected === $nodes;
    }

    private function json(string $host, array $command): array
    {
        $output = $this->brokers->exec($host, array_merge($command, ['--formatter', 'json']));
        $data = json_decode($output, true);
        if (! is_array($data)) {
            throw new RuntimeException('Invalid RabbitMQ CLI response: '.$output);
        }

        return $data;
    }
}
