<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Queue\Jobs;

use Exception;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Support\Arr;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Symfony\Component\Debug\Exception\FatalThrowableError;
use Throwable;

class RabbitMQJob extends Job implements JobContract
{
    /**
     * The RabbitMQ queue instance.
     *
     * @var RabbitMQQueue
     */
    protected $rabbitmq;

    /**
     * The RabbitMQ message instance.
     *
     * @var AMQPMessage
     */
    protected $message;

    /**
     * The JSON decoded version of "$message".
     *
     * @var array
     */
    protected $decoded;

    public function __construct(
        Container $container,
        RabbitMQQueue $rabbitmq,
        AMQPMessage $message,
        string $connectionName,
        string $queue
    ) {
        $this->container = $container;
        $this->rabbitmq = $rabbitmq;
        $this->message = $message;
        $this->connectionName = $connectionName;
        $this->queue = $queue;
        $this->decoded = $this->payload();
    }

    /**
     * {@inheritdoc}
     */
    public function getJobId()
    {
        return $this->decoded['id'] ?? null;
    }

    /**
     * {@inheritdoc}
     */
    public function getRawBody(): string
    {
        return $this->message->getBody();
    }

    /**
     * {@inheritdoc}
     */
    public function attempts(): int
    {
        if (! $headers = $this->getRabbitMQMessageHeaders()) {
            return 1;
        }

        $laravelAttempts = $this->attemptCount(Arr::get($headers, 'laravel.attempts'));
        $redeliveries = $this->message->isRedelivered() === true
            ? $this->attemptCount($headers['x-delivery-count'] ?? null)
            : 0;

        // Leave room for the current delivery without promoting the sum to a float.
        if ($laravelAttempts >= PHP_INT_MAX - $redeliveries) {
            return PHP_INT_MAX;
        }

        return $laravelAttempts + $redeliveries + 1;
    }

    public function fail($e = null): void
    {
        // The worker may call fail() after an explicit release threw and requeued the delivery.
        if (! $this->isReleased()) {
            parent::fail($e);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function delete(): void
    {
        if ($this->isDeletedOrReleased()) {
            return;
        }

        parent::delete();

        if ($this->hasFailed()) {
            $this->rejectSafely(false);
        } else {
            $this->rabbitmq->ack($this);
        }
    }

    /**
     * Release the job back into the queue.
     *
     * @param  int  $delay
     *
     * @throws Throwable
     */
    public function release($delay = 0): void
    {
        if ($this->hasFailed() || $this->isDeletedOrReleased()) {
            return;
        }

        parent::release($delay);
        if (! $this->rabbitmq->canRespond($this)) {
            return;
        }

        try {
            $this->rabbitmq->laterRaw($delay, $this->message->getBody(), $this->queue, $this->attempts());
        } catch (Throwable $exception) {
            // Do not leave a delivery occupying a prefetch slot when republishing fails.
            $this->rejectSafely(true);

            throw $exception;
        }

        $this->rabbitmq->ack($this);
    }

    /**
     * Get the underlying RabbitMQ connection.
     */
    public function getRabbitMQ(): RabbitMQQueue
    {
        return $this->rabbitmq;
    }

    /**
     * Get the underlying RabbitMQ message.
     */
    public function getRabbitMQMessage(): AMQPMessage
    {
        return $this->message;
    }

    /**
     * Get the headers from the rabbitMQ message.
     */
    protected function getRabbitMQMessageHeaders(): ?array
    {
        /** @var AMQPTable|null $headers */
        if (! $headers = Arr::get($this->message->get_properties(), 'application_headers')) {
            return null;
        }

        return $headers->getNativeData();
    }

    private function attemptCount($value): int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = filter_var(ltrim($value, '0'), FILTER_VALIDATE_INT);
        }

        return is_int($value) && $value >= 0 ? $value : 0;
    }

    private function rejectSafely(bool $requeue): void
    {
        try {
            $this->rabbitmq->reject($this, $requeue);
        } catch (Throwable $exception) {
            try {
                $this->resolve(ExceptionHandler::class)->report(
                    $exception instanceof Exception ? $exception : new FatalThrowableError($exception)
                );
            } catch (Throwable $reportingException) {
                // A broken reporter must not interrupt Job::fail() or mask a publish exception.
            }
        }
    }
}
