<?php

namespace Xincheng\Health\Laravel;

use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Xincheng\Health\CheckResult;

class HealthCommand extends Command
{
    protected $signature = 'health:run {--f|format=text : Output text or json}';
    protected $description = 'Run the application health checks';

    public function handle(HealthService $health): int
    {
        $format = $this->option('format');
        if (!in_array($format, ['json', 'text'], true)) {
            $this->error('Use --format=json or --format=text.');
            return self::INVALID;
        }

        $report = $health->runChecks();
        $output = $format === 'json'
            ? json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
            : $health->formatText($report);
        $this->output->writeln($output, OutputInterface::OUTPUT_RAW);

        return $report['status'] === CheckResult::STATUS_CRITICAL ? self::FAILURE : self::SUCCESS;
    }
}
