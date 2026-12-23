<?php

namespace Jiannei\LaravelRabbitMQ\Queue;

use Exception;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Queue;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Jiannei\LaravelRabbitMQ\Queue\Connection\ConnectionFactory;
use Jiannei\LaravelRabbitMQ\Queue\Jobs\RabbitMQJob;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Exception\AMQPChannelClosedException;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPIOException;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Exception\AMQPSocketException;
use PhpAmqpLib\Exchange\AMQPExchangeType;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

class RabbitMQQueue extends Queue implements QueueContract
{
    /** @var array */
    protected $connectionConfig;

    /** @var AbstractConnection|null */
    protected $connection;

    /** @var AMQPChannel|null Dedicated to publisher confirms, separate from consumer deliveries. */
    protected $confirmChannel;

    /**
     * The RabbitMQ channel instance.
     *
     * @var AMQPChannel|null
     */
    protected $channel = null;

    /**
     * The name of the default queue.
     *
     * @var string
     */
    protected $default;

    /**
     * List of already declared exchanges.
     */
    protected $exchanges = [];

    /**
     * List of already declared queues.
     */
    protected $queues = [];

    /**
     * List of already bound queues to exchanges.
     */
    protected $boundQueues = [];

    /**
     * Current job being processed.
     *
     * @var RabbitMQJob|null
     */
    protected $currentJob = null;

    /** @var QueueConfig */
    protected $config;

    /**
     * RabbitMQQueue constructor.
     */
    public function __construct(array $config, array $connection, $default = 'default')
    {
        $this->config = QueueConfigFactory::make($config);
        $this->connectionConfig = $connection;
        $this->default = $default;
    }

    /**
     * {@inheritdoc}
     *
     * @throws AMQPProtocolChannelException
     */
    public function size($queue = null): int
    {
        $queue = $this->getQueue($queue);

        if (!$this->isQueueExists($queue)) {
            return 0;
        }

        // create a temporary channel, so the main channel will not be closed on exception
        $channel = $this->createChannel();
        [, $size] = $channel->queue_declare($queue, true);
        $channel->close();

        return $size;
    }

    /**
     * {@inheritdoc}
     *
     * @throws AMQPProtocolChannelException
     */
    public function push($job, $data = '', $queue = null)
    {
        return $this->pushRaw($this->createPayload($job, $queue, $data), $queue);
    }

    /**
     * {@inheritdoc}
     *
     * @throws AMQPProtocolChannelException
     */
    public function pushRaw($payload, $queue = null, array $options = [])
    {
        return $this->publishRaw($payload, $queue, $options);
    }

    /**
     * {@inheritdoc}
     *
     * @throws AMQPProtocolChannelException
     */
    public function later($delay, $job, $data = '', $queue = null)
    {
        return $this->laterRaw(
            $delay,
            $this->createPayload($job, $queue, $data),
            $queue
        );
    }

    /**
     * @throws AMQPProtocolChannelException
     */
    public function laterRaw($delay, string $payload, $queue = null, int $attempts = 0)
    {
        return $this->publishRaw($payload, $queue, ['attempts' => $attempts], $this->secondsUntil($delay) * 1000);
    }

    private function publishRaw($payload, $queue, array $options, int $ttl = 0)
    {
        $queue = $this->getQueue($queue);
        [$destination, $exchange, $type, $attempts] = $this->publishProperties($queue, $options);
        [$message, $id] = $this->createMessage($payload, $attempts);

        $this->publishWithRetry(function (AMQPChannel $channel) use ($destination, $exchange, $type, $queue, $ttl, $message) {
            $this->declareDestination($destination, $exchange, $type);

            if ($ttl > 0) {
                $delayQueue = $queue.'.delay.'.$ttl;
                $this->declareQueue($delayQueue, true, false, $this->getDelayQueueArguments($queue, $ttl));
                $channel->basic_publish($message, '', $delayQueue, true);
            } else {
                $channel->basic_publish($message, $exchange, $destination, true);
            }
        }, compact('id', 'queue', 'exchange', 'destination'), $attempts === 0);

        return $id;
    }

