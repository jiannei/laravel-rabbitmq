<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Queue\Connectors;

use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Jiannei\LaravelRabbitMQ\Queue\Connection\ConnectionConfigFactory;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;

class RabbitMQConnector implements ConnectorInterface
{
    private const SSL_OPTIONS = [
        'cafile' => 'ssl_ca_cert',
        'local_cert' => 'ssl_cert',
        'local_key' => 'ssl_key',
        'verify_peer' => 'ssl_verify',
        'passphrase' => 'ssl_pass_phrase',
    ];

    /** @return RabbitMQQueue */
    public function connect(array $config): Queue
    {
        $config = self::normalize($config);

        return new RabbitMQQueue($config['options'], $config['connection'], $config['queue'] ?? 'default');
    }

    /**
     * Translate legacy keys before merging so explicit values win over inherited flat defaults.
     */
    public static function normalize(array $config, array $defaults = [], ?string $vhost = null): array
    {
        $connection = $config['connection'] ?? [];
        if ($connection === 'default') {
            $connection = [];
        }
        if (! is_array($connection)) {
            throw new InvalidArgumentException(sprintf(
                'RabbitMQ custom connection classes (%s) are no longer supported. Set "connection" to an array or "default".',
                is_string($connection) ? $connection : gettype($connection)
            ));
        }

        $options = $config['options'] ?? [];
        $connection += Arr::only($config, ['secure', 'lazy', 'network_protocol']);
        $connection += Arr::only($options, ['heartbeat']);
        foreach (self::SSL_OPTIONS as $key => $field) {
            if (isset($options['ssl_options'][$key])) {
                $connection += [$field => $options['ssl_options'][$key]];
            }
        }

        if (! empty($config['hosts']) && ! isset($connection['hosts']) && ! isset($connection['host'])) {
            $connection = self::withHosts($connection, $config['hosts']);
        }
        if ($vhost !== null && ! isset($connection['vhost'])) {
            $connection['vhost'] = $vhost;
        }
        if (! empty($defaults['connection']['hosts']) && ! isset($connection['host']) && ! isset($connection['hosts'])) {
            $connection = self::withHosts($connection, $defaults['connection']['hosts']);
        }
        // A host list replaces the inherited list, never merge brokers by numeric index.
        unset($defaults['connection']['hosts']);

        $options += Arr::only($config, ['after_commit']);
        if (is_array($options['queue'] ?? null)) {
            $options += $options['queue'];
        }
        if (isset($options['queue_max_priority'])) {
            $options += ['max_priority' => $options['queue_max_priority']];
        }

        unset($options['queue'], $options['queue_max_priority'], $options['heartbeat'], $options['ssl_options']);
        unset($config['hosts'], $config['secure'], $config['lazy'], $config['network_protocol'], $config['after_commit']);
        $config['connection'] = $connection;
        $config['options'] = $options;

        return array_replace_recursive($defaults, $config);
    }

    private static function withHosts(array $connection, $hosts): array
    {
        if (! is_array($hosts)) {
            throw new InvalidArgumentException('RabbitMQ hosts must be an array of endpoints.');
        }
        $hosts = array_map([ConnectionConfigFactory::class, 'endpoint'], $hosts);
        if (count($hosts) === 1) {
            return $connection + reset($hosts);
        }

        // Keep all candidates in the config cache, excluding fields explicitly overridden here.
        $connection['hosts'] = array_map(static function (array $host) use ($connection) {
            return array_diff_key($host, $connection);
        }, $hosts);

        return $connection;
    }
}
