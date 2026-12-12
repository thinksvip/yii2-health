<?php

namespace Xincheng\Health\Laravel\Checks;

use Xincheng\Health\checks\BaseCheck;
use Xincheng\Health\CheckResult;

class QueueCheck extends BaseCheck
{
    public $componentId = 'queue';
    public $connection;
    public $queue;

    protected function isAvailable(): bool
    {
        $name = $this->connection ?? config('queue.default');
        $driver = config("queue.connections.{$name}.driver");
        return $name && !in_array($driver, ['sync', 'null', 'deferred', 'background'], true);
    }

    protected function doCheck(): CheckResult
    {
        $name = $this->connection ?? config('queue.default');
        $size = $this->getComponent()->connection($name)->size($this->queue);
        if (!is_numeric($size) || $size < 0) {
            throw new \UnexpectedValueException('Unable to read the queue size.');
        }

        return new CheckResult($this->id, $this->name, CheckResult::STATUS_OK, [
            'connection' => $name,
            'size' => (int)$size,
        ]);
    }
}
