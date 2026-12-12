<?php

namespace Xincheng\Health\Laravel;

use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Xincheng\Health\checks\BaseCheck;
use Xincheng\Health\checks\KafkaCheck;
use Xincheng\Health\checks\TdengineCheck;
use Xincheng\Health\HealthCheckInterface;
use Xincheng\Health\Laravel\Checks\DbCheck;
use Xincheng\Health\RunsHealthChecks;

class HealthService
{
    use RunsHealthChecks;

    public $checks;
    public $autoDiscover;

    /** @var Application */
    private $app;

    public function __construct(Application $app)
    {
        $this->app = $app;
        $this->autoDiscover = $app['config']->get('health.autoDiscover', false);
        $this->checks = $app['config']->get('health.checks', []);
        $defaults = require dirname(__DIR__, 2) . '/config/laravel.php';
        $this->applyCheckDefaults($defaults['checks']);
    }

    protected function logSlowCheck(string $message): void
    {
        $this->app['log']->warning($message);
    }

    protected function getCheckDefinitions(): array
    {
        return $this->checks + $this->discoverDatabases();
    }

    protected function createCheck(string $id, array $definition): HealthCheckInterface
    {
        $class = $definition['class'] ?? $definition['__class'] ?? null;
        if (!$class) {
            throw new InvalidArgumentException("Health check {$id} is missing class definition");
        }
        unset($definition['class'], $definition['__class']);

        $check = $this->app->make($class);
        if (!$check instanceof HealthCheckInterface) {
            throw new InvalidArgumentException("Health check {$id} must implement HealthCheckInterface");
        }

        // Two configured IDs can use the same container binding. Keep the
        // per-check options off a shared instance owned by the application.
        if ($this->app->isShared($class)) {
            $check = clone $check;
        }
        if ($check instanceof BaseCheck) {
            $definition['id'] = $id;
            $definition['name'] = $definition['name'] ?? ucfirst($id);
            $definition['componentId'] = $definition['componentId'] ?? $check->componentId ?? $id;
            if (!isset($definition['componentResolver'])) {
                // Resolve lazily so disabled and filtered checks never open a connection.
                $app = $this->app;
                $socket = $check instanceof KafkaCheck || $check instanceof TdengineCheck;
                $definition['componentExists'] = $definition['componentExists'] ?? static fn ($key) => $app->bound($key);
                $definition['componentResolver'] = static function ($key) use ($app, $socket) {
                    if ($app->bound($key)) {
                        return $app->make($key);
                    }

                    return $socket ? $app['config']->get("services.{$key}") : null;
                };
            }
        }

        foreach ($definition as $key => $value) {
            if (!property_exists($check, $key)) {
                throw new InvalidArgumentException("Unknown option {$key} for health check {$id}");
            }
            $check->$key = $value;
        }

        return $check;
    }

    private function discoverDatabases(): array
    {
        if (!$this->autoDiscover) {
            return [];
        }

        $config = $this->app['config'];
        $default = $config->get('database.default');
        $covered = [];
        foreach ($this->checks as $check) {
            if (($check['class'] ?? $check['__class'] ?? null) === DbCheck::class) {
                $covered[] = $check['connection'] ?? $default;
            }
        }

        $discovered = [];
        foreach ($config->get('database.connections', []) as $id => $connection) {
            if (!is_array($connection) || in_array($id, $covered, true)) {
                continue;
            }
            if (is_array($this->autoDiscover) && !in_array($id, $this->autoDiscover, true)) {
                continue;
            }
            $discovered[$id] = [
                'class' => DbCheck::class,
                'name' => "DB ({$id})",
                'connection' => $id,
            ];
        }

        return $discovered;
    }
}