    /**
     * {@inheritdoc}
     *
     * @throws AMQPProtocolChannelException
     */
    public function bulk($jobs, $data = '', $queue = null): void
    {
        // Materialize the payloads once, including for generators that cannot be rewound.
        $messages = [];
        foreach ($jobs as $job) {
            [$message] = $this->createMessage($this->createPayload($job, $queue, $data));
            $messages[] = $message;
        }
        if (! $messages) {
            return;
        }

        [$destination, $exchange, $type] = $this->publishProperties($queue);
        $this->publishWithRetry(function (AMQPChannel $channel) use ($messages, $destination, $exchange, $type) {
            $this->declareDestination($destination, $exchange, $type);
            try {
                foreach ($messages as $message) {
                    $channel->batch_basic_publish($message, $exchange, $destination, true);
                }
                $channel->publish_batch();
            } catch (Throwable $exception) {
                // php-amqplib only clears the outgoing batch after a successful write.
                $this->discardChannel($channel);
                throw $exception;
            }
        }, ['count' => count($messages), 'exchange' => $exchange, 'destination' => $destination]);
    }

    /**
     * @throws AMQPProtocolChannelException
     */
    public function bulkRaw(string $payload, ?string $queue = null, array $options = [])
    {
        [$destination, $exchange, $exchangeType, $attempts] = $this->publishProperties($queue, $options);

        $this->declareDestination($destination, $exchange, $exchangeType);

        [$message, $correlationId] = $this->createMessage($payload, $attempts);

        $this->getChannel()->batch_basic_publish($message, $exchange, $destination);

        return $correlationId;
    }

    /**
     * {@inheritdoc}
     *
     * @throws Throwable
     */
    public function pop($queue = null)
    {
        try {
            $queue = $this->getQueue($queue);

            $job = $this->getJobClass();

            /** @var AMQPMessage|null $message */
            if ($message = $this->getChannel()->basic_get($queue)) {
                return $this->currentJob = new $job(
                    $this->container,
                    $this,
                    $message,
                    $this->connectionName,
                    $queue
                );
            }
        } catch (AMQPProtocolChannelException $exception) {
            // If there is no exchange or queue AMQP will throw exception with code 404
            // We need to catch it and return null
            if ($exception->amqp_reply_code === 404) {
                // Because of the channel exception the channel was closed and removed.
                // We have to open a new channel. Because else the worker(s) are stuck in a loop, without processing.
                $this->getChannel(true);

                return null;
            }

            throw $exception;
        } catch (AMQPChannelClosedException|AMQPConnectionClosedException $exception) {
            // Queue::pop used by worker to receive new job
            // Thrown exception is checked by Illuminate\Database\DetectsLostConnections::causedByLostConnection
            // Is has to contain one of the several phrases in exception message in order to restart worker
            // Otherwise worker continues to work with broken connection
            throw new AMQPRuntimeException(
                'Lost connection: '.$exception->getMessage(),
                $exception->getCode(),
                $exception
            );
        }

        return null;
    }

    /**
     * @throws Exception
     */
    public function getConnection(): AbstractConnection
    {
        if ($this->connection === null) {
            $this->connection = ConnectionFactory::make($this->connectionConfig);
        }

        return $this->connection;
    }

    /**
     * Job class to use.
     *
     *
     * @throws Throwable
     */
    public function getJobClass(): string
    {
        $job = $this->getConfig()->getAbstractJob();

        throw_if(
            !is_a($job, RabbitMQJob::class, true),
            Exception::class,
            sprintf('Class %s must extend: %s', $job, RabbitMQJob::class)
        );

        return $job;
    }

    /**
     * Gets a queue/destination, by default the queue option set on the connection.
     */
    public function getQueue($queue = null): string
    {
        return $queue === null || $queue === '' ? $this->default : $queue;
    }

    /**
     * Checks if the given exchange already present/defined in RabbitMQ.
     * Returns false when the exchange is missing.
     *
     *
     * @throws AMQPProtocolChannelException
     */
    public function isExchangeExists(string $exchange): bool
    {
        if ($this->isExchangeDeclared($exchange)) {
            return true;
        }

        try {
            // create a temporary channel, so the main channel will not be closed on exception
            $channel = $this->createChannel();
            $channel->exchange_declare($exchange, '', true);
            $channel->close();

            $this->exchanges[] = $exchange;

            return true;
        } catch (AMQPProtocolChannelException $exception) {
            if ($exception->amqp_reply_code === 404) {
                return false;
            }

            throw $exception;
        }
    }

