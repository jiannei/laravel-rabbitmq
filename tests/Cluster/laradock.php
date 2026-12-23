<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

use Jiannei\LaravelRabbitMQ\Tests\Cluster\QuorumCluster;
use Jiannei\LaravelRabbitMQ\Tests\Recovery\LaradockBrokers;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$partial = array_slice($argv, 1) === ['--partial'];
if ($argc > 1 && ! $partial) {
    throw new InvalidArgumentException('Usage: composer test:cluster [-- --partial]');
}

$brokers = new LaradockBrokers();
try {
    $cluster = new QuorumCluster($brokers);
    $phases = [
        'kill leader' => static function () use ($cluster) {
            $cluster->failLeader('cluster.failover');
        },
        'rotate leader' => [$cluster, 'rotateLeader'],
        'restore leader' => [$cluster, 'restore'],
        'lose majority' => [$cluster, 'loseMajority'],
        'restore majority' => [$cluster, 'restore'],
        'kill delay leader' => static function () use ($cluster) {
            $cluster->failLeader('laravel.delay.');
        },
        'restore delay leader' => [$cluster, 'restore'],
        'kill client endpoint' => [$cluster, 'failClientEndpoint'],
        'restore client endpoint' => [$cluster, 'restore'],
    ];
    $options = ['--stop-on-failure'];
    if ($partial) {
        $options = array_merge($options, ['--exclude-group', 'whole-cluster']);
    } else {
        $phases['stop all'] = [$cluster, 'stopAll'];
        $phases['restore all'] = [$cluster, 'restore'];
        $phases['crash all'] = [$cluster, 'crashAll'];
    }
    $steps = [];
    foreach ($phases as $phase => $action) {
        $steps[] = [$phase, static function () use ($phase, $action, $cluster) {
            $action();

            return json_encode(['phase' => $phase] + $cluster->state());
        }];
    }
    $status = $brokers->test(array_merge($options, ['tests/Cluster']), $steps);
    if ($status !== 0) {
        $brokers->reportRecoveryErrors();
    }
} finally {
    $brokers->remove();
}

exit($status);
