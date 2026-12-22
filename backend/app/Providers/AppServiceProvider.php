<?php

namespace App\Providers;

use App\Models\Attempt;
use App\Models\Quest;
use App\Models\Task;
use App\Policies\AttemptPolicy;
use App\Policies\QuestPolicy;
use App\Policies\TaskPolicy;
use App\Security\AuthenticationRateLimiter;
use App\Security\MigratingArgon2idHasher;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Client-side session storage cannot provide the required invalidation guarantees.
        $allowedDrivers = match (true) {
            $this->app->environment('testing') => ['array', 'database', 'redis', 'file'],
            $this->app->environment('local') => ['database', 'redis', 'file'],
            default => ['database', 'redis'],
        };
        if (! in_array(config('session.driver'), $allowedDrivers, true)) {
            throw new RuntimeException('A supported server-side session driver is required.');
        }

        $lockDriver = config('cache.stores.'.config('session.block_store').'.driver');
        if (! $this->app->environment('local', 'testing') && ! in_array($lockDriver, ['database', 'redis'], true)) {
            throw new RuntimeException('Production session locks require a shared database or Redis cache.');
        }

        Gate::policy(Quest::class, QuestPolicy::class);
        Gate::policy(Attempt::class, AttemptPolicy::class);
        Gate::policy(Task::class, TaskPolicy::class);

        RateLimiter::for('auth-login', AuthenticationRateLimiter::loginIpLimit(...));
        RateLimiter::for('auth-register', AuthenticationRateLimiter::registrationIpLimit(...));

        RateLimiter::for('media-write', fn (Request $request) => [
            Limit::perMinute(30)->by('account:'.$request->user()->getAuthIdentifier()),
            Limit::perMinute(60)->by('ip:'.($request->ip() ?? 'unknown')),
        ]);

        Hash::extend('argon2id-migrate', fn ($app) => new MigratingArgon2idHasher(
            $app['config']->get('hashing.argon'),
            (bool) $app['config']->get('hashing.allow_legacy_bcrypt'),
        ));
    }
}
