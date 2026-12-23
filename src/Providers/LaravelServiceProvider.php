<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Providers;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\ServiceProvider;
use Jiannei\LaravelRabbitMQ\Console\Commands\ConsumeCommand;
use Jiannei\LaravelRabbitMQ\Console\Commands\ExchangeDeclareCommand;
use Jiannei\LaravelRabbitMQ\Console\Commands\ExchangeDeleteCommand;
use Jiannei\LaravelRabbitMQ\Console\Commands\QueueBindCommand;
use Jiannei\LaravelRabbitMQ\Console\Commands\QueueDeclareCommand;
use Jiannei\LaravelRabbitMQ\Console\Commands\QueueDeleteCommand;
use Jiannei\LaravelRabbitMQ\Console\Commands\QueuePurgeCommand;
use Jiannei\LaravelRabbitMQ\Queue\Connectors\RabbitMQConnector;
use Jiannei\LaravelRabbitMQ\Queue\Consumer;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;

class LaravelServiceProvider extends ServiceProvider
{
    public function register()
    {
        if ($this->app->runningInConsole()) {
            $this->app->singleton('rabbitmq.consumer', function () {
                return new Consumer(
                    $this->app['queue'],
                    $this->app['events'],
                    $this->app[ExceptionHandler::class],
                    function () {
                        return $this->app->isDownForMaintenance();
                    }
                );
            });

            $this->app->singleton(ConsumeCommand::class, static function ($app) {
                return new ConsumeCommand(
                    $app['rabbitmq.consumer'],
                    $app['cache.store']
                );
            });

            $this->commands([
                ConsumeCommand::class,
                ExchangeDeclareCommand::class,
                ExchangeDeleteCommand::class,
                QueueBindCommand::class,
                QueueDeclareCommand::class,
                QueueDeleteCommand::class,
                QueuePurgeCommand::class,
            ]);
        }
    }

    public function boot()
    {
        $this->setupConfig();

        /** @var QueueManager $queue */
        $queue = $this->app['queue'];
        $queue->addConnector('rabbitmq', static function () {
            return new RabbitMQConnector();
        });

        $queue->stopping(function () use ($queue): void {
            foreach ($this->app['config']->get('queue.connections', []) as $name => $config) {
                if (($config['driver'] ?? null) !== 'rabbitmq' || ! $queue->connected($name)) {
                    continue;
                }

                $connection = $queue->connection($name);
                if ($connection instanceof RabbitMQQueue) {
                    $connection->close();
                }
            }
        });
    }

    protected function setupConfig(): void
    {
        if ($this->app->configurationIsCached()) {
            return;
        }

        $config = $this->app['config'];
        $connections = $config->get('queue.connections', []);
        $defaults = require dirname(__DIR__, 2).'/config/rabbitmq.php';
        if (($connections['rabbitmq']['driver'] ?? 'rabbitmq') === 'rabbitmq') {
            $defaults = RabbitMQConnector::normalize($connections['rabbitmq'] ?? [], $defaults);
            $connections['rabbitmq'] = $defaults;
        }

        foreach ($connections as $name => $connection) {
            if ($name !== 'rabbitmq' && ($connection['driver'] ?? null) === 'rabbitmq') {
                $connections[$name] = RabbitMQConnector::normalize($connection, $defaults, $name);
            }
        }

        $config->set('queue.connections', $connections);
    }
}
