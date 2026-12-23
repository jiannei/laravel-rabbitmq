<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Tests\Recovery;

use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/** Host-side Docker controls. No Docker socket or cluster cookie is passed to PHPUnit. */
final class LaradockBrokers
{
    private $compose;
    private $containers = [];
    private $password;
    private $cookie;

    public function __construct()
    {
        $laradock = getenv('LARADOCK_PATH') ?: getenv('HOME').'/laradock';
        $this->compose = ['docker', 'compose', '-f', $laradock.'/docker-compose.yml', '-f', __DIR__.'/../Integration/laradock.yml'];
        $this->password = bin2hex(random_bytes(24));
        $this->cookie = bin2hex(random_bytes(24));
    }

    public function provision(int $count = 1): array
    {
        $source = $this->run(array_merge($this->compose, ['ps', '-q', 'rabbitmq']));
        if (! preg_match('/^[a-f0-9]{64}$/D', $source)) {
            throw new RuntimeException('Start one Laradock rabbitmq service before running recovery tests.');
        }
        $image = $this->inspect($source, '{{.Image}}');
        $env = [
            'RABBITMQ_RECOVERY_IMAGE' => $this->inspect($source, '{{.Config.Image}}'),
            'RABBITMQ_RECOVERY_PASSWORD' => $this->password,
        ];
        $compose = array_merge($this->compose, ['-f', __DIR__.'/laradock.yml']);
        if ($count > 1) {
            $compose = array_merge($compose, ['-f', __DIR__.'/../Cluster/laradock.yml']);
            $env['RABBITMQ_RECOVERY_COOKIE'] = $this->cookie;
        }

        for ($i = 0; $i < $count; $i++) {
            $host = 'rabbitmq-recovery-'.bin2hex(random_bytes(8));
            $id = $this->run(array_merge($compose, [
                'run', '--no-deps', '--pull', 'never', '-T', '-d', '--name', $host, 'rabbitmq-recovery',
            ]), $env + ['RABBITMQ_RECOVERY_HOST' => $host]);

            // Only immutable IDs of verified one-off containers can enter the fault/cleanup set.
            if (! preg_match('/^[a-f0-9]{64}$/D', $id) || $id === $source || $this->inspect($id, '{{.Name}}') !== '/'.$host) {
                throw new RuntimeException('Cannot verify the temporary RabbitMQ container.');
            }
            $this->containers[$host] = $id;
            if ($this->inspect($id, '{{.Image}}') !== $image) {
                throw new RuntimeException('The recovery and Laradock brokers must use the same image.');
            }
        }

        $hosts = array_keys($this->containers);
        $this->waitUntilHealthy($hosts);
        $this->exec($hosts[0], ['rabbitmqctl', '-q', 'set_user_tags', 'recovery']);
        $version = $this->exec($hosts[0], ['rabbitmq-diagnostics', '-q', 'server_version']);
        echo 'Testing disposable RabbitMQ '.$version.' ('.implode(', ', $hosts).')'."\n";

        return $hosts;
    }

    public function exec(string $host, array $command): string
    {
        return $this->run(array_merge(['docker', 'exec', '-u', 'rabbitmq', $this->id($host)], $command));
    }

    public function stop(array $hosts, bool $graceful = false): void
    {
        $ids = array_map([$this, 'id'], $hosts);
        $command = $graceful ? ['docker', 'stop', '--time', '20'] : ['docker', 'kill', '--signal', 'KILL'];
        $this->run(array_merge($command, $ids));
        $expected = $graceful ? '0' : '137';
        foreach ($ids as $id) {
            $code = $this->inspect($id, '{{.State.ExitCode}}');
            if ($code !== $expected) {
                throw new RuntimeException('Unexpected broker exit code: '.$code);
            }
        }
        echo 'Stopped '.implode(', ', $hosts).' (exit '.$expected.")\n";
    }

    public function start(array $hosts): void
    {
        // Start all members before waiting: a node may need its peers to recover metadata.
        $this->run(array_merge(['docker', 'start'], array_map([$this, 'id'], $hosts)));
        $this->waitUntilHealthy($hosts);
    }

