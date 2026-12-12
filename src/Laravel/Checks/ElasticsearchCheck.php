<?php

namespace Xincheng\Health\Laravel\Checks;

use Xincheng\Health\checks\BaseCheck;
use Xincheng\Health\CheckResult;

class ElasticsearchCheck extends BaseCheck
{
    protected function doCheck(): CheckResult
    {
        $response = $this->getComponent()->cluster()->health();
        if (is_object($response) && method_exists($response, 'asArray')) {
            $response = $response->asArray();
        }
        $status = is_string($response['status'] ?? null) ? strtolower($response['status']) : 'unknown';
        $statuses = ['green' => CheckResult::STATUS_OK, 'yellow' => CheckResult::STATUS_WARNING];

        return new CheckResult($this->id, $this->name, $statuses[$status] ?? CheckResult::STATUS_CRITICAL, [
            'clusterStatus' => $status,
        ]);
    }
}
