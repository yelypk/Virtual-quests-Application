<?php

namespace Tests\Feature;

use App\Http\Resources\AttemptResource;
use App\Models\Attempt;
use App\Models\Quest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AuthorizationPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function quest(User $author, string $title = 'Quest', bool $media = false): Quest
    {
        $quest = $author->quests()->create([
            'title' => $title, 'description' => 'Find the answer', 'time_limit_seconds' => 600,
        ]);
        $path = $media ? "quest-media/quest-{$quest->id}.png" : null;
        if ($path) {
            Storage::disk('local')->put($path, UploadedFile::fake()->image('task.png')->get());
        }
        $quest->tasks()->create([
            'position' => 1, 'title' => 'Task', 'question' => 'Pick A', 'answer_type' => 'choice',
            'options' => ['A', 'B'], 'solution' => ['value' => 'A'],
            'media_path' => $path, 'media_type' => $media ? 'image/png' : null,
        ]);

        return $quest;
    }

    private function attempt(User $player, Quest $quest): Attempt
    {
        return $player->attempts()->create([
            'quest_id' => $quest->id, 'started_at' => now(), 'expires_at' => now()->addMinutes(10),
        ]);
    }

    public function test_guests_cannot_access_any_authenticated_resource_endpoint(): void
    {
        Storage::fake('local');
        $author = User::factory()->create();
        $player = User::factory()->create();
        $quest = $this->quest($author, 'Guest test', true);
        $attempt = $this->attempt($player, $quest);
        $task = $quest->tasks()->firstOrFail();

        foreach ([
            ['GET', '/api/v1/me'], ['POST', '/api/v1/me'], ['GET', '/api/v1/me/avatar'],
            ['GET', '/api/v1/me/attempts'], ['GET', '/api/v1/quests'], ['POST', '/api/v1/quests'],
            ['GET', "/api/v1/quests/$quest->id"], ['POST', "/api/v1/quests/$quest->id/attempt"],
            ['GET', "/api/v1/attempts/$attempt->id"], ['POST', "/api/v1/attempts/$attempt->id/finish"],
            ['PUT', "/api/v1/attempts/$attempt->id/answers/$task->id"], ['PUT', "/api/v1/attempts/$attempt->id/review"],
            ['GET', "/api/v1/tasks/$task->id/media"], ['POST', '/api/v1/logout'],
        ] as [$method, $url]) {
            $this->json($method, $url)->assertUnauthorized();
        }

        $this->assertDatabaseCount('quests', 1);
        $this->assertDatabaseCount('attempts', 1);
        $this->assertDatabaseCount('answers', 0);
        $this->assertNull($attempt->fresh()->finished_at);
    }

    public function test_attempt_author_and_stranger_cannot_read_or_modify_player_attempt(): void
    {
        $author = User::factory()->create();
        $player = User::factory()->create();
        $stranger = User::factory()->create();
        $quest = $this->quest($author);
        $attempt = $this->attempt($player, $quest);
        $task = $quest->tasks()->firstOrFail();
        $url = "/api/v1/attempts/$attempt->id";

        foreach ([$author, $stranger] as $other) {
            $this->actingAs($other);
            // Knowing the exact ID, or owning the quest, does not grant access.
            $this->getJson($url)->assertForbidden();
            $this->putJson("$url/answers/$task->id", ['value' => 'A'])->assertForbidden();
            $this->putJson("$url/answers/$task->id", ['value' => ['bad']])->assertForbidden();
            $this->postJson("$url/finish")->assertForbidden();
            $this->putJson("$url/review", ['rating' => 5])->assertForbidden();
            $this->putJson("$url/review", ['rating' => 999])->assertForbidden();
        }
        $this->assertDatabaseCount('answers', 0);
        $this->assertNull($attempt->fresh()->finished_at);
        $this->assertNull($attempt->fresh()->rating);

        $this->actingAs($player);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.tasks.0.solution');
        $this->putJson("$url/answers/$task->id", ['value' => 'A'])->assertOk()
            ->assertJsonMissingPath('data.tasks.0.is_correct');
        $this->postJson("$url/finish")->assertOk()->assertJsonPath('data.tasks.0.solution.value', 'A');
        $this->putJson("$url/review", ['rating' => 4, 'review' => 'Private note'])->assertOk();

        foreach ([$author, $stranger] as $other) {
            $this->actingAs($other)->getJson($url)->assertForbidden();
            $this->putJson("$url/review", ['rating' => 1])->assertForbidden();
        }
        $this->assertDatabaseHas('attempts', ['id' => $attempt->id, 'rating' => 4, 'review' => 'Private note']);
    }

    public function test_attempts_are_created_for_actor_and_foreign_task_is_rejected_even_if_both_quests_are_accessible(): void
    {
        $author = User::factory()->create();
        $player = User::factory()->create();
        $other = User::factory()->create();
        $quest = $this->quest($author);
        $second = $this->quest($author, 'Second');
        $otherAttempt = $this->attempt($other, $quest);
        $foreignTask = $second->tasks()->firstOrFail();

        $first = $this->actingAs($player)->postJson("/api/v1/quests/$quest->id/attempt", [
            'user_id' => $other->id, 'quest_id' => $second->id, 'id' => $otherAttempt->id,
        ])->assertOk()->json('data.id');
        $this->assertNotSame($otherAttempt->id, $first);
        $this->assertDatabaseHas('attempts', ['id' => $first, 'user_id' => $player->id, 'quest_id' => $quest->id]);
        $this->postJson("/api/v1/quests/$quest->id/attempt")->assertOk()->assertJsonPath('data.id', $first);
        $this->postJson("/api/v1/quests/$second->id/attempt")->assertOk();
        $this->putJson("/api/v1/attempts/$first/answers/$foreignTask->id", ['value' => 'A'])->assertNotFound();
        $this->assertDatabaseCount('answers', 0);
        $this->assertDatabaseCount('attempts', 3);
    }

    public function test_media_policy_checks_exact_quest_and_authorization_precedes_storage_lookup(): void
    {
        Storage::fake('local');
        $author = User::factory()->create();
        $player = User::factory()->create();
        $stranger = User::factory()->create();
        $quest = $this->quest($author, 'Media quest', true);
        $task = $quest->tasks()->firstOrFail();
        $missing = $quest->tasks()->create([
            'position' => 2, 'title' => 'No file', 'question' => 'Pick A', 'answer_type' => 'choice',
            'options' => ['A', 'B'], 'solution' => ['value' => 'A'],
        ]);
        $otherQuest = $this->quest($author, 'Other quest');
        $url = "/api/v1/tasks/$task->id/media";
        $missingUrl = "/api/v1/tasks/$missing->id/media";

        $this->actingAs($author)->get($url)->assertOk()
            ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get($missingUrl)->assertNotFound();

        $this->actingAs($player)->getJson($url)->assertForbidden();
        $this->getJson($missingUrl)->assertForbidden(); // Do not reveal file presence to nonparticipants.
        $this->postJson("/api/v1/quests/$otherQuest->id/attempt")->assertOk();
        $this->getJson($url)->assertForbidden();

        $attempt = $this->postJson("/api/v1/quests/$quest->id/attempt")->assertOk()->json('data.id');
        $this->get($url)->assertOk()->assertHeaderContains('Cache-Control', 'no-store');
        $this->getJson($missingUrl)->assertNotFound();
        $this->postJson("/api/v1/attempts/$attempt/finish")->assertOk();
        $this->get($url)->assertOk();

        $this->actingAs($stranger)->getJson($url)->assertForbidden();
        $this->getJson($missingUrl)->assertForbidden();
    }

    public function test_catalog_and_history_collections_use_current_user_not_query_supplied_owner(): void
    {
        $first = User::factory()->create(['name' => 'First']);
        $second = User::factory()->create(['name' => 'Second']);
        $myQuest = $this->quest($first, 'First quest');
        $otherQuest = $this->quest($second, 'Second quest');
        $mine = $this->attempt($first, $otherQuest);
        $theirs = $this->attempt($second, $otherQuest);
        $theirs->update(['finished_at' => now(), 'score' => 10, 'rating' => 5, 'review' => 'Private review']);

        $this->actingAs($first);
        $this->getJson('/api/v1/quests')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/quests?mine=1&owner_id=$second->id")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $myQuest->id);
        $this->getJson("/api/v1/me/attempts?user_id=$second->id")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id);
        $this->getJson("/api/v1/attempts/$theirs->id")->assertForbidden();
        $this->getJson("/api/v1/quests/$otherQuest->id")->assertOk()
            ->assertJsonPath('data.rating', 5)->assertJsonMissingPath('data.tasks')
            ->assertJsonMissingPath('data.review')->assertJsonMissingPath('data.email');
    }

    public function test_profile_and_avatar_are_bound_to_current_session_not_request_ids_or_paths(): void
    {
        Storage::fake('local');
        $first = User::factory()->create(['name' => 'First', 'avatar_path' => 'avatars/first.png']);
        $second = User::factory()->create(['name' => 'Second', 'avatar_path' => 'avatars/second.png']);
        $firstBytes = UploadedFile::fake()->image('first.png', 10, 10)->get();
        $secondBytes = UploadedFile::fake()->image('second.png', 20, 20)->get();
        Storage::disk('local')->put($first->avatar_path, $firstBytes);
        Storage::disk('local')->put($second->avatar_path, $secondBytes);

        $this->actingAs($first)->getJson("/api/v1/me?user_id=$second->id")->assertOk()
            ->assertJsonPath('data.id', $first->id)->assertJsonPath('data.email', $first->email);
        $file = $this->get("/api/v1/me/avatar?user_id=$second->id&avatar_path=avatars/second.png")->assertOk();
        $this->assertSame($firstBytes, file_get_contents($file->baseResponse->getFile()->getPathname()));
        $this->postJson('/api/v1/me', [
            'name' => 'Updated', 'id' => $second->id, 'user_id' => $second->id,
            'email' => 'forged@example.com', 'avatar_path' => $second->avatar_path, 'password' => 'forged',
        ])->assertOk()->assertJsonPath('data.id', $first->id);
        $this->assertSame('Updated', $first->fresh()->name);
        $this->assertSame($first->email, $first->fresh()->email);
        $this->assertSame($first->avatar_path, $first->fresh()->avatar_path);
        $this->assertSame($first->password, $first->fresh()->password);
        $this->assertSame('Second', $second->fresh()->name);
        $this->getJson("/api/v1/users/$second->id")->assertNotFound();
    }

    public function test_policies_deny_guests_and_undefined_abilities_and_gate_solutions_on_completion(): void
    {
        $author = User::factory()->create();
        $player = User::factory()->create();
        $quest = $this->quest($author);
        $attempt = $this->attempt($player, $quest);

        $this->assertTrue(Gate::forUser($player)->allows('view', $quest));
        $this->assertFalse(Gate::forUser(null)->allows('view', $quest));
        $this->assertFalse(Gate::forUser($author)->allows('delete', $quest));
        $this->assertFalse(Gate::forUser($player)->allows('viewSolution', $attempt));
        $attempt->update(['finished_at' => now(), 'score' => 10]);
        $this->assertTrue(Gate::forUser($player)->allows('viewSolution', $attempt));
        $this->assertFalse(Gate::forUser($author)->allows('viewSolution', $attempt));
    }

    public function test_private_resource_itself_rejects_a_foreign_viewer_even_without_route_middleware(): void
    {
        $author = User::factory()->create();
        $player = User::factory()->create();
        $quest = $this->quest($author);
        $attempt = $this->attempt($player, $quest);
        $attempt->update(['finished_at' => now(), 'score' => 10]);
        $request = Request::create('/internal');
        $request->setUserResolver(fn () => $author);

        $this->expectException(AuthorizationException::class);
        (new AttemptResource($attempt))->toArray($request);
    }
}