    /**
     * Declare an exchange in rabbitMQ, when not already declared.
     */
    public function declareExchange(
        string $name,
        string $type = AMQPExchangeType::DIRECT,
        bool $durable = true,
        bool $autoDelete = false,
        array $arguments = []
    ): void {
        if ($this->isExchangeDeclared($name)) {
            return;
        }

        $this->getChannel()->exchange_declare(
            $name,
            $type,
            false,
            $durable,
            $autoDelete,
            false,
            false, // The publisher-confirm channel must see the exchange before publishing.
            new AMQPTable($arguments)
        );
    }

    /**
     * Delete an exchange from rabbitMQ, only when present in RabbitMQ.
     *
     *
     * @throws AMQPProtocolChannelException
     */
    public function deleteExchange(string $name, bool $unused = false): void
    {
        if (!$this->isExchangeExists($name)) {
            return;
        }

        $idx = array_search($name, $this->exchanges);
        unset($this->exchanges[$idx]);

        $this->getChannel()->exchange_delete(
            $name,
            $unused
        );
    }

    /**
     * Checks if the given queue already present/defined in RabbitMQ.
     * Returns false when the queue is missing.
     *
     *
     * @throws AMQPProtocolChannelException
     */
    public function isQueueExists(?string $name = null): bool
    {
        $queueName = $this->getQueue($name);

        if ($this->isQueueDeclared($queueName)) {
            return true;
        }

        try {
            // create a temporary channel, so the main channel will not be closed on exception
            $channel = $this->createChannel();
            $channel->queue_declare($queueName, true);
            $channel->close();

            $this->queues[] = $queueName;

            return true;
        } catch (AMQPProtocolChannelException $exception) {
            if ($exception->amqp_reply_code === 404) {
                return false;
            }

            throw $exception;
        }
    }

    /**
     * Declare a queue in rabbitMQ, when not already declared.
     */
    public function declareQueue(
        string $name,
        bool $durable = true,
        bool $autoDelete = false,
        array $arguments = []
    ): void {
        if ($this->isQueueDeclared($name)) {
            return;
        }

        $this->getChannel()->queue_declare(
            $name,
            false,
            $durable,
            false,
            $autoDelete,
            false,
            new AMQPTable($arguments)
        );
    }

    /**
     * Delete a queue from rabbitMQ, only when present in RabbitMQ.
     *
     *
     * @throws AMQPProtocolChannelException
     */
    public function deleteQueue(string $name, bool $if_unused = false, bool $if_empty = false): void
    {
        if (!$this->isQueueExists($name)) {
            return;
        }

        $idx = array_search($name, $this->queues);
        unset($this->queues[$idx]);

        $this->getChannel()->queue_delete($name, $if_unused, $if_empty);
    }

    /**
     * Bind a queue to an exchange.
     */
    public function bindQueue(string $queue, string $exchange, string $routingKey = ''): void
    {
        if (in_array(
            implode('', compact('queue', 'exchange', 'routingKey')),
            $this->boundQueues,
            true
        )) {
            return;
        }

        $this->getChannel()->queue_bind($queue, $exchange, $routingKey);
    }

    /**
     * Purge the queue of messages.
     */
    public function purge(?string $queue = null): void
    {
        // create a temporary channel, so the main channel will not be closed on exception
        $channel = $this->createChannel();
        $channel->queue_purge($this->getQueue($queue));
        $channel->close();
    }

    /**
     * Acknowledge the message.
     */
    public function ack(RabbitMQJob $job): void
    {
        if ($this->canRespond($job)) {
            $job->getRabbitMQMessage()->ack();
        }
    }

    /**
     * Reject the message.
     */
    public function reject(RabbitMQJob $job, bool $requeue = false): void
    {
        if ($this->canRespond($job)) {
            $job->getRabbitMQMessage()->reject($requeue);
        }
    }

    public function canRespond(RabbitMQJob $job): bool
    {
        $channel = $job->getRabbitMQMessage()->getChannel();
        if ($channel && $channel->is_open() && ! $channel->closeIfDisconnected()) {
            return true;
        }

        // RabbitMQ requeues unacknowledged deliveries when their original channel closes.
        Log::warning('RabbitMQ delivery channel closed before settlement.', ['id' => $job->getJobId()]);

        return false;
    }

