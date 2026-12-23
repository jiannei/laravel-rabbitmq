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

use Exception;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Jiannei\LaravelRabbitMQ\Queue\Connection\Channels;
use Jiannei\LaravelRabbitMQ\Queue\Connection\ConnectionFactory;
use Jiannei\LaravelRabbitMQ\Queue\Connection\Failover;
use Jiannei\LaravelRabbitMQ\Queue\Jobs\RabbitMQJob;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Exception\AMQPChannelClosedException;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Exchange\AMQPExchangeType;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

class RabbitMQQueue extends Queue implements QueueContract
{
    private const BATCH_SIZE = 100;

    protected $connectionConfig;

    /** @var AbstractConnection|null */
    protected $connection;

    protected $default;

    /** @var RabbitMQJob|null */
    protected $currentJob;

    /** @var QueueConfig */
    protected $config;

    /** @var Failover */
    private $failover;

    /** @var Channels */
    private $channels;

    /** @var RabbitMQPublisher */
    private $publisher;

    /** @var RabbitMQTopology */
    private $topology;

    public function __construct(array $config, array $connection, $default = 'default')
    {
        $this->config = QueueConfigFactory::make($config);

        if ($this->config->isDispatchAfterCommit()) {
            throw new InvalidArgumentException(
                'The RabbitMQ queue driver does not support after_commit on Laravel 6. Dispatch jobs after the transaction commits.'
            );
        }

        if ($this->config->getExchange() === '' && $this->config->getExchangeRoutingKey() !== '%s') {
            throw new InvalidArgumentException(
                'The default RabbitMQ exchange requires exchange_routing_key=%s. Use the queue name or configure a named exchange.'
            );
        }

        $this->default = $default;
        $this->failover = new Failover($connection, function () {
            $this->disconnect();
        });
        $this->connectionConfig = $this->failover->current();
        $this->channels = new Channels(function () {
            return $this->failover->run(function () {
                return $this->createChannel();
            });
        });
        $this->topology = new RabbitMQTopology($this->channels, $this->config, $this->failover->enabled());
        $this->publisher = new RabbitMQPublisher($this->channels, $this->failover, $this->config->getPublishConfirmTimeout(), function () {
            $this->reconnect();
        });
    }

    /**
     * RabbitMQ reports ready messages only, excluding delayed and unacknowledged deliveries.
     */
    public function size($queue = null): int
    {
        return $this->failover->run(function () use ($queue) {
            return $this->topology->size($this->getQueue($queue));
        });
    }

    public function push($job, $data = '', $queue = null)
    {
        return $this->publishRaw($this->createPayload($job, $queue, $data), $queue, []);
    }

    public function pushRaw($payload, $queue = null, array $options = [])
    {
        // Laravel 6 queue:retry supplies the failed queue name, not the original exchange.
        return $this->publishRaw($payload, $queue, $options, 0, ! isset($options['exchange']));
    }

    public function later($delay, $job, $data = '', $queue = null)
    {
        return $this->laterRaw($delay, $this->createPayload($job, $queue, $data), $queue);
    }

    public function laterRaw($delay, string $payload, $queue = null, int $attempts = 0)
    {
        $ttl = $this->secondsUntil($delay) * 1000;

        return $this->publishRaw($payload, $queue, ['attempts' => $attempts], $ttl, $attempts > 0);
    }

    private function publishRaw($payload, $queue, array $options, int $ttl = 0, bool $retry = false)
    {
        $queue = $this->getQueue($queue);
        if ($retry) {
            $options['exchange'] = '';
        }

        [$destination, $exchange, $type, $attempts] = $this->publishProperties($queue, $options);
        [$message, $id] = $this->createMessage($payload, $attempts);

        // Resolve the route again after reconnect, but never recreate the Laravel payload.
        $route = function (AMQPChannel $channel) use ($destination, $exchange, $type, $retry, $ttl) {
            if (! $retry) {
                $this->declareDestination($destination, $exchange, $type);
            } elseif ($ttl > 0 || $this->failover->enabled() || $this->config->requiresPredeclared()) {
                // A delay queue confirm alone cannot detect a missing final queue.
                $channel->queue_declare($destination, true);
            }

            if ($ttl > 0) {
                $arguments = $this->getDelayQueueArguments($destination, $ttl);

                return ['', $this->topology->declareDelayQueue($channel, $exchange, $ttl, $arguments)];
            }

            return [$exchange, $destination];
        };

        $context = compact('id', 'queue', 'exchange', 'destination');
        $this->publisher->publish($message, $route, $context, $retry || $attempts > 0, $attempts > 0);

        return $id;
    }

