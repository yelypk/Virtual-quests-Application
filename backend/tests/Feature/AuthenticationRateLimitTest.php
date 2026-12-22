<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AuthenticationRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $email, string $password, string $ip = '192.0.2.10'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/login', ['email' => $email, 'password' => $password]);
    }

    private function assertLimited(TestResponse $response, int $seconds): void
    {
        $response->assertStatus(429)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeaderContains('Content-Security-Policy', "frame-ancestors 'none'")
            ->assertHeader('Retry-After', (string) $seconds)
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('retry_after', $seconds)
            ->assertJsonPath('message', 'Too many authentication attempts. Try again later.');
    }

    public function test_pair_limit_counts_normalized_email_and_ignores_untrusted_forwarding_headers(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['email' => 'player@example.com']);

        for ($i = 1; $i <= 5; $i++) {
            // Changing case or untrusted X-Forwarded-For does not create a new budget.
            $email = $i % 2 ? 'PLAYER@example.com' : 'player@example.com';
            $this->withHeader('X-Forwarded-For', "198.51.100.$i");
            $this->login($email, 'wrong')->assertUnprocessable();
        }

        $this->assertLimited($this->login($user->email, 'password'), 60);
        $this->assertGuest();

        $this->travel(30)->seconds();
        $this->assertLimited($this->login($user->email, 'password'), 30);
        $this->travel(31)->seconds();

        // Requests received while limited must not prolong the pair window.
        $this->login($user->email, 'password')->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_account_limit_applies_across_different_ips_and_expires(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['email' => 'player@example.com']);
        $other = User::factory()->create();

        for ($i = 0; $i < 10; $i++) {
            $ip = '192.0.2.'.(20 + intdiv($i, 4));
            $this->login($user->email, 'wrong', $ip)->assertUnprocessable();
        }

        $this->assertLimited($this->login($user->email, 'password', '192.0.2.80'), 300);
        $this->assertGuest();

        // The account budget is not a permanent ban or a global login shutdown.
        $this->login($other->email, 'password', '192.0.2.80')->assertOk();
        $this->assertAuthenticatedAs($other);
        $this->postJson('/api/v1/logout')->assertNoContent();

        $this->travel(301)->seconds();
        $this->login($user->email, 'password', '192.0.2.80')->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_ip_limit_counts_malformed_requests_and_rotating_email_addresses(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();

        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
                ->postJson('/api/v1/login', ['email' => ['invalid'], 'password' => 'wrong'])
                ->assertUnprocessable();
        }
        for ($i = 0; $i < 5; $i++) {
            $this->login("unknown$i@example.com", 'wrong')->assertUnprocessable();
        }

        $this->assertLimited($this->login($user->email, 'password'), 60);
        $this->assertGuest();
        $this->login($user->email, 'password', '192.0.2.99')->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_successful_login_clears_pair_failures_but_does_not_reset_ip_budget(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();

        for ($round = 0; $round < 2; $round++) {
            for ($i = 0; $i < 4; $i++) {
                $this->login($user->email, 'wrong')->assertUnprocessable();
            }
            $this->login($user->email, 'password')->assertOk();
            $this->postJson('/api/v1/logout')->assertNoContent();
        }

        // Ten checks already consumed this IP budget, even though two succeeded.
        $this->assertLimited($this->login($user->email, 'password'), 60);
        $this->assertGuest();
    }

    public function test_successful_login_clears_account_failures_accumulated_across_ips(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();

        for ($i = 0; $i < 8; $i++) {
            $ip = '192.0.2.'.(20 + intdiv($i, 4));
            $this->login($user->email, 'wrong', $ip)->assertUnprocessable();
        }
        $this->login($user->email, 'password', '192.0.2.22')->assertOk();
        $this->postJson('/api/v1/logout')->assertNoContent();

        // A successful check clears the account-wide counter.
        for ($i = 0; $i < 4; $i++) {
            $this->login($user->email, 'wrong', '192.0.2.23')->assertUnprocessable();
        }
        $this->login($user->email, 'password', '192.0.2.23')->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_registration_has_independent_ip_budget(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/register', ['email' => ['invalid']])->assertUnprocessable();
        }
        $this->assertLimited($this->postJson('/api/v1/register', [
            'name' => 'Player', 'email' => 'new@example.com', 'password' => 'A sufficiently long passphrase',
        ]), 60);
        $this->assertDatabaseCount('users', 1);

        // Registration abuse does not consume the independent login budget.
        $this->login($user->email, 'password')->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->postJson('/api/v1/logout')->assertNoContent();

        $this->travel(61)->seconds();
        $this->postJson('/api/v1/register', [
            'name' => 'Player', 'email' => 'new@example.com', 'password' => 'A sufficiently long passphrase',
        ])->assertCreated();
        $this->assertDatabaseCount('users', 2);
    }

    public function test_unknown_and_existing_accounts_return_the_same_failure_and_throttle_bodies(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['email' => 'player@example.com']);
        $known = $this->login($user->email, 'wrong', '192.0.2.10')->assertUnprocessable();
        $unknown = $this->login('nobody@example.com', 'wrong', '192.0.2.11')->assertUnprocessable();
        $this->assertSame($known->json(), $unknown->json());

        for ($i = 0; $i < 4; $i++) {
            $this->login($user->email, 'wrong', '192.0.2.10')->assertUnprocessable();
            $this->login('nobody@example.com', 'wrong', '192.0.2.11')->assertUnprocessable();
        }
        $known = $this->login($user->email, 'wrong', '192.0.2.10');
        $unknown = $this->login('nobody@example.com', 'wrong', '192.0.2.11');
        $this->assertLimited($known, 60);
        $this->assertLimited($unknown, 60);
        $this->assertSame($known->json(), $unknown->json());
    }
}
