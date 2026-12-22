<?php

namespace Tests\Feature;

use App\Models\User;
use App\Security\AuthenticatedSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Concerns\InteractsWithBrowserSession;
use Tests\TestCase;

class SessionSecurityTest extends TestCase
{
    use RefreshDatabase, InteractsWithBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();

        // Exercise persistent, encrypted session rows and real database session locks.
        config([
            'session.driver' => 'database',
            'session.block_store' => 'database',
            'session.lifetime' => 120,
            'session.absolute_lifetime' => 720,
            'session.lottery' => [0, 100],
            'session.secure' => false,
        ]);
    }

    private function login(User $user, ?Cookie $cookie = null): TestResponse
    {
        return $this->browser($cookie)->postJson('/api/v1/login', [
            'email' => $user->email, 'password' => 'password',
        ])->assertOk();
    }

    public function test_login_and_logout_rotate_ids_and_replayed_old_cookies_cannot_authenticate(): void
    {
        $user = User::factory()->create();
        $anonymous = $this->browser()->getJson('/api/v1/csrf')->assertOk();
        $anonymousCookie = $this->wireCookie($anonymous);
        $anonymousId = $this->sessionId($anonymous);
        $this->assertDatabaseHas('sessions', ['id' => $anonymousId, 'user_id' => null]);

        $loggedIn = $this->login($user, $anonymousCookie);
        $authCookie = $this->wireCookie($loggedIn);
        $authId = $this->sessionId($loggedIn);
        $this->assertNotSame($anonymousId, $authId);
        $this->assertDatabaseMissing('sessions', ['id' => $anonymousId]);
        $this->assertDatabaseHas('sessions', ['id' => $authId, 'user_id' => $user->id]);

        $this->browser($anonymousCookie)->getJson('/api/v1/me')->assertUnauthorized();
        $this->browser($authCookie)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);

        $loggedOut = $this->browser($authCookie)->postJson('/api/v1/logout')->assertNoContent();
        $logoutCookie = $this->wireCookie($loggedOut);
        $logoutId = $this->sessionId($loggedOut);
        $this->assertNotSame($authId, $logoutId);
        $this->assertDatabaseMissing('sessions', ['id' => $authId]);
        $this->browser($authCookie)->getJson('/api/v1/me')->assertUnauthorized();
        $this->browser($logoutCookie)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_registration_rotates_a_preexisting_anonymous_session(): void
    {
        $before = $this->browser()->getJson('/api/v1/csrf')->assertOk();
        $oldId = $this->sessionId($before);
        $oldCookie = $this->wireCookie($before);
        $after = $this->browser($oldCookie)->postJson('/api/v1/register', [
            'name' => 'Player', 'email' => 'new@example.com', 'password' => 'A sufficiently long passphrase',
        ])->assertCreated();
        $this->assertNotSame($oldId, $this->sessionId($after));
        $this->assertDatabaseMissing('sessions', ['id' => $oldId]);
        $this->browser($oldCookie)->getJson('/api/v1/me')->assertUnauthorized();
        $this->browser($this->wireCookie($after))->getJson('/api/v1/me')->assertOk();
    }

    public function test_idle_timeout_is_enforced_by_persistent_store(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $login = $this->login($user);
        $cookie = $this->wireCookie($login);

        $this->travel(121)->minutes();

        // Force a replay even though a browser may already have expired its cookie.
        $this->browser($cookie)->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_absolute_timeout_is_enforced_even_with_continuous_activity(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $login = $this->login($user);
        $authId = $this->sessionId($login);
        $cookie = $this->wireCookie($login);

        // Six requests just inside the 120-minute idle timeout: 714 minutes total.
        for ($i = 0; $i < 6; $i++) {
            $this->travel(119)->minutes();
            $this->browser($cookie)->getJson('/api/v1/me')->assertOk();
        }
        $this->travel(6)->minutes(); // Exactly 12 hours after authentication.
        $response = $this->browser($cookie)->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertNotSame($authId, $this->sessionId($response));
        $this->assertDatabaseMissing('sessions', ['id' => $authId]);
        $this->browser($cookie)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_csrf_refresh_invalidates_expired_authenticated_session_but_returns_guest_token(): void
    {
        $this->freezeTime();
        config(['session.absolute_lifetime' => 1]); // Short absolute timeout, independent of idle.
        $user = User::factory()->create();
        $login = $this->login($user);
        $id = $this->sessionId($login);
        $cookie = $this->wireCookie($login);
        $this->travel(1)->minutes();

        $refresh = $this->browser($cookie)->getJson('/api/v1/csrf')->assertOk()
            ->assertJsonStructure(['token']);
        $this->assertNotSame($id, $this->sessionId($refresh));
        $this->assertDatabaseMissing('sessions', ['id' => $id]);
        $this->browser($cookie)->getJson('/api/v1/me')->assertUnauthorized();
        $this->login($user, $this->wireCookie($refresh))->assertOk();
    }

    public function test_session_payload_is_encrypted_and_missing_login_marker_fails_closed(): void
    {
        $user = User::factory()->create();
        $login = $this->login($user);
        $id = $this->sessionId($login);
        $cookie = $this->wireCookie($login);
        $row = DB::table('sessions')->where('id', $id)->first();
        $this->assertNotNull($row);

        $encrypted = base64_decode($row->payload, true);
        $this->assertIsString($encrypted);
        $serialized = Crypt::decrypt($encrypted);
        $this->assertIsString($serialized);
        $this->assertNotSame($serialized, $encrypted);
        $data = unserialize($serialized, ['allowed_classes' => false]);
        $this->assertTrue(Arr::has($data, AuthenticatedSession::STARTED_AT));
        $this->assertIsInt(Arr::get($data, AuthenticatedSession::STARTED_AT));

        // Simulate an authenticated row created before the absolute timeout policy.
        Arr::forget($data, AuthenticatedSession::STARTED_AT);
        DB::table('sessions')->where('id', $id)->update([
            'payload' => base64_encode(Crypt::encrypt(serialize($data))),
        ]);
        $this->browser($cookie)->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertDatabaseMissing('sessions', ['id' => $id]);
    }

    public function test_session_cookie_is_http_only_host_only_lax_and_secure_when_enabled(): void
    {
        $response = $this->browser()->getJson('/api/v1/csrf')->assertOk();
        $cookie = $this->wireCookie($response);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertFalse($cookie->isSecure()); // Local HTTP is intentionally supported.
        $this->assertSame('/', $cookie->getPath());
        $this->assertEmpty($cookie->getDomain());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertNotSame($this->sessionId($response), $cookie->getValue());

        config(['session.secure' => true, 'session.cookie' => '__Host-virtual-quests-session']);
        $response = $this->browser()->getJson('https://localhost/api/v1/csrf')->assertOk();
        $cookie = $this->wireCookie($response);
        $this->assertSame('__Host-virtual-quests-session', $cookie->getName());
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/', $cookie->getPath());
        $this->assertEmpty($cookie->getDomain());
        $this->assertSame('lax', $cookie->getSameSite());
    }

    public function test_api_responses_are_not_cacheable_and_session_cookie_tampering_fails(): void
    {
        $user = User::factory()->create();
        $login = $this->login($user)->assertHeaderContains('Cache-Control', 'no-store');
        $cookie = $this->wireCookie($login);
        $this->browser($cookie)->getJson('/api/v1/me')->assertOk()
            ->assertHeaderContains('Cache-Control', 'no-store');
        $this->browser($cookie)->getJson('/api/v1/quests')->assertOk()
            ->assertHeaderContains('Cache-Control', 'no-store');

        $value = $cookie->getValue();
        $value[0] = $value[0] === 'a' ? 'b' : 'a';
        $this->browser()->withUnencryptedCookie($cookie->getName(), $value)
            ->getJson('/api/v1/me')->assertUnauthorized()->assertHeaderContains('Cache-Control', 'no-store');
    }

    public function test_session_lock_contention_returns_retryable_response(): void
    {
        $response = $this->browser()->getJson('/api/v1/csrf')->assertOk();
        $id = $this->sessionId($response);
        $cookie = $this->wireCookie($response);
        $lock = Cache::store('database')->lock('session:'.$id, 120);
        $this->assertTrue($lock->get());
        config(['session.block_wait_seconds' => 0]);

        try {
            $this->browser($cookie)->getJson('/api/v1/csrf')->assertStatus(503)
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeaderContains('Content-Security-Policy', "frame-ancestors 'none'")
                ->assertHeader('Retry-After', '1')
                ->assertHeaderContains('Cache-Control', 'no-store');
        } finally {
            $lock->release();
        }

        $this->browser($cookie)->getJson('/api/v1/csrf')->assertOk();
    }
}
