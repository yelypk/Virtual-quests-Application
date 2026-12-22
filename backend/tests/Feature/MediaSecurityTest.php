<?php

namespace Tests\Feature;

use App\Models\Quest;
use App\Models\User;
use App\Security\VideoSpool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MediaSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function task(?UploadedFile $file = null): array
    {
        return [
            'title' => 'Task', 'question' => 'Answer yes', 'answer_type' => 'boolean',
            'solution' => ['value' => 'true'], 'media' => $file,
        ];
    }

    private function draft(array $tasks): array
    {
        return [
            'title' => 'Media quest', 'description' => 'Answer questions',
            'time_limit_seconds' => 120, 'tasks' => $tasks,
        ];
    }

    private function createQuest(array $tasks)
    {
        return $this->post('/api/v1/quests', $this->draft($tasks), ['Accept' => 'application/json']);
    }

    private function avatar(UploadedFile $file)
    {
        return $this->post('/api/v1/me', ['name' => 'Updated', 'avatar' => $file], ['Accept' => 'application/json']);
    }

    private function png(): string
    {
        return UploadedFile::fake()->image('valid.png', 20, 20)->get();
    }

    public function test_malformed_spoofed_and_disallowed_files_are_rejected_without_writes(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['name' => 'Original']);
        $this->actingAs($user);
        foreach ([
            UploadedFile::fake()->createWithContent('fake.png', '<svg xmlns="http://www.w3.org/2000/svg"/>')->mimeType('image/png'),
            UploadedFile::fake()->createWithContent('bad.png', substr($this->png(), 0, 33)),
            UploadedFile::fake()->createWithContent('script.php', $this->png())->mimeType('image/png'),
            UploadedFile::fake()->createWithContent('wrong.jpg', $this->png())->mimeType('image/jpeg'),
            UploadedFile::fake()->createWithContent('fake.png', ''),
        ] as $file) {
            $this->avatar($file)->assertUnprocessable()->assertJsonValidationErrors('avatar');
            $this->assertSame('Original', $user->fresh()->name);
            $this->assertNull($user->fresh()->avatar_path);
        }
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_reencoding_removes_original_trailing_data_and_uses_generated_names(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $this->actingAs($user);
        $sentinel = 'original-extra-metadata-marker';
        $original = $this->png().$sentinel;
        $this->avatar(UploadedFile::fake()->createWithContent('original.name.png', $original))->assertOk();
        $path = $user->fresh()->avatar_path;
        $stored = Storage::disk('local')->get($path);
        $this->assertMatchesRegularExpression('~^avatars/[a-f0-9]{40}\.png$~', $path);
        $this->assertStringNotContainsString($sentinel, $stored);
        $this->assertNotSame($original, $stored);
        $this->assertSame([20, 20], array_slice(getimagesizefromstring($stored), 0, 2));
        $this->actingAs($user->fresh())->get('/api/v1/me/avatar')->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'; sandbox")
            ->assertHeaderContains('Content-Disposition', 'filename="media.png"')
            ->assertHeaderContains('Cache-Control', 'no-store');
    }

    public function test_jpeg_and_webp_uploads_and_avatar_replacement(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->avatar(UploadedFile::fake()->image('photo.jpeg', 20, 15))->assertOk();
        $old = $user->fresh()->avatar_path;
        $this->actingAs($user->fresh())->get('/api/v1/me/avatar')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->avatar(UploadedFile::fake()->image('broken.png', 2049, 1))->assertUnprocessable();
        $this->assertSame($old, $user->fresh()->avatar_path);
        Storage::disk('local')->assertExists($old);
        $this->avatar(UploadedFile::fake()->image('replacement.webp', 15, 20))->assertOk();
        Storage::disk('local')->assertMissing($old);
        Storage::disk('local')->assertExists($user->fresh()->avatar_path);
        $this->actingAs($user->fresh())->get('/api/v1/me/avatar')->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_image_side_and_pixel_limits_and_real_byte_limits(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $this->avatar(UploadedFile::fake()->image('wide.png', 2049, 1))->assertUnprocessable()->assertJsonValidationErrors('avatar');
        $this->createQuest([$this->task(UploadedFile::fake()->image('wide.png', 4097, 1))])
            ->assertUnprocessable()->assertJsonValidationErrors('tasks.0.media');
        config(['media.image_pixels' => 100]);
        $this->createQuest([$this->task(UploadedFile::fake()->image('pixels.png', 11, 10))])
            ->assertUnprocessable()->assertJsonValidationErrors('tasks.0.media');
        config(['media.avatar_bytes' => 50]);
        $this->avatar(UploadedFile::fake()->createWithContent('oversized.png', $this->png()))
            ->assertUnprocessable()->assertJsonValidationErrors('avatar');
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('quests', 0);
    }

    public function test_input_sum_is_bounded_and_invalid_later_file_rolls_back_all_writes(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $png = $this->png();
        config(['media.quest_bytes' => strlen($png) * 2 - 1]);
        $this->createQuest([
            $this->task(UploadedFile::fake()->createWithContent('one.png', $png)),
            $this->task(UploadedFile::fake()->createWithContent('two.png', $png)),
        ])->assertUnprocessable()->assertJsonValidationErrors('tasks');
        config(['media.quest_bytes' => 40 * 1024 * 1024]);
        $this->createQuest([
            $this->task(UploadedFile::fake()->createWithContent('one.png', $png)),
            $this->task(UploadedFile::fake()->createWithContent('bad.png', substr($png, 0, 33))),
        ])->assertUnprocessable()->assertJsonValidationErrors('tasks.1.media');
        $this->assertDatabaseCount('quests', 0);
        $this->assertDatabaseCount('tasks', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_encoded_output_size_is_checked_even_if_input_fits(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        $image = imagecreatetruecolor(128, 128);
        for ($y = 0; $y < 128; $y++) {
            for ($x = 0; $x < 128; $x++) {
                imagesetpixel($image, $x, $y, (($x * 7919 + $y * 11939) * 31) & 0xFFFFFF);
            }
        }
        ob_start();
        imagejpeg($image, null, 5);
        $compact = ob_get_clean();
        $decoded = imagecreatefromstring($compact);
        ob_start();
        imagejpeg($decoded, null, 90);
        $normalized = ob_get_clean();
        $this->assertGreaterThan(strlen($compact), strlen($normalized));
        config(['media.avatar_bytes' => strlen($compact)]);
        $this->avatar(UploadedFile::fake()->createWithContent('compact.jpg', $compact))
            ->assertUnprocessable()->assertJsonValidationErrors('avatar');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_account_quota_counts_stored_bytes_and_other_authors_have_separate_budgets(): void
    {
        Storage::fake('local');
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->actingAs($first);
        $id = $this->createQuest([$this->task(UploadedFile::fake()->image('first.png'))])->assertCreated()->json('data.id');
        $task = Quest::findOrFail($id)->tasks()->firstOrFail();
        $size = Storage::disk('local')->size($task->media_path);
        config(['media.account_quest_bytes' => $size]);
        $this->createQuest([$this->task(UploadedFile::fake()->image('second.png'))])
            ->assertUnprocessable()->assertJsonValidationErrors('tasks.0.media');
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->actingAs($second);
        // Account budget must not include the first author's file.
        $newInput = UploadedFile::fake()->image('second.png');
        $budget = max($size, strlen($newInput->get()));
        $this->assertLessThan($size * 2, $budget);
        config(['media.account_quest_bytes' => $budget]);
        $this->createQuest([$this->task($newInput)])->assertCreated();
        config(['media.account_quests' => 1]);
        $this->createQuest([$this->task()])->assertUnprocessable()->assertJsonValidationErrors('tasks');
        $this->assertDatabaseCount('quests', 2);
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_media_response_refuses_legacy_mismatched_content_and_paths(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['avatar_path' => 'avatars/legacy.png']);
        $this->actingAs($user);
        Storage::disk('local')->put('avatars/legacy.png', '<html>Not an image</html>');
        $this->get('/api/v1/me/avatar')->assertNotFound();
        Storage::disk('local')->put('avatars/legacy.png', $this->png());
        $this->actingAs($user->fresh())->get('/api/v1/me/avatar')->assertOk();
        $user->update(['avatar_path' => 'quest-media/other.png']);
        Storage::disk('local')->put('quest-media/other.png', $this->png());
        $this->actingAs($user)->get('/api/v1/me/avatar')->assertNotFound();
        $user->update(['avatar_path' => 'avatars/../quest-media/other.png']);
        $this->actingAs($user)->get('/api/v1/me/avatar')->assertNotFound();
        $id = $this->createQuest([$this->task(UploadedFile::fake()->image('task.png'))])->assertCreated()->json('data.id');
        $task = Quest::findOrFail($id)->tasks()->firstOrFail();
        $task->update(['media_type' => 'text/html']);
        $this->get("/api/v1/tasks/$task->id/media")->assertNotFound();
    }

    public function test_video_compatibility_and_rejecting_video_as_image(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $this->actingAs($user);
        $canonical = file_get_contents(base_path('tests/Fixtures/media-normalized.mp4'));
        $this->mock(VideoSpool::class)->shouldReceive('normalize')->twice()->andReturn($canonical);
        foreach (['mp4' => 'video/mp4', 'webm' => 'video/webm'] as $extension => $type) {
            $contents = file_get_contents(base_path("tests/Fixtures/media-test.$extension"));
            $file = fn () => UploadedFile::fake()->createWithContent("clip.$extension", $contents)->mimeType($type);
            $id = $this->createQuest([$this->task($file())])->assertCreated()->json('data.id');
            $task = Quest::findOrFail($id)->tasks()->firstOrFail();
            $this->assertSame('video/mp4', $task->media_type);
            $this->assertMatchesRegularExpression('~^quest-media/video-v1-[a-f0-9]{40}\.mp4$~', $task->media_path);
            $this->assertNotSame($contents, Storage::disk('local')->get($task->media_path));
            $this->assertSame($canonical, Storage::disk('local')->get($task->media_path));
            $this->get("/api/v1/tasks/$task->id/media")->assertOk()->assertHeader('Content-Type', 'video/mp4')
                ->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->avatar($file())->assertUnprocessable()->assertJsonValidationErrors('avatar');
            $this->createQuest([[
                'title' => 'Point', 'question' => 'Select a region', 'answer_type' => 'image_point',
                'solution' => ['x1' => '0.1', 'y1' => '0.1', 'x2' => '0.5', 'y2' => '0.5'], 'media' => $file(),
            ]])->assertUnprocessable()->assertJsonValidationErrors('tasks.0.solution');
        }
        $this->createQuest([$this->task(UploadedFile::fake()->createWithContent('fake.mp4', '<html>wrong</html>'))])
            ->assertUnprocessable()->assertJsonValidationErrors('tasks.0.media');
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_declared_body_limit_uses_413_and_write_budget_uses_429(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create());
        config(['media.profile_body_bytes' => 100]);
        $this->call('POST', '/api/v1/me', ['name' => 'Updated'], [], [], ['CONTENT_LENGTH' => '101', 'HTTP_ACCEPT' => 'application/json'])
            ->assertStatus(413)->assertHeaderContains('Cache-Control', 'no-store');
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/v1/me', ['name' => 'Updated'])->assertOk();
        }
        $this->postJson('/api/v1/me', ['name' => 'Blocked'])->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
