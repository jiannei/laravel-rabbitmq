<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Tests;

use Illuminate\Support\Facades\DB;
use Jiannei\LaravelRabbitMQ\Providers\LaravelServiceProvider;
use Monolog\Handler\NullHandler;

abstract class TestCase extends \Orchestra\Testbench\TestCase
{
    protected function getPackageProviders($app)
    {
        return [
            LaravelServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('app.debug', true);
        $app['config']->set('logging.default', 'daily');
        $app['config']->set('logging.channels.daily.path', dirname(__DIR__).'/tests/storage/logs/laravel.log');
    }

    protected function setUpFailedJobs(): void
    {
        config([
            'logging.default' => 'null',
            'logging.channels.null' => ['driver' => 'monolog', 'handler' => NullHandler::class],
            'database.default' => 'sqlite',
            'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'queue.failed' => ['database' => 'sqlite', 'table' => 'failed_jobs'],
        ]);
        DB::statement('CREATE TABLE failed_jobs (
            id INTEGER PRIMARY KEY, connection TEXT, queue TEXT, payload TEXT, exception TEXT, failed_at DATETIME
        )');
    }
}
