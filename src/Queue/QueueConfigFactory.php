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

class QueueConfigFactory
{
    /**
     * Create a config object from config array.
     */
    public static function make(array $config = []): QueueConfig
    {
        return tap(new QueueConfig(), function (QueueConfig $queueConfig) use ($config) {
            if (isset($config['after_commit'])) {
                $queueConfig->setDispatchAfterCommit($config['after_commit']);
            }

            if (! empty($config['job'])) {
                $queueConfig->setAbstractJob($config['job']);
            }

            // Feature: Prioritize delayed messages.
            if (isset($config['prioritize_delayed'])) {
                $queueConfig->setPrioritizeDelayed($config['prioritize_delayed']);
            }

            if (isset($config['max_priority'])) {
                $queueConfig->setMaxPriority($config['max_priority']);
            }

            if (isset($config['publish_confirm_timeout'])) {
                $queueConfig->setPublishConfirmTimeout($config['publish_confirm_timeout']);
            }

            if (isset($config['require_predeclared'])) {
                $queueConfig->setRequirePredeclared($config['require_predeclared']);
            }

            if (isset($config['quorum_delay_queues'])) {
                $queueConfig->setQuorumDelayQueues($config['quorum_delay_queues']);
            }

            // Feature: Working with Exchange and routing-keys
            if (isset($config['exchange'])) {
                $queueConfig->setExchange($config['exchange']);
            }
            if (isset($config['exchange_type'])) {
                $queueConfig->setExchangeType($config['exchange_type']);
            }
            if (isset($config['exchange_routing_key'])) {
                $queueConfig->setExchangeRoutingKey($config['exchange_routing_key']);
            }

            // Feature: Reroute failed messages
            if (isset($config['reroute_failed'])) {
                $queueConfig->setRerouteFailed($config['reroute_failed']);
            }
            if (isset($config['failed_exchange'])) {
                $queueConfig->setFailedExchange($config['failed_exchange']);
            }
            if (isset($config['failed_routing_key'])) {
                $queueConfig->setFailedRoutingKey($config['failed_routing_key']);
            }

            // Feature: Mark queue as quorum
            if (isset($config['quorum'])) {
                $queueConfig->setQuorum($config['quorum']);
            }
        });
    }
}
