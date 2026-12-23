<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Queue;

use Closure;
use Jiannei\LaravelRabbitMQ\Queue\Connection\Channels;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Wire\AMQPTable;

/** @internal */
final class RabbitMQTopology
{
    private $channels;

    private $config;

    private $probeChannel;

    private $freshProbes;

    private $queues = [];

    private $exchanges = [];

    public function __construct(Channels $channels, QueueConfig $config, bool $failover)
    {
        $this->channels = $channels;
        $this->config = $config;
        $this->freshProbes = $failover || $config->requiresPredeclared();
    }

    public function size(string $queue): int
    {
        return $this->inspectQueue($queue) ?? 0;
    }

    public function queueExists(string $queue): bool
    {
        return (! $this->freshProbes && isset($this->queues[$queue])) || $this->inspectQueue($queue) !== null;
    }

    private function inspectQueue(string $queue): ?int
    {
        $size = $this->probe(static function (AMQPChannel $channel) use ($queue) {
            $result = $channel->queue_declare($queue, true);

            return $result[1] ?? 0;
        });
        if ($size === null) {
            $this->forgetQueue($queue);
        } else {
            $this->queues[$queue] = true;
        }

        return $size;
    }

    private function probe(Closure $inspect)
    {
        // Passive declarations close their channel on a miss. Never probe on a delivery channel.
        $channel = $this->probeChannel;
        if (! $channel || ! $channel->is_open()) {
            $channel = $this->channels->open();
        }
        $this->probeChannel = null;
        try {
            $result = $inspect($channel);
            if ($this->freshProbes) {
                // Reuse the channel, not the result: this RPC also detects a dead endpoint before writing.
                $this->probeChannel = $channel;
            }

            return $result;
        } catch (AMQPProtocolChannelException $exception) {
            if ($exception->amqp_reply_code !== 404) {
                throw $exception;
            }

            return null;
        } finally {
            if (! $this->probeChannel) {
                $this->channels->discard($channel);
            }
        }
    }

    public function declareQueue(string $name, bool $durable, bool $autoDelete, array $arguments): void
    {
        if (($arguments['x-queue-type'] ?? null) === 'quorum' || ($arguments['x-max-priority'] ?? null) === 0) {
            unset($arguments['x-max-priority']);
        }

        try {
            $this->channels->writer()->queue_declare($name, false, $durable, false, $autoDelete, false, new AMQPTable($arguments));
            $this->queues[$name] = true;
        } catch (AMQPProtocolChannelException $exception) {
            if ($exception->amqp_reply_code !== 406) {
                throw $exception;
            }

            throw new AMQPRuntimeException(
                "RabbitMQ rejected the declaration of queue [{$name}]. Check its arguments and migrate incompatible queues explicitly. ".$exception->getMessage(),
                406,
                $exception
            );
        }
    }

    public function deleteQueue(string $name, bool $ifUnused, bool $ifEmpty): void
    {
        if ($this->queueExists($name)) {
            $this->forgetQueue($name);
            $this->channels->writer()->queue_delete($name, $ifUnused, $ifEmpty);
        }
    }

    public function forgetQueue(string $queue): void
    {
        unset($this->queues[$queue]);
    }

    public function bindQueue(string $queue, string $exchange, string $routingKey): void
    {
        $this->channels->writer()->queue_bind($queue, $exchange, $routingKey);
    }

    public function purge(string $queue): void
    {
        $this->channels->writer()->queue_purge($queue);
    }

    public function exchangeExists(string $exchange): bool
    {
        if (! $this->freshProbes && isset($this->exchanges[$exchange])) {
            return true;
        }

        $exists = $this->probe(static function (AMQPChannel $channel) use ($exchange) {
            $channel->exchange_declare($exchange, '', true);

            return true;
        });
        if ($exists) {
            $this->exchanges[$exchange] = true;
        }

        return (bool) $exists;
    }

    public function declareExchange(string $name, string $type, bool $durable, bool $autoDelete, array $arguments): void
    {
        $this->channels->writer()->exchange_declare(
            $name, $type, false, $durable, $autoDelete, false, false, new AMQPTable($arguments)
        );
        $this->exchanges[$name] = true;
    }

    public function deleteExchange(string $name, bool $unused): void
    {
        if ($this->exchangeExists($name)) {
            unset($this->exchanges[$name]);
            $this->channels->writer()->exchange_delete($name, $unused);
        }
    }

    public function queueArguments(string $destination): array
    {
        $arguments = [];

        if ($this->config->isPrioritizeDelayed()) {
            $arguments['x-max-priority'] = $this->config->getMaxPriority();
        }
        if ($this->config->isRerouteFailed()) {
            $arguments['x-dead-letter-exchange'] = $this->config->getFailedExchange();
            $arguments['x-dead-letter-routing-key'] = ltrim(sprintf($this->config->getFailedRoutingKey(), $destination), '.');
        }
        if ($this->config->isQuorum()) {
            $arguments['x-queue-type'] = 'quorum';
        }

        return $arguments;
    }

    public function delayQueueArguments(string $destination, int $ttl): array
    {
        $route = [
            'x-dead-letter-routing-key' => $destination,
            'x-message-ttl' => $ttl,
        ];

        if ($this->config->usesQuorumDelayQueues()) {
            // Expiring this queue could delete messages still awaiting DLX confirmation.
            return $route + [
                'x-queue-type' => 'quorum',
                'x-dead-letter-strategy' => 'at-least-once',
                'x-overflow' => 'reject-publish',
            ];
        }

        return ['x-queue-type' => 'classic'] + $route + ['x-expires' => $ttl * 2];
    }

    public function declareDelayQueue(AMQPChannel $channel, string $exchange, int $ttl, array $arguments): string
    {
        $arguments = ['x-dead-letter-exchange' => $exchange] + $arguments;
        $name = 'laravel.delay.'.$ttl.'.'.substr(hash('sha256', serialize($arguments)), 0, 32);

        // A delay queue can expire between publishes and must not inherit the business queue's DLX.
        $channel->queue_declare($name, false, true, false, false, false, new AMQPTable($arguments));

        return $name;
    }

    public function reset(): void
    {
        $this->probeChannel = null;
        $this->queues = $this->exchanges = [];
    }
}