    public function bulk($jobs, $data = '', $queue = null): void
    {
        [$destination, $exchange, $type] = $this->publishProperties($queue);
        $prepare = function () use ($destination, $exchange, $type) {
            $this->declareDestination($destination, $exchange, $type);
        };

        // Bound memory and retry only the current chunk, even for non-rewindable generators.
        $messages = [];
        foreach ($jobs as $job) {
            [$message] = $this->createMessage($this->createPayload($job, $queue, $data));
            $messages[] = $message;

            if (count($messages) === self::BATCH_SIZE) {
                $this->publisher->bulk($messages, $exchange, $destination, $prepare);
                $messages = [];
            }
        }

        if ($messages) {
            $this->publisher->bulk($messages, $exchange, $destination, $prepare);
        }
    }

    /**
     * @deprecated Only buffers on getChannel() until an explicit publish_batch(). Use bulk() or pushRaw().
     */
    public function bulkRaw(string $payload, ?string $queue = null, array $options = [])
    {
        [$destination, $exchange, $type, $attempts] = $this->publishProperties($queue, $options);
        $this->declareDestination($destination, $exchange, $type);
        [$message, $id] = $this->createMessage($payload, $attempts);
        $this->getChannel()->batch_basic_publish($message, $exchange, $destination);

        return $id;
    }

    protected function createPayloadArray($job, $queue, $data = ''): array
    {
        $payload = parent::createPayloadArray($job, $this->getQueue($queue), $data);
        $payload['id'] = Str::random(32);

        // Raw releases and queue:retry only have the payload, not the original job.
        $priority = is_object($job) ? (get_object_vars($job)['priority'] ?? null) : null;
        if (is_string($priority)) {
            $priority = filter_var($priority, FILTER_VALIDATE_INT);
        }
        if ($this->isValidPriority($priority)) {
            $payload['rabbitmq_priority'] = $priority;
        }

        return $payload;
    }

    protected function createMessage($payload, int $attempts = 0): array
    {
        $properties = [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'application_headers' => new AMQPTable(['laravel' => ['attempts' => $attempts]]),
        ];

        $metadata = json_decode($payload, true);
        $id = $metadata['id'] ?? null;
        if ($id !== null) {
            $properties['correlation_id'] = $id;
        }

        $priority = $metadata['rabbitmq_priority'] ?? null;
        if ($this->isValidPriority($priority)) {
            $properties['priority'] = $priority;
        } elseif ($this->getConfig()->isPrioritizeDelayed()) {
            $properties['priority'] = max(0, min($attempts, 255));
        }

        return [new AMQPMessage($payload, $properties), $id];
    }

    private function isValidPriority($priority): bool
    {
        return is_int($priority) && $priority >= 0 && $priority <= 255;
    }

    public function pop($queue = null)
    {
        $queue = $this->getQueue($queue);
        $this->getJobClass(); // Validate the wrapper before reserving a delivery.

        try {
            $message = $this->failover->run(function () use ($queue) {
                $channel = $this->getChannel();
                try {
                    return $channel->basic_get($queue);
                } catch (AMQPTimeoutException $exception) {
                    // A late basic.get-ok must not be mistaken for the next queue's response.
                    $this->channels->discard($channel);

                    throw $exception;
                }
            });
        } catch (AMQPProtocolChannelException $exception) {
            if ($exception->amqp_reply_code !== 404) {
                throw $exception;
            }

            $this->topology->forgetQueue($queue);

            return null;
        } catch (AMQPChannelClosedException|AMQPConnectionClosedException $exception) {
            if (! Failover::isTransportFailure($exception)) {
                throw $exception;
            }

            // Laravel 6's Worker recognizes this phrase and exits instead of polling a broken connection.
            throw new AMQPRuntimeException('Lost connection: '.$exception->getMessage(), $exception->getCode(), $exception);
        }

        return $message ? $this->createJob($message, $queue) : null;
    }