    /**
     * Create a AMQP message.
     */
    protected function createMessage($payload, int $attempts = 0): array
    {
        $properties = [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
        ];

        $currentPayload = json_decode($payload, true);
        if ($correlationId = $currentPayload['id'] ?? null) {
            $properties['correlation_id'] = $correlationId;
        }

        if ($this->getConfig()->isPrioritizeDelayed()) {
            $properties['priority'] = $attempts;
        }

        if (isset($currentPayload['data']['command'])) {
            $commandData = unserialize($currentPayload['data']['command']);
            if (property_exists($commandData, 'priority')) {
                $properties['priority'] = $commandData->priority;
            }
        }

        $message = new AMQPMessage($payload, $properties);

        $message->set('application_headers', new AMQPTable([
            'laravel' => [
                'attempts' => $attempts,
            ],
        ]));

        return [
            $message,
            $correlationId,
        ];
    }

    /**
     * Create a payload array from the given job and data.
     *
     * @param  string|object  $job
     * @param  string  $queue
     * @param  mixed  $data
     */
    protected function createPayloadArray($job, $queue, $data = ''): array
    {
        return array_merge(parent::createPayloadArray($job, $queue, $data), [
            'id' => Str::random(32),
        ]);
    }

    /**
     * Close the connection to RabbitMQ.
     *
     *
     * @throws Exception
     */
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

    /**
     * Get the Queue arguments.
     */
    protected function getQueueArguments(string $destination): array
    {
        $arguments = [];

        // Messages without a priority property are treated as if their priority were 0.
        // Messages with a priority which is higher than the queue's maximum, are treated as if they were
        // published with the maximum priority.
        // Quorum queues does not support priority.
        if ($this->getConfig()->isPrioritizeDelayed() && !$this->getConfig()->isQuorum()) {
            $arguments['x-max-priority'] = $this->getConfig()->getMaxPriority();
        }

        if ($this->getConfig()->isRerouteFailed()) {
            $arguments['x-dead-letter-exchange'] = $this->getFailedExchange();
            $arguments['x-dead-letter-routing-key'] = $this->getFailedRoutingKey($destination);
        }

        if ($this->getConfig()->isQuorum()) {
            $arguments['x-queue-type'] = 'quorum';
        }

        return $arguments;
    }

    /**
     * Get the Delay queue arguments.
     */
    protected function getDelayQueueArguments(string $destination, int $ttl): array
    {
        return [
            'x-dead-letter-exchange' => $this->getExchange(),
            'x-dead-letter-routing-key' => $this->getRoutingKey($destination),
            'x-message-ttl' => $ttl,
            'x-expires' => $ttl * 2,
        ];
    }

    /**
     * Get the exchange name, or empty string; as default value.
     */
    protected function getExchange(?string $exchange = null): string
    {
        return $exchange ?? $this->getConfig()->getExchange();
    }

    /**
     * Get the routing-key for when you use exchanges
     * The default routing-key is the given destination.
     */
    protected function getRoutingKey(string $destination): string
    {
        return ltrim(sprintf($this->getConfig()->getExchangeRoutingKey(), $destination), '.');
    }

    /**
     * Get the exchangeType, or AMQPExchangeType::DIRECT as default.
     */
    protected function getExchangeType(?string $type = null): string
    {
        $constant = AMQPExchangeType::class.'::'.Str::upper($type ?: $this->getConfig()->getExchangeType());

        return defined($constant) ? constant($constant) : AMQPExchangeType::DIRECT;
    }

    /**
     * Get the exchange for failed messages.
     */
    protected function getFailedExchange(?string $exchange = null): string
    {
        return $exchange ?? $this->getConfig()->getFailedExchange();
    }

    /**
     * Get the routing-key for failed messages
     * The default routing-key is the given destination substituted by '.failed'.
     */
    protected function getFailedRoutingKey(string $destination): string
    {
        return ltrim(sprintf($this->getConfig()->getFailedRoutingKey(), $destination), '.');
    }

    /**
     * Checks if the exchange was already declared.
     */
    protected function isExchangeDeclared(string $name): bool
    {
        return in_array($name, $this->exchanges, true);
    }

    /**
     * Checks if the queue was already declared.
     */
    protected function isQueueDeclared(string $name): bool
    {
        return in_array($name, $this->queues, true);
    }

