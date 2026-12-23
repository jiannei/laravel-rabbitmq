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

use Closure;
use Exception;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PhpAmqpLib\Exception\AMQPChannelClosedException;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPDataReadException;
use PhpAmqpLib\Exception\AMQPIOException;
use PhpAmqpLib\Exception\AMQPIOWaitException;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Exception\AMQPSocketException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use Throwable;

/** @internal One ordered set of endpoints per Laravel queue connection. */
final class Failover
{
    private $hosts;
    private $disconnect;
    private $backoff;
    private $index = 0;
    private $running = false;

    public function __construct(array $config, Closure $disconnect)
    {
        $this->hosts = ConnectionConfigFactory::candidates($config);
        $this->disconnect = $disconnect;
        if ($this->enabled()) {
            $this->configureEndpoints($config);
        }
        $this->backoff = filter_var($config['failover_backoff'] ?? 100, FILTER_VALIDATE_INT);
        if ($this->backoff === false || $this->backoff < 0 || $this->backoff > 1000) {
            throw new InvalidArgumentException('failover_backoff must be between 0 and 1000 milliseconds.');
        }
    }

    private function configureEndpoints(array $config): void
    {
        unset($config['hosts']);
        $common = ConnectionConfigFactory::make($config);
        $first = ConnectionConfigFactory::make($this->hosts[0]);
        foreach ($this->hosts as $index => $host) {
            $connection = ConnectionConfigFactory::make($host);
            if ($connection->getVhost() !== $first->getVhost()) {
                throw new InvalidArgumentException('All RabbitMQ failover endpoints must use the same vhost.');
            }
            if (($common->isSecure() && ! $connection->isSecure())
                || ($common->isSecure() && $common->getSslVerify() !== false && $connection->getSslVerify() === false)
                || $connection->isSecure() !== $first->isSecure()
                || $connection->getNetworkProtocol() !== $first->getNetworkProtocol()
                || $connection->getSslVerify() !== $first->getSslVerify()) {
                throw new InvalidArgumentException('All RabbitMQ failover endpoints must use the same TLS and verification settings.');
            }

            // An unbounded channel.open or basic.get would prevent trying the next node.
            if (! $connection->getChannelRPCTimeout()) {
                $this->hosts[$index]['channel_rpc_timeout'] = min($connection->getReadTimeout(), $connection->getWriteTimeout());
            }
        }
    }

    public function enabled(): bool
    {
        return count($this->hosts) > 1;
    }

    public function current(): array
    {
        return $this->hosts[$this->index];
    }

    /** Only wrap operations that can safely start over, never a message write or confirm wait. */
    public function run(Closure $operation, bool $retry = true)
    {
        // A route may open several channels. Restart the entire preparation, not a nested RPC.
        if (! $this->enabled() || $this->running) {
            return $operation();
        }

        $this->running = true;
        try {
            $delay = $this->backoff;
            $remaining = count($this->hosts);
            while (true) {
                try {
                    return $operation();
                } catch (Exception $exception) {
                    if (! $this->invalidate($exception) || ! $retry) {
                        throw $exception;
                    }
                    if (--$remaining === 0) {
                        // Laravel 6's native Worker recognizes this phrase and exits for its supervisor.
                        throw new AMQPRuntimeException('Lost connection: all RabbitMQ endpoints failed.', 0, $exception);
                    }
                    Log::warning('RabbitMQ endpoint unavailable; trying the next host.', [
                        'exception' => get_class($exception), 'backoff_ms' => $delay,
                    ]);
                    if ($delay > 0) {
                        usleep($delay * 1000);
                        $delay = min(1000, $delay * 2);
                    }
                }
            }
        } finally {
            $this->running = false;
        }
    }

    public function invalidate(Throwable $exception): bool
    {
        if (! $this->enabled() || ! self::isTransportFailure($exception)) {
            return false;
        }

        $this->index = ($this->index + 1) % count($this->hosts);
        ($this->disconnect)();

        return true;
    }

    public static function isTransportFailure(Throwable $exception): bool
    {
        if ($exception instanceof AMQPConnectionClosedException) {
            // AMQP connection.close can also report authentication, vhost or protocol errors.
            return $exception->getCode() < 300 || $exception->getCode() === 320;
        }

        // StreamIO also uses a plain runtime exception when fwrite() returns false.
        if (get_class($exception) === AMQPRuntimeException::class && $exception->getMessage() === 'Error sending data') {
            return true;
        }

        return $exception instanceof AMQPIOException || $exception instanceof AMQPSocketException
            || $exception instanceof AMQPDataReadException || $exception instanceof AMQPIOWaitException
            || $exception instanceof AMQPChannelClosedException || $exception instanceof AMQPTimeoutException;
    }
}
