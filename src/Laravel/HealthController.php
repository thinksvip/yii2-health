<?php

namespace Xincheng\Health\Laravel;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Xincheng\Health\CheckResult;
use Xincheng\Health\InvalidProbeException;

class HealthController
{
    public function livez(): Response
    {
        return $this->text('ok', 200);
    }

    public function readyz(Request $request, HealthService $health): Response
    {
        try {
            $report = $this->probe($request, $health);
        } catch (InvalidProbeException $e) {
            return $this->text('not-ready', 400);
        }

        $code = $health->getHttpStatusCode($report['status']);
        return $this->text($code === 200 ? 'ready' : 'not-ready', $code);
    }

    public function healthz(Request $request, HealthService $health): JsonResponse
    {
        try {
            $verbose = $this->flag($request, 'verbose');
            $report = $this->probe($request, $health);
        } catch (InvalidProbeException $e) {
            return new JsonResponse([
                'status' => CheckResult::STATUS_CRITICAL,
                'ready' => false,
                'error' => $e->getMessage(),
            ], 400);
        }

        $payload = $health->probePayload($this->httpReport($report), (bool)$verbose);
        return new JsonResponse($payload, $health->getHttpStatusCode($report['status']));
    }

    public function json(HealthService $health): JsonResponse
    {
        $report = $health->runChecks();
        return new JsonResponse($this->httpReport($report), $health->getHttpStatusCode($report['status']));
    }

    public function summary(HealthService $health): Response
    {
        $report = $health->runChecks();
        return $this->text($report['status'], $health->getHttpStatusCode($report['status']));
    }

    public function index(HealthService $health): Response
    {
        $report = $health->runChecks();
        return response()->view(
            'xincheng-health::index',
            ['report' => $this->httpReport($report)],
            $health->getHttpStatusCode($report['status'])
        );
    }

    private function httpReport(array $report): array
    {
        // Driver exceptions may include SQL, connection URLs and credentials.
        // Keep those diagnostics in the local CLI report only.
        foreach ($report['checks'] as &$check) {
            if (isset($check['meta']['error'])) {
                $check['meta']['error'] = 'Dependency check failed';
            }
            unset($check['meta']['host'], $check['meta']['port'], $check['meta']['brokers']);
        }
        unset($check);

        return $report;
    }

    private function text(string $body, int $code): Response
    {
        return new Response($body, $code, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    private function probe(Request $request, HealthService $health): array
    {
        // ConvertEmptyStringsToNull can turn ?checks= into a present null.
        $query = $request->query->all();
        if (array_key_exists('checks', $query) && !is_string($query['checks'])) {
            throw new InvalidProbeException('Specify a comma-separated list of check IDs.');
        }

        return $health->runProbeChecks($this->flag($request, 'full'), $query['checks'] ?? null);
    }

    private function flag(Request $request, string $key): int
    {
        $query = $request->query->all();
        if (!array_key_exists($key, $query)) {
            return 0;
        }
        $value = filter_var($query[$key], FILTER_VALIDATE_INT);
        if ($value === false) {
            throw new InvalidProbeException("Invalid {$key} parameter.");
        }

        return $value;
    }
}
