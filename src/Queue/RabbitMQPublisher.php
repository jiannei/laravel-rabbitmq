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
use Illuminate\Support\Facades\Log;
use Jiannei\LaravelRabbitMQ\Queue\Connection\Channels;
use Jiannei\LaravelRabbitMQ\Queue\Connection\Failover;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPChannelClosedException;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPIOException;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Exception\AMQPSocketException;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;

/** @internal */
final class RabbitMQPublisher
{
    private $channels;

    private $failover;

    private $timeout;

    private $reconnect;

    private $confirmChannel;

    public function __construct(Channels $channels, Failover $failover, float $timeout, Closure $reconnect)
    {
        $this->channels = $channels;
        $this->failover = $failover;
        $this->timeout = $timeout;
        $this->reconnect = $reconnect;
    }

    public function publish(AMQPMessage $message, Closure $route, array $context, bool $retry, bool $pinned): void
    {
        $this->send($route, static function (AMQPChannel $channel, $exchange, $destination) use ($message) {
            $channel->basic_publish($message, $exchange, $destination, true);
        }, $context, $retry, $pinned);
    }

    public function bulk(array $messages, string $exchange, string $destination, Closure $prepare): void
    {
        $context = ['count' => count($messages), 'exchange' => $exchange, 'destination' => $destination];

        $route = static function () use ($prepare, $exchange, $destination) {
            $prepare();

            return [$exchange, $destination];
        };
        $this->send($route, static function (AMQPChannel $channel, $exchange, $destination) use ($messages) {
            foreach ($messages as $message) {
                $channel->batch_basic_publish($message, $exchange, $destination, true);
            }
            $channel->publish_batch();
        }, $context);
    }

    private function send(Closure $route, Closure $write, array $context, bool $retry = false, bool $pinned = false): void
    {
        // A replacement must be confirmed before Laravel can forget the original job.
        $timeout = $retry && ! $this->timeout ? QueueConfig::DEFAULT_PUBLISH_CONFIRM_TIMEOUT : $this->timeout;
        $prepare = function () use ($route, $timeout) {
            $channel = $this->channel($timeout);

            return [$channel, $route($channel)];
        };

        try {
            $channel = $this->write($prepare, $write, $pinned);
        } catch (AMQPConnectionClosedException|AMQPChannelClosedException|AMQPIOException|AMQPSocketException $exception) {
            // Retain the legacy single-host reconnect only for first deliveries.
            if ($this->failover->enabled() || $retry || ! Failover::isTransportFailure($exception)) {
                throw $exception;
            }

            Log::warning('RabbitMQ publish interrupted; retrying once.', $context + ['exception' => get_class($exception)]);
            ($this->reconnect)();
            $channel = $this->write($prepare, $write, $pinned);
        }

        if ($timeout > 0) {
            try {
                $channel->wait_for_pending_acks_returns($timeout);
            } catch (Throwable $exception) {
                $this->fail($channel, PublishOutcomeUnknownException::CONFIRM, $exception);
            }
        }
    }

    private function write(Closure $prepare, Closure $write, bool $pinned): AMQPChannel
    {
        // A live release cannot move to another connection: the broker will requeue its delivery.
        [$channel, $route] = $this->failover->run($prepare, ! $pinned);
        try {
            $write($channel, ...$route);
        } catch (Throwable $exception) {
            $this->fail($channel, PublishOutcomeUnknownException::WRITE, $exception);
        }

        return $channel;
    }

    private function fail(AMQPChannel $channel, string $phase, Throwable $exception): void
    {
        if ($this->failover->invalidate($exception)) {
            throw new PublishOutcomeUnknownException($phase, $exception);
        }

        // Never reuse outstanding confirms or a partially buffered php-amqplib batch.
        $this->discard($channel);

        throw $exception;
    }

    private function channel(float $timeout): AMQPChannel
    {
        if ($timeout === 0.0) {
            return $this->channels->writer();
        }

        if ($this->confirmChannel && $this->confirmChannel->is_open()) {
            return $this->confirmChannel;
        }

        $channel = $this->channels->open();
        try {
            $channel->confirm_select();
            $channel->set_nack_handler(static function () {
                throw new AMQPRuntimeException('RabbitMQ rejected a published message.');
            });
            $channel->set_return_listener(static function ($code) {
                throw new AMQPRuntimeException('RabbitMQ returned an unroutable message.', $code);
            });
        } catch (Throwable $exception) {
            $this->channels->discard($channel);

            throw $exception;
        }

        return $this->confirmChannel = $channel;
    }

    private function discard(AMQPChannel $channel): void
    {
        if ($this->confirmChannel === $channel) {
            $this->reset();
        }

        $this->channels->discard($channel);
    }

    public function reset(): void
    {
        $this->confirmChannel = null;
    }
}
