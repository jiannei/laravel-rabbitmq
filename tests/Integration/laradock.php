<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$laradock = getenv('LARADOCK_PATH') ?: getenv('HOME').'/laradock';
$project = getenv('LARADOCK_PROJECT_PATH') ?: '/var/www/'.basename(dirname(__DIR__, 2));
$compose = ['docker', 'compose', '-f', $laradock.'/docker-compose.yml', '-f', __DIR__.'/laradock.yml', 'exec', '-T'];
$ctl = static function (array $arguments, ?string $input = null) use ($compose): string {
    $command = array_merge($compose, ['-u', 'rabbitmq', 'rabbitmq', 'rabbitmqctl', '-s'], $arguments);

    return trim((new Process($command, null, null, $input, 20))->mustRun()->getOutput());
};

$vhost = 'laravel_rabbitmq_test';
if (! in_array($vhost, preg_split('/\R/', $ctl(['list_vhosts', 'name'])), true)) {
    $ctl(['add_vhost', $vhost]);
}

// Only the isolated vhost persists. Keep the temporary password out of command arguments.
$user = 'queue_test_'.bin2hex(random_bytes(8));
$password = bin2hex(random_bytes(24));
$ctl(['add_user', $user], $password."\n");

try {
    $ctl(['set_permissions', '-p', $vhost, $user, '.*', '.*', '.*']);
    $environment = [
        'RABBITMQ_TEST_HOST' => 'rabbitmq',
        'RABBITMQ_TEST_PORT' => '5672',

        'RABBITMQ_TEST_USER' => $user,
        'RABBITMQ_TEST_PASSWORD' => $password,
    ];
    foreach (array_keys($environment) as $key) {
        $compose[] = '-e';
        $compose[] = $key;
    }
    $command = array_merge($compose, [
        '-e', 'RABBITMQ_TEST_VHOST='.$vhost, '-u', 'laradock', '-w', $project, 'workspace',
        'vendor/bin/phpunit', '--do-not-cache-result', 'tests/Integration',
    ]);
    $tests = new Process($command, null, $environment, null, 90);
    $status = $tests->run(static function ($type, $output) use ($password) {
        echo str_replace($password, '[redacted]', $output);
    });
} finally {
    $ctl(['delete_user', $user]);
}

exit($status);
