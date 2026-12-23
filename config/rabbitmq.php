<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

use Jiannei\LaravelRabbitMQ\Queue\Jobs\RabbitMQJob;
use Jiannei\LaravelRabbitMQ\Queue\QueueConfig;

$hosts = trim((string) env('RABBITMQ_HOSTS', ''));

return [
    'driver' => 'rabbitmq',
    'queue' => env('RABBITMQ_QUEUE', 'default'),
    'connection' => [
        'host' => env('RABBITMQ_HOST', '127.0.0.1'),
        'hosts' => $hosts === '' ? [] : array_map('trim', explode(',', $hosts)),
        'failover_backoff' => env('RABBITMQ_FAILOVER_BACKOFF', 100),
        'port' => env('RABBITMQ_PORT', 5672),
        'user' => env('RABBITMQ_USER', 'guest'),
        'password' => env('RABBITMQ_PASSWORD', 'guest'),
        'vhost' => env('RABBITMQ_VHOST', '/'),
        'lazy' => env('RABBITMQ_LAZY', true),
        'secure' => env('RABBITMQ_SECURE', false),
        'network_protocol' => env('RABBITMQ_NETWORK_PROTOCOL'),
        'ssl_ca_cert' => env('RABBITMQ_SSL_CA_CERT'),
        'ssl_cert' => env('RABBITMQ_SSL_CERT'),
        'ssl_key' => env('RABBITMQ_SSL_KEY'),
        'ssl_verify' => env('RABBITMQ_SSL_VERIFY'),
        'ssl_pass_phrase' => env('RABBITMQ_SSL_PASS_PHRASE'),
        'connection_timeout' => env('RABBITMQ_CONNECTION_TIMEOUT', 3.0),
        'read_timeout' => env('RABBITMQ_READ_TIMEOUT', 3.0),
        'write_timeout' => env('RABBITMQ_WRITE_TIMEOUT', 3.0),
        'channel_rpc_timeout' => env('RABBITMQ_CHANNEL_RPC_TIMEOUT', 0.0),
        'heartbeat' => env('RABBITMQ_HEARTBEAT', 0),
    ],
    'options' => [
        'publish_confirm_timeout' => env('RABBITMQ_PUBLISH_CONFIRM_TIMEOUT', QueueConfig::DEFAULT_PUBLISH_CONFIRM_TIMEOUT),
        'quorum_delay_queues' => env('RABBITMQ_QUORUM_DELAY_QUEUES', false),
        'require_predeclared' => env('RABBITMQ_REQUIRE_PREDECLARED', false),
        'job' => env('RABBITMQ_JOB', RabbitMQJob::class),
        'prioritize_delayed' => env('RABBITMQ_PRIORITIZE_DELAYED', false),
        'max_priority' => env('RABBITMQ_MAX_PRIORITY', 2),
        'exchange' => env('RABBITMQ_EXCHANGE', ''),
        'exchange_type' => env('RABBITMQ_EXCHANGE_TYPE', 'direct'),
        'exchange_routing_key' => env('RABBITMQ_EXCHANGE_ROUTING_KEY', '%s'),
        'reroute_failed' => env('RABBITMQ_REROUTE_FAILED', false),
        'failed_exchange' => env('RABBITMQ_FAILED_EXCHANGE', ''),
        'failed_routing_key' => env('RABBITMQ_FAILED_ROUTING_KEY', '%s.failed'),
        'quorum' => env('RABBITMQ_QUORUM', false),
    ],
];
