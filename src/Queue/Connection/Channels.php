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
use PhpAmqpLib\Channel\AMQPChannel;

/** @internal */
final class Channels
{
    private $factory;

    private $consumer;

    private $writer;

    public function __construct(Closure $factory)
    {
        $this->factory = $factory;
    }

    public function open(): AMQPChannel
    {
        return ($this->factory)();
    }

    public function consumer(bool $forceNew = false): AMQPChannel
    {
        if ($forceNew || ! $this->consumer || ! $this->consumer->is_open()) {
            $this->consumer = $this->open();
        }

        return $this->consumer;
    }

    public function writer(): AMQPChannel
    {
        // A declaration error must not close the channel of a job being processed.
        if (! $this->writer || ! $this->writer->is_open()) {
            $this->writer = $this->open();
        }

        return $this->writer;
    }

    public function discard(AMQPChannel $channel): void
    {
        if ($channel === $this->consumer) {
            $this->consumer = null;
        }
        if ($channel === $this->writer) {
            $this->writer = null;
        }

        try {
            if ($channel->is_open() && ! $channel->closeIfDisconnected()) {
                $channel->close();
            }
        } catch (Exception $exception) {
            // Do not mask the original failure with a second exception during cleanup.
            Log::warning('RabbitMQ channel cleanup failed.', ['exception' => get_class($exception)]);
        }
    }

    public function reset(): void
    {
        if ($this->consumer) {
            $this->consumer->closeIfDisconnected();
        }

        $this->consumer = $this->writer = null;
    }
}
