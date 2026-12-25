<?php

namespace Tests\Feature;

use App\Models\Quest;
use App\Models\User;
use App\Services\QuestCatalogCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class QuestCatalogCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['quest_catalog.enabled' => true, 'quest_catalog.store' => 'array']);
    }

    private function draft(string $title): array
    {
        return [
            'title' => $title,
            'description' => 'Find the answer',
            'time_limit_seconds' => 60,
            'tasks' => [[
                'title' => 'Task', 'question' => 'Say hello', 'answer_type' => 'text',
                'solution' => ['value' => 'Hello'],
            ]],
        ];
    }

    private function createQuest(User $owner, string $title): Quest
    {
        return $owner->quests()->create([
            'title' => $title, 'description' => 'Find the answer', 'time_limit_seconds' => 60,
        ]);
    }

    private function catalogReads(): int
    {
        return count(array_filter(DB::getQueryLog(), fn (array $query) =>
            str_starts_with(strtolower($query['query']), 'select')
            && str_contains(strtolower($query['query']), 'from "quests"')
        ));
    }

    public function test_cache_hit_avoids_catalog_sql_and_preserves_response_contract(): void
    {
        $author = User::factory()->create();
        $this->createQuest($author, 'Quest A');
        $this->actingAs($author);

        config(['quest_catalog.enabled' => false]);
        $uncached = $this->getJson('/api/v1/quests')->assertOk()->json();
        config(['quest_catalog.enabled' => true]);

        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $this->getJson('/api/v1/quests')->assertOk()->assertExactJson($uncached);
            $this->assertGreaterThan(0, $this->catalogReads());

            DB::flushQueryLog();
            $this->getJson('/api/v1/quests')->assertOk()->assertExactJson($uncached)
                ->assertHeaderContains('Cache-Control', 'no-store');
            $this->assertSame(0, $this->catalogReads());
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_shared_cache_does_not_bypass_auth_or_cache_personal_lists(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $one = $this->createQuest($first, 'Quest A');
        $two = $this->createQuest($second, 'Quest B');

        $this->actingAs($first)->getJson('/api/v1/quests')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/quests?mine=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $one->id);

        $this->actingAs($second)->getJson('/api/v1/quests?mine=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $two->id);
        $this->getJson('/api/v1/quests')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonMissingPath('data.0.email')->assertJsonMissingPath('data.0.tasks')
            ->assertJsonMissingPath('data.0.review')->assertJsonMissingPath('data.0.solution');

        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->getJson('/api/v1/quests')->assertUnauthorized();
    }

    public function test_search_and_deep_pages_bypass_cache_and_sort_keys_are_distinct(): void
    {
        $author = User::factory()->create();
        $this->actingAs($author);
        for ($i = 21; $i >= 1; $i--) {
            $this->createQuest($author, sprintf('Quest %02d', $i));
        }

        $this->getJson('/api/v1/quests?sort=title')->assertOk()
            ->assertJsonPath('data.0.title', 'Quest 01')->assertJsonPath('meta.total', 21);
        // All ratings are null, so the deterministic ID tiebreaker is used.
        $this->getJson('/api/v1/quests?sort=rating')->assertOk()
            ->assertJsonPath('data.0.title', 'Quest 21');
        $this->getJson('/api/v1/quests?sort=title&page=2')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Quest 21');
        $this->getJson('/api/v1/quests?sort=title&search=Quest+14')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Quest 14');
        $this->getJson('/api/v1/quests?page=10001')->assertUnprocessable();
        $this->getJson('/api/v1/quests?sort=unknown')->assertUnprocessable();
    }

    public function test_create_rating_and_author_name_invalidate_shared_catalog(): void
    {
        $author = User::factory()->create(['name' => 'Author']);
        $player = User::factory()->create();
        $this->actingAs($author)->getJson('/api/v1/quests')->assertOk()->assertJsonCount(0, 'data');
        $id = $this->postJson('/api/v1/quests', $this->draft('Quest'))->assertCreated()->json('data.id');
        $this->getJson('/api/v1/quests')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.author', 'Author');
        $this->postJson('/api/v1/me', ['name' => 'Renamed'])->assertOk();
        $this->getJson('/api/v1/quests')->assertOk()->assertJsonPath('data.0.author', 'Renamed');

        $this->actingAs($player);
        $attempt = $this->postJson("/api/v1/quests/$id/attempt")->assertOk()->json('data.id');
        $this->postJson("/api/v1/attempts/$attempt/finish")->assertOk();
        $this->getJson('/api/v1/quests')->assertOk()->assertJsonPath('data.0.rating', null);
        $this->putJson("/api/v1/attempts/$attempt/review", ['rating' => 4])->assertOk();
        $this->getJson('/api/v1/quests')->assertOk()->assertJsonPath('data.0.rating', 4);
    }

    public function test_author_name_observer_invalidates_only_after_successful_write(): void
    {
        $author = User::factory()->create(['name' => 'Original']);
        $this->createQuest($author, 'Quest');
        $this->actingAs($author)->getJson('/api/v1/quests')->assertOk()
            ->assertJsonPath('data.0.author', 'Original');

        try {
            DB::transaction(function () use ($author) {
                $author->update(['name' => 'Rolled back']);
                throw new RuntimeException('Rollback');
            });
            $this->fail('Expected update to roll back.');
        } catch (RuntimeException $error) {
            $this->assertSame('Rollback', $error->getMessage());
        }
        $author->refresh();
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $this->getJson('/api/v1/quests')->assertOk()->assertJsonPath('data.0.author', 'Original');
            $this->assertSame(0, $this->catalogReads());
        } finally {
            DB::disableQueryLog();
        }

        DB::transaction(fn () => $author->update(['name' => 'Committed']));
        $this->getJson('/api/v1/quests')->assertOk()->assertJsonPath('data.0.author', 'Committed');
    }

    public function test_cache_expires_after_sixty_seconds(): void
    {
        $author = User::factory()->create();
        $quest = $this->createQuest($author, 'Old title');
        $this->actingAs($author)->getJson('/api/v1/quests')->assertOk()->assertJsonPath('data.0.title', 'Old title');
        // Simulate a database write outside the API, without explicit invalidation.
        $quest->update(['title' => 'New title']);
        $this->getJson('/api/v1/quests')->assertOk()->assertJsonPath('data.0.title', 'Old title');
        $this->travel(61)->seconds();
        $this->getJson('/api/v1/quests')->assertOk()->assertJsonPath('data.0.title', 'New title');
    }

    public function test_late_cache_write_cannot_resurrect_invalidated_generation(): void
    {
        $cache = app(QuestCatalogCache::class);
        $old = ['data' => [['id' => 1]], 'total' => 1];
        $new = ['data' => [['id' => 2]], 'total' => 1];
        $cache->remember('rating', function () use ($cache, $old) {
            $cache->invalidate();

            return $old;
        });

        $this->assertSame($new, $cache->remember('rating', fn () => $new));
        $this->assertSame($new, $cache->remember('rating', fn () => $old));
    }

    public function test_loader_exception_propagates_and_releases_refresh_lock(): void
    {
        $catalog = app(QuestCatalogCache::class);
        $calls = 0;
        try {
            $catalog->remember('rating', function () use (&$calls) {
                $calls++;
                throw new RuntimeException('Database error');
            });
            $this->fail('Expected loader exception.');
        } catch (RuntimeException $error) {
            $this->assertSame('Database error', $error->getMessage());
        }

        $this->assertSame(1, $calls);
        $snapshot = ['data' => [], 'total' => 0];
        $this->assertSame($snapshot, $catalog->remember('rating', fn () => $snapshot));
    }

    public function test_unavailable_metrics_sink_never_breaks_catalog_or_loader_exception(): void
    {
        config([
            'quest_catalog.metrics_enabled' => true,
            'quest_catalog.metrics_connection' => 'missing_quest_catalog_metrics_connection',
        ]);
        $catalog = app(QuestCatalogCache::class);
        $snapshot = ['data' => [], 'total' => 0];
        $this->assertSame($snapshot, $catalog->remember('rating', fn () => $snapshot));
        $this->assertSame($snapshot, $catalog->remember('rating', fn () => throw new RuntimeException('Unexpected load')));

        try {
            $catalog->remember('title', fn () => throw new RuntimeException('Database error'));
            $this->fail('Expected loader exception.');
        } catch (RuntimeException $error) {
            $this->assertSame('Database error', $error->getMessage());
        }
    }

    public function test_cache_connection_failure_falls_back_to_database_loader(): void
    {
        Cache::shouldReceive('store')->with('array')->twice()
            ->andThrow(new RuntimeException('Cache unavailable'));
        $cache = app(QuestCatalogCache::class);
        $snapshot = ['data' => [], 'total' => 0];
        $this->assertSame($snapshot, $cache->remember('rating', fn () => $snapshot));
        $cache->invalidate();
    }
}
