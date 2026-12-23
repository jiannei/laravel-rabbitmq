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
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Wire\AMQPReader;

final class DropsFirstConfirm extends RabbitMQQueue
{
    public $faultChannel;

    protected function createChannel(): AMQPChannel
    {
        if ($this->faultChannel) {
            return parent::createChannel();
        }

        // Suppress the real ACK at the decoder. Leave php-amqplib's wait and timeout intact.
        return $this->faultChannel = new class($this->getConnection(), null, true, 3) extends AMQPChannel
        {
            public $dropped = 0;

            protected function basic_ack_from_server(AMQPReader $reader): void
            {
                $this->dropped++;
            }
        };
    }
}
