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

class QueuePurgeCommand extends TopologyCommand
{
    protected $destructive = true;

    protected $signature = 'rabbitmq:queue-purge
                           {queue}
                           {connection=rabbitmq : The name of the queue connection to use}
                           {--force : Force the operation to run when in production}';

    protected $description = 'Purge all messages in queue';

    protected function executeOn(RabbitMQQueue $queue): void
    {
        $queue->purge($this->argument('queue'));

        $this->info('Queue purged successfully.');
    }
}
