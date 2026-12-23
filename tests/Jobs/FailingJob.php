<?php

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
