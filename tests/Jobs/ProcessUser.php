<?php

namespace Jiannei\LaravelRabbitMQ\Tests\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Auth\User;
use Illuminate\Queue\SerializesModels;

class ProcessUser implements ShouldQueue
{
    use SerializesModels;

    public $deleteWhenMissingModels = true;

    public $user;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    public function handle()
    {
        throw new \LogicException('A missing user should not reach the handler.');
    }
}
