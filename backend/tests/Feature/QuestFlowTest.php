<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\Quest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QuestFlowTest extends TestCase
{
    use RefreshDatabase;

    private function draft(): array
    {
        return [
            'title' => 'World quest', 'description' => 'Find the answers', 'time_limit_seconds' => 60,
            'tasks' => [
                ['title' => 'Capital', 'question' => 'Capital of Ukraine?', 'answer_type' => 'choice', 'options' => ['Kyiv', 'Lviv'], 'solution' => ['value' => 'Kyiv']],
                ['title' => 'Text', 'question' => 'Say hello', 'answer_type' => 'text', 'solution' => ['value' => 'Hello']],
                ['title' => 'True/false', 'question' => 'Is the sky green?', 'answer_type' => 'boolean', 'solution' => ['value' => false]],
            ],
        ];
    }

    public function test_authentication_and_profile_lifecycle(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->postJson('/api/v1/register', ['name' => 'Player', 'email' => 'PLAYER@example.com', 'password' => 'StrongPassword123'])
            ->assertCreated()->assertJsonPath('data.email', 'player@example.com')->assertJsonMissingPath('data.password');
        $this->assertAuthenticated();
        $this->postJson('/api/v1/me', ['name' => 'Updated'])->assertOk()->assertJsonPath('data.name', 'Updated');
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->postJson('/api/v1/login', ['email' => 'player@example.com', 'password' => 'wrong'])->assertUnprocessable();
        $this->postJson('/api/v1/login', ['email' => 'player@example.com', 'password' => 'StrongPassword123'])->assertOk();
    }

    public function test_creation_is_atomic_and_rejects_bad_task(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $draft = $this->draft();
        $draft['tasks'][0]['solution']['value'] = 'Wrong option';
        $this->postJson('/api/v1/quests', $draft)->assertUnprocessable();
        $this->assertDatabaseCount('quests', 0);
        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_complete_flow_and_no_answer_leak(): void
    {
        $author = User::factory()->create();
        $player = User::factory()->create();
        $quest = $this->actingAs($author)->postJson('/api/v1/quests', $this->draft())->assertCreated()
            ->assertJsonPath('data.task_count', 3)->json('data.id');
        $this->actingAs($player);
        $this->getJson('/api/v1/quests?search=World&sort=rating')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/quests/$quest")->assertOk()->assertJsonMissingPath('data.tasks');
        $start = $this->postJson("/api/v1/quests/$quest/attempt", ['started_at' => '1900-01-01'])->assertOk()
            ->assertJsonMissingPath('data.tasks.0.solution')->assertJsonMissingPath('data.tasks.0.is_correct')->json('data');
        $this->assertSame(60, (int) (strtotime($start['expires_at']) - strtotime($start['started_at'])));
        $attempt = $start['id'];
        $tasks = array_column($start['tasks'], 'id');
        $this->postJson("/api/v1/quests/$quest/attempt")->assertOk()->assertJsonPath('data.id', $attempt);
        $this->putJson("/api/v1/attempts/$attempt/answers/{$tasks[0]}", ['value' => 'Kyiv', 'is_correct' => false])
            ->assertOk()->assertJsonMissingPath('data.tasks.0.is_correct')->assertJsonPath('data.tasks.0.answered', true);
        $this->putJson("/api/v1/attempts/$attempt/answers/{$tasks[1]}", ['value' => '  HELLO  '])->assertOk();
        $this->putJson("/api/v1/attempts/$attempt/answers/{$tasks[2]}", ['value' => 'false'])->assertUnprocessable();
        $this->putJson("/api/v1/attempts/$attempt/answers/{$tasks[2]}", ['value' => false])->assertOk();
        $this->getJson("/api/v1/attempts/$attempt")->assertOk()->assertJsonPath('data.tasks.2.answer', false);
        $this->putJson("/api/v1/attempts/$attempt/review", ['rating' => 5])->assertConflict();
        $this->postJson("/api/v1/attempts/$attempt/finish", ['score' => 999])->assertOk()->assertJsonPath('data.score', 10)
            ->assertJsonPath('data.tasks.0.solution.value', 'Kyiv')->assertJsonPath('data.tasks.2.is_correct', true);
        $this->postJson("/api/v1/attempts/$attempt/finish")->assertOk()->assertJsonPath('data.score', 10);
        $this->putJson("/api/v1/attempts/$attempt/review", ['rating' => 6])->assertUnprocessable();
        $this->putJson("/api/v1/attempts/$attempt/review", ['rating' => 4, 'review' => 'Nice'])->assertOk()->assertJsonPath('data.rating', 4);
        $this->getJson("/api/v1/quests/$quest")->assertOk()->assertJsonPath('data.rating', 4);
        $this->getJson('/api/v1/me/attempts')->assertOk()->assertJsonPath('data.0.score', 10);
        $this->putJson("/api/v1/attempts/$attempt/answers/{$tasks[0]}", ['value' => 'Lviv'])->assertConflict();
        $this->assertDatabaseCount('attempts', 1);
    }

    public function test_attempt_is_private_and_time_limit_is_server_enforced(): void
    {
        $player = User::factory()->create();
        $stranger = User::factory()->create();
        $quest = $this->actingAs($stranger)->postJson('/api/v1/quests', $this->draft())->assertCreated()->json('data.id');
        $data = $this->actingAs($player)->postJson("/api/v1/quests/$quest/attempt")->assertOk()->json('data');
        $attempt = $data['id'];
        $task = $data['tasks'][0]['id'];
        $this->actingAs($stranger)->getJson("/api/v1/attempts/$attempt")->assertForbidden();
        $this->putJson("/api/v1/attempts/$attempt/answers/$task", ['value' => 'Kyiv'])->assertForbidden();
        $this->postJson("/api/v1/attempts/$attempt/finish")->assertForbidden();
        $this->actingAs($player);
        $this->putJson("/api/v1/attempts/$attempt/answers/$task", ['value' => 'Kyiv'])->assertOk();
        $this->travel(61)->seconds();
        $this->putJson("/api/v1/attempts/$attempt/answers/$task", ['value' => 'Lviv'])->assertConflict();
        $this->getJson("/api/v1/attempts/$attempt")->assertOk()->assertJsonPath('data.score', 3.33)->assertJsonPath('data.tasks.0.answer', 'Kyiv');
        $this->assertNotNull(Attempt::findOrFail($attempt)->finished_at);
    }

    public function test_wrong_answers_penalize_and_task_from_other_quest_rejected(): void
    {
        $this->actingAs(User::factory()->create());
        $first = $this->postJson('/api/v1/quests', $this->draft())->assertCreated()->json('data.id');
        $second = $this->postJson('/api/v1/quests', $this->draft())->assertCreated()->json('data.id');
        $foreignTask = Quest::findOrFail($second)->tasks()->firstOrFail()->id;
        $data = $this->postJson("/api/v1/quests/$first/attempt")->assertOk()->json('data');
        $attempt = $data['id'];
        $tasks = array_column($data['tasks'], 'id');
        $this->putJson("/api/v1/attempts/$attempt/answers/$foreignTask", ['value' => 'Kyiv'])->assertNotFound();
        $this->putJson("/api/v1/attempts/$attempt/answers/{$tasks[0]}", ['value' => 'Lviv'])->assertOk();
        $this->putJson("/api/v1/attempts/$attempt/answers/{$tasks[1]}", ['value' => 'hello'])->assertOk();
        $this->postJson("/api/v1/attempts/$attempt/finish")->assertOk()->assertJsonPath('data.score', 0);
    }

    public function test_image_point_task_and_private_media(): void
    {
        Storage::fake('local');
        $image = UploadedFile::fake()->createWithContent('point.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a38sAAAAASUVORK5CYII='));
        $author = User::factory()->create();
        $player = User::factory()->create();
        $draft = $this->draft();
        $draft['tasks'] = [[
            'title' => 'Image', 'question' => 'Pick a point', 'answer_type' => 'image_point',
            'solution' => ['x1' => '0.1', 'y1' => '0.1', 'x2' => '0.6', 'y2' => '0.6'],
            'media' => $image,
        ]];
        $quest = $this->actingAs($author)->post('/api/v1/quests', $draft, ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $task = Quest::findOrFail($quest)->tasks()->firstOrFail();
        Storage::disk('local')->assertExists($task->media_path);
        $this->actingAs($player)->get("/api/v1/tasks/{$task->id}/media")->assertForbidden();
        $attempt = $this->postJson("/api/v1/quests/$quest/attempt")->assertOk()->json('data.id');
        $this->get("/api/v1/tasks/{$task->id}/media")->assertOk();
        $this->putJson("/api/v1/attempts/$attempt/answers/{$task->id}", ['value' => ['x' => 2, 'y' => 0.4]])->assertUnprocessable();
        $this->putJson("/api/v1/attempts/$attempt/answers/{$task->id}", ['value' => ['x' => 0.4, 'y' => 0.4]])->assertOk();
        $this->postJson("/api/v1/attempts/$attempt/finish")->assertOk()->assertJsonPath('data.score', 10);
    }
}
