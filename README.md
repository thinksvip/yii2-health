# xincheng/yii2-health

为 Yii2 和 Laravel 提供 Kubernetes 存活探针、就绪探针、健康报告和 CLI 检查。两个框架共用检查结果、状态汇总、筛选逻辑和 HTML 面板。原 Yii2 包名、组件、配置、路由和命令保持不变。

| 框架 | 已验证的环境 | 自动注册 | 命令 |
| --- | --- | --- | --- |
| Yii2 `~2.0.54` | PHP 7.4、8.5 | `yiisoft/yii2-composer` | `php yii health/run` |
| Laravel 12 | PHP 8.2、8.5 | [包自动发现](https://laravel.com/docs/12.x/packages#package-discovery) | `php artisan health:run` |
| Laravel 13 | PHP 8.3、8.5 | [包自动发现](https://laravel.com/docs/13.x/packages#package-discovery) | `php artisan health:run` |

## 安装或升级

扩展要求 PHP 7.4 及以上和 ext-json，宿主应用还需满足其框架的 PHP 版本要求。在已有的 Yii2 或 Laravel 应用中安装扩展不会引入另一个框架。使用 Yii2 的项目应在自己的 `composer.json` 中依赖 `yiisoft/yii2` 并启用 `yiisoft/yii2-composer` 插件。

```bash
composer require 'xincheng/yii2-health:^0.1.0'
```

从 `0.0.x` 升级时请使用上面的命令更新版本约束。`0.1.0` 起支持 Laravel，原有的 Yii2 健康检查配置可以继续使用。

## Laravel 接入

安装后直接运行健康检查。需要调整默认值时再发布配置到应用的 `config/health.php`。

```bash
php artisan health:run --format=json
php artisan vendor:publish --tag=xincheng-health-config
```

如果项目关闭了包自动发现，在 `bootstrap/providers.php` 的数组中加入 `\Xincheng\Health\Laravel\HealthServiceProvider::class`。使用配置或路由缓存的项目，请在安装或修改配置后按部署流程重建相应缓存。

默认配置见 [config/laravel.php](config/laravel.php)。下面的示例只保留主库、Redis 和队列，并让完整报告额外检查 `database.connections.orders`。

```php
return [
    'autoRegisterRoutes' => true, // 设为 false 可关闭 HTTP 路由，保留 Artisan 命令
    'prefix' => '',       // 设为 internal 后，探针路径为 /internal/readyz 等
    'middleware' => [],   // 作用于全部六个入口
    'autoDiscover' => ['orders'],
    'checks' => [
        'db' => ['enabled' => true],
        'redis' => ['connection' => 'default'],
        'queue' => ['enabled' => 'auto'],
    ],
];
```

Laravel 的 `database.connections` 通常含有未使用的示例连接，默认关闭多库发现。可将 `autoDiscover` 设为额外连接名列表，或设为 `true` 检查全部已配置连接。已显式配置的连接不会被自动发现重复添加。示例中 `/readyz?checks=orders` 只查订单库，`/readyz?full=1` 同时检查显式配置项和订单库。

### Laravel 内置检查

| ID | 默认行为和可选配置 |
| --- | --- |
| `db` | 对 `database.default` 执行 `SELECT 1`，可通过 `connection` 指定连接。MongoDB 驱动使用 ping。 |
| `redis` | 对默认缓存、队列或会话实际使用的第一个 Redis 连接执行 `PING`。项目直接使用 Redis 时，指定 `connection`，例如 `default` 或 `cache`。 |
| `queue` | 调用默认队列连接的 `size()` 读取积压量，不投递或消费任务。可指定 `connection` 和 `queue`。自动模式跳过 sync、null、deferred 和 background。 |
| `mongodb` | 检查名为 `mongodb` 的数据库连接，可用 `connection` 改名。使用 `mongodb/laravel-mongodb` 的 `getDatabase()->command(['ping' => 1])`。 |
| `elasticsearch` | 使用容器绑定 `elasticsearch` 的 `cluster()->health()`。green 正常，yellow 告警，red 或未知状态为故障。 |
| `rabbitmq` | 使用容器绑定 `rabbitmq` 的 AMQP 连接，打开并关闭探针自己的 channel，保留业务连接。 |
| `tdengine` | 指定 `host` 和 `port`，或从容器绑定或 `services.tdengine` 读取主机端口或 `dsn`，验证 TCP 连通性。 |
| `kafka` | 指定 `brokers`，或从容器绑定或 `services.kafka.brokers` 读取。安装 ext-rdkafka 时查询元数据，否则验证至少一个 broker 的 TCP 连通性。 |

- `componentId` 可指定已有容器绑定，如 `'elasticsearch' => ['componentId' => \Elastic\Elasticsearch\Client::class]`。扩展不会自动安装可选客户端。
- Laravel 原生连接和容器中的客户端沿用业务项目的连接、读取和重试设置。请按探针预算配置客户端超时。Kafka 和 TDengine 的 `timeout` 单位为秒。
- 应用内可注入 `\Xincheng\Health\Laravel\HealthService`，调用 `runChecks()` 或 `runChecksByIds(['db', 'queue'])`。自定义检查可继承 `\Xincheng\Health\checks\BaseCheck`，在 `checks` 中配置 `class`。无需绑定组件的检查请设置 `enabled => true`。

## Yii2 接入

Yii2 沿用 [config/health.php](config/health.php) 和 `Yii::$app->health`。默认会自动发现额外的 `yii\db\Connection`。可在应用配置中覆盖。

```php
'components' => [
    'health' => [
        'class' => \Xincheng\Health\HealthComponent::class,
        'autoDiscover' => false, // worker/readiness 建议关闭
        'checks' => [
            'db' => [
                'enabled' => false, // 显式关闭：请使用 bool，避免字符串歧义
            ],
            'kafka' => [
                'enabled' => 'auto',
                'brokers' => 'kafka-1:9092,kafka-2:9092',
            ],
        ],
    ],
],
```

## 两个框架通用的行为

默认运行全部内置检查。指定非空 `checks` 后只保留列出的检查项，内置项可只写要覆盖的选项。默认 `enabled = 'auto'` 会跳过未配置的可选组件，`false` 显式关闭，`true` 启用。自动发现的数据库另由 `autoDiscover` 控制。

### CLI

```bash
# Yii2
php yii health/run --format=json
php yii health/run --format=text

# Laravel
php artisan health:run --format=json
php artisan health:run --format=text
```

健康报告状态为 `critical` 时退出码为 1，`ok`、`warning` 和 `skipped` 均为 0。Yii2 宿主的 `yii` 入口需要用 `exit($application->run());` 将退出码传给进程。

### HTTP

| GET 路径 | 内容 |
| --- | --- |
| `/livez` | 存活探针。直接返回 200 和 `ok`，不检查外部依赖。 |
| `/readyz` | 就绪探针。返回 `ready` 或 `not-ready`。 |
| `/healthz` | JSON 就绪状态。设置 `verbose=1` 或发生故障时包含 `checks`。 |
| `/health.json` | 完整 JSON 报告，含 `status`、`timestamp`、`duration` 和 `checks`。 |
| `/health/summary` | 完整检查后的纯文本状态。 |
| `/health` | HTML 面板。 |

- `critical` 对应 HTTP 503，其余正常报告均为 200。检查耗时的单位为毫秒。
- `/readyz` 和 `/healthz` 默认跳过自动发现的数据库。`full=1` 包含已启用的自动发现项，`checks=db,redis` 只运行指定项。显式指定的 `checks` 为空、包含未知 ID 或类型错误时返回 400。
- 默认注册的路由没有额外鉴权。建议在内网提供探针，通过网关限制明细接口的访问。Laravel HTTP 报告会隐藏原始驱动异常和内置检查的主机、端口及 broker 列表，完整诊断可在受信任的环境中通过 CLI 查看。

## Kubernetes 配置示例

### 模型一：纯 CLI / Worker（无 Nginx、无 HTTP 入口）

下面使用 Yii2 命令。Laravel 将第一条 command 换成 `["php", "artisan", "health:run", "--format=json"]`。

```yaml
readinessProbe:
  exec:
    command: ["sh", "-lc", "php yii health/run --format=json > /dev/null"]
  initialDelaySeconds: 10
  periodSeconds: 15
  timeoutSeconds: 10
  failureThreshold: 3

# livenessProbe 不建议做外部依赖检查（避免依赖抖动导致重启风暴）
livenessProbe:
  exec:
    command: ["sh", "-lc", "php -r \"echo 'ok';\" > /dev/null"]
  initialDelaySeconds: 30
  periodSeconds: 30
  timeoutSeconds: 3
  failureThreshold: 3
```

### 模型二：Web / PHP-FPM（有 HTTP 服务）

推荐用 **httpGet probe**：

```yaml
ports:
  - name: http
    containerPort: 80

livenessProbe:
  httpGet:
    path: /livez
    port: http
  initialDelaySeconds: 30
  periodSeconds: 30
  timeoutSeconds: 3
  failureThreshold: 3

readinessProbe:
  httpGet:
    path: /readyz
    port: http
  initialDelaySeconds: 10
  periodSeconds: 15
  timeoutSeconds: 10
  failureThreshold: 3
```

补充说明：
- 如果你的容器 **只有 php-fpm:9000**（没有 nginx/http server），k8s 的 `httpGet` probe 无法直接用，请改用上面的 **exec probe**。
- 如果 Pod 里有 **nginx 容器 + php-fpm 容器** 两个容器：通常把 `httpGet` probe 配在 nginx 容器上；php-fpm 容器可选用 exec probe 做兜底。

## 测试

在扩展根目录运行 Yii2 测试。可选驱动测试需要安装对应的 PHP 扩展和 Yii2 驱动。

```bash
composer install
vendor/bin/phpunit
```

在已安装本扩展、Yii2 和 PHPUnit 的业务项目中运行。

```bash
vendor/bin/phpunit -c vendor/xincheng/yii2-health/phpunit.xml.dist
```

Laravel 的测试项目独立安装依赖，使用真实的包自动发现、HTTP 内核和 Artisan。将版本改为 `^13.0` 即可验证 Laravel 13。

```bash
cd integration/laravel
composer update --with 'laravel/framework:^12.0'
vendor/bin/phpunit LaravelHealthTest.php
```

## License

MIT
