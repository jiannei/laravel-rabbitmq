<?php

namespace Jiannei\LaravelRabbitMQ\Queue;

use Closure;
use Illuminate\Support\Facades\Log;
use Jiannei\LaravelRabbitMQ\Queue\Connection\Channels;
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

    private $timeout;

    private $reconnect;

    private $confirmChannel;

    public function __construct(Channels $channels, float $timeout, Closure $reconnect)
    {
        $this->channels = $channels;
        $this->timeout = $timeout;
        $this->reconnect = $reconnect;
    }

    public function publish(AMQPMessage $message, Closure $route, array $context, bool $retry): void
    {
        // A replacement must be confirmed before Laravel can forget the original job.
        $timeout = $retry && ! $this->timeout ? QueueConfig::DEFAULT_PUBLISH_CONFIRM_TIMEOUT : $this->timeout;

        $this->send(function (AMQPChannel $channel) use ($message, $route) {
            [$exchange, $destination] = $route($channel);
            $channel->basic_publish($message, $exchange, $destination, true);
        }, $context, $timeout, ! $retry);
    }

    public function bulk(array $messages, string $exchange, string $destination, Closure $prepare): void
    {
        $context = ['count' => count($messages), 'exchange' => $exchange, 'destination' => $destination];

        $this->send(function (AMQPChannel $channel) use ($messages, $exchange, $destination, $prepare) {
            $prepare();

            try {
                foreach ($messages as $message) {
                    $channel->batch_basic_publish($message, $exchange, $destination, true);
                }
                $channel->publish_batch();
            } catch (Throwable $exception) {
                // php-amqplib only clears its buffered batch after a successful write.
                $this->discard($channel);

                throw $exception;
            }
        }, $context, $this->timeout, true);
    }

    private function send(Closure $publish, array $context, float $timeout, bool $allowReconnect): void
    {
        try {
            $channel = $this->channel($timeout);
            $publish($channel);
        } catch (AMQPConnectionClosedException | AMQPChannelClosedException | AMQPIOException | AMQPSocketException $exception) {
            if (! $allowReconnect) {
                if (isset($channel)) {
                    $this->discard($channel);
                }

                throw $exception;
            }

            Log::warning('RabbitMQ publish interrupted; retrying once.', $context + ['exception' => get_class($exception)]);
            ($this->reconnect)();
            $channel = $this->channel($timeout);
            $publish($channel);
        }

        // Once written, a missing confirmation is ambiguous. Never replay on a lost ACK.
        if ($timeout > 0) {
            try {
                $channel->wait_for_pending_acks_returns($timeout);
            } catch (Throwable $exception) {
                $this->discard($channel);

                throw $exception;
            }
        }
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
