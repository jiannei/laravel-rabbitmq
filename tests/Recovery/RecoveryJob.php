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

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class RecoveryJob implements ShouldQueue
{
    use InteractsWithQueue;

    public function handle(): void
    {
        fwrite(STDOUT, sprintf("handling %s %d %d\n", $this->job->getJobId(), $this->attempts(),
            $this->job->getRabbitMQMessage()->isRedelivered()));

        // Hold a real unacknowledged delivery until the parent has injected the fault.
        $deadline = microtime(true) + 10;
        while (! Cache::has('resume')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Recovery test did not release the worker.');
            }
            usleep(20000);
        }
    }
}
