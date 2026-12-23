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

use Illuminate\Support\Arr;
use InvalidArgumentException;
use PhpAmqpLib\Connection\AMQPConnectionConfig;

class ConnectionConfigFactory
{
    public static function endpoint($host, array $defaults = []): array
    {
        if (is_string($host)) {
            $host = ['host' => $host];
        }
        if (! is_array($host) || ! is_string($host['host'] ?? null) || trim($host['host']) === '' || isset($host['hosts'])) {
            throw new InvalidArgumentException('Each RabbitMQ endpoint requires a single non-empty host.');
        }
        $host['host'] = trim($host['host']);
        $host += $defaults;
        if (array_key_exists('port', $host)) {
            $port = filter_var($host['port'], FILTER_VALIDATE_INT);
            if (is_bool($host['port']) || $port === false || $port < 1 || $port > 65535) {
                throw new InvalidArgumentException('RabbitMQ port must be between 1 and 65535.');
            }
            $host['port'] = $port;
        }

        return $host;
    }

    public static function candidates(array $config): array
    {
        $hosts = $config['hosts'] ?? [];
        unset($config['hosts']);
        if ($hosts === []) {
            return [$config];
        }
        if (! is_array($hosts)) {
            throw new InvalidArgumentException('RabbitMQ hosts must be an array of endpoints.');
        }

        $candidates = [];
        foreach ($hosts as $host) {
            $candidate = self::endpoint($host, $config + ['port' => 5672]);
            $key = strtolower($candidate['host']).':'.$candidate['port'];
            if (isset($candidates[$key])) {
                throw new InvalidArgumentException('Duplicate RabbitMQ host and port in failover list.');
            }
            $candidates[$key] = $candidate;
        }

        return array_values($candidates);
    }

    /**
     * Create a config object from config array.
     */
    public static function make(array $config = []): AMQPConnectionConfig
    {
        if (! empty($config['hosts'])) {
            $config = self::candidates($config)[0];
        }

        return tap(new AMQPConnectionConfig(), function (AMQPConnectionConfig $connectionConfig) use ($config) {
            $lazy = filter_var($config['lazy'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $connectionConfig->setIsLazy($lazy ?? true);
            $connectionConfig->setIsSecure(filter_var($config['secure'] ?? false, FILTER_VALIDATE_BOOLEAN));

            if (! empty($config['network_protocol'])) {
                $connectionConfig->setNetworkProtocol($config['network_protocol']);
            }

            if ($connectionConfig->isSecure()) {
                self::getSSLOptionsFromConfig($connectionConfig, $config);
            }

            self::getHostFromConfig($connectionConfig, $config);
            self::getTimeoutFromConfig($connectionConfig, $config);
            self::getHeartbeatFromConfig($connectionConfig, $config);
        });
    }

    protected static function getHostFromConfig(AMQPConnectionConfig $connectionConfig, array $hostConfig): void
    {
        if (isset($hostConfig['host'])) {
            $connectionConfig->setHost($hostConfig['host']);
        }
        if (isset($hostConfig['port'])) {
            $connectionConfig->setPort($hostConfig['port']);
        }
        if (isset($hostConfig['vhost'])) {
            $connectionConfig->setVhost($hostConfig['vhost']);
        }
        if (isset($hostConfig['user'])) {
            $connectionConfig->setUser($hostConfig['user']);
        }
        if (isset($hostConfig['password'])) {
            $connectionConfig->setPassword($hostConfig['password']);
        }
    }

    protected static function getSSLOptionsFromConfig(AMQPConnectionConfig $connectionConfig, array $config): void
    {
        if ($sslCaCert = Arr::get($config, 'ssl_ca_cert')) {
            $connectionConfig->setSslCaCert($sslCaCert);
        }
        if ($sslCert = Arr::get($config, 'ssl_cert')) {
            $connectionConfig->setSslCert($sslCert);
        }
        if ($sslKey = Arr::get($config, 'ssl_key')) {
            $connectionConfig->setSslKey($sslKey);
        }
        if (isset($config['ssl_verify']) && $config['ssl_verify'] !== '') {
            $verify = filter_var($config['ssl_verify'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($verify !== null) {
                $connectionConfig->setSslVerify($verify);
            }
        }
        if (isset($config['ssl_pass_phrase'])) {
            $connectionConfig->setSslPassPhrase($config['ssl_pass_phrase']);
        }
    }

    protected static function getTimeoutFromConfig(AMQPConnectionConfig $connectionConfig, array $config): void
    {
        $connectionTimeout = $config['connection_timeout'] ?? null;
        if (is_numeric($connectionTimeout) && $connectionTimeout > 0) {
            $connectionConfig->setConnectionTimeout((float) $connectionTimeout);
        }

        $readTimeout = $config['read_timeout'] ?? null;
        if (is_numeric($readTimeout) && $readTimeout > 0) {
            $connectionConfig->setReadTimeout((float) $readTimeout);
        }

        $writeTimeout = $config['write_timeout'] ?? null;
        if (is_numeric($writeTimeout) && $writeTimeout > 0) {
            $connectionConfig->setWriteTimeout((float) $writeTimeout);
        }

        $channelRPCTimeout = $config['channel_rpc_timeout'] ?? null;
        if (is_numeric($channelRPCTimeout) && $channelRPCTimeout > 0) {
            $connectionConfig->setChannelRPCTimeout((float) $channelRPCTimeout);
        }
    }

    protected static function getHeartbeatFromConfig(AMQPConnectionConfig $connectionConfig, array $config): void
    {
        $heartbeat = Arr::get($config, 'heartbeat');

        if (is_numeric($heartbeat) && intval($heartbeat) > 0) {
            $connectionConfig->setHeartbeat((int) $heartbeat);
        }
    }
}
