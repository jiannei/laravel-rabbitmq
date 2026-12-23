<?php

/*
 * This file is part of the jiannei/laravel-rabbitmq.
 *
 * (c) jiannei <longjian.huang@foxmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Jiannei\LaravelRabbitMQ\Tests\Unit;

use Error;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Events\JobFailed;
use Jiannei\LaravelRabbitMQ\Queue\Jobs\RabbitMQJob;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

class RabbitMQJobTest extends TestCase
{
    private const BODY = '{"id":"42","job":"handler@call","data":[]}';

    private $container;
    private $queue;

    protected function setUp(): void
    {
        $this->container = new Container();
        $this->queue = $this->createMock(RabbitMQQueue::class);
    }

    public function testMarkAsFailedOnlySetsTheLaravelFlag(): void
    {
        $this->queue->expects($this->never())->method($this->anything());
        $job = $this->job();

        $job->markAsFailed();
        $job->markAsFailed();
        $job->release();

        $this->assertTrue($job->hasFailed());
        $this->assertFalse($job->isDeletedOrReleased());
    }

    public function testSuccessfulDeletionOnlyAcknowledgesOnce(): void
    {
        $job = $this->job();
        $this->queue->expects($this->once())->method('ack')->with($this->identicalTo($job));
        $this->queue->expects($this->never())->method('reject');

        $job->delete();
        $job->delete();
        $job->markAsFailed();
        $job->delete();

        $this->assertTrue($job->isDeleted());
    }

    public function testFailedDeletionRejectsOnceWithoutRequeueing(): void
    {
        $job = $this->job();
        $this->queue->expects($this->never())->method('ack');
        $this->queue->expects($this->once())->method('reject')->with($this->identicalTo($job), false);

        $job->markAsFailed();
        $job->delete();
        $job->delete();

        $this->assertTrue($job->isDeleted());
    }

    public function testRejectFailureIsReportedWithoutInterruptingLaravelFailureHandling(): void
    {
        $job = $this->job();
        $original = new RuntimeException('job failed');
        $settlement = new RuntimeException('reject failed');
        $this->queue->expects($this->never())->method('ack');
        $this->queue->expects($this->once())->method('reject')->with($this->identicalTo($job), false)
            ->willThrowException($settlement);

        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects($this->once())->method('report')->with($this->identicalTo($settlement));
        $this->container->instance(ExceptionHandler::class, $exceptions);
        $handler = $this->createMock(CallQueuedHandler::class);
        $handler->expects($this->once())->method('failed')->with([], $this->identicalTo($original));
        $this->container->instance('handler', $handler);
        $events = $this->createMock(Dispatcher::class);
        $events->expects($this->once())->method('dispatch')->with($this->callback(function (JobFailed $event) use ($job, $original) {
            return $event->job === $job && $event->exception === $original;
        }));
        $this->container->instance(Dispatcher::class, $events);

        $job->fail($original);
        $job->fail($original);

        $this->assertTrue($job->hasFailed());
        $this->assertTrue($job->isDeleted());
    }

    public function testReleasePublishesTheOriginalBodyWithCombinedAttemptsBeforeAck(): void
    {
        $job = $this->job(['laravel' => ['attempts' => 2], 'x-delivery-count' => '3'], true);
        $this->queue->expects($this->once())->method('canRespond')->with($job)->willReturn(true);
        $this->queue->expects($this->once())->method('laterRaw')->with(15, self::BODY, 'mail', 6)->id('published');
        $this->queue->expects($this->once())->method('ack')->with($job)->after('published');
        $this->queue->expects($this->never())->method('reject');

        $job->release(15);
        $job->release(15);
        $job->delete();

        $this->assertTrue($job->isReleased());
    }

    public function testReleaseSkipsPublishingWhenTheQueueCannotRespond(): void
    {
        $job = $this->job();
        $this->queue->expects($this->once())->method('canRespond')->with($job)->willReturn(false);
        $this->queue->expects($this->never())->method('laterRaw');
        $this->queue->expects($this->never())->method('ack');
        $this->queue->expects($this->never())->method('reject');

        $job->release();
        $job->delete();

        $this->assertTrue($job->isReleased());
    }

    public function testRequeueAndReportingErrorsDoNotMaskThePublishException(): void
    {
        $job = $this->job();
        $publish = new RuntimeException('publish failed');
        $this->queue->method('canRespond')->willReturn(true);
        $this->queue->expects($this->once())->method('laterRaw')->willThrowException($publish);
        $this->queue->expects($this->once())->method('reject')->with($job, true)->willThrowException(new Error('requeue failed'));
        $this->queue->expects($this->never())->method('ack');

        $reported = null;
        $exceptions = $this->createMock(ExceptionHandler::class);
        $exceptions->expects($this->once())->method('report')->willReturnCallback(function ($exception) use (&$reported) {
            $reported = $exception;
            throw new RuntimeException('report failed');
        });
        $this->container->instance(ExceptionHandler::class, $exceptions);

        try {
            $job->release();
            $this->fail('Expected the original publish exception.');
        } catch (Throwable $exception) {
            $this->assertSame($publish, $exception);
        }

        $this->assertSame('requeue failed', $reported->getMessage());
        $job->release();
        $job->delete();
    }

    public function testAckFailureAfterPublishingDoesNotRequeueTheOriginal(): void
    {
        $this->queue->method('canRespond')->willReturn(true);
        $this->queue->expects($this->once())->method('laterRaw');
        $this->queue->expects($this->once())->method('ack')->willThrowException(new RuntimeException('ack failed'));
        $this->queue->expects($this->never())->method('reject');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ack failed');
        $this->job()->release();
    }

    /** @dataProvider attemptCounts */
    public function testAttempts(array $headers, bool $redelivered, int $expected): void
    {
        $this->assertSame($expected, $this->job($headers, $redelivered)->attempts());
    }

    public function attemptCounts(): array
    {
        return [
            'first delivery' => [[], false, 1],
            'classic redelivery' => [[], true, 1],
            'classic after release' => [['laravel' => ['attempts' => '2']], true, 3],
            'not redelivered' => [['laravel' => ['attempts' => 2], 'x-delivery-count' => 7], false, 3],
            'broker only' => [['x-delivery-count' => '3'], true, 4],
            'combined counts' => [['laravel' => ['attempts' => '002'], 'x-delivery-count' => 3], true, 6],
            'expired delay' => [['x-death' => [['reason' => 'expired', 'count' => 9]]], true, 1],
            'negative application count' => [['laravel' => ['attempts' => -5], 'x-delivery-count' => 2], true, 3],
            'negative broker count' => [['laravel' => ['attempts' => 2], 'x-delivery-count' => '-1'], true, 3],
            'invalid types' => [['laravel' => ['attempts' => true], 'x-delivery-count' => [4]], true, 1],
            'decimal and exponent' => [['laravel' => ['attempts' => '2.5'], 'x-delivery-count' => '1e3'], true, 1],
            'partial numbers' => [['laravel' => ['attempts' => '3jobs'], 'x-delivery-count' => "4\n"], true, 1],
            'oversized string' => [['laravel' => ['attempts' => PHP_INT_MAX.'0'], 'x-delivery-count' => 2], true, 3],
            'large valid string' => [['x-delivery-count' => (string) (PHP_INT_MAX - 2)], true, PHP_INT_MAX - 1],
            'increment overflow' => [['laravel' => ['attempts' => PHP_INT_MAX]], false, PHP_INT_MAX],
            'addition overflow' => [['laravel' => ['attempts' => 2], 'x-delivery-count' => PHP_INT_MAX], true, PHP_INT_MAX],
        ];
    }

    private function job(array $headers = [], bool $redelivered = false): RabbitMQJob
    {
        $message = new AMQPMessage(self::BODY);
        if ($headers) {
            $message->set('application_headers', new AMQPTable($headers));
        }
        $message->setDeliveryInfo(1, $redelivered, '', 'mail');

        return new RabbitMQJob($this->container, $this->queue, $message, 'rabbitmq', 'mail');
    }
}
