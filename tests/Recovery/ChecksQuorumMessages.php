<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Tests\Recovery;

use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use PhpAmqpLib\Message\AMQPMessage;

trait ChecksQuorumMessages
{
    private function publishConfirmedPair(RabbitMQQueue $queue, string $name): array
    {
        $id = $queue->push(new RecoveryJob(), '', $name);

        // A second publication bypasses the driver and explicitly observes the broker ACK.
        $control = $queue->getChannel(true);
        $control->confirm_select();
        $acks = 0;
        $control->set_ack_handler(static function () use (&$acks) {
            $acks++;
        });
        $control->basic_publish(new AMQPMessage('control', [
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT, 'correlation_id' => 'control',
        ]), '', $name, true);
        $control->wait_for_pending_acks_returns(2);
        $this->assertSame(1, $acks);
        $control->close();
        $this->assertSame(2, $queue->size($name));

        return [$id, 'control'];
    }

    private function assertPairRecovered(RabbitMQQueue $queue, string $name, array $expected): void
    {
        $recovered = [];
        $deadline = microtime(true) + 5;
        while (count($recovered) < 2 && microtime(true) < $deadline) {
            if ($message = $queue->getChannel()->basic_get($name)) {
                $recovered[] = $message->get('correlation_id');
                $message->ack();
            } else {
                usleep(50000);
            }
        }
        fwrite(STDERR, $name.': recovered '.count($recovered).'/'.count($expected)." confirmed messages.\n");
        $this->assertSame($expected, $recovered, "Confirmed messages missing from quorum queue {$name}.");
    }
}
