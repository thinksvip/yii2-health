<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase;
use Xincheng\Health\checks\BaseCheck;
use Xincheng\Health\CheckResult;
use Xincheng\Health\Laravel\HealthService;
use Xincheng\Health\Laravel\HealthServiceProvider;

class LaravelHealthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'main',
            'database.connections' => [
                'main' => ['driver' => 'sqlite', 'database' => ':memory:'],
                'offline' => ['driver' => 'sqlite', 'database' => '/missing/test.sqlite'],
            ],
            'queue.default' => 'sync',
            'cache.default' => 'array',
            'session.driver' => 'array',
        ]);
    }

    public function testPackageDiscoveryAndDefaultEndpointsWithoutYii(): void
    {
        $this->assertFalse(class_exists(\yii\base\Component::class));
        $this->assertInstanceOf(HealthServiceProvider::class, $this->app->getProvider(HealthServiceProvider::class));
        $this->get('/livez')->assertOk()->assertContent('ok');
        $this->get('/readyz')->assertOk()->assertContent('ready');
        $this->get('/healthz')->assertOk()->assertJsonPath('ready', true)->assertJsonMissingPath('checks');
        $this->get('/health/summary')->assertOk()->assertContent('ok');
        $this->get('/health')->assertOk()->assertSee('Service health')->assertSee('Primary DB');

        $response = $this->get('/health.json')->assertOk()->assertJsonStructure([
            'status', 'timestamp', 'duration', 'checks' => [['id', 'name', 'status', 'duration', 'meta']],
        ]);
        $this->assertSame([
            'db' => 'ok', 'redis' => 'skipped', 'queue' => 'skipped', 'mongodb' => 'skipped',
            'elasticsearch' => 'skipped', 'rabbitmq' => 'skipped', 'tdengine' => 'skipped', 'kafka' => 'skipped',
        ], array_column($response->json('checks'), 'status', 'id'));
    }

    public function testDiscoveryAndExplicitSelectionDoNotChangeSubsequentProbes(): void
    {
        config(['health.checks' => ['db' => []], 'health.autoDiscover' => true]);
        $this->get('/healthz?verbose=1')->assertOk()->assertJsonCount(1, 'checks')->assertJsonPath('checks.0.id', 'db');
        $this->get('/healthz?checks=offline')->assertStatus(503)
            ->assertJsonPath('ready', false)->assertJsonCount(1, 'checks')->assertJsonPath('checks.0.id', 'offline');
        $this->get('/readyz?full=1')->assertStatus(503)->assertContent('not-ready');
        $this->get('/readyz')->assertOk()->assertContent('ready');
        $this->get('/health.json')->assertStatus(503)->assertJsonCount(2, 'checks');
        $this->get('/health/summary')->assertStatus(503)->assertContent('critical');
        $this->get('/health')->assertStatus(503)->assertSee('DB (offline)');

        config(['database.connections.orders' => config('database.connections.main'), 'health.autoDiscover' => ['orders']]);
        $this->get('/healthz?full=1&verbose=1')->assertOk()->assertJsonCount(2, 'checks')->assertJsonPath('checks.1.id', 'orders');
        $this->get('/readyz?checks=offline')->assertStatus(400);
    }

    public function testMalformedProbeParametersDoNotReportReady(): void
    {
        foreach (['checks=', 'checks=,%20', 'checks=%FF', 'checks=db,unknown', 'checks[]=db', 'full[]=1', 'full=abc'] as $query) {
            $this->get('/readyz?' . $query)->assertStatus(400)->assertContent('not-ready');
            $this->get('/healthz?' . $query)->assertStatus(400)
                ->assertJsonPath('ready', false)->assertJsonPath('status', 'critical')->assertJsonStructure(['error']);
        }
        $this->get('/healthz?verbose[]=1')->assertStatus(400);
    }

    public function testLivenessAndDisabledOrFilteredChecksDoNotResolveClients(): void
    {
        $resolutions = 0;
        $this->app->bind('elasticsearch', static function () use (&$resolutions) {
            ++$resolutions;
            throw new RuntimeException('offline');
        });
        config(['health.checks' => ['db' => ['enabled' => false], 'elasticsearch' => []]]);
        $this->get('/livez')->assertOk()->assertContent('ok');
        $this->get('/healthz?checks=db&verbose=1')->assertOk()->assertJsonPath('status', 'skipped')
            ->assertJsonPath('checks.0.meta.reason', 'disabled');
        $this->assertSame(0, $resolutions);
        $this->get('/readyz')->assertStatus(503);
        $this->assertSame(1, $resolutions);
        foreach (['/healthz', '/health.json', '/health'] as $path) {
            $this->get($path)->assertStatus(503)->assertDontSee('offline');
        }
        $this->assertSame('offline', $this->app->make(HealthService::class)->runChecks()['checks'][1]['meta']['error']);
    }

    public function testArtisanFormatsAndExitCodes(): void
    {
        $kernel = $this->app->make(Kernel::class);
        config(['health.checks' => ['db' => []]]);
        $this->assertSame(0, $kernel->call('health:run', ['--format' => 'text']));
        $this->assertStringContainsString('Overall: ok', $kernel->output());

        config(['health.autoDiscover' => true]);
        $this->assertSame(1, $kernel->call('health:run', ['--format' => 'json']));
        $report = json_decode($kernel->output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('critical', $report['status']);
        $this->assertSame(['db', 'offline'], array_column($report['checks'], 'id'));
        $this->assertSame(2, $kernel->call('health:run', ['--format' => 'bad']));
    }

    public function testDatabaseQueueCheckIsReadOnlyAndKeepsHostTransactionOpen(): void
    {
        $connection = $this->app['db']->connection();
        $connection->statement('CREATE TABLE jobs (queue TEXT)');
        $connection->beginTransaction();
        $connection->table('jobs')->insert(['queue' => 'orders']);
        config([
            'queue.default' => 'database',
            'health.checks' => ['db' => [], 'queue' => ['queue' => 'orders']],
        ]);

        $this->get('/health.json')->assertOk()->assertJsonPath('checks.1.meta.size', 1);
        $this->assertSame(1, $connection->transactionLevel());
        $this->assertSame(1, $connection->table('jobs')->count());
        $connection->rollBack();
        $this->assertSame(0, $connection->table('jobs')->count());
    }

    public function testRedisDetectsTheActiveCacheConnectionAndRequiresPong(): void
    {
        $redis = new class {
            public $name;
            public $reply = '+PONG';

            public function connection($name)
            {
                $this->name = $name;
                return $this;
            }

            public function ping()
            {
                return $this->reply;
            }
        };
        $this->app->instance('redis', $redis);
        config([
            'cache.default' => 'redis',
            'cache.stores.redis.connection' => 'session-cache',
            'health.checks' => ['redis' => []],
        ]);
        $this->get('/readyz')->assertOk();
        $this->assertSame('session-cache', $redis->name);
        $redis->reply = false;
        $this->get('/readyz')->assertStatus(503);
    }

    public function testElasticsearchWarningsAndErrorsHaveDifferentProbeSemantics(): void
    {
        $client = new class {
            public $result = ['status' => 'yellow'];

            public function cluster()
            {
                return $this;
            }

            public function health()
            {
                return $this;
            }

            public function asArray()
            {
                return $this->result;
            }
        };
        $this->app->instance('search.client', $client);
        config(['health.checks' => ['elasticsearch' => ['componentId' => 'search.client']]]);
        $this->get('/healthz')->assertOk()->assertJsonPath('ready', true)->assertJsonPath('status', 'warning');
        $this->assertSame(0, $this->app->make(Kernel::class)->call('health:run'));
        foreach ([['status' => 'red'], []] as $result) {
            $client->result = $result;
            $this->get('/healthz')->assertStatus(503)->assertJsonPath('checks.0.status', 'critical');
        }
    }

    public function testRabbitMqClosesOnlyTheProbeChannel(): void
    {
        $connection = new class {
            public $channel;
            public $closed = false;

            public function channel()
            {
                return $this->channel = new class {
                    public $closed = false;

                    public function close()
                    {
                        $this->closed = true;
                    }
                };
            }

            public function close()
            {
                $this->closed = true;
            }
        };
        $this->app->instance('rabbitmq', $connection);
        $this->get('/readyz?checks=rabbitmq')->assertOk();
        $this->assertTrue($connection->channel->closed);
        $this->assertFalse($connection->closed);
    }

    public function testMongoDbConnectionUsesPingInsteadOfSql(): void
    {
        $manager = new class {
            public $ping;

            public function connection($name)
            {
                return $this;
            }

            public function getDriverName()
            {
                return 'mongodb';
            }

            public function getDatabase()
            {
                return $this;
            }

            public function command($command)
            {
                $this->ping = $command;
            }
        };
        $this->app->instance('mongo.manager', $manager);
        config([
            'database.connections.documents' => ['driver' => 'mongodb'],
            'health.checks' => ['mongodb' => ['connection' => 'documents', 'componentId' => 'mongo.manager']],
        ]);
        $this->get('/health.json')->assertOk()->assertJsonPath('checks.0.status', 'ok');
        $this->assertSame(['ping' => 1], $manager->ping);
    }

    public function testSharedSocketChecksReadLaravelServicesConfiguration(): void
    {
        if (class_exists(\RdKafka\Producer::class)) {
            $this->markTestSkipped('This test exercises the TCP fallback without ext-rdkafka.');
        }
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($server, false);
        config([
            'services.kafka.brokers' => $address,
            'services.tdengine.dsn' => "taos://{$address}/example",
            'health.checks' => ['kafka' => [], 'tdengine' => []],
        ]);
        try {
            $this->get('/health.json')->assertOk()->assertJsonPath('checks.0.status', 'ok')
                ->assertJsonPath('checks.1.status', 'ok')->assertDontSee('127.0.0.1');
        } finally {
            fclose($server);
        }
        $this->get('/healthz')->assertStatus(503)->assertJsonPath('checks.0.status', 'critical')
            ->assertJsonPath('checks.1.status', 'critical');
    }

    public function testCustomCheckUsesContainerInjectionAndEscapedView(): void
    {
        $this->app->singleton(CustomHealthCheck::class);
        config(['health.checks' => [
            'custom' => [
                'class' => CustomHealthCheck::class,
                'name' => '<strong>Example</strong>',
                'enabled' => true,
            ],
            'other' => ['class' => CustomHealthCheck::class, 'enabled' => false],
        ]]);
        $this->get('/health')->assertOk()->assertSee('&lt;strong&gt;Example&lt;/strong&gt;', false);
        $this->get('/health.json')->assertOk()->assertJsonPath('checks.0.id', 'custom')
            ->assertJsonPath('checks.0.meta.connection', 'main')
            ->assertJsonPath('checks.1.id', 'other')->assertJsonPath('checks.1.status', 'skipped');
        $this->assertNull($this->app->make(CustomHealthCheck::class)->id);
    }

    public function testInvalidQueueSizeCannotPassAsAnEmptyQueue(): void
    {
        $this->app->instance('queue.client', new class {
            public function connection($name)
            {
                return $this;
            }

            public function size($queue)
            {
                return false;
            }
        });
        config(['health.checks' => ['queue' => ['componentId' => 'queue.client', 'enabled' => true]]]);
        $this->get('/healthz')->assertStatus(503)->assertJsonPath('checks.0.status', 'critical');
    }

    public function testRoutePrefixMiddlewareAndOptOut(): void
    {
        $provider = $this->app->getProvider(HealthServiceProvider::class);
        config(['health.prefix' => 'internal', 'health.middleware' => ['signed']]);
        $provider->boot();
        $request = \Illuminate\Http\Request::create('/internal/readyz');
        $route = $this->app['router']->getRoutes()->match($request);
        $this->assertContains('signed', $route->middleware());

        config(['health.prefix' => 'disabled', 'health.autoRegisterRoutes' => false]);
        $provider->boot();
        $this->get('/disabled/readyz')->assertNotFound();
    }
}

class CustomHealthCheck extends BaseCheck
{
    private $config;

    public function __construct(\Illuminate\Contracts\Config\Repository $config)
    {
        $this->config = $config;
    }

    protected function doCheck(): CheckResult
    {
        return new CheckResult($this->id, $this->name, CheckResult::STATUS_OK, [
            'connection' => $this->config->get('database.default'),
        ]);
    }
}
