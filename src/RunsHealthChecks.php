<?php

namespace Xincheng\Health;

/**
 * Shared by the Yii component and Laravel service. Each adapter owns its
 * check definitions, dependency resolution and logging.
 */
trait RunsHealthChecks
{
    abstract protected function getCheckDefinitions(): array;

    abstract protected function createCheck(string $id, array $definition): HealthCheckInterface;

    abstract protected function logSlowCheck(string $message): void;

    public function runChecks(): array
    {
        return $this->runChecksFiltered(null);
    }

    public function runChecksByIds(array $ids): array
    {
        $ids = array_values(array_filter(array_map('strval', $ids), static function (string $id) {
            return $id !== '';
        }));

        if (empty($ids)) {
            return $this->runChecksFiltered(static function () {
                return false;
            });
        }

        $set = array_fill_keys($ids, true);

        return $this->runChecksFiltered(static function (HealthCheckInterface $check) use ($set) {
            return isset($set[$check->getId()]);
        });
    }

    public function runChecksFiltered(?callable $predicate = null): array
    {
        $startedAt = microtime(true);
        $checkObjects = $this->buildChecks();
        if ($predicate !== null) {
            $checkObjects = array_values(array_filter($checkObjects, $predicate));
        }
        $results = [];

        foreach ($checkObjects as $check) {
            $checkStartTime = microtime(true);
            $results[] = $check->run();

            $checkDuration = microtime(true) - $checkStartTime;
            if ($checkDuration > 10) {
                $this->logSlowCheck(sprintf(
                    'Health check "%s" took %.2f seconds, which is unusually long',
                    $check->getId(),
                    $checkDuration
                ));
            }
        }

        $status = $this->calculateStatus($results);

        return [
            'status' => $status,
            'timestamp' => time(),
            'duration' => round((microtime(true) - $startedAt) * 1000, 2),
            'checks' => array_map(static function (CheckResult $result) {
                return $result->toArray();
            }, $results),
        ];
    }

    public function formatText(array $report): string
    {
        $lines = [];
        $lines[] = sprintf('Overall: %s (%sms)', $report['status'], $report['duration']);
        foreach ($report['checks'] as $check) {
            $meta = $check['meta'] ?? [];
            $detail = $meta['reason'] ?? ($meta['error'] ?? '');
            if ($detail === '' && !empty($meta)) {
                $detail = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            $lines[] = sprintf(
                '- %s: %s (%sms)%s',
                $check['id'],
                $check['status'],
                $check['duration'],
                $detail ? ' - ' . $detail : ''
            );
        }

        return implode(PHP_EOL, $lines);
    }

    public function getHttpStatusCode(string $status): int
    {
        return $status === CheckResult::STATUS_CRITICAL ? 503 : 200;
    }

    public function runProbeChecks(int $full = 0, ?string $checks = null): array
    {
        if ($checks !== null) {
            // Reject malformed UTF-8 before reflecting unknown IDs in JSON errors.
            $ids = preg_split('/\\s*,\\s*/u', trim($checks), -1, PREG_SPLIT_NO_EMPTY);
            if (!$ids) {
                throw new InvalidProbeException('Specify at least one check ID.');
            }
            $report = $this->runChecksByIds($ids);
            $missing = array_diff($ids, array_column($report['checks'], 'id'));
            if ($missing) {
                throw new InvalidProbeException('Unknown health checks: ' . implode(', ', $missing));
            }
            return $report;
        }

        $originalAutoDiscover = $this->autoDiscover;
        if (!$full) {
            $this->autoDiscover = false;
        }
        try {
            return $this->runChecks();
        } finally {
            $this->autoDiscover = $originalAutoDiscover;
        }
    }

    public function probePayload(array $report, bool $verbose = false): array
    {
        $statusCode = $this->getHttpStatusCode($report['status']);
        $payload = [
            'status' => $report['status'],
            'ready' => $statusCode === 200,
            'timestamp' => $report['timestamp'],
            'duration' => $report['duration'],
        ];

        if ($verbose || $statusCode >= 400) {
            $payload['checks'] = $report['checks'];
        }

        return $payload;
    }

    protected function buildChecks(): array
    {
        $definitions = $this->getCheckDefinitions();
        $checks = [];

        foreach ($definitions as $id => $definition) {
            $checks[] = $this->createCheck($id, $definition);
        }

        return $checks;
    }

    protected function applyCheckDefaults(array $defaults): void
    {
        if (empty($this->checks)) {
            $this->checks = $defaults;
            return;
        }

        foreach ($this->checks as $id => $definition) {
            if (is_array($definition) && !isset($definition['class']) && !isset($definition['__class']) && isset($defaults[$id])) {
                $this->checks[$id] = $definition + $defaults[$id];
            }
        }
    }

    protected function calculateStatus(array $results): string
    {
        if (empty($results)) {
            return CheckResult::STATUS_SKIPPED;
        }

        $statuses = array_map(static function (CheckResult $result) {
            return $result->status;
        }, $results);

        if (in_array(CheckResult::STATUS_CRITICAL, $statuses, true)) {
            return CheckResult::STATUS_CRITICAL;
        }
        if (in_array(CheckResult::STATUS_WARNING, $statuses, true)) {
            return CheckResult::STATUS_WARNING;
        }
        if (count(array_unique($statuses)) === 1 && reset($statuses) === CheckResult::STATUS_SKIPPED) {
            return CheckResult::STATUS_SKIPPED;
        }

        return CheckResult::STATUS_OK;
    }
}
