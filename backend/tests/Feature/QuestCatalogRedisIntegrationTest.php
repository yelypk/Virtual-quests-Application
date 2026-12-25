<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\QuestCatalogCache;
use App\Services\QuestCatalogMetrics;
use Illuminate\Cache\RedisStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class QuestCatalogRedisIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const NODE_A = 'quest_catalog_test_a';

    private const NODE_B = 'quest_catalog_test_b';

    private const VERSION_KEY = 'quests:catalog:v1:generation';

    private const SORTS = ['rating', 'rating_asc', 'newest', 'title'];

    private bool $redisReady = false;

    private array $generations = [];

    private ?string $metricsPrefix = null;

    private ?int $metricsStartMinute = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Real Redis is optional for the ordinary regression suite.
        if (getenv('RUN_REDIS_INTEGRATION_TESTS') !== '1') {
            $this->markTestSkipped('Set RUN_REDIS_INTEGRATION_TESTS=1 to test real Redis.');
        }

        $this->assertSame('phpredis', config('database.redis.client'));
        $source = config('cache.stores.redis.connection', 'cache');
        $connection = config('database.redis.'.$source);
        $this->assertIsArray($connection);

        // Separate cache repositories and sockets share only a per-test namespace.
        // Never use flush(), FLUSHDB, or the live catalog's keys.
        $prefix = 'quest-catalog-it:'.Str::uuid().':';
        $connection['persistent'] = false;
        foreach ([self::NODE_A, self::NODE_B] as $node) {
            config([
                'database.redis.'.$node => $connection,
                'cache.stores.'.$node => [
                    'driver' => 'redis',
                    'connection' => $node,
                    'lock_connection' => $node,
                    'prefix' => $prefix,
                ],
            ]);
        }

        // Ensure the Redis manager resolves the two test-only connection names.
        $this->app->forgetInstance('redis');
        $first = Cache::store(self::NODE_A)->getStore();
        $second = Cache::store(self::NODE_B)->getStore();
        $this->assertInstanceOf(RedisStore::class, $first);
        $this->assertInstanceOf(RedisStore::class, $second);
        $this->assertNotSame($first->connection(), $second->connection());
        $this->assertSame($prefix, $first->getPrefix());
        $this->assertSame($prefix, $second->getPrefix());

        $this->redisReady = true;
        config(['quest_catalog.enabled' => true, 'quest_catalog.store' => self::NODE_A]);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->redisReady) {
                $cache = Cache::store(self::NODE_A);
                $current = $cache->get(self::VERSION_KEY);
                if (is_string($current)) {
                    $this->generations[$current] = true;
                }

                // Delete only this test's known keys. Unobserved snapshots expire.
                foreach (array_keys($this->generations) as $generation) {
                    foreach (self::SORTS as $sort) {
                        $cache->forget(self::VERSION_KEY.':'.$generation.':'.$sort.':page:1');
                    }
                }
                $cache->forget(self::VERSION_KEY);

                if ($this->metricsPrefix !== null) {
                    $connection = Redis::connection(self::NODE_A);
                    for ($minute = $this->metricsStartMinute; $minute <= intdiv(time(), 60); $minute++) {
                        $connection->del($this->metricsPrefix.':'.$minute);
                    }
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    private function node(string $node): void
    {
        config(['quest_catalog.store' => $node]);
    }

    private function enableMetrics(): void
    {
        $this->metricsPrefix = Cache::store(self::NODE_A)->getStore()->getPrefix().'metrics';
        $this->metricsStartMinute = intdiv(time(), 60);
        config([
            'quest_catalog.metrics_enabled' => true,
            'quest_catalog.metrics_connection' => self::NODE_A,
            'quest_catalog.metrics_prefix' => $this->metricsPrefix,
        ]);
    }

    private function generation(string $node = self::NODE_A): string
    {
        $generation = Cache::store($node)->get(self::VERSION_KEY);
        $this->assertIsString($generation);
        $this->generations[$generation] = true;

        return $generation;
    }

    private function catalogReads(): int
    {
        return count(array_filter(DB::getQueryLog(), fn (array $query) =>
            str_starts_with(strtolower($query['query']), 'select')
            && str_contains(strtolower($query['query']), 'from "quests"')
        ));
    }

    public function test_catalog_hit_is_shared_across_independent_redis_connections(): void
    {
        $author = User::factory()->create();
        $author->quests()->create([
            'title' => 'Shared quest', 'description' => 'Find the answer', 'time_limit_seconds' => 60,
        ]);
        $this->actingAs($author);

        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $first = $this->getJson('/api/v1/quests')->assertOk()->assertJsonCount(1, 'data')->json();
            $this->assertGreaterThan(0, $this->catalogReads());
            $this->generation();

            $this->node(self::NODE_B);
            DB::flushQueryLog();
            $this->getJson('/api/v1/quests')->assertOk()->assertExactJson($first)
                ->assertHeaderContains('Cache-Control', 'no-store');
            $this->assertSame(0, $this->catalogReads());
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_catalog_mutation_on_one_connection_invalidates_other_connection(): void
    {
        $author = User::factory()->create(['name' => 'Author']);
        $this->actingAs($author)->getJson('/api/v1/quests')->assertOk()->assertJsonCount(0, 'data');
        $oldGeneration = $this->generation();

        $this->node(self::NODE_B);
        $id = $this->postJson('/api/v1/quests', [
            'title' => 'New quest', 'description' => 'Find the answer', 'time_limit_seconds' => 60,
            'tasks' => [[
                'title' => 'Task', 'question' => 'Say hello', 'answer_type' => 'text',
                'solution' => ['value' => 'Hello'],
            ]],
        ])->assertCreated()->json('data.id');

        $this->assertNull(Cache::store(self::NODE_A)->get(self::VERSION_KEY));
        $this->node(self::NODE_A);
        $this->getJson('/api/v1/quests')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.author', 'Author');
        $this->assertNotSame($oldGeneration, $this->generation());

        $this->node(self::NODE_B);
        $this->postJson('/api/v1/me', ['name' => 'Renamed'])->assertOk();
        $this->node(self::NODE_A);
        $this->getJson('/api/v1/quests')->assertOk()->assertJsonPath('data.0.author', 'Renamed');
        $this->generation();
    }

    public function test_late_snapshot_cannot_resurrect_invalidated_generation_in_redis(): void
    {
        $old = ['data' => [['id' => 1]], 'total' => 1];
        $new = ['data' => [['id' => 2]], 'total' => 1];

        app(QuestCatalogCache::class)->remember('rating', function () use ($old) {
            $this->generation();
            $this->node(self::NODE_B);
            app(QuestCatalogCache::class)->invalidate();
            $this->node(self::NODE_A);

            return $old;
        });

        $this->node(self::NODE_B);
        $this->assertSame($new, app(QuestCatalogCache::class)->remember('rating', fn () => $new));
        $this->generation(self::NODE_B);

        $this->node(self::NODE_A);
        $this->assertSame($new, app(QuestCatalogCache::class)->remember('rating', fn () => $old));
    }

    public function test_contended_refresh_returns_retryable_503_without_catalog_query(): void
    {
        $this->enableMetrics();
        $author = User::factory()->create();
        $this->actingAs($author)->getJson('/api/v1/quests')->assertOk();
        $generation = $this->generation();

        $cache = Cache::store(self::NODE_A);
        $key = self::VERSION_KEY.':'.$generation.':rating:page:1';
        $cache->forget($key);
        $lock = $cache->lock($key.':lock', 15);
        $this->assertTrue($lock->get());

        try {
            $this->node(self::NODE_B);
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->getJson('/api/v1/quests')->assertStatus(503)
                ->assertHeader('Retry-After', '1')
                ->assertHeaderContains('Cache-Control', 'no-store');
            $this->assertSame(0, $this->catalogReads());
        } finally {
            DB::disableQueryLog();
            $lock->release();
        }

        // A later request can refresh normally once the lock is released.
        $this->getJson('/api/v1/quests')->assertOk();
        $stats = app(QuestCatalogMetrics::class)->summary(2);
        foreach ([
            'requests' => 3, 'hits' => 0, 'misses' => 3, 'refreshes' => 2,
            'lock_contentions' => 1, 'lock_timeouts' => 1,
            'busy_responses' => 1, 'database_fallbacks' => 0,
        ] as $field => $expected) {
            $this->assertSame($expected, $stats[$field], $field);
        }
    }

    public function test_two_concurrent_php_processes_execute_only_one_loader(): void
    {
        $this->enableMetrics();
        // Child processes have their own Laravel container and Redis socket.
        // They share this test's unique prefix but do not access a real database.
        $cache = Cache::store(self::NODE_A);
        $prefix = $cache->getStore()->getPrefix();
        $source = config('cache.stores.redis.connection', 'cache');
        $snapshot = ['data' => [['id' => 123]], 'total' => 1];
        $worker = <<<'WORKER'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$prefix = $argv[1];
$id = $argv[2];
$source = $argv[3];
config([
    'quest_catalog.enabled' => true,
    'quest_catalog.store' => 'stampede_child',
    'quest_catalog.metrics_enabled' => true,
    'quest_catalog.metrics_connection' => $source,
    'quest_catalog.metrics_prefix' => $prefix.'metrics',
    'cache.stores.stampede_child' => [
        'driver' => 'redis', 'connection' => $source,
        'lock_connection' => $source, 'prefix' => $prefix,
    ],
]);
$cache = \Illuminate\Support\Facades\Cache::store('stampede_child');
$cache->put('stampede:ready:'.$id, true, 30);
$deadline = microtime(true) + 12;
while (! $cache->get('stampede:start')) {
    if (microtime(true) >= $deadline) {
        throw new \RuntimeException('Start barrier timed out.');
    }
    usleep(10000);
}
$cache->increment('stampede:entered');
$result = $app->make(\App\Services\QuestCatalogCache::class)->remember('rating', function () use ($cache) {
    $cache->increment('stampede:loads');
    $deadline = microtime(true) + 0.75;
    while ((int) $cache->get('stampede:entered') < 2 && microtime(true) < $deadline) {
        usleep(10000);
    }
    usleep(350000);
    return ['data' => [['id' => 123]], 'total' => 1];
});
echo json_encode($result, JSON_THROW_ON_ERROR);
WORKER;

        $cache->put('stampede:loads', 0, 30);
        $cache->put('stampede:entered', 0, 30);
        $processes = [];
        try {
            foreach (['a', 'b'] as $id) {
                $process = new Process([
                    PHP_BINARY, '-r', $worker, '--', $prefix, $id, $source,
                ], base_path());
                $process->setTimeout(20);
                $processes[$id] = $process;
                $process->start();
            }

            $deadline = microtime(true) + 10;
            while (! $cache->get('stampede:ready:a') || ! $cache->get('stampede:ready:b')) {
                foreach ($processes as $process) {
                    $this->assertTrue($process->isRunning(), $process->getErrorOutput().$process->getOutput());
                }
                if (microtime(true) >= $deadline) {
                    $this->fail('Workers did not reach the start barrier.');
                }
                usleep(20000);
            }

            $cache->put('stampede:start', true, 30);
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput().$process->getOutput());
                $this->assertSame($snapshot, json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR));
            }
            $this->assertSame(2, (int) $cache->get('stampede:entered'));
            $this->assertSame(1, (int) $cache->get('stampede:loads'));
            $stats = app(QuestCatalogMetrics::class)->summary(2);
            $this->assertSame(2, $stats['requests']);
            $this->assertSame(1, $stats['refreshes']);
            $this->assertSame(1, $stats['hits'] + $stats['recheck_hits']);
            $this->assertSame(0, $stats['database_fallbacks']);
            $this->generation();
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
            foreach (['loads', 'entered', 'ready:a', 'ready:b', 'start'] as $key) {
                $cache->forget('stampede:'.$key);
            }
        }
    }

    public function test_metrics_aggregate_hits_misses_failures_and_fallbacks_in_redis(): void
    {
        $this->enableMetrics();
        $snapshot = ['data' => [], 'total' => 0];
        $catalog = app(QuestCatalogCache::class);
        $this->assertSame($snapshot, $catalog->remember('rating', function () use ($snapshot) {
            usleep(10000);

            return $snapshot;
        }));
        $this->generation();

        $this->node(self::NODE_B);
        config(['quest_catalog.metrics_connection' => self::NODE_B]);
        $this->assertSame($snapshot, $catalog->remember('rating', fn () => throw new RuntimeException('Unexpected load')));
        try {
            $catalog->remember('title', fn () => throw new RuntimeException('Database error'));
            $this->fail('Expected a loader exception.');
        } catch (RuntimeException $error) {
            $this->assertSame('Database error', $error->getMessage());
        }

        // A separate metrics connection remains available during cache failure.
        $this->node('missing_quest_catalog_test_cache');
        $this->assertSame($snapshot, $catalog->remember('rating', fn () => $snapshot));
        $this->node(self::NODE_A);
        config(['quest_catalog.metrics_connection' => self::NODE_A]);

        $stats = app(QuestCatalogMetrics::class)->summary(2);
        foreach ([
            'requests' => 4, 'hits' => 1, 'misses' => 2, 'recheck_hits' => 0,
            'refreshes' => 2, 'refresh_failures' => 1, 'database_fallbacks' => 1,
            'cache_errors' => 1, 'busy_responses' => 0,
        ] as $field => $expected) {
            $this->assertSame($expected, $stats[$field], $field);
        }
        $this->assertGreaterThanOrEqual(10000, $stats['refresh_total_us']);

        $connection = Redis::connection(self::NODE_A);
        $minute = intdiv(time(), 60);
        $ttl = $connection->ttl($this->metricsPrefix.':'.$minute);
        if ($ttl === -2) {
            $ttl = $connection->ttl($this->metricsPrefix.':'.($minute - 1));
        }
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(86400, $ttl);
    }

    public function test_metrics_artisan_command_reports_hit_ratio_and_validates_window(): void
    {
        $this->enableMetrics();
        $catalog = app(QuestCatalogCache::class);
        $snapshot = ['data' => [], 'total' => 0];
        $catalog->remember('rating', fn () => $snapshot);
        $catalog->remember('rating', fn () => $snapshot);
        $this->generation();

        $this->assertSame(0, Artisan::call('quest:cache-metrics', ['--minutes' => 2]));
        $output = Artisan::output();
        $this->assertStringContainsString('50.00%', $output);
        $this->assertStringContainsString('Eligible catalog requests', $output);
        $this->assertSame(2, Artisan::call('quest:cache-metrics', ['--minutes' => 0]));
    }

    public function test_redis_snapshot_has_a_real_expiration(): void
    {
        $snapshot = ['data' => [], 'total' => 0];
        app(QuestCatalogCache::class)->remember('rating', fn () => $snapshot);
        $generation = $this->generation();
        $store = Cache::store(self::NODE_A)->getStore();

        $key = self::VERSION_KEY.':'.$generation.':rating:page:1';
        $ttl = $store->connection()->ttl($store->getPrefix().$key);
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(60, $ttl);
    }
}
