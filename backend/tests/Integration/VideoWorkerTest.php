<?php

namespace Tests\Integration;

use App\Models\Quest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Run explicitly with a dedicated, running video worker and a private spool.
// This suite is intentionally not part of the ordinary PHPUnit suites.
class VideoWorkerTest extends TestCase
{
    use RefreshDatabase;

    public function test_real_mp4_webm_and_corrupt_input(): void
    {
        $this->assertNotEmpty(config('media.video_spool_dir'), 'Configure a dedicated VIDEO_SPOOL_DIR and start the worker first.');
        Storage::fake('local');
        $this->actingAs(User::factory()->create());

        foreach (['mp4' => 'video/mp4', 'webm' => 'video/webm'] as $extension => $type) {
            $raw = file_get_contents(base_path("tests/Fixtures/media-test.$extension"));
            $id = $this->create($raw, $extension, $type)->assertCreated()->json('data.id');
            $task = Quest::findOrFail($id)->tasks()->firstOrFail();
            $this->assertSame('video/mp4', $task->media_type);
            $this->assertNotSame($raw, Storage::disk('local')->get($task->media_path));
            $this->get("/api/v1/tasks/$task->id/media")->assertOk()->assertHeader('Content-Type', 'video/mp4');
        }
        $raw = file_get_contents(base_path('tests/Fixtures/media-test.mp4'));
        $this->create(substr($raw, 0, 32), 'mp4', 'video/mp4')
            ->assertUnprocessable()->assertJsonValidationErrors('tasks.0.media');
        $this->assertDatabaseCount('quests', 2);
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $this->assertSame([], glob(config('media.video_spool_dir').DIRECTORY_SEPARATOR.'*.input'));
    }

    private function create(string $bytes, string $extension, string $type)
    {
        return $this->post('/api/v1/quests', [
            'title' => 'Worker integration test',
            'description' => 'Synthetic fixture only',
            'time_limit_seconds' => 120,
            'tasks' => [[
                'title' => 'Task', 'question' => 'Answer yes', 'answer_type' => 'boolean',
                'solution' => ['value' => 'true'],
                'media' => UploadedFile::fake()->createWithContent("test.$extension", $bytes)->mimeType($type),
            ]],
        ], ['Accept' => 'application/json']);
    }
}
