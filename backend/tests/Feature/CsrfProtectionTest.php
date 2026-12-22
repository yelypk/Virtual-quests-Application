<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateSpaCsrfToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Concerns\InteractsWithBrowserSession;
use Tests\TestCase;

// Laravel's built-in middleware normally skips verification in PHPUnit.
// Override only that skip, never the token extraction or comparison logic.
class EnforcedSpaCsrfToken extends ValidateSpaCsrfToken
{
    protected function runningUnitTests()
    {
        return false;
    }
}

class CsrfProtectionTest extends TestCase
{
    use RefreshDatabase, InteractsWithBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(ValidateSpaCsrfToken::class, EnforcedSpaCsrfToken::class);
        config([
            'session.driver' => 'database',
            'session.block_store' => 'database',
            'session.lottery' => [0, 100],
            'session.secure' => false,
        ]);
    }

    private function token(?Cookie $cookie = null): TestResponse
    {
        return $this->browser($cookie)->getJson('/api/v1/csrf')
            ->assertOk()
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonStructure(['token'])
            ->assertCookieMissing('XSRF-TOKEN');
    }

    private function rejected(TestResponse $response): void
    {
        $response->assertStatus(419)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeaderContains('Content-Security-Policy', "frame-ancestors 'none'")
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertExactJson(['message' => 'CSRF token mismatch. Request a new token and try again.']);
    }

    /** @return array{Cookie, string} */
    private function authenticated(User $user): array
    {
        $guest = $this->token();
        $login = $this->browser($this->wireCookie($guest))->postJson('/api/v1/login', [
            'email' => $user->email, 'password' => 'password',
        ], ['X-CSRF-TOKEN' => $guest->json('token')])->assertOk();

        $context = $this->token($this->wireCookie($login));

        return [$this->wireCookie($context), $context->json('token')];
    }

    public function test_registration_requires_a_token_bound_to_guest_session_and_rotates_it(): void
    {
        $registration = [
            'name' => 'Player', 'email' => 'new@example.com', 'password' => 'A sufficiently long passphrase',
        ];
        $this->rejected($this->browser()->postJson('/api/v1/register', $registration));
        $guest = $this->token();
        $cookie = $this->wireCookie($guest);
        $token = $guest->json('token');
        $this->assertIsString($token);
        $this->assertNotEmpty($token);
        $this->rejected($this->browser()->postJson('/api/v1/register', $registration, ['X-CSRF-TOKEN' => $token]));
        $this->rejected($this->browser($cookie)->postJson('/api/v1/register', $registration, ['X-CSRF-TOKEN' => 'wrong']));
        $this->assertDatabaseCount('users', 0);

        $registered = $this->browser($cookie)->postJson('/api/v1/register', $registration, [
            'X-CSRF-TOKEN' => $token, 'Sec-Fetch-Site' => 'same-origin',
        ])->assertCreated();
        $authCookie = $this->wireCookie($registered);
        $newToken = $this->token($authCookie)->json('token');
        $this->assertNotSame($token, $newToken);
        $this->rejected($this->browser($authCookie)->postJson('/api/v1/me', ['name' => 'Wrong'], [
            'X-CSRF-TOKEN' => $token,
        ]));
        $this->browser($authCookie)->postJson('/api/v1/me', ['name' => 'Updated'], [
            'X-CSRF-TOKEN' => $newToken,
        ])->assertOk();
        $this->assertDatabaseHas('users', ['email' => 'new@example.com', 'name' => 'Updated']);
    }

    public function test_login_rejects_other_session_token_and_accepts_own_token(): void
    {
        $user = User::factory()->create();
        $first = $this->token();
        $second = $this->token();
        $cookie = $this->wireCookie($first);
        $credentials = ['email' => $user->email, 'password' => 'password'];

        $this->assertNotSame($first->json('token'), $second->json('token'));
        $this->rejected($this->browser($cookie)->postJson('/api/v1/login', $credentials));
        $this->rejected($this->browser($cookie)->postJson('/api/v1/login', $credentials, [
            'X-CSRF-TOKEN' => $second->json('token'),
        ]));
        $this->assertGuest();

        $login = $this->browser($cookie)->postJson('/api/v1/login', $credentials, [
            'X-CSRF-TOKEN' => $first->json('token'),
        ])->assertOk();
        $authCookie = $this->wireCookie($login);
        $this->browser($authCookie)->getJson('/api/v1/me')->assertOk();
        $newToken = $this->token($authCookie)->json('token');
        $this->assertNotSame($first->json('token'), $newToken);
    }

    public function test_logout_requires_token_and_invalidates_old_token(): void
    {
        $user = User::factory()->create();
        [$cookie, $token] = $this->authenticated($user);

        $this->rejected($this->browser($cookie)->postJson('/api/v1/logout'));
        $this->rejected($this->browser($cookie)->postJson('/api/v1/logout', [], ['X-CSRF-TOKEN' => 'wrong']));
        $this->browser($cookie)->getJson('/api/v1/me')->assertOk();

        $logout = $this->browser($cookie)->postJson('/api/v1/logout', [], ['X-CSRF-TOKEN' => $token])->assertNoContent();
        $guestCookie = $this->wireCookie($logout);
        $this->browser($cookie)->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertNotSame($token, $this->token($guestCookie)->json('token'));
        $this->rejected($this->browser($guestCookie)->postJson('/api/v1/login', [
            'email' => $user->email, 'password' => 'password',
        ], ['X-CSRF-TOKEN' => $token]));
    }

    public function test_api_accepts_only_x_csrf_token_header_not_body_query_or_legacy_header(): void
    {
        $user = User::factory()->create(['name' => 'Original']);
        [$cookie, $token] = $this->authenticated($user);

        $this->rejected($this->browser($cookie)->postJson('/api/v1/me', ['name' => 'Changed', '_token' => $token]));
        $this->rejected($this->browser($cookie)->postJson('/api/v1/me?_token='.urlencode($token), ['name' => 'Changed']));
        $this->rejected($this->browser($cookie)->postJson('/api/v1/me', ['name' => 'Changed'], ['X-XSRF-TOKEN' => $token]));
        $this->assertSame('Original', $user->fresh()->name);

        $this->browser($cookie)->postJson('/api/v1/me', ['name' => 'Changed'], ['X-CSRF-TOKEN' => $token])->assertOk();
        $this->assertSame('Changed', $user->fresh()->name);
    }

    public function test_json_quest_and_attempt_mutations_require_token_without_changing_database(): void
    {
        $user = User::factory()->create();
        [$cookie, $token] = $this->authenticated($user);
        $headers = ['X-CSRF-TOKEN' => $token];
        $draft = [
            'title' => 'Quest', 'description' => 'Find the answer', 'time_limit_seconds' => 60,
            'tasks' => [['title' => 'Task', 'question' => 'Pick A', 'answer_type' => 'choice',
                'options' => ['A', 'B'], 'solution' => ['value' => 'A']]],
        ];

        $this->rejected($this->browser($cookie)->postJson('/api/v1/quests', $draft));
        $this->assertDatabaseCount('quests', 0);
        $quest = $this->browser($cookie)->postJson('/api/v1/quests', $draft, $headers)->assertCreated()->json('data.id');
        $this->rejected($this->browser($cookie)->postJson("/api/v1/quests/$quest/attempt"));
        $this->assertDatabaseCount('attempts', 0);
        $attempt = $this->browser($cookie)->postJson("/api/v1/quests/$quest/attempt", [], $headers)->assertOk()->json('data');
        $attemptId = $attempt['id'];
        $taskId = $attempt['tasks'][0]['id'];

        $this->rejected($this->browser($cookie)->putJson("/api/v1/attempts/$attemptId/answers/$taskId", ['value' => 'A']));
        $this->assertDatabaseCount('answers', 0);
        $this->browser($cookie)->putJson("/api/v1/attempts/$attemptId/answers/$taskId", ['value' => 'A'], $headers)->assertOk();
        $this->rejected($this->browser($cookie)->postJson("/api/v1/attempts/$attemptId/finish"));
        $this->assertDatabaseHas('attempts', ['id' => $attemptId, 'finished_at' => null]);
        $this->browser($cookie)->postJson("/api/v1/attempts/$attemptId/finish", [], $headers)->assertOk();
        $this->rejected($this->browser($cookie)->putJson("/api/v1/attempts/$attemptId/review", ['rating' => 5]));
        $this->assertDatabaseHas('attempts', ['id' => $attemptId, 'rating' => null]);
        $this->browser($cookie)->putJson("/api/v1/attempts/$attemptId/review", ['rating' => 5], $headers)->assertOk();
        $this->assertDatabaseHas('attempts', ['id' => $attemptId, 'rating' => 5]);
    }

    public function test_multipart_profile_upload_is_rejected_before_storage_without_token(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['name' => 'Original']);
        [$cookie, $token] = $this->authenticated($user);
        $data = fn () => [
            'name' => 'Updated',
            'avatar' => UploadedFile::fake()->image('avatar.png', 20, 20),
        ];

        $this->rejected($this->browser($cookie)->post('/api/v1/me', $data(), ['Accept' => 'application/json']));
        $this->assertNull($user->fresh()->avatar_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->browser($cookie)->post('/api/v1/me', $data(), [
            'Accept' => 'application/json', 'X-CSRF-TOKEN' => $token,
        ])->assertOk();
        $this->assertSame('Updated', $user->fresh()->name);
        Storage::disk('local')->assertExists($user->fresh()->avatar_path);
    }

    public function test_fetch_metadata_rejects_cross_origin_api_requests_even_with_valid_token(): void
    {
        $user = User::factory()->create(['name' => 'Original']);
        [$cookie, $token] = $this->authenticated($user);

        foreach (['cross-site', 'same-site'] as $site) {
            $this->browser($cookie)->getJson('/api/v1/csrf', ['Sec-Fetch-Site' => $site])
                ->assertForbidden()->assertJsonMissingPath('token')->assertHeaderMissing('Set-Cookie');
            $this->browser($cookie)->postJson('/api/v1/me', ['name' => 'Changed'], [
                'Sec-Fetch-Site' => $site, 'X-CSRF-TOKEN' => $token,
            ])->assertForbidden()->assertHeaderContains('Cache-Control', 'no-store');
        }
        $this->assertSame('Original', $user->fresh()->name);
        $this->browser($cookie)->postJson('/api/v1/me', ['name' => 'Changed'], [
            'Sec-Fetch-Site' => 'same-origin', 'X-CSRF-TOKEN' => $token,
        ])->assertOk();
    }

    public function test_no_cors_grant_for_external_origin_even_without_fetch_metadata(): void
    {
        $headers = ['Origin' => 'https://external.example'];
        $this->browser()->getJson('/api/v1/csrf', $headers)
            ->assertOk()
            ->assertHeaderMissing('Access-Control-Allow-Origin')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');

        $this->browser()->call('OPTIONS', '/api/v1/me', [], [], [], [
            'HTTP_ORIGIN' => 'https://external.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'x-csrf-token',
        ])->assertHeaderMissing('Access-Control-Allow-Origin')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');
    }

    public function test_expired_authentication_refresh_returns_new_guest_token_and_rejects_old_token(): void
    {
        $this->freezeTime();
        config(['session.absolute_lifetime' => 1]);
        $user = User::factory()->create();
        [$cookie, $oldToken] = $this->authenticated($user);
        $this->travel(1)->minutes();

        $guest = $this->token($cookie);
        $guestCookie = $this->wireCookie($guest);
        $newToken = $guest->json('token');
        $this->assertNotSame($oldToken, $newToken);
        $this->browser($guestCookie)->getJson('/api/v1/me')->assertUnauthorized();
        $credentials = ['email' => $user->email, 'password' => 'password'];
        $this->rejected($this->browser($guestCookie)->postJson('/api/v1/login', $credentials, ['X-CSRF-TOKEN' => $oldToken]));
        $this->browser($guestCookie)->postJson('/api/v1/login', $credentials, ['X-CSRF-TOKEN' => $newToken])->assertOk();
    }
}
