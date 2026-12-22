<?php

namespace Tests;

use App\Security\AuthenticatedSession;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    // actingAs() bypasses the login controller; mirror the authenticated session marker.
    public function actingAs(Authenticatable $user, $guard = null)
    {
        $this->withSession([AuthenticatedSession::STARTED_AT => now()->timestamp]);

        return parent::actingAs($user, $guard);
    }
}
