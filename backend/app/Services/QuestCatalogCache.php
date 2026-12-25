<?php

namespace App\Services;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

final class QuestCatalogCache
{
    private const VERSION_KEY = 'quests:catalog:v1:generation';

    private const TTL_SECONDS = 60;

    private const GENERATION_TTL_SECONDS = 86400;

    private const LOCK_LEASE_SECONDS = 15;

    private const LOCK_WAIT_SECONDS = 2;

    private const RETRY_AFTER_SECONDS = 1;

    public function __construct(private readonly QuestCatalogMetrics $metrics) {}

    /**
     * Cache only the explicitly allowed catalog snapshot, never the entire response.
     *
     * @param Closure(): array{data: array, total: int} $load
     * @return array{data: array, total: int}
     */
    public function remember(string $sort, Closure $load): array
    {
        if (! config('quest_catalog.enabled') || ! in_array($sort, ['rating', 'rating_asc', 'newest', 'title'], true)) {
            return $load();
        }

        $observation = ['requests' => 1];
        try {
            return $this->rememberCached($sort, $load, $observation);
        } finally {
            $this->metrics->record($observation);
        }
    }

    private function rememberCached(string $sort, Closure $load, array &$observation): array
    {
        try {
            $store = Cache::store(config('quest_catalog.store'));
            $generation = $store->get(self::VERSION_KEY);
            if (! is_string($generation)) {
                $candidate = (string) Str::uuid();
                $generation = $store->add(self::VERSION_KEY, $candidate, self::GENERATION_TTL_SECONDS)
                    ? $candidate
                    : $store->get(self::VERSION_KEY);
            }
            $key = is_string($generation)
                ? self::VERSION_KEY.':'.$generation.':'.$sort.':page:1'
                : null;
            $cached = $key === null ? null : $store->get($key);
        } catch (Throwable) {
            // Cache availability must not determine catalog availability.
            Log::warning('Quest catalog cache read failed.');
            $this->count($observation, 'cache_errors');

            return $this->fallback($load, $observation);
        }

        if (($snapshot = $this->validSnapshot($cached)) !== null) {
            $this->count($observation, 'hits');

            return $snapshot;
        }

        if ($key === null) {
            return $this->fallback($load, $observation);
        }
        $this->count($observation, 'misses');

        // Single flight per catalog generation and sort. A healthy cache that
        // reports contention must not cause all waiters to query the database.
        try {
            $lock = $store->lock($key.':lock', self::LOCK_LEASE_SECONDS);
            if (! $lock->get()) {
                $this->count($observation, 'lock_contentions');
                $lock->block(self::LOCK_WAIT_SECONDS);
            }
        } catch (LockTimeoutException) {
            $this->count($observation, 'lock_timeouts');
            // The publisher may have completed exactly at the wait deadline.
            try {
                $snapshot = $this->validSnapshot($store->get($key));
            } catch (Throwable) {
                Log::warning('Quest catalog cache read failed after lock timeout.');
                $this->count($observation, 'cache_errors');

                return $this->fallback($load, $observation);
            }

            if ($snapshot !== null) {
                $this->count($observation, 'recheck_hits');

                return $snapshot;
            }

            $this->count($observation, 'busy_responses');
            throw new ServiceUnavailableHttpException(
                self::RETRY_AFTER_SECONDS,
                'Quest catalog is being refreshed. Please try again.'
            );
        } catch (Throwable) {
            Log::warning('Quest catalog cache lock failed.');
            $this->count($observation, 'cache_errors');

            return $this->fallback($load, $observation);
        }

        try {
            // Double-check after acquiring the lock: the prior owner may
            // already have filled the cache while this request was waiting.
            try {
                $snapshot = $this->validSnapshot($store->get($key));
            } catch (Throwable) {
                Log::warning('Quest catalog cache read failed inside lock.');
                $this->count($observation, 'cache_errors');

                return $this->fallback($load, $observation);
            }

            if ($snapshot !== null) {
                $this->count($observation, 'recheck_hits');

                return $snapshot;
            }

            // Measure only the DB loader inside the refresh lock, including
            // failed attempts; propagate its exception unchanged.
            $this->count($observation, 'refreshes');
            $started = hrtime(true);
            try {
                $snapshot = $load();
            } catch (Throwable $error) {
                $this->count($observation, 'refresh_failures');
                throw $error;
            } finally {
                $observation['refresh_total_us'] = intdiv(max(0, hrtime(true) - $started), 1000);
            }
            try {
                // Do not publish after losing the lease. Atomic add also
                // prevents overwriting a snapshot published by another owner.
                if ($lock->isOwnedByCurrentProcess()) {
                    $store->add($key, $snapshot, self::TTL_SECONDS);
                }
            } catch (Throwable) {
                Log::warning('Quest catalog cache write failed.');
                $this->count($observation, 'cache_errors');
            }

            return $snapshot;
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // The finite lease recovers if the backend cannot release it.
                Log::warning('Quest catalog cache lock release failed.');
                $this->count($observation, 'cache_errors');
            }
        }
    }

    private function count(array &$observation, string $field): void
    {
        $observation[$field] = ($observation[$field] ?? 0) + 1;
    }

    private function fallback(Closure $load, array &$observation): array
    {
        $this->count($observation, 'database_fallbacks');

        return $load();
    }

    private function validSnapshot(mixed $cached): ?array
    {
        return is_array($cached) && isset($cached['data'], $cached['total'])
            && is_array($cached['data']) && is_int($cached['total'])
            ? $cached
            : null;
    }

    public function invalidate(): void
    {
        // A late writer may still populate an old generation, but future
        // requests cannot read that generation. Old keys expire naturally.
        try {
            Cache::store(config('quest_catalog.store'))->forget(self::VERSION_KEY);
        } catch (Throwable) {
            // The mutation has already committed; never report it as failed
            // solely because cache invalidation failed. TTL bounds staleness.
            Log::warning('Quest catalog cache invalidation failed.');
        }
    }
}
