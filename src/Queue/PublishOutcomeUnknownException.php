<?php

namespace Jiannei\LaravelRabbitMQ\Queue;

use PhpAmqpLib\Exception\AMQPRuntimeException;
use Throwable;

class PublishOutcomeUnknownException extends AMQPRuntimeException
{
    public const WRITE = 'write';
    public const CONFIRM = 'confirm';

    private $phase;

    public function __construct(string $phase, Throwable $previous)
    {
        $this->phase = $phase;

        parent::__construct("RabbitMQ publish outcome unknown during {$phase}; the message may have been accepted.", 0, $previous);
    }

    public function getPhase(): string
    {
        return $this->phase;
    }
}
