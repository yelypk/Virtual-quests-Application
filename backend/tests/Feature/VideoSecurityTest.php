<?php

namespace Tests\Feature;

use App\Models\Quest;
use App\Models\User;
use App\Security\VideoSpool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VideoSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function video(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('clip.mp4', file_get_contents(base_path('tests/Fixtures/media-test.mp4')))->mimeType('video/mp4');
    }

    private function task(UploadedFile $file): array
    {
        return [
            'title' => 'Task', 'question' => 'Answer yes', 'answer_type' => 'boolean',
            'solution' => ['value' => 'true'], 'media' => $file,
        ];
    }

    private function create(array $files)
    {
        return $this->post('/api/v1/quests', [
            'title' => 'Video quest', 'description' => 'Answer questions', 'time_limit_seconds' => 120,
            'tasks' => array_map(fn ($f) => $this->task($f), $files),
        ], ['Accept' => 'application/json']);
    }

    private function nothingStored(): void
    {
        $this->assertDatabaseCount('quests', 0);
        $this->assertDatabaseCount('tasks', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_missing_worker_fails_closed_without_preceding_image_or_raw_video(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        config(['media.video_spool_dir' => null]);
        $this->create([UploadedFile::fake()->image('first.png'), $this->video()])
            ->assertStatus(503)->assertHeader('Retry-After');
        $this->nothingStored();
    }

    public function test_multiple_videos_are_rejected_before_dispatch(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $this->mock(VideoSpool::class)->shouldNotReceive('normalize');
        $this->create([$this->video(), $this->video()])->assertUnprocessable()->assertJsonValidationErrors('tasks');
        $this->nothingStored();
    }

    public function test_worker_rejection_is_atomic_and_preserves_field_error(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $this->mock(VideoSpool::class)->shouldReceive('normalize')->once()
            ->withArgs(fn ($file, $type, $field) => $type === 'video/mp4' && $field === 'tasks.1.media')
            ->andThrow(ValidationException::withMessages(['tasks.1.media' => 'Rejected video.']));
        $this->create([UploadedFile::fake()->image('first.png'), $this->video()])
            ->assertUnprocessable()->assertJsonValidationErrors('tasks.1.media');
        $this->nothingStored();
    }

    public function test_invalid_or_oversize_worker_result_never_reaches_storage(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $canonical = file_get_contents(base_path('tests/Fixtures/media-normalized.mp4'));
        $this->mock(VideoSpool::class)->shouldReceive('normalize')->twice()->andReturn('not-a-video', $canonical);
        $this->create([$this->video()])->assertStatus(503);
        config(['media.video_output_bytes' => strlen($canonical) - 1]);
        $this->create([$this->video()])->assertStatus(503);
        $this->nothingStored();
    }

    public function test_worker_output_must_fit_remaining_account_quota_even_if_input_fits(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $inputBytes = strlen($this->video()->get());
        $canonical = file_get_contents(base_path('tests/Fixtures/media-normalized.mp4'));
        $this->assertGreaterThan($inputBytes, strlen($canonical));
        config(['media.account_quest_bytes' => $inputBytes]);
        $this->mock(VideoSpool::class)->shouldReceive('normalize')->once()->andReturn($canonical);
        $this->create([$this->video()])->assertUnprocessable()->assertJsonValidationErrors('tasks.0.media');
        $this->nothingStored();
    }

    public function test_legacy_video_is_quarantined_even_for_author_without_deletion(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $canonical = file_get_contents(base_path('tests/Fixtures/media-normalized.mp4'));
        $this->mock(VideoSpool::class)->shouldReceive('normalize')->once()->andReturn($canonical);
        $id = $this->create([$this->video()])->assertCreated()->json('data.id');
        $task = Quest::findOrFail($id)->tasks()->firstOrFail();
        $this->get("/api/v1/tasks/$task->id/media")->assertOk();
        $path = 'quest-media/legacy.mp4';
        Storage::disk('local')->put($path, $this->video()->get());
        $task->update(['media_path' => $path]);
        $this->get("/api/v1/tasks/$task->id/media")->assertNotFound();
        Storage::disk('local')->assertExists($path);
        $this->postJson("/api/v1/quests/$id/attempt")->assertOk()
            ->assertJsonPath('data.tasks.0.media_url', null);
    }

    public function test_stale_busy_and_timed_out_spool_refuses_and_cleans_only_own_job(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'quests-test-'.bin2hex(random_bytes(8));
        mkdir($directory);
        $ready = $directory.DIRECTORY_SEPARATOR.'worker.ready';
        $unrelated = $directory.DIRECTORY_SEPARATOR.'unrelated.txt';
        file_put_contents($unrelated, 'keep');
        config(['media.video_spool_dir' => $directory, 'media.video_wait_seconds' => 0]);
        try {
            touch($ready, time() - 60);
            $this->create([$this->video()])->assertStatus(503);
            touch($ready);
            $lock = Cache::store(config('session.block_store'))->lock('video-normalize-v1', 90);
            $this->assertTrue($lock->get());
            try {
                $this->create([$this->video()])->assertStatus(503);
                $this->assertCount(2, glob($directory.DIRECTORY_SEPARATOR.'*'));
            } finally {
                $lock->release();
            }
            $this->create([$this->video()])->assertStatus(503);
            $this->assertCount(2, glob($directory.DIRECTORY_SEPARATOR.'*'));
            $this->assertSame('keep', file_get_contents($unrelated));
            $another = Cache::store(config('session.block_store'))->lock('video-normalize-v1', 90);
            $this->assertTrue($another->get());
            $another->release();
            $this->nothingStored();
        } finally {
            unlink($ready);
            unlink($unrelated);
            rmdir($directory);
        }
    }
}
