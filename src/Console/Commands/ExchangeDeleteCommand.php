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

class ExchangeDeleteCommand extends TopologyCommand
{
    protected $destructive = true;

    protected $signature = 'rabbitmq:exchange-delete
                            {name : The name of the exchange to delete}
                            {connection=rabbitmq : The name of the queue connection to use}
                            {--unused=0 : Check if exchange is unused}
                            {--force : Force the operation to run when in production}';

    protected $description = 'Delete exchange';

    protected function executeOn(RabbitMQQueue $queue): void
    {
        if (! $queue->exchangeExists($this->argument('name'))) {
            $this->warn('Exchange does not exist.');

            return;
        }

        $queue->deleteExchange(
            $this->argument('name'),
            (bool) $this->option('unused')
        );

        $this->info('Exchange deleted successfully.');
    }
}
