<?php

namespace App\Services;

use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class QuestCatalogMetrics
{
    public const MAX_MINUTES = 1440;

    private const RETENTION_SECONDS = 86400;

    private const FIELDS = [
        'requests', 'hits', 'misses', 'recheck_hits', 'refreshes',
        'refresh_failures', 'refresh_total_us', 'lock_contentions',
        'lock_timeouts', 'busy_responses', 'database_fallbacks', 'cache_errors',
    ];

    // All counts and the TTL for one observation are applied in one Redis
    // operation. Fixed field names and one minute bucket bound key cardinality.
    private const RECORD = <<<'LUA'
for i = 2, #ARGV, 2 do
    redis.call('HINCRBY', KEYS[1], ARGV[i], ARGV[i + 1])
end
redis.call('EXPIRE', KEYS[1], ARGV[1])
return 1
LUA;

    public function record(array $observation): void
    {
        if (! config('quest_catalog.metrics_enabled')) {
            return;
        }

        $arguments = [self::RETENTION_SECONDS];
        foreach (self::FIELDS as $field) {
            $value = $observation[$field] ?? 0;
            if (is_int($value) && $value > 0) {
                $arguments[] = $field;
                $arguments[] = $value;
            }
        }
        if (count($arguments) === 1) {
            return;
        }

        try {
            Redis::connection(config('quest_catalog.metrics_connection'))->eval(
                self::RECORD, 1, $this->key(intdiv(time(), 60)), ...$arguments
            );
        } catch (Throwable) {
            // Observability is best effort. Loss of the metrics sink must
            // never change the result of a catalog request or a DB exception.
            // Existing cache-failure warnings remain available in logs.
        }
    }

    public function summary(int $minutes): array
    {
        if ($minutes < 1 || $minutes > self::MAX_MINUTES) {
            throw new InvalidArgumentException('Invalid minute window.');
        }

        $current = intdiv(time(), 60);
        $keys = [];
        for ($i = 0; $i < $minutes; $i++) {
            $keys[] = $this->key($current - $i);
        }

        // Read only the known minute buckets; never scan or flush Redis.
        $rows = Redis::connection(config('quest_catalog.metrics_connection'))->pipeline(function ($pipe) use ($keys) {
            foreach ($keys as $key) {
                $pipe->hgetall($key);
            }
        });
        if (! is_array($rows) || count($rows) !== $minutes) {
            throw new RuntimeException('Unable to retrieve catalog metrics.');
        }

        $totals = array_fill_keys(self::FIELDS, 0);
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new RuntimeException('Invalid catalog metrics response.');
            }
            foreach (self::FIELDS as $field) {
                if (isset($row[$field])) {
                    $totals[$field] += (int) $row[$field];
                }
            }
        }

        return $totals;
    }

    private function key(int $minute): string
    {
        return rtrim((string) config('quest_catalog.metrics_prefix'), ':').':'.$minute;
    }
}
