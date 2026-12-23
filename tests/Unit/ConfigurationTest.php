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

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\QueueManager;
use InvalidArgumentException;
use Jiannei\LaravelRabbitMQ\Providers\LaravelServiceProvider;
use Jiannei\LaravelRabbitMQ\Queue\Connection\ConnectionConfigFactory;
use Jiannei\LaravelRabbitMQ\Queue\Connectors\RabbitMQConnector;
use Jiannei\LaravelRabbitMQ\Queue\QueueConfigFactory;
use Jiannei\LaravelRabbitMQ\Queue\RabbitMQQueue;
use Jiannei\LaravelRabbitMQ\Tests\TestCase;
use PhpAmqpLib\Connection\AMQPStreamConnection;

class ConfigurationTest extends TestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('queue.connections.rabbitmq', [
            'connection' => ['host' => 'broker', 'vhost' => '/base', 'connection_timeout' => '0.25'],
            'options' => ['exchange' => 'events', 'prioritize_delayed' => true],
        ]);
        $app['config']->set('queue.connections.orders', [
            'driver' => 'rabbitmq',
            'connection' => ['port' => 5673],
            'options' => ['prioritize_delayed' => false],
        ]);
        $app['config']->set('queue.connections.shared', [
            'driver' => 'rabbitmq', 'connection' => ['vhost' => '/'],
        ]);
        $app['config']->set('queue.connections.cluster', [
            'driver' => 'rabbitmq',
            'connection' => ['hosts' => ['first', ['host' => 'second', 'port' => 5673]]],
            'options' => ['require_predeclared' => true],
        ]);
    }

    public function testCustomConnectionsInheritDefaultsButNotTheDefaultVhost(): void
    {
        $config = config('queue.connections.orders');
        $connection = ConnectionConfigFactory::make($config['connection']);

        $this->assertSame(env('RABBITMQ_USER', 'guest'), $config['connection']['user']);
        $this->assertSame('broker', $connection->getHost());
        $this->assertSame(5673, $connection->getPort());
        $this->assertSame(0.25, $connection->getConnectionTimeout());
        $this->assertSame('orders', $connection->getVhost());
        $this->assertSame('/', config('queue.connections.shared.connection.vhost'));
        $this->assertSame('events', $config['options']['exchange']);
        $this->assertFalse($config['options']['prioritize_delayed']);
    }

    public function testCachedQueueConfigurationResolvesTheSameNamedConnections(): void
    {
        // Boot a second manager with the configuration snapshot produced by the first boot.
        $cached = new class extends Container
        {
            public function configurationIsCached(): bool
            {
                return true;
            }
        };
        $cached['config'] = new Repository(['queue' => config('queue')]);
        $cached['events'] = new Dispatcher($cached);
        $cached['queue'] = new QueueManager($cached);
        (new LaravelServiceProvider($cached))->boot();

        foreach (['rabbitmq', 'orders', 'shared', 'cluster'] as $name) {
            $config = $cached['config']->get("queue.connections.{$name}");
            $this->assertSame(config("queue.connections.{$name}"), $config);
            $this->assertSame($config, RabbitMQConnector::normalize($config));
            $queue = $cached['queue']->connection($name);
            $this->assertInstanceOf(RabbitMQQueue::class, $queue);
            $this->assertSame($name, $queue->getConnectionName());
            $this->assertSame($this->app['queue']->connection($name)->getQueue(), $queue->getQueue());
        }
    }

    public function testLegacyOptionsOverrideFlatDefaults(): void
    {
        $config = RabbitMQConnector::normalize([
            'connection' => 'default',
            'hosts' => [['host' => 'legacy', 'vhost' => '/billing']],
            'secure' => true, 'lazy' => false, 'network_protocol' => 'tlsv1.2', 'after_commit' => true,
            'options' => [
                'heartbeat' => 15,
                'ssl_options' => ['cafile' => 'ca.pem', 'verify_peer' => false],
                'queue' => ['queue_max_priority' => 7, 'exchange' => 'invoices'],
            ],
        ], config('queue.connections.rabbitmq'), 'billing');

        $connection = ConnectionConfigFactory::make($config['connection']);
        $this->assertSame('legacy', $connection->getHost());
        $this->assertSame('/billing', $connection->getVhost());
        $this->assertTrue($connection->isSecure());
        $this->assertFalse($connection->isLazy());
        $this->assertSame('tlsv1.2', $connection->getNetworkProtocol());
        $this->assertSame(15, $connection->getHeartbeat());
        $this->assertSame('ca.pem', $connection->getSslCaCert());
        $this->assertFalse($connection->getSslVerify());

        $options = QueueConfigFactory::make($config['options']);
        $this->assertTrue($options->isDispatchAfterCommit());
        $this->assertSame(7, $options->getMaxPriority());
        $this->assertSame('invoices', $options->getExchange());
    }

    /** @dataProvider afterCommitConfigurations */
    public function testAfterCommitIsRejectedWhenResolvingTheConnection(array $config): void
    {
        config(['queue.connections.billing' => ['driver' => 'rabbitmq'] + $config]);

        $this->assertInstanceOf(RabbitMQQueue::class, $this->app['queue']->connection('orders'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('after_commit');
        $this->app['queue']->connection('billing');
    }

    public function afterCommitConfigurations(): array
    {
        return [
            'connection' => [['after_commit' => true]],
            'options' => [['options' => ['after_commit' => 'true']]],
            'legacy queue options' => [['options' => ['queue' => ['after_commit' => 1]]]],
        ];
    }

    public function testConfirmsAreEnabledByDefaultAndZeroRemainsAnExplicitOptOut(): void
    {
        $this->assertSame(2.0, QueueConfigFactory::make()->getPublishConfirmTimeout());
        $this->assertSame((float) env('RABBITMQ_PUBLISH_CONFIRM_TIMEOUT', 2), (float) config('queue.connections.rabbitmq.options.publish_confirm_timeout'));
        $this->assertSame(0.0, QueueConfigFactory::make(['publish_confirm_timeout' => '0'])->getPublishConfirmTimeout());
    }

    public function testDefaultExchangeRejectsARoutingTemplateThatWouldChangeTheQueueName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exchange_routing_key');
        new RabbitMQQueue(['exchange_routing_key' => 'jobs.%s'], []);
    }

    public function testDisabledAfterCommitIsAccepted(): void
    {
        $this->assertInstanceOf(RabbitMQQueue::class, (new RabbitMQConnector())->connect(['after_commit' => 'false']));
    }

    public function testHostSelectionIsDeferredAndKeepsEachBrokersSettingsTogether(): void
    {
        $hosts = [['host' => 'a', 'vhost' => '/one'], ['host' => 'b', 'vhost' => '/two']];
        $config = RabbitMQConnector::normalize(['connection' => 'default', 'hosts' => $hosts]);
        $this->assertSame($hosts, $config['connection']['hosts']);

        $connection = ConnectionConfigFactory::make($config['connection']);
        $this->assertContains(['host' => $connection->getHost(), 'vhost' => $connection->getVhost()], $hosts);
        $custom = RabbitMQConnector::normalize([], $config, 'orders');
        $this->assertSame('orders', ConnectionConfigFactory::make($custom['connection'])->getVhost());
    }

    public function testHostListsInheritCommonFieldsButAreNeverMergedByIndex(): void
    {
        $cluster = config('queue.connections.cluster');
        $hosts = ConnectionConfigFactory::candidates($cluster['connection']);
        $this->assertSame(['first', 'second'], array_column($hosts, 'host'));
        $this->assertSame([5672, 5673], array_column($hosts, 'port'));
        $this->assertSame(['cluster', 'cluster'], array_column($hosts, 'vhost'));
        $this->assertTrue(QueueConfigFactory::make($cluster['options'])->requiresPredeclared());

        $inherited = RabbitMQConnector::normalize(['connection' => ['port' => 5674]], $cluster, 'orders');
        $candidates = ConnectionConfigFactory::candidates($inherited['connection']);
        $this->assertSame([5674, 5674], array_column($candidates, 'port'));
        $this->assertSame(['orders', 'orders'], array_column($candidates, 'vhost'));
        $single = RabbitMQConnector::normalize(['connection' => ['host' => 'only'], 'hosts' => ['old']], $cluster);
        $this->assertSame('only', ConnectionConfigFactory::make($single['connection'])->getHost());
        $this->assertArrayNotHasKey('hosts', $single['connection']);
        $override = RabbitMQConnector::normalize(['connection' => ['hosts' => [' replacement ']]], $cluster);
        $this->assertSame('replacement', ConnectionConfigFactory::make($override['connection'])->getHost());
        $this->assertCount(1, ConnectionConfigFactory::candidates($override['connection']));
    }

    /** @dataProvider unsafeEndpointConfigurations */
    public function testInvalidFailoverConfigurationsAreRejectedBeforeConnecting(array $connection): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RabbitMQQueue([], $connection);
    }

    public function unsafeEndpointConfigurations(): array
    {
        return [
            'empty endpoint' => [['hosts' => ['first', '  ']]],
            'duplicate' => [['hosts' => ['first', ['host' => ' FIRST ', 'port' => '5672']]]],
            'invalid port' => [['hosts' => ['first', ['host' => 'second', 'port' => 65536]]]],
            'invalid shared port' => [['hosts' => ['first', 'second'], 'port' => 0]],
            'nested hosts' => [['hosts' => ['first', ['host' => 'second', 'hosts' => ['other']]]]],
            'different vhost' => [['hosts' => ['first', ['host' => 'second', 'vhost' => 'another']]]],
            'TLS downgrade' => [['secure' => true, 'hosts' => ['first', ['host' => 'second', 'secure' => false]]]],
            'TLS verification' => [['secure' => true, 'hosts' => ['first', ['host' => 'second', 'ssl_verify' => false]]]],
            'common TLS disabled on both hosts' => [['secure' => true, 'hosts' => [
                ['host' => 'first', 'secure' => false], ['host' => 'second', 'secure' => false],
            ]]],
            'negative backoff' => [['failover_backoff' => -1]],
            'unbounded backoff' => [['failover_backoff' => 1001]],
        ];
    }

    public function testUnsupportedConnectionClassIsNotSilentlyReplaced(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(AMQPStreamConnection::class);
        (new RabbitMQConnector())->connect(['connection' => AMQPStreamConnection::class]);
    }

    public function testStoppingClosesOnlyTheResolvedCustomConnection(): void
    {
        $manager = $this->app['queue'];
        $this->assertFalse($manager->connected('rabbitmq'));
        $queue = $this->createMock(RabbitMQQueue::class);
        $queue->method('setConnectionName')->willReturnSelf();
        $queue->expects($this->once())->method('close');
        $connector = $this->createMock(RabbitMQConnector::class);
        $connector->expects($this->once())->method('connect')->willReturn($queue);
        $manager->addConnector('rabbitmq', static function () use ($connector) {
            return $connector;
        });

        $manager->connection('orders');
        $this->app['events']->dispatch(new WorkerStopping());
        $this->assertFalse($manager->connected('rabbitmq'));
        $this->assertFalse($manager->connected('shared'));
    }
}
