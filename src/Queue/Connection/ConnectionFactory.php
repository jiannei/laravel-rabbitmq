<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Queue\Connection;

use Exception;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Connection\AMQPConnectionFactory;

class ConnectionFactory
{
    /**
     * Create a Connection.
     *
     * @throws Exception
     */
    public static function make(array $config): AbstractConnection
    {
        return AMQPConnectionFactory::create(ConnectionConfigFactory::make($config));
    }
}
