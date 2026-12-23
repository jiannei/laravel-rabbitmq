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

use Illuminate\Queue\WorkerOptions as LaravelWorkerOptions;
use InvalidArgumentException;

class WorkerOptions extends LaravelWorkerOptions
{
    /** @var int */
    public $prefetchSize;

    /** @var int */
    public $prefetchCount;

    /** @var int|null */
    public $xPriority;

    /** @var string|null */
    public $consumerTag;

    public function __construct(
        int $delay = 0,
        int $memory = 128,
        int $timeout = 60,
        int $sleep = 3,
        int $maxTries = 1,
        bool $force = false,
        ?string $consumerTag = null,
        bool $stopWhenEmpty = false,
        $prefetchSize = 0,
        $prefetchCount = 10,
        $xPriority = null
    ) {
        parent::__construct($delay, $memory, $timeout, $sleep, $maxTries, $force, $stopWhenEmpty);

        $consumerTag = trim((string) $consumerTag);
        $this->consumerTag = $consumerTag === '' ? null : $consumerTag;
        $this->prefetchSize = self::integer('prefetch-size', $prefetchSize, 0, 4294967295);
        $this->prefetchCount = self::integer('prefetch-count', $prefetchCount, 0, 65535);
        $this->xPriority = $xPriority === null || $xPriority === ''
            ? null : self::integer('x-priority', $xPriority, -2147483648, 2147483647);
    }

    private static function integer($option, $value, $min, $max): int
    {
        $value = filter_var($value, FILTER_VALIDATE_INT);
        if ($value === false || $value < $min || $value > $max) {
            throw new InvalidArgumentException("--{$option} must be an integer between {$min} and {$max}.");
        }

        return $value;
    }
}
