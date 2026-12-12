<?php

namespace Xincheng\Health\Laravel;

use Illuminate\Support\ServiceProvider;

class HealthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 2) . '/config/laravel.php', 'health');
        $this->app->bind(HealthService::class);
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadViewsFrom($root . '/views', 'xincheng-health');

        if ($this->app->runningInConsole()) {
            $this->publishes([$root . '/config/laravel.php' => $this->app->configPath('health.php')], 'xincheng-health-config');
            $this->commands([HealthCommand::class]);
        }

        $config = $this->app['config'];
        if (!$config->get('health.autoRegisterRoutes') || $this->app->routesAreCached()) {
            return;
        }

        $router = $this->app['router'];
        $router->group([
            'prefix' => $config->get('health.prefix'),
            'middleware' => $config->get('health.middleware'),
        ], static function () use ($router) {
            $router->get('livez', [HealthController::class, 'livez']);
            $router->get('readyz', [HealthController::class, 'readyz']);
            $router->get('healthz', [HealthController::class, 'healthz']);
            $router->get('health.json', [HealthController::class, 'json']);
            $router->get('health/summary', [HealthController::class, 'summary']);
            $router->get('health', [HealthController::class, 'index']);
        });
    }
}
