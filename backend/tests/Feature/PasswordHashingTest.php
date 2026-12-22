<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordHashingTest extends TestCase
{
    use RefreshDatabase;

    private function userWithStoredHash(string $hash): User
    {
        // Simulate an existing row written before migration, not a new registration.
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['password' => $hash]);

        return $user->fresh();
    }

    private function login(User $user, string $password)
    {
        return $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => $password]);
    }

    public function test_new_registrations_use_argon2id_with_expected_parameters_and_unique_salts(): void
    {
        $data = ['name' => 'Player', 'password' => 'A sufficiently long passphrase'];
        $this->postJson('/api/v1/register', $data + ['email' => 'first@example.com'])
            ->assertCreated()->assertJsonMissingPath('data.password');
        $first = User::where('email', 'first@example.com')->firstOrFail()->password;
        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->postJson('/api/v1/register', $data + ['email' => 'second@example.com'])
            ->assertCreated();
        $second = User::where('email', 'second@example.com')->firstOrFail()->password;

        $info = password_get_info($first);
        $this->assertSame('argon2id', $info['algoName']);
        $this->assertGreaterThanOrEqual(19456, $info['options']['memory_cost']);
        $this->assertGreaterThanOrEqual(2, $info['options']['time_cost']);
        $this->assertGreaterThanOrEqual(1, $info['options']['threads']);
        $this->assertNotSame($first, $second);
        $this->assertNotSame($data['password'], $first);
        $this->assertTrue(Hash::check($data['password'], $first));
        $this->assertTrue(Hash::check($data['password'], $second));
        $this->assertFalse(Hash::needsRehash($first));
    }

    public function test_new_registration_requires_fifteen_characters(): void
    {
        $data = ['name' => 'Player', 'email' => 'player@example.com'];
        $this->postJson('/api/v1/register', $data + ['password' => str_repeat('a', 14)])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertDatabaseCount('users', 0);
        $this->postJson('/api/v1/register', $data + ['password' => str_repeat('ї', 15)])
            ->assertCreated();
    }

    public function test_argon2id_distinguishes_passwords_with_identical_first_72_bytes(): void
    {
        $prefix = str_repeat('a', 72);
        $password = $prefix.'correct suffix';
        $this->postJson('/api/v1/register', [
            'name' => 'Player', 'email' => 'player@example.com', 'password' => $password,
        ])->assertCreated();
        $user = User::firstOrFail();
        $this->postJson('/api/v1/logout')->assertNoContent();

        $this->login($user, $prefix.'different suffix')->assertUnprocessable();
        $this->assertGuest();
        $this->assertSame($user->password, $user->fresh()->password);
        $this->login($user, $password)->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_legacy_bcrypt_hash_is_migrated_only_after_successful_login(): void
    {
        $password = 'Legacy8!';
        $oldHash = Hash::driver('bcrypt')->make($password);
        $user = $this->userWithStoredHash($oldHash);
        $this->assertSame('bcrypt', password_get_info($oldHash)['algoName']);

        $this->login($user, 'wrong password')->assertUnprocessable();
        $this->assertGuest();
        $this->assertSame($oldHash, $user->fresh()->password);

        $this->login($user, $password)->assertOk()->assertJsonMissingPath('data.password');
        $this->assertAuthenticatedAs($user);
        $newHash = $user->fresh()->password;
        $this->assertNotSame($oldHash, $newHash);
        $this->assertSame('argon2id', password_get_info($newHash)['algoName']);
        $this->assertTrue(Hash::check($password, $newHash));
        $this->assertFalse(Hash::needsRehash($newHash));

        $this->postJson('/api/v1/logout')->assertNoContent();
        $this->login($user, $password)->assertOk();
        $this->assertSame($newHash, $user->fresh()->password);
    }

    public function test_legacy_bcrypt_rejects_overlong_password_even_when_prefix_matches(): void
    {
        $password = str_repeat('ї', 36); // Exactly 72 UTF-8 bytes.
        $oldHash = Hash::driver('bcrypt')->make($password);
        $user = $this->userWithStoredHash($oldHash);

        $this->login($user, $password.'extra')->assertUnprocessable();
        $this->assertGuest();
        $this->assertSame($oldHash, $user->fresh()->password);

        $this->login($user, $password)->assertOk();
        $this->assertSame('argon2id', password_get_info($user->fresh()->password)['algoName']);
    }

    public function test_unsupported_or_malformed_hashes_fail_closed(): void
    {
        $password = 'A sufficiently long passphrase';
        $unsupported = password_hash($password, PASSWORD_ARGON2I, ['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1]);
        foreach ([$unsupported, 'not-a-hash'] as $hash) {
            $user = $this->userWithStoredHash($hash);
            $this->login($user, $password)->assertUnprocessable();
            $this->assertGuest();
            $this->assertSame($hash, $user->fresh()->password);
        }
    }

    public function test_lower_argon2id_work_factor_is_upgraded_after_valid_login(): void
    {
        $password = 'A sufficiently long passphrase';
        $oldHash = password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1]);
        $user = $this->userWithStoredHash($oldHash);
        $this->assertTrue(Hash::needsRehash($oldHash));

        $this->login($user, 'wrong password')->assertUnprocessable();
        $this->assertSame($oldHash, $user->fresh()->password);
        $this->login($user, $password)->assertOk();
        $newHash = $user->fresh()->password;
        $this->assertNotSame($oldHash, $newHash);
        $this->assertFalse(Hash::needsRehash($newHash));
        $this->assertTrue(Hash::check($password, $newHash));
    }

    public function test_bcrypt_compatibility_can_be_disabled_without_breaking_argon2id_login(): void
    {
        $password = 'A sufficiently long passphrase';
        $legacyHash = Hash::driver('bcrypt')->make($password);
        $legacyUser = $this->userWithStoredHash($legacyHash);
        $newUser = $this->userWithStoredHash(Hash::make($password));

        config(['hashing.allow_legacy_bcrypt' => false]);
        Hash::forgetDrivers();

        $this->login($legacyUser, $password)->assertUnprocessable();
        $this->assertGuest();
        $this->assertSame($legacyHash, $legacyUser->fresh()->password);
        $this->login($newUser, $password)->assertOk();
        $this->assertAuthenticatedAs($newUser);
    }
}