    public function test(array $arguments, array $steps): int
    {
        $project = getenv('LARADOCK_PROJECT_PATH') ?: '/var/www/'.basename(dirname(__DIR__, 2));
        $input = new InputStream();
        $tests = new Process(array_merge($this->compose, [
            'exec', '-T', '-e', 'RABBITMQ_RECOVERY_HOST', '-e', 'RABBITMQ_RECOVERY_HOSTS', '-e', 'RABBITMQ_RECOVERY_PASSWORD',
            '-u', 'laradock', '-w', $project, 'workspace', 'vendor/bin/phpunit', '--do-not-cache-result',
        ], $arguments), null, [
            'RABBITMQ_RECOVERY_HOST' => key($this->containers),
            'RABBITMQ_RECOVERY_HOSTS' => implode(',', array_keys($this->containers)),
            'RABBITMQ_RECOVERY_PASSWORD' => $this->password,
        ], $input, 200);

        // Requests are fixed barriers, never container IDs, shell commands or arbitrary queue names.
        $pending = '';
        $tests->start(function ($type, $output) use (&$pending, &$steps, $input) {
            $pending .= $output;
            if (! preg_match('/^RECOVERY: ([a-z -]+)\n/m', $pending, $match)) {
                return;
            }
            $pending = '';
            if (! $steps || $steps[0][0] !== $match[1]) {
                throw new RuntimeException('Unexpected recovery request: '.$match[1]);
            }
            [, $action] = array_shift($steps);
            echo 'RECOVERY: '.$match[1]."\n";
            $input->write($action()."\n");
            if (! $steps) {
                $input->close();
            }
        });
        // wait() also waits for stdin, which stays open if PHPUnit fails before the last barrier.
        while ($tests->isRunning()) {
            $tests->checkTimeout();
            usleep(20000);
        }
        $status = $tests->getExitCode();
        $errors = preg_replace('/\nRECOVERY: [a-z -]+\n/', '', $tests->getErrorOutput());
        echo $this->redact($tests->getOutput().$errors);
        if ($status === 0 && $steps) {
            throw new RuntimeException('Not all broker recovery scenarios ran.');
        }

        return $status;
    }

    public function reportRecoveryErrors(): void
    {
        foreach ($this->containers as $host => $id) {
            $lines = explode("\n", $this->run(['docker', 'logs', '--tail', '350', $id]));
            foreach (preg_grep('/Quorum queue recovery:|\[error\]/i', $lines) as $line) {
                echo $host.': '.$this->redact($line)."\n";
            }
        }
    }

    public function remove(): void
    {
        if ($this->containers) {
            $this->run(array_merge(['docker', 'rm', '-f', '-v'], array_values($this->containers)));
            $this->containers = [];
        }
    }

    private function waitUntilHealthy(array $hosts): void
    {
        $deadline = microtime(true) + 35;
        foreach ($hosts as $host) {
            do {
                $state = $this->inspect($this->id($host), '{{.State.Status}}:{{.State.Health.Status}}');
                if ($state === 'running:healthy') {
                    continue 2;
                }
                usleep(500000);
            } while ($state === 'running:starting' && microtime(true) < $deadline);

            throw new RuntimeException("Temporary RabbitMQ {$host} did not become healthy: {$state}");
        }
    }

    private function id(string $host): string
    {
        if (! isset($this->containers[$host])) {
            throw new RuntimeException('Not a member of the disposable test environment: '.$host);
        }

        return $this->containers[$host];
    }

    private function inspect(string $id, string $format): string
    {
        return $this->run(['docker', 'inspect', '--format', $format, $id]);
    }

    private function run(array $command, array $env = []): string
    {
        return trim((new Process($command, null, $env, null, 45))->mustRun()->getOutput());
    }

    private function redact(string $text): string
    {
        return str_replace([$this->password, $this->cookie], '[redacted]', $text);
    }
}
