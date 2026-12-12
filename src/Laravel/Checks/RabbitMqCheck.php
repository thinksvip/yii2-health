<?php

namespace Xincheng\Health\Laravel\Checks;

use Xincheng\Health\checks\BaseCheck;
use Xincheng\Health\CheckResult;

class RabbitMqCheck extends BaseCheck
{
    protected function doCheck(): CheckResult
    {
        // Only the newly opened channel belongs to this probe.
        $channel = $this->getComponent()->channel();
        $channel->close();

        return new CheckResult($this->id, $this->name, CheckResult::STATUS_OK);
    }
}
