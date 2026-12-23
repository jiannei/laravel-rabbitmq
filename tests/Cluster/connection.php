<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

$config = require __DIR__.'/../Recovery/connection.php';
$hosts = explode(',', (string) getenv('RABBITMQ_RECOVERY_HOSTS'));
if (count($hosts) !== 3 || count(array_unique($hosts)) !== 3 || $hosts[0] !== $config['connection']['host']
    || preg_grep('/^rabbitmq-recovery-[a-f0-9]{16}$/D', $hosts, PREG_GREP_INVERT)) {
    throw new RuntimeException('Expected three disposable RabbitMQ cluster members.');
}

$config['connection']['hosts'] = $hosts;
$config['options'] = ['quorum' => true, 'require_predeclared' => true];

return $config;
