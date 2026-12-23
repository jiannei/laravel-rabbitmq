<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Tests\Jobs;

use DomainException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Throwable;

class FailingJob implements ShouldQueue
{
    public function handle(): void
    {
        throw new DomainException('Order processing failed.');
    }

    public function failed(Throwable $exception): void
    {
        event('order.failed', [$exception]);
    }
}
