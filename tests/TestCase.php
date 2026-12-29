<?php

namespace Tests;

use App\Models\User;
use App\Services\UserSession\UserSessionService;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Tests render panel HTML, not CSS: the staffsus Vite theme is only built in the Docker image,
     * so without this every full-page render would fail on a missing Vite manifest in CI.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /**
     * Sign a user in: the tokens of a new session. `token.access` only lets an access token
     * through while its session is active, so a bare JWT of the user is not enough.
     *
     * @return array{token: string, refresh_token: string}
     */
    protected function signIn(User $user): array
    {
        // As on an API route. A test that acted as staff before would otherwise leave JWTAuth,
        // resolved here for the first time, looking users up with the panel's guard.
        auth()->shouldUse('api');

        return app(UserSessionService::class)->startSession($user);
    }

    /**
     * signIn() that also leaves the guard holding the user, as auth()->login() does, for tests
     * that call a service directly.
     *
     * @return string the access token
     */
    protected function actingWithToken(User $user): string
    {
        $token = $this->signIn($user)['token'];
        auth('api')->setToken($token)->setUser($user);

        return $token;
    }
}
