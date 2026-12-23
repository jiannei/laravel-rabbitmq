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

class ExchangeDeclareCommand extends TopologyCommand
{
    protected $signature = 'rabbitmq:exchange-declare
                            {name : The name of the exchange to declare}
                            {connection=rabbitmq : The name of the queue connection to use}
                            {--type=direct}
                            {--durable=1}
                            {--auto-delete=0}';

    protected $description = 'Declare exchange';

    protected function executeOn(RabbitMQQueue $queue): void
    {
        if ($queue->exchangeExists($this->argument('name'))) {
            $this->warn('Exchange already exists.');

            return;
        }

        $queue->declareExchange(
            $this->argument('name'),
            $this->option('type'),
            (bool) $this->option('durable'),
            (bool) $this->option('auto-delete')
        );

        $this->info('Exchange declared successfully.');
    }
}
