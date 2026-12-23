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

use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;

class QueueDeleteCommand extends TopologyCommand
{
    protected $destructive = true;

    protected $signature = 'rabbitmq:queue-delete
                           {name : The name of the queue to delete}
                           {connection=rabbitmq : The name of the queue connection to use}
                           {--unused=0 : Check if queue has no consumers}
                           {--empty=0 : Check if queue is empty}
                           {--force : Force the operation to run when in production}';

    protected $description = 'Delete queue';

    protected function executeOn(RabbitMQQueue $queue): void
    {
        if (! $queue->queueExists($this->argument('name'))) {
            $this->warn('Queue does not exist.');

            return;
        }

        $queue->deleteQueue(
            $this->argument('name'),
            (bool) $this->option('unused'),
            (bool) $this->option('empty')
        );

        $this->info('Queue deleted successfully.');
    }
}
