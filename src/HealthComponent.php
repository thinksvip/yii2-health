<?php

namespace Xincheng\Health;

use Closure;
use Yii;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\db\Connection;
use Xincheng\Health\checks\DbCheck;

class HealthComponent extends Component
{
    use RunsHealthChecks;

    public $checks = [];
    public $autoDiscover = true;
    public $autoRegisterRoutes = true;
    public $viewPath;

    public function init()
    {
        parent::init();
        $this->bootstrapDefaults();
    }

    protected function logSlowCheck(string $message): void
    {
        Yii::warning($message, self::class . '::runChecksFiltered');
    }

    protected function bootstrapDefaults(): void
    {
        $configFile = dirname(__DIR__) . '/config/health.php';
        if (!is_file($configFile)) {
            return;
        }

        $config = require $configFile;
        $this->applyCheckDefaults($config['checks'] ?? []);
    }

    protected function getCheckDefinitions(): array
    {
        $definitions = $this->checks;
        $definitions = array_merge($definitions, $this->autoDiscoverChecks($definitions));
        foreach ($definitions as $id => &$definition) {
            if (!is_array($definition)) {
                throw new InvalidConfigException('Check definition must be an array');
            }
            $definition['id'] = $id;
            $definition['componentId'] = $definition['componentId'] ?? $id;
            $definition['name'] = $definition['name'] ?? ucfirst($id);
            if (!isset($definition['componentResolver'])) {
                $definition['componentResolver'] = $this->getComponentResolver();
                $definition['componentExists'] = $definition['componentExists'] ?? $this->getComponentExistsDetector();
            }
        }
        unset($definition);

        return $definitions;
    }

    protected function createCheck(string $id, array $definition): HealthCheckInterface
    {
        if (!isset($definition['class']) && !isset($definition['__class'])) {
            throw new InvalidConfigException("Health check {$id} is missing class definition");
        }

        /** @var HealthCheckInterface $check */
        $check = Yii::createObject($definition);

        return $check;
    }

    protected function getComponentExistsDetector(): Closure
    {
        return static function (string $id): bool {
            if (!Yii::$app) {
                return false;
            }
            $definitions = Yii::$app->getComponents(true);

            return array_key_exists($id, $definitions) || Yii::$app->has($id, false);
        };
    }

    protected function getComponentResolver(): Closure
    {
        return static function (string $id, array $overrides = []) {
            if (!Yii::$app) {
                return null;
            }

            $definition = Yii::$app->getComponents(false)[$id] ?? Yii::$app->getComponents(true)[$id] ?? null;
            if (is_string($definition)) {
                $definition = ['class' => $definition];
            }
            if (is_array($definition) && isset($definition['class']) && !Yii::$container->has($definition['class'])) {
                if (isset($overrides['attributes']) && is_a($definition['class'], Connection::class, true)) {
                    $overrides['attributes'] += $definition['attributes'] ?? get_class_vars($definition['class'])['attributes'] ?? [];
                }
                return Yii::createObject(array_replace($definition, $overrides));
            }

            // Let the service locator invoke factories, then isolate the probe
            // from the instance the application (or the factory) may reuse.
            $component = Yii::$app->get($id, false);
            if (!is_object($component)) {
                return $component;
            }
            if ($component instanceof Connection && isset($overrides['attributes'])) {
                $overrides['attributes'] += $component->attributes ?? [];
            }
            try {
                $probe = clone $component;
            } catch (\Throwable $e) {
                throw new InvalidConfigException("Cannot isolate component \"$id\" for a health check", 0, $e);
            }

            return Yii::configure($probe, $overrides);
        };
    }

    protected function autoDiscoverChecks(array $existing): array
    {
        if (!$this->autoDiscover || !Yii::$app) {
            return [];
        }

        $components = array_replace(Yii::$app->getComponents(true), Yii::$app->getComponents(false));
        $auto = [];
        foreach ($components as $id => $definition) {
            if (isset($existing[$id]) || isset($auto[$id])) {
                continue;
            }
            if ($this->isDbComponent($definition)) {
                $auto[$id] = [
                    'class' => DbCheck::class,
                    'name' => sprintf('DB (%s)', $id),
                    'componentId' => $id,
                    'enabled' => 'auto',
                ];
            }
        }

        return $auto;
    }

    private function isDbComponent($definition): bool
    {
        if ($definition instanceof Connection) {
            return true;
        }
        if (is_array($definition) && isset($definition['class'])) {
            return is_a($definition['class'], Connection::class, true);
        }
        if (is_string($definition)) {
            return is_a($definition, Connection::class, true);
        }

        return false;
    }
}
