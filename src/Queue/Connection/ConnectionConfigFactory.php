<?php

namespace Jiannei\LaravelRabbitMQ\Queue\Connection;

use Illuminate\Support\Arr;
use PhpAmqpLib\Connection\AMQPConnectionConfig;

class ConnectionConfigFactory
{
    /**
     * Create a config object from config array.
     */
    public static function make(array $config = []): AMQPConnectionConfig
    {
        if (! empty($config['hosts'])) {
            $config = Arr::first(Arr::shuffle($config['hosts'])) + $config;
        }

        return tap(new AMQPConnectionConfig(), function (AMQPConnectionConfig $connectionConfig) use ($config) {
            $lazy = filter_var($config['lazy'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $connectionConfig->setIsLazy($lazy ?? true);
            $connectionConfig->setIsSecure(filter_var($config['secure'] ?? false, FILTER_VALIDATE_BOOLEAN));

            if (! empty($config['network_protocol'])) {
                $connectionConfig->setNetworkProtocol($config['network_protocol']);
            }

            if ($connectionConfig->isSecure()) {
                self::getSLLOptionsFromConfig($connectionConfig, $config);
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

    protected static function getSLLOptionsFromConfig(AMQPConnectionConfig $connectionConfig, array $config): void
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
