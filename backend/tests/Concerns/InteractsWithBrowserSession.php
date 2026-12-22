<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;

trait InteractsWithBrowserSession
{
    protected function browser(?Cookie $cookie = null): self
    {
        // The Laravel test container persists between HTTP requests; drop the cached
        // guard and session store so the next request must load the supplied cookie.
        Auth::forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        if ($cookie) {
            $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        }

        return $this->withCredentials();
    }

    protected function wireCookie(TestResponse $response): Cookie
    {
        $cookie = $response->getCookie(config('session.cookie'), false);
        $this->assertInstanceOf(Cookie::class, $cookie);

        return $cookie;
    }

    protected function sessionId(TestResponse $response): string
    {
        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertInstanceOf(Cookie::class, $cookie);

        return $cookie->getValue();
    }

}
