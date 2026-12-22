<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ResponseSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function protectedResponse(TestResponse $response): TestResponse
    {
        return $response
            ->assertHeader('Content-Security-Policy', "default-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'; sandbox")
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-XSS-Protection', '0')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()')
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertHeader('Content-Type', 'application/json');
    }

    public function test_success_and_error_responses_have_security_headers(): void
    {
        $this->protectedResponse($this->getJson('/api/v1/csrf')->assertOk());
        $this->protectedResponse($this->getJson('/api/v1/me')->assertUnauthorized());
        $this->protectedResponse($this->getJson('/api/v1/unknown')->assertNotFound());
        $this->protectedResponse($this->postJson('/api/v1/csrf')->assertStatus(405));
        $this->protectedResponse($this->getJson('/api/v1/csrf', ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden());
        $this->protectedResponse($this->postJson('/api/v1/register', [])->assertUnprocessable());

        config(['media.quest_body_bytes' => 1]);
        $this->protectedResponse($this->call('POST', '/api/v1/quests', [], [], [], ['CONTENT_LENGTH' => '100', 'HTTP_ACCEPT' => 'application/json'])->assertStatus(413));
    }

    public function test_user_content_round_trips_as_json_text_without_html_encoding(): void
    {
        $literal = '<script>console.log("text")</script>';
        $author = User::factory()->create();
        $this->actingAs($author)->postJson('/api/v1/me', ['name' => $literal])
            ->assertOk()->assertJsonPath('data.name', $literal);

        $draft = [
            'title' => $literal, 'description' => 'A & B < C',
            'time_limit_seconds' => 120,
            'tasks' => [[
                'title' => $literal, 'question' => $literal, 'answer_type' => 'choice',
                'options' => [$literal, 'Other'], 'solution' => ['value' => $literal],
            ]],
        ];
        $quest = $this->postJson('/api/v1/quests', $draft)->assertCreated()
            ->assertJsonPath('data.title', $literal)->json('data.id');
        $this->assertDatabaseHas('quests', ['id' => $quest, 'title' => $literal, 'description' => 'A & B < C']);
        $this->actingAs(User::factory()->create());
        $this->protectedResponse($this->getJson("/api/v1/quests/$quest")->assertOk()
            ->assertJsonPath('data.title', $literal)
            ->assertJsonPath('data.description', 'A & B < C')
            ->assertJsonPath('data.author', $literal));

        $attempt = $this->postJson("/api/v1/quests/$quest/attempt")->assertOk()
            ->assertJsonPath('data.tasks.0.question', $literal)
            ->assertJsonPath('data.tasks.0.options.0', $literal)->json('data');
        $id = $attempt['id'];
        $task = $attempt['tasks'][0]['id'];
        $this->putJson("/api/v1/attempts/$id/answers/$task", ['value' => $literal])->assertOk();
        $this->postJson("/api/v1/attempts/$id/finish")->assertOk()
            ->assertJsonPath('data.tasks.0.answer', $literal);
        $this->putJson("/api/v1/attempts/$id/review", ['rating' => 5, 'review' => $literal])
            ->assertOk()->assertJsonPath('data.review', $literal);
    }
}
