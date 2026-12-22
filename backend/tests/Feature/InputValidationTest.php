<?php

namespace Tests\Feature;

use App\Models\Quest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class InputValidationTest extends TestCase
{
    use RefreshDatabase;

    private function draft(): array
    {
        return [
            'title' => 'Security quest', 'description' => 'A test quest', 'time_limit_seconds' => 60,
            'tasks' => [
                ['title' => 'Choose', 'question' => 'Pick A', 'answer_type' => 'choice', 'options' => ['A', 'B'], 'solution' => ['value' => 'A']],
                ['title' => 'Text', 'question' => 'Say hello', 'answer_type' => 'text', 'solution' => ['value' => 'hello']],
                ['title' => 'Boolean', 'question' => 'Is 1 = 2?', 'answer_type' => 'boolean', 'solution' => ['value' => false]],
            ],
        ];
    }

    private function registration(): array
    {
        return ['name' => 'Player', 'email' => 'player@example.com', 'password' => 'StrongPassword123'];
    }

    public function test_malformed_email_is_rejected_without_creating_user(): void
    {
        foreach ([['not-an-email'], 123, null] as $email) {
            $this->postJson('/api/v1/register', array_replace($this->registration(), ['email' => $email]))
                ->assertUnprocessable()->assertJsonValidationErrors('email');
        }
        $this->postJson('/api/v1/login', ['email' => ['wrong'], 'password' => 'StrongPassword123'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_bcrypt_password_length_is_checked_in_bytes_and_null_bytes_are_rejected(): void
    {
        foreach ([str_repeat('a', 73), str_repeat('ї', 37), "Strong\0Password"] as $password) {
            $this->postJson('/api/v1/register', array_replace($this->registration(), ['password' => $password]))
                ->assertUnprocessable()->assertJsonValidationErrors('password');
        }
        $this->assertDatabaseCount('users', 0);
        $password = str_repeat('ї', 36);
        $this->postJson('/api/v1/register', array_replace($this->registration(), ['password' => $password]))
            ->assertCreated();
        $this->assertTrue(Hash::check($password, User::firstOrFail()->password));
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->postJson('/api/v1/login', ['email' => 'PLAYER@example.com', 'password' => $password.'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/login', ['email' => 'PLAYER@example.com', 'password' => $password])->assertOk();
    }

    public function test_hash_shaped_password_is_hashed_as_plaintext_and_profile_fields_are_allowlisted(): void
    {
        $password = Hash::make('different-password');
        $this->postJson('/api/v1/register', array_replace($this->registration(), [
            'password' => $password, 'id' => 9999, 'avatar_path' => 'forged/path',
        ]))->assertCreated()->assertJsonMissingPath('data.password');
        $user = User::firstOrFail();
        $this->assertNotSame(9999, $user->id);
        $this->assertNull($user->avatar_path);
        $this->assertNotSame($password, $user->password);
        $this->assertTrue(Hash::check($password, $user->password));

        $this->postJson('/api/v1/me', ['name' => "Valid\0Name"])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/me', ['name' => 'Updated', 'email' => 'other@example.com', 'avatar_path' => 'forged/path'])->assertOk();
        $this->assertSame('player@example.com', $user->fresh()->email);
        $this->assertNull($user->fresh()->avatar_path);
    }

    public function test_quest_payload_rejects_invalid_nested_shapes_atomically(): void
    {
        $this->actingAs(User::factory()->create());
        $cases = [
            ['tasks.0', fn ($draft) => array_replace_recursive($draft, ['tasks' => [['owner_id' => 999]]])],
            ['tasks.0.solution', fn ($draft) => array_replace_recursive($draft, ['tasks' => [['solution' => ['is_correct' => true]]]])],
            ['tasks.0.solution', fn ($draft) => array_replace_recursive($draft, ['tasks' => [['solution' => ['x1' => 0.1]]]])],
            ['tasks.0.solution', fn ($draft) => array_replace_recursive($draft, ['tasks' => [['options' => ['A', 'A']]]])],
            ['tasks.0.solution', fn ($draft) => array_replace_recursive($draft, ['tasks' => [['solution' => ['value' => ['A']]]]])],
            ['tasks.1.options', fn ($draft) => array_replace_recursive($draft, ['tasks' => [1 => ['options' => ['A', 'B']]]])],
            ['tasks.1.solution', fn ($draft) => array_replace_recursive($draft, ['tasks' => [1 => ['solution' => ['value' => str_repeat('a', 1001)]]]])],
            ['tasks.0.answer_type', fn ($draft) => array_replace_recursive($draft, ['tasks' => [['answer_type' => ['choice']]]])],
            ['tasks.0.question', fn ($draft) => array_replace_recursive($draft, ['tasks' => [['question' => "Hello\0world"]]])],
            ['tasks', fn ($draft) => array_replace($draft, ['tasks' => array_fill(0, 31, $draft['tasks'][0])])],
            ['time_limit_seconds', fn ($draft) => array_replace($draft, ['time_limit_seconds' => 86401])],
        ];
        foreach ($cases as [$field, $mutate]) {
            $this->postJson('/api/v1/quests', $mutate($this->draft()))
                ->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->assertDatabaseCount('quests', 0);
            $this->assertDatabaseCount('tasks', 0);
        }
    }

    public function test_search_and_pagination_are_validated_and_query_values_remain_data(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($user);
        $draft = $this->draft();
        $draft['owner_id'] = $other->id;
        $draft['description'] = '<script>alert("text")</script>';
        $quest = $this->postJson('/api/v1/quests', $draft)->assertCreated()->json('data.id');
        $this->assertSame($user->id, Quest::findOrFail($quest)->owner_id);
        $this->assertSame($draft['description'], Quest::findOrFail($quest)->description);
        foreach (['page[]=1', 'page=0', 'page=10001', 'page=99999999999999999999'] as $query) {
            $this->getJson('/api/v1/quests?'.$query)->assertUnprocessable()->assertJsonValidationErrors('page');
            $this->getJson('/api/v1/me/attempts?'.$query)->assertUnprocessable()->assertJsonValidationErrors('page');
        }
        $this->getJson('/api/v1/quests?sort[]=title')->assertUnprocessable()->assertJsonValidationErrors('sort');
        $this->getJson('/api/v1/quests?search[]=Security')->assertUnprocessable()->assertJsonValidationErrors('search');
        $this->getJson('/api/v1/quests?search='.urlencode("' OR '1'='1"))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/quests?search=Security&sort=title&page=1')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_invalid_answers_and_reviews_do_not_mutate_attempt(): void
    {
        $player = User::factory()->create();
        $this->actingAs($player);
        $quest = $this->postJson('/api/v1/quests', $this->draft())->assertCreated()->json('data.id');
        $data = $this->postJson("/api/v1/quests/$quest/attempt")->assertOk()->json('data');
        $attempt = $data['id'];
        $task = $data['tasks'][1]['id'];
        $booleanTask = $data['tasks'][2]['id'];
        foreach ([[], ['value' => null], ['value' => 42], ['value' => ['hello']], ['value' => str_repeat('x', 1001)],
            ['value' => ['x' => 0.2, 'y' => 0.3, 'extra' => true]], ['value' => ['x' => '0.2', 'y' => 0.3]],
            ['value' => ['x' => -0.1, 'y' => 0.5]], ['value' => ['x' => 0.5]], ['value' => "hello\0world"]] as $payload) {
            $this->putJson("/api/v1/attempts/$attempt/answers/$task", $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('value');
        }
        $this->assertDatabaseCount('answers', 0);
        $this->putJson("/api/v1/attempts/$attempt/answers/$booleanTask", ['value' => false, 'is_correct' => false])->assertOk();
        $this->assertDatabaseHas('answers', ['task_id' => $booleanTask, 'is_correct' => true]);
        $this->putJson("/api/v1/attempts/$attempt/answers/$task", ['value' => 'hello'])->assertOk();
        $this->postJson("/api/v1/attempts/$attempt/finish")->assertOk();
        foreach ([true, '4', 4.5, 0, 6, [4]] as $rating) {
            $this->putJson("/api/v1/attempts/$attempt/review", ['rating' => $rating])
                ->assertUnprocessable()->assertJsonValidationErrors('rating');
        }
        $this->putJson("/api/v1/attempts/$attempt/review", ['rating' => 4, 'review' => str_repeat('x', 1001)])
            ->assertUnprocessable()->assertJsonValidationErrors('review');
        $this->assertDatabaseHas('attempts', ['id' => $attempt, 'rating' => null, 'review' => null]);
        $this->putJson("/api/v1/attempts/$attempt/review", ['rating' => 4, 'review' => 'Good'])->assertOk();
    }

    public function test_route_ids_outside_supported_range_are_rejected(): void
    {
        $this->actingAs(User::factory()->create());
        $quest = $this->postJson('/api/v1/quests', $this->draft())->assertCreated()->json('data.id');
        $attempt = $this->postJson("/api/v1/quests/$quest/attempt")->assertOk()->json('data.id');
        foreach (['0', '-1', '99999999999999999999999'] as $invalid) {
            $this->getJson("/api/v1/quests/$invalid")->assertNotFound();
            $this->getJson("/api/v1/attempts/$invalid")->assertNotFound();
            $this->getJson("/api/v1/tasks/$invalid/media")->assertNotFound();
            $this->putJson("/api/v1/attempts/$attempt/answers/$invalid", ['value' => 'A'])->assertNotFound();
        }
        $this->assertDatabaseCount('answers', 0);
    }

    public function test_foreign_attempt_is_forbidden_even_when_payload_is_invalid(): void
    {
        $this->actingAs(User::factory()->create());
        $quest = $this->postJson('/api/v1/quests', $this->draft())->assertCreated()->json('data.id');
        $data = $this->postJson("/api/v1/quests/$quest/attempt")->assertOk()->json('data');
        $attempt = $data['id'];
        $task = $data['tasks'][0]['id'];
        $this->actingAs(User::factory()->create());
        $this->putJson("/api/v1/attempts/$attempt/answers/$task", ['value' => ['invalid']])->assertForbidden();
        $this->putJson("/api/v1/attempts/$attempt/review", ['rating' => 999])->assertForbidden();
        $this->assertDatabaseCount('answers', 0);
    }
}
