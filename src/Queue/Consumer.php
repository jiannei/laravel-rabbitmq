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
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions as LaravelWorkerOptions;
use Illuminate\Support\Str;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exception\AMQPBasicCancelException;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use PhpAmqpLib\Exception\AMQPRuntimeException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;

class Consumer extends Worker
{
    const EXIT_SUCCESS = 0;
    const EXIT_ERROR = 1;
    const EXIT_MEMORY_LIMIT = 12;

    /** @var AMQPChannel */
    protected $channel;

    /** @var array */
    protected $consumerTags = [];

    /**
     * Listen to the given queue in a loop.
     *
     * @param  string  $connectionName
     * @param  string  $queue
     * @param  WorkerOptions  $options
     * @return int
     *
     * @throws Throwable
     */
    public function daemon($connectionName, $queue, LaravelWorkerOptions $options): int
    {
        $queues = array_map('trim', explode(',', (string) $queue));
        $queues = array_filter($queues, 'strlen');
        if (! $queues) {
            return self::EXIT_SUCCESS;
        }

        if ($options->stopWhenEmpty) {
            // Only polling can establish that every queue is empty.
            parent::daemon($connectionName, implode(',', $queues), $options);

            return self::EXIT_SUCCESS;
        }

        if ($this->supportsAsyncSignals()) {
            $this->listenForSignals();
        }

        $lastRestart = $this->getTimestampOfLastQueueRestart();

        /** @var RabbitMQQueue $connection */
        $connection = $this->manager->connection($connectionName);
        $connection->getJobClass();

        $this->consumerTags = [];
        $this->channel = $connection->getChannel();
        $this->channel->basic_qos($options->prefetchSize, $options->prefetchCount, false);

        $queues = array_unique($queues);
        $baseTag = $options->consumerTag ?? $this->getConsumerTag();

        $arguments = [];
        if ($options->xPriority !== null) {
            $arguments['x-priority'] = ['I', $options->xPriority];
        }

        foreach ($queues as $queueName) {
            $consumerTag = count($queues) > 1 ? $baseTag.'_'.$queueName : $baseTag;
            if (strlen($consumerTag) > 255) {
                // AMQP shortstr is byte-limited; don't truncate away the queue's identity.
                $suffix = '_'.md5($consumerTag);
                $consumerTag = mb_strcut($consumerTag, 0, 255 - strlen($suffix), 'UTF-8').$suffix;
            }

            $this->consumerTags[] = $this->channel->basic_consume(
                $queueName,
                $consumerTag,
                false,
                false,
                false,
                false,
                function (AMQPMessage $message) use ($connection, $options, $connectionName, $queueName): void {
                    $job = $connection->createJob($message, $queueName);
                    $withTimeout = $this->supportsAsyncSignals();
                    if ($withTimeout) {
                        $this->registerTimeoutHandler($job, $options);
                    }

                    try {
                        $this->runJob($job, $connectionName, $options);
                    } finally {
                        if ($withTimeout) {
                            $this->resetTimeoutHandler();
                        }
                    }
                },
                null,
                $arguments
            );
        }

        while ($this->channel->is_open() && $this->channel->is_consuming()) {
            if (! $this->daemonShouldRun($options, $connectionName, $queue)) {
                $this->pauseWorker($options, $lastRestart);

                continue;
            }

            try {
                $this->channel->wait(null, false, 1);
            } catch (AMQPTimeoutException $exception) {
                // An idle subscription still needs to check for shutdown and queue:restart.
            } catch (AMQPBasicCancelException|AMQPRuntimeException $exception) {
                $this->exceptions->report($exception);

                $this->kill(self::EXIT_ERROR);
            } catch (Exception $exception) {
                $this->exceptions->report($exception);

                $this->stopWorkerIfLostConnection($exception);
            }

            // A publish during the job may have reconnected and closed this channel.
            if (! $this->channel->is_open()) {
                break;
            }

            $this->stopIfNecessary($options, $lastRestart);
        }

        if (! $this->channel->is_open()) {
            $this->stop(self::EXIT_ERROR);
        }

        $this->consumerTags = [];

        return self::EXIT_SUCCESS;
    }

    /**
     * Stop listening and bail out of the script.
     *
     * @param  int  $status
     * @return void
     */
    public function stop($status = 0)
    {
        $this->cancelConsumers();

        parent::stop($status);
    }

    protected function cancelConsumers(): void
    {
        foreach ($this->consumerTags as $consumerTag) {
            if (! $this->channel->is_open() || ! $this->channel->is_consuming()) {
                break;
            }

            try {
                $this->channel->basic_cancel($consumerTag, false, true);
            } catch (AMQPExceptionInterface $exception) {
                $this->exceptions->report($exception);
                break;
            }
        }

        $this->consumerTags = [];
    }

    protected function getConsumerTag(): string
    {
        return Str::slug(config('app.name', 'laravel')).'_'.md5(Str::random().getmypid());
    }
}