    /**
     * Declare the destination when necessary.
     *
     * @throws AMQPProtocolChannelException
     */
    protected function declareDestination(string $destination, ?string $exchange = null, string $exchangeType = AMQPExchangeType::DIRECT): void
    {
        // When an exchange is provided and no exchange is present in RabbitMQ, create an exchange.
        if ($exchange && !$this->isExchangeExists($exchange)) {
            $this->declareExchange($exchange, $exchangeType);
        }

        // When an exchange is provided, just return.
        if ($exchange) {
            return;
        }

        // When the queue already exists, just return.
        if ($this->isQueueExists($destination)) {
            return;
        }

        // Create a queue for amq.direct publishing.
        $this->declareQueue($destination, true, false, $this->getQueueArguments($destination));
    }

    /**
     * Determine all publish properties.
     */
    protected function publishProperties($queue, array $options = []): array
    {
        $queue = $this->getQueue($queue);
        $attempts = Arr::get($options, 'attempts') ?: 0;

        $destination = $this->getRoutingKey($queue);
        $exchange = $this->getExchange(Arr::get($options, 'exchange'));
        $exchangeType = $this->getExchangeType(Arr::get($options, 'exchange_type'));

        return [$destination, $exchange, $exchangeType, $attempts];
    }

    protected function getConfig(): QueueConfig
    {
        return $this->config;
    }

    private function publishWithRetry(callable $publish, array $context, bool $allowRetry = true): void
    {
        try {
            $publish($this->getPublishChannel());
        } catch (AMQPConnectionClosedException | AMQPChannelClosedException | AMQPIOException | AMQPSocketException $exception) {
            // On release, reconnecting would requeue the original delivery as well as its replacement.
            if (! $allowRetry) {
                throw $exception;
            }

            Log::warning('RabbitMQ publish interrupted; retrying once.', $context + ['exception' => get_class($exception)]);
            $this->reconnect();
            $publish($this->getPublishChannel());
        }

        // Once written, a missing confirmation is ambiguous. Never replay the batch on a lost ACK.
        if ($this->confirmChannel !== null) {
            try {
                $this->confirmChannel->wait_for_pending_acks_returns($this->config->getPublishConfirmTimeout());
            } catch (Throwable $exception) {
                $this->discardChannel($this->confirmChannel);
                throw $exception;
            }
        }
    }

    private function getPublishChannel(): AMQPChannel
    {
        if ($this->config->getPublishConfirmTimeout() === 0.0) {
            return $this->getChannel();
        }

        if (! $this->confirmChannel || ! $this->confirmChannel->is_open()) {
            $channel = $this->createChannel();
            try {
                $channel->confirm_select();
            } catch (Throwable $exception) {
                $this->discardChannel($channel);
                throw $exception;
            }
            $channel->set_nack_handler(static function () {
                throw new AMQPRuntimeException('RabbitMQ rejected a published message.');
            });
            $channel->set_return_listener(static function ($code) {
                throw new AMQPRuntimeException('RabbitMQ returned an unroutable message.', $code);
            });
            $this->confirmChannel = $channel;
        }

        return $this->confirmChannel;
    }

    public function getChannel($forceNew = false): AMQPChannel
    {
        if (! $this->channel || $forceNew || ! $this->channel->is_open()) {
            $this->channel = $this->createChannel();
        }

        return $this->channel;
    }

    protected function createChannel(): AMQPChannel
    {
        return $this->getConnection()->channel();
    }

    /**
     * @throws Exception
     */
    protected function reconnect(): void
    {
        if ($this->channel) {
            $this->channel->closeIfDisconnected();
        }
        $this->resetChannels();
        if ($this->connection !== null) {
            $this->connection->reconnect();
        }
    }

    private function discardChannel(AMQPChannel $channel): void
    {
        if ($channel === $this->confirmChannel) {
            $this->confirmChannel = null;
        }
        if ($channel === $this->channel) {
            $this->channel = null;
        }

        try {
            if ($channel->is_open() && ! $channel->closeIfDisconnected()) {
                $channel->close();
            }
        } catch (Exception $exception) {
            // Preserve the original publish or confirmation failure.
            Log::warning('RabbitMQ channel cleanup failed.', ['exception' => get_class($exception)]);
        }
    }

    private function resetChannels(): void
    {
        $this->channel = null;
        $this->confirmChannel = null;
        $this->exchanges = $this->queues = $this->boundQueues = [];
    }
}
