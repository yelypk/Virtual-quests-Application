<?php

namespace App\Console\Commands;

use App\Services\QuestCatalogMetrics;
use Illuminate\Console\Command;
use Throwable;

final class QuestCatalogMetricsCommand extends Command
{
    protected $signature = 'quest:cache-metrics {--minutes=60 : Number of minute buckets to aggregate (1-1440)}';

    protected $description = 'Display aggregated quest catalog cache metrics from Redis';

    public function handle(QuestCatalogMetrics $metrics): int
    {
        $minutes = filter_var($this->option('minutes'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => QuestCatalogMetrics::MAX_MINUTES],
        ]);
        if ($minutes === false) {
            $this->error('Minutes must be an integer from 1 to 1440.');

            return self::INVALID;
        }

        if (! config('quest_catalog.metrics_enabled')) {
            $this->warn('Metric collection is disabled; showing retained metrics only.');
        }

        try {
            $stats = $metrics->summary($minutes);
        } catch (Throwable) {
            $this->error('Could not read catalog metrics from Redis.');

            return self::FAILURE;
        }

        $lookups = $stats['hits'] + $stats['misses'];
        $hitRatio = $lookups > 0 ? sprintf('%.2f%%', 100 * $stats['hits'] / $lookups) : 'n/a';
        $averageRefresh = $stats['refreshes'] > 0
            ? sprintf('%.2f ms', $stats['refresh_total_us'] / (1000 * $stats['refreshes']))
            : 'n/a';

        $this->line("Last $minutes minute bucket(s), including the current partial minute.");
        $this->table(['Metric', 'Value'], [
            ['Eligible catalog requests', $stats['requests']],
            ['Initial hits', $stats['hits']],
            ['Initial misses', $stats['misses']],
            ['Hit ratio', $hitRatio],
            ['Hits after lock/recheck', $stats['recheck_hits']],
            ['Refresh attempts', $stats['refreshes']],
            ['Refresh failures', $stats['refresh_failures']],
            ['Average refresh duration', $averageRefresh],
            ['Lock contentions', $stats['lock_contentions']],
            ['Lock timeouts', $stats['lock_timeouts']],
            ['Retryable busy responses', $stats['busy_responses']],
            ['Database fallbacks', $stats['database_fallbacks']],
            ['Cache errors', $stats['cache_errors']],
        ]);

        return self::SUCCESS;
    }
}
