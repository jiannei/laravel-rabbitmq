<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Jiannei\LaravelRabbitMQ\Providers\LaravelServiceProvider;
use Orchestra\Testbench\Foundation\Application;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = Application::create(Application::applicationBasePath());
$app->register(LaravelServiceProvider::class);
config([
    'queue.connections.recovery' => require ($argv[3] === 'cluster' ? __DIR__.'/../Cluster/connection.php' : __DIR__.'/connection.php'),
    'cache.default' => 'file',
    'cache.stores.file.path' => $argv[2],
    'logging.default' => 'stderr',
]);

Queue::after(static function (JobProcessed $event) use ($argv) {
    if ($argv[3] === 'cluster') {
        $socket = $event->job->getRabbitMQ()->getConnection()->getIO()->getSocket();
        fwrite(STDOUT, 'endpoint '.stream_socket_get_name($socket, true)."\n");
    }
    fwrite(STDOUT, 'processed '.$event->job->getJobId()."\n");
});

$drain = $argv[3] === 'drain';
exit(Artisan::call('queue:work', [
    'connection' => 'recovery', '--queue' => $argv[1], '--tries' => 3, '--timeout' => 15,
    '--stop-when-empty' => $drain, '--sleep' => $drain ? 0 : 1,
]));
