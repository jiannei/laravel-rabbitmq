<?php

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
