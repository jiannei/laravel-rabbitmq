<?php

namespace Jiannei\LaravelRabbitMQ\Console\Commands;

use Illuminate\Queue\Console\WorkCommand;
use Jiannei\LaravelRabbitMQ\Queue\WorkerOptions;

class ConsumeCommand extends WorkCommand
{
    protected $signature = 'rabbitmq:consume
                            {connection=rabbitmq : The name of the queue connection to work}
                            {--queue= : The names of the queues to work}
                            {--daemon : Run the worker in daemon mode (Deprecated)}
                            {--once : Only process the next job on the queue}
                            {--stop-when-empty : Stop when the queue is empty}
                            {--delay=0 : The number of seconds to delay failed jobs}
                            {--force : Force the worker to run even in maintenance mode}
                            {--memory=128 : The memory limit in megabytes}
                            {--sleep=3 : Number of seconds to sleep when no job is available}
                            {--timeout=60 : The number of seconds a child process can run}
                            {--tries=1 : Number of times to attempt a job before logging it failed}

                            {--consumer-tag= : Consumer tag or prefix for multiple queues}
                            {--prefetch-size=0}
                            {--prefetch-count=10 : Maximum unacknowledged messages per queue (0 for unlimited)}
                            {--x-priority= : Consumer priority}
                           ';

    protected $description = 'Consume messages';

    protected function getQueue($connection)
    {
        // Laravel 6's fallback also treats the queue name "0" as empty.
        $queue = $this->option('queue');

        return $queue !== null && $queue !== '' ? $queue : parent::getQueue($connection);
    }

    protected function gatherWorkerOptions(): WorkerOptions
    {
        return new WorkerOptions(
            $this->option('delay'),
            $this->option('memory'),
            $this->option('timeout'),
            $this->option('sleep'),
            $this->option('tries'),
            $this->option('force'),
            $this->option('consumer-tag'),
            $this->option('stop-when-empty'),
            $this->option('prefetch-size'),
            $this->option('prefetch-count'),
            $this->option('x-priority')
        );
    }
}
