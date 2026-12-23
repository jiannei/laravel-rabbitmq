<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Contracts\Queue\Factory;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;

abstract class TopologyCommand extends Command
{
    use ConfirmableTrait;

    protected $destructive = false;

    public function handle(Factory $queues): int
    {
        $name = $this->argument('connection');

        // QueueManager falls back to the default connection for a falsy name.
        if (! $name || $this->laravel['config']->get("queue.connections.{$name}.driver") !== 'rabbitmq') {
            $this->error("Queue connection [{$name}] is not configured for RabbitMQ.");

            return 1;
        }

        if ($this->destructive && ! $this->confirmToProceed()) {
            return 1;
        }

        $queue = $queues->connection($name);

        if (! $queue instanceof RabbitMQQueue) {
            $this->error("Queue connection [{$name}] did not resolve to a RabbitMQ queue.");

            return 1;
        }

        $this->executeOn($queue);

        return 0;
    }

    abstract protected function executeOn(RabbitMQQueue $queue): void;
}
