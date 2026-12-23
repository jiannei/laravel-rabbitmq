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

use InvalidArgumentException;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;

class QueueDeclareCommand extends TopologyCommand
{
    protected $signature = 'rabbitmq:queue-declare
                           {name : The name of the queue to declare}
                           {connection=rabbitmq : The name of the queue connection to use}
                           {--max-priority= : Override the classic queue priority limit (0 disables it)}
                           {--durable=1}
                           {--auto-delete=0}
                           {--quorum= : Override the queue type (1 for quorum, 0 for classic)}';

    protected $description = 'Declare queue';

    protected function executeOn(RabbitMQQueue $queue): void
    {
        $arguments = [];

        if ($this->option('max-priority') !== null) {
            $priority = filter_var($this->option('max-priority'), FILTER_VALIDATE_INT);
            if ($priority === false || $priority < 0 || $priority > 255) {
                throw new InvalidArgumentException('The --max-priority option must be an integer between 0 and 255.');
            }

            $arguments['x-max-priority'] = $priority;
        }

        if ($this->option('quorum') !== null) {
            $quorum = filter_var($this->option('quorum'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($quorum === null) {
                throw new InvalidArgumentException('The --quorum option must be 0 or 1.');
            }

            $arguments['x-queue-type'] = $quorum ? 'quorum' : 'classic';
        }

        $queue->declareQueue(
            $this->argument('name'),
            (bool) $this->option('durable'),
            (bool) $this->option('auto-delete'),
            $arguments
        );

        $this->info('Queue declared successfully.');
    }
}
