<?php

namespace Xincheng\Health\Laravel\Checks;

use Xincheng\Health\checks\BaseCheck;
use Xincheng\Health\CheckResult;

class DbCheck extends BaseCheck
{
    public $componentId = 'db';
    public $connection;

    protected function isAvailable(): bool
    {
        if ($this->connection === null) {
            return (bool)config('database.default');
        }

        return isset(config('database.connections')[$this->connection]);
    }

    protected function doCheck(): CheckResult
    {
        $connection = $this->getComponent()->connection($this->connection);
        $driver = $connection->getDriverName();
        if ($driver === 'mongodb') {
            $connection->getDatabase()->command(['ping' => 1]);
        } elseif (!$connection->selectOne('SELECT 1')) {
            throw new \UnexpectedValueException('The database returned no result for SELECT 1.');
        }

        return new CheckResult($this->id, $this->name, CheckResult::STATUS_OK, [
            'connection' => $this->connection ?? config('database.default'),
            'driver' => $driver,
        ]);
    }
}
