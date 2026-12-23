<?php

$host = getenv('RABBITMQ_RECOVERY_HOST');
$password = getenv('RABBITMQ_RECOVERY_PASSWORD');
if (! preg_match('/^rabbitmq-recovery-[a-f0-9]{16}$/D', (string) $host) || ! $password) {
    throw new RuntimeException('Use composer test:recovery with a disposable broker.');
}

return [
    'driver' => 'rabbitmq',
    'connection' => [
        'host' => $host,
        'port' => 5672,
        'user' => 'recovery',
        'password' => $password,
        'vhost' => 'laravel_rabbitmq_recovery',
        'connection_timeout' => 3,
        'channel_rpc_timeout' => 3,
    ],
];