    public function createJob(AMQPMessage $message, string $queue): RabbitMQJob
    {
        $job = $this->getJobClass();

        return $this->currentJob = new $job($this->container, $this, $message, $this->connectionName, $queue);
    }

    public function getJobClass(): string
    {
        $job = $this->getConfig()->getAbstractJob();
        if (! is_a($job, RabbitMQJob::class, true)) {
            throw new Exception(sprintf('Class %s must extend: %s', $job, RabbitMQJob::class));
        }

        return $job;
    }

    public function ack(RabbitMQJob $job): void
    {
        if ($this->canRespond($job)) {
            $job->getRabbitMQMessage()->ack();
        }
    }

    public function reject(RabbitMQJob $job, bool $requeue = false): void
    {
        if ($this->canRespond($job)) {
            $job->getRabbitMQMessage()->reject($requeue);
        }
    }

    public function canRespond(RabbitMQJob $job): bool
    {
        $channel = $job->getRabbitMQMessage()->getChannel();
        if ($channel && $channel->is_open() && ! $channel->closeIfDisconnected()
            && (! $this->failover->enabled() || ($this->connection && $channel->getConnection() === $this->connection))) {
            return true;
        }

        // RabbitMQ requeues unacknowledged deliveries when their original channel closes.
        Log::warning('RabbitMQ delivery channel closed before settlement.', ['id' => $job->getJobId()]);

        return false;
    }

    public function getQueue($queue = null): string
    {
        return $queue === null || $queue === '' ? $this->default : $queue;
    }

    protected function publishProperties($queue, array $options = []): array
    {
        $queue = $this->getQueue($queue);
        $exchange = $this->getExchange($options['exchange'] ?? null);
        $destination = $exchange === '' ? $queue : $this->getRoutingKey($queue);
        $type = $this->getExchangeType($options['exchange_type'] ?? null);

        return [$destination, $exchange, $type, max(0, (int) ($options['attempts'] ?? 0))];
    }

    protected function getExchange(?string $exchange = null): string
    {
        return $exchange ?? $this->getConfig()->getExchange();
    }

    protected function getRoutingKey(string $destination): string
    {
        return ltrim(sprintf($this->getConfig()->getExchangeRoutingKey(), $destination), '.');
    }

    protected function getExchangeType(?string $type = null): string
    {
        $constant = AMQPExchangeType::class.'::'.Str::upper($type ?: $this->getConfig()->getExchangeType());

        return defined($constant) ? constant($constant) : AMQPExchangeType::DIRECT;
    }

    protected function declareDestination(string $destination, ?string $exchange = null, string $exchangeType = AMQPExchangeType::DIRECT): void
    {
        if ($exchange !== null && $exchange !== '') {
            if (! $this->exchangeExists($exchange)) {
                if ($this->config->requiresPredeclared()) {
                    throw new AMQPRuntimeException("RabbitMQ exchange [{$exchange}] must be predeclared.", 404);
                }
                $this->declareExchange($exchange, $exchangeType);
            }
        } elseif (! $this->queueExists($destination)) {
            if ($this->config->requiresPredeclared()) {
                throw new AMQPRuntimeException("RabbitMQ queue [{$destination}] must be predeclared.", 404);
            }
            $this->declareQueue($destination);
        }
    }

    public function exchangeExists(string $exchange): bool
    {
        return $this->failover->run(function () use ($exchange) {
            return $this->topology->exchangeExists($exchange);
        });
    }

