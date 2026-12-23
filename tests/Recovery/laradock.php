<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

use Jiannei\LaravelRabbitMQ\Tests\Recovery\LaradockBrokers;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$predeclaredOnly = array_slice($argv, 1) === ['--predeclared'];
if ($argc > 1 && ! $predeclaredOnly) {
    throw new InvalidArgumentException('Usage: composer test:recovery [-- --predeclared]');
}

$brokers = new LaradockBrokers();
try {
    $hosts = $brokers->provision();
    $restart = static function (bool $graceful = false) use ($brokers, $hosts): string {
        $brokers->stop($hosts, $graceful);
        $brokers->start($hosts);

        return 'restarted';
    };
    $steps = [
        ['graceful restart', static function () use ($restart) {
            return $restart(true);
        }],
        ['crash restart', $restart],
    ];
    $options = [];
    if ($predeclaredOnly) {
        $options = ['--exclude-group', 'fresh-quorum'];
    } else {
        $steps[] = ['crash restart', $restart];
    }
    $status = $brokers->test(array_merge($options, ['tests/Recovery']), $steps);
    if ($status !== 0) {
        echo $brokers->exec($hosts[0], [
            'rabbitmqctl', '-q', 'list_queues', '-p', 'laravel_rabbitmq_recovery', 'name', 'type', 'state',
            'durable', 'messages_ready', 'messages_unacknowledged', 'messages_persistent',
        ])."\n";
        $brokers->reportRecoveryErrors();
    }
} finally {
    $brokers->remove();
}

exit($status);
