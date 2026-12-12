<?php

namespace Xincheng\Health\Laravel\Checks;

use Xincheng\Health\checks\BaseCheck;
use Xincheng\Health\CheckResult;

class RedisCheck extends BaseCheck
{
    public $componentId = 'redis';
    public $connection;

    protected function isAvailable(): bool
    {
        return $this->connectionName() !== null;
    }

    protected function doCheck(): CheckResult
    {
        $name = $this->connectionName() ?? 'default';
        $pong = $this->getComponent()->connection($name)->ping();
        $ok = $pong === true || strtoupper(ltrim((string)$pong, '+')) === 'PONG';

        return new CheckResult($this->id, $this->name, $ok ? CheckResult::STATUS_OK : CheckResult::STATUS_CRITICAL, [
            'connection' => $name,
            'reply' => $ok ? 'PONG' : 'unexpected reply',
        ]);
    }

    private function connectionName(): ?string
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        // The stock database.php contains Redis examples even when unused.
        $cache = config('cache.stores.' . config('cache.default'));
        if (($cache['driver'] ?? null) === 'redis') {
            return $cache['connection'] ?? 'default';
        }
        $queue = config('queue.connections.' . config('queue.default'));
        if (($queue['driver'] ?? null) === 'redis') {
            return $queue['connection'] ?? 'default';
        }
        if (config('session.driver') === 'redis') {
            return config('session.connection') ?? 'default';
        }

        return null;
    }
}