    /** @deprecated Use exchangeExists(). */
    public function isExchangeExists(string $exchange): bool
    {
        return $this->exchangeExists($exchange);
    }

    public function declareExchange(
        string $name,
        string $type = AMQPExchangeType::DIRECT,
        bool $durable = true,
        bool $autoDelete = false,
        array $arguments = []
    ): void {
        $this->failover->run(function () use ($name, $type, $durable, $autoDelete, $arguments) {
            $this->topology->declareExchange($name, $type, $durable, $autoDelete, $arguments);
        });
    }

    public function deleteExchange(string $name, bool $unused = false): void
    {
        $this->topology->deleteExchange($name, $unused);
    }

    public function queueExists(?string $name = null): bool
    {
        return $this->failover->run(function () use ($name) {
            return $this->topology->queueExists($this->getQueue($name));
        });
    }

    /** @deprecated Use queueExists(). */
    public function isQueueExists(?string $name = null): bool
    {
        return $this->queueExists($name);
    }

    public function declareQueue(
        string $name,
        bool $durable = true,
        bool $autoDelete = false,
        array $arguments = []
    ): void {
        $this->failover->run(function () use ($name, $durable, $autoDelete, $arguments) {
            $this->topology->declareQueue($name, $durable, $autoDelete, $arguments + $this->getQueueArguments($name));
        }, $name !== '');
    }

    protected function getQueueArguments(string $destination): array
    {
        return $this->topology->queueArguments($destination);
    }

    protected function getDelayQueueArguments(string $destination, int $ttl): array
    {
        return $this->topology->delayQueueArguments($destination, $ttl);
    }

    public function deleteQueue(string $name, bool $if_unused = false, bool $if_empty = false): void
    {
        $this->topology->deleteQueue($name, $if_unused, $if_empty);
    }

    public function bindQueue(string $queue, string $exchange, string $routingKey = ''): void
    {
        $this->failover->run(function () use ($queue, $exchange, $routingKey) {
            $this->topology->bindQueue($queue, $exchange, $routingKey);
        });
    }

    public function purge(?string $queue = null): void
    {
        $this->topology->purge($this->getQueue($queue));
    }

    protected function getConfig(): QueueConfig
    {
        return $this->config;
    }

    public function getConnection(): AbstractConnection
    {
        if ($this->connection === null) {
            $this->connection = $this->failover->run(function () {
                return $this->createConnection($this->connectionConfig);
            });
        }

        return $this->connection;
    }

    public function getChannel($forceNew = false): AMQPChannel
    {
        return $this->channels->consumer($forceNew);
    }

    protected function createConnection(array $config): AbstractConnection
    {
        return ConnectionFactory::make($config);
    }

    protected function createChannel(): AMQPChannel
    {
        return $this->getConnection()->channel();
    }

    protected function reconnect(): void
    {
        $this->resetChannels();
        if ($this->connection !== null) {
            $this->connection->reconnect();
        }
    }

    private function disconnect(): void
    {
        $connection = $this->connection;
        $this->connection = $this->currentJob = null;
        $this->connectionConfig = $this->failover->current();
        $this->resetChannels();

        // Never settle an old delivery or mask the transport exception while failing over.
        if ($connection) {
            try {
                $connection->close();
            } catch (Exception $exception) {
                Log::warning('RabbitMQ connection cleanup failed.', ['exception' => get_class($exception)]);
            }
        }
    }

    private function resetChannels(): void
    {
        $this->channels->reset();
        $this->publisher->reset();
        $this->topology->reset();
    }

    public function close(): void
    {
        if ($this->connection === null) {
            return;
        }

        try {
            if ($this->currentJob && ! $this->currentJob->isDeletedOrReleased() && ! $this->currentJob->hasFailed()) {
                $this->reject($this->currentJob, true);
            }
        } finally {
            $connection = $this->connection;
            $this->connection = null;
            $this->currentJob = null;
            $this->resetChannels();
            $connection->close();
        }
    }
}
