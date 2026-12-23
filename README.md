# Laravel RabbitMQ 集成

面向 Laravel 6.20 的 RabbitMQ 队列驱动，使用 `php-amqplib/php-amqplib` 3.7。Composer 包名为 `utils/laravel-rabbitmq`，PHP 命名空间为 `Jiannei\LaravelRabbitMQ`。

## 安装

> **版本限制**：Laravel 6 已停止安全维护。Composer 启用默认安全阻断时，重新解析依赖可能被 Laravel 6 和 `symfony/process` 4.x 的安全公告阻止。已有锁文件能安装不代表依赖安全。请在接入前评估应用的锁定版本和升级计划，不建议全局关闭安全检查。

在已有 Laravel 6.20 应用中配置有访问权限的 VCS 仓库，再通过 Composer 安装：

```bash
composer config repositories.rabbitmq vcs https://codeup.aliyun.com/jitang/utils/laravel-rabbitmq.git
composer require utils/laravel-rabbitmq:dev-main
```

若项目采用 Git submodule，可改用本地 path 仓库。不要只把源码放入 `vendor/`，否则 Composer 不会自动注册依赖和服务提供者。

```bash
git submodule add https://codeup.aliyun.com/jitang/utils/laravel-rabbitmq.git packages/laravel-rabbitmq
composer config repositories.rabbitmq path ./packages/laravel-rabbitmq
composer require utils/laravel-rabbitmq:@dev
```

Laravel 自动发现 `Jiannei\LaravelRabbitMQ\Providers\LaravelServiceProvider`。若应用禁用了包发现，请手动注册该类。修改配置或升级后，请重建应用的配置缓存并重启常驻 Worker。

## 配置

默认连接 `queue.connections.rabbitmq` 来自 [`config/rabbitmq.php`](config/rabbitmq.php)，可通过应用的 `.env` 设置：

```dotenv
QUEUE_CONNECTION=rabbitmq
RABBITMQ_HOST=127.0.0.1
RABBITMQ_PORT=5672
RABBITMQ_USER=guest
RABBITMQ_PASSWORD=guest
RABBITMQ_VHOST=/
RABBITMQ_QUEUE=default
RABBITMQ_CONNECTION_TIMEOUT=3
RABBITMQ_READ_TIMEOUT=3
RABBITMQ_WRITE_TIMEOUT=3
RABBITMQ_CHANNEL_RPC_TIMEOUT=0
RABBITMQ_HEARTBEAT=0
RABBITMQ_PUBLISH_CONFIRM_TIMEOUT=0
```

`guest` 仅供本地示例使用。生产环境请使用独立账号和 vhost。TLS 可通过 `RABBITMQ_SECURE=true`、`RABBITMQ_SSL_CA_CERT`、`RABBITMQ_SSL_CERT`、`RABBITMQ_SSL_KEY` 配置。超时单位为秒，默认流连接使用读、写超时的较小值。

在应用的 `config/queue.php` 的 `connections` 中可以只覆盖需要修改的字段：

```php
'rabbitmq' => [
    'driver' => 'rabbitmq',
    'connection' => ['heartbeat' => 30, 'read_timeout' => 65, 'write_timeout' => 65],
    'options' => ['publish_confirm_timeout' => 5],
],
'orders' => [
    'driver' => 'rabbitmq',
    'queue' => 'invoices',
],
'shared' => [
    'driver' => 'rabbitmq',
    'connection' => ['vhost' => '/'],
],
```

自定义连接继承默认连接参数和队列选项。未显式指定 `connection.vhost` 时使用连接名：上例 `orders` 使用 `orders`，`shared` 使用 `/`。请事先在 RabbitMQ 中创建对应 vhost 并授权。使用非默认交换机时，还需预先声明并绑定目标队列。

### 旧配置迁移

| 旧字段 | 推荐字段 |
| --- | --- |
| `connection: 'default'`、`hosts[0].host` 等 | `connection.host`、`connection.port`、`connection.user`、`connection.password`、`connection.vhost` |
| `secure`、`lazy`、`network_protocol`、`options.heartbeat` | `connection` 下的同名字段 |
| `options.ssl_options.cafile`、`local_cert`、`local_key`、`verify_peer`、`passphrase` | `connection.ssl_ca_cert`、`ssl_cert`、`ssl_key`、`ssl_verify`、`ssl_pass_phrase` |
| `options.queue.*`、`options.queue.queue_max_priority` | `options.*`、`options.max_priority` |

上述旧字段仍可读取，显式的新字段优先。旧的多个 `hosts` 会在创建连接时随机选一台，并非自动故障转移。`connection` 不再接受自定义连接类名。自定义 Job 请继承 `Jiannei\LaravelRabbitMQ\Queue\Jobs\RabbitMQJob`。

## 发布与消费

```php
// 使用应用内实现 ShouldQueue 的任务类。
GenerateInvoice::dispatch($orderId)->onConnection('orders')->onQueue('invoices');
```

```bash
# 消费前确保队列已存在。第二个位置参数是连接名。
php artisan rabbitmq:queue-declare invoices orders
php artisan rabbitmq:queue-declare receipts orders
php artisan rabbitmq:consume orders --queue=invoices,receipts --consumer-tag=billing --prefetch-count=10 --x-priority=2

# 也可以使用 Laravel 的轮询 Worker。
php artisan queue:work rabbitmq --queue=default --once
```

- `rabbitmq:consume` 默认为 `rabbitmq` 连接，逗号分隔的队列分别建立订阅。`--prefetch-count` 默认每个订阅 10 条，`0` 为不限制。多队列下总预取量随订阅数增加。
- `--consumer-tag` 接受字符串，多队列时追加队列名。`--x-priority` 是消费者优先级，不是 `rabbitmq:queue-declare --max-priority` 的消息优先级。
- `--once` 走 Laravel 的单次轮询路径，不建立长期订阅。失败重试间隔使用 Laravel 6 的 `--delay`；不提供 `--backoff`、`--max-jobs`、`--max-time`、`--name`、`--rest`。

## 投递和重试

- 普通、延迟及批量发布只在连接或 Channel 中断等传输错误时重试一次，复用原消息和 ID。重试日志只记录路由、ID 或批次数量、异常类型，不记录消息正文。
- `options.publish_confirm_timeout` 默认为 `0`（不等待 Broker 确认）。设为正数可在独立 Channel 上启用 Publisher Confirm；收到 NACK、无法路由、等待确认超时均向调用方报错。等待确认时断线不会自动重发，超时不代表 Broker 一定未收到消息。
- 任务释放时先发布替代消息，成功后再确认原消息；失败时在原 Channel 上请求重新入队。若原 Channel 已关闭，未确认消息由 Broker 重新投递，不在新 Channel 上使用旧的 delivery tag。
- 网络中断和批量部分写入仍可能造成重复投递。消费者应按业务唯一键或消息 ID 幂等处理；发布确认并不保证业务只执行一次。

## 测试

本仓库不跟踪 `composer.lock`。下列命令适用于已有可用锁文件的开发环境；全新检出时请先核对上面的版本限制。

```bash
composer install
composer test
```

测试使用 Laravel Testbench 和模拟的 AMQP Channel，不需要运行 RabbitMQ 服务。
