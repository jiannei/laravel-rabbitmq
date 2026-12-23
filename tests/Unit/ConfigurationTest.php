<?php

namespace Jiannei\LaravelRabbitMQ\Tests\Unit;

use Illuminate\Queue\Events\WorkerStopping;
use InvalidArgumentException;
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
