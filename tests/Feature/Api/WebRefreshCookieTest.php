<?php

namespace Tests\Feature\Api;

use App\Enums\OtpType;
use App\Enums\TokenType;
use App\Enums\UserStatus;
use App\Helpers\TokenHelper;
use App\Models\User;
use App\Models\UserKey;
use App\Models\UserSeasons;
use App\Repositories\Redis\RedisRepository;
use App\Services\Auth\AuthService;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\Testing\TestResponse;
use Mockery;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

class WebRefreshCookieTest extends TestCase
{
    use CryptoFixtures;
    use RefreshDatabase;

    private const COOKIE = '__Host-uangku_rt';

    private const ORIGIN = 'https://app.uangku.id';

    private const AUTH_KEY = 'client-derived-auth-key';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'auth_web.cookie.name' => self::COOKIE,
            'auth_web.cookie.secure' => true,
            'auth_web.allowed_origins' => [self::ORIGIN, 'http://localhost:5173'],
            'jwt.refresh_token_ttl_days' => 7,
        ]);
    }

    // ---------------------------------------------------------------------
    // Mobile mode: unchanged
    // ---------------------------------------------------------------------

    public function test_mobile_login_returns_the_refresh_token_in_the_body_without_a_cookie(): void
    {
        $this->createLoginableUser();

        $response = $this->send('POST', '/api/auth/login', $this->credentials());

        $response->assertStatus(200)->assertJsonStructure(['data' => ['token', 'refresh_token']]);
        $this->assertNoCookies($response);
    }

    public function test_mobile_register_returns_the_refresh_token_in_the_body_without_a_cookie(): void
    {
        $response = $this->register([]);

        $response->assertStatus(201)->assertJsonStructure(['data' => ['id', 'token', 'refresh_token']]);
        $this->assertNoCookies($response);
    }

    public function test_mobile_refresh_returns_the_refresh_token_in_the_body_without_a_cookie(): void
    {
        $refresh = $this->issueSession(User::factory()->create());

        // No Origin header: mobile clients do not send one.
        $response = $this->send('POST', '/api/auth/refresh-token', ['refresh_token' => $refresh]);

        $response->assertStatus(200)->assertJsonStructure(['data' => ['token', 'refresh_token']]);
        $this->assertNoCookies($response);
    }

    public function test_mobile_logout_works_without_an_origin_and_sets_no_cookie(): void
    {
        $user = User::factory()->create();
        ['token' => $access, 'refresh_token' => $refresh] = $this->signIn($user);

        $response = $this->send('POST', '/api/auth/logout', ['refresh_token' => $refresh], bearer: $access);

        $response->assertStatus(200);
        $this->assertNoCookies($response);
    }

    public function test_refresh_without_the_client_header_ignores_the_cookie(): void
    {
        $user = User::factory()->create();
        $cookie = $this->issueSession($user);
        $headers = ['Origin' => self::ORIGIN];

        $this->send('POST', '/api/auth/refresh-token', headers: $headers, cookie: $cookie)
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['refresh_token']]);

        $this->assertSessions($user, [$cookie]);

        // With a body token it is plain mobile mode: the cookie plays no part.
        $body = $this->issueSession($user);
        $response = $this->send('POST', '/api/auth/refresh-token', ['refresh_token' => $body], headers: $headers, cookie: $cookie);

        $response->assertStatus(200)->assertJsonStructure(['data' => ['refresh_token']]);
        $this->assertNoCookies($response);
        $this->assertSessions($user, [$cookie, $response->json('data.refresh_token')]);
    }

    // ---------------------------------------------------------------------
    // Web mode: login and register
    // ---------------------------------------------------------------------

    public function test_web_login_sends_the_refresh_token_only_as_a_cookie(): void
    {
        $user = $this->createLoginableUser();

        $response = $this->send('POST', '/api/auth/login', $this->credentials(), headers: $this->webHeaders(self::ORIGIN));

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => ['id', 'name', 'token', 'public_key', 'wrapped_private_key']])
            ->assertJsonMissingPath('data.refresh_token');

        $token = $this->assertRefreshCookieSet($response);
        $this->assertStringNotContainsString($token, $response->getContent());
        $this->assertSessions($user, [$token]);
    }

    public function test_web_register_sends_the_refresh_token_only_as_a_cookie(): void
    {
        $response = $this->register(['X-Client-Type' => 'web']);

        $response->assertStatus(201)
            ->assertJsonStructure(['data' => ['id', 'token']])
            ->assertJsonMissingPath('data.refresh_token');

        $token = $this->assertRefreshCookieSet($response);
        $this->assertStringNotContainsString($token, $response->getContent());
        $this->assertSessions(User::findOrFail($response->json('data.id')), [$token]);
    }

    public function test_cookie_secure_flag_follows_the_config(): void
    {
        config(['auth_web.cookie.name' => 'uangku_rt', 'auth_web.cookie.secure' => false]);
        $this->createLoginableUser();

        $cookie = $this->send('POST', '/api/auth/login', $this->credentials(), headers: $this->webHeaders(self::ORIGIN))
            ->assertStatus(200)
            ->getCookie('uangku_rt', decrypt: false);

        $this->assertNotNull($cookie);
        $this->assertFalse($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
    }

    public function test_failed_web_login_sets_no_cookie(): void
    {
        $this->createLoginableUser();

        $response = $this->send(
            'POST',
            '/api/auth/login',
            ['auth_key' => 'wrong'] + $this->credentials(),
            headers: $this->webHeaders(self::ORIGIN),
        );

        $response->assertStatus(400);
        $this->assertNoCookies($response);
    }

    // ---------------------------------------------------------------------
    // Web mode: refresh
    // ---------------------------------------------------------------------

    public function test_web_refresh_rotates_the_cookie(): void
    {
        $user = User::factory()->create();
        $old = $this->issueSession($user);

        $response = $this->webRefresh($old);

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => ['token']])
            ->assertJsonMissingPath('data.refresh_token');

        $new = $this->assertRefreshCookieSet($response);
        $this->assertNotSame($old, $new);
        $this->assertStringNotContainsString($new, $response->getContent());
        // The old hash is gone, only the new one is stored.
        $this->assertSessions($user, [$new]);

        $this->send('GET', '/api/user', bearer: $response->json('data.token'))->assertStatus(200);
        $this->webRefresh($new)->assertStatus(200);
    }

    public function test_web_refresh_accepts_every_allowlisted_origin(): void
    {
        $refresh = $this->issueSession(User::factory()->create());

        $this->webRefresh($refresh, origin: 'http://localhost:5173')->assertStatus(200);
    }

    public function test_reusing_a_rotated_cookie_revokes_every_session_and_clears_the_cookie(): void
    {
        $user = User::factory()->create();
        $old = $this->issueSession($user);
        $this->issueSession($user);

        $this->webRefresh($old)->assertStatus(200);
        $this->travel(config('jwt.refresh_token_grace_seconds') + 1)->seconds();

        $response = $this->webRefresh($old);

        $response->assertStatus(401);
        $this->assertRefreshCookieCleared($response);
        $this->assertSessions($user, []);
    }

    public function test_a_browser_that_missed_the_new_cookie_can_refresh_again(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $old = $this->issueSession($user);
        $missed = $this->assertRefreshCookieSet($this->webRefresh($old)->assertStatus(200));

        $response = $this->webRefresh($old)->assertStatus(200);
        $response->assertJsonMissingPath('data.refresh_token');
        $new = $this->assertRefreshCookieSet($response);

        $this->assertNotSame($missed, $new);
        $this->assertSessions($user, [$new]);
        $this->webRefresh($new)->assertStatus(200);
    }

    public function test_web_refresh_without_a_cookie_is_unauthenticated(): void
    {
        $response = $this->webRefresh(null);

        $response->assertStatus(401);
        $this->assertRefreshCookieCleared($response);
    }

    public function test_web_refresh_with_an_invalid_cookie_clears_it(): void
    {
        $response = $this->webRefresh('not-a-jwt');

        $response->assertStatus(401);
        $this->assertRefreshCookieCleared($response);
    }

    public function test_web_refresh_with_an_expired_cookie_clears_it(): void
    {
        $refresh = $this->issueSession(User::factory()->create());

        $this->travel(config('jwt.refresh_token_ttl_days') * 24 + 1)->hours();

        $response = $this->webRefresh($refresh);

        $response->assertStatus(401)->assertJson(['message' => 'Refresh token expired']);
        $this->assertRefreshCookieCleared($response);
    }

    public function test_suspended_user_cannot_web_refresh_and_loses_the_cookie(): void
    {
        $user = User::factory()->create();
        $refresh = $this->issueSession($user);
        $user->update(['status' => UserStatus::Suspended]);

        $response = $this->webRefresh($refresh);

        // 403, the same status mobile clients get.
        $response->assertStatus(403);
        $this->assertRefreshCookieCleared($response);
        $this->assertSessions($user, []);
    }

    public function test_web_login_from_a_disallowed_origin_is_forbidden(): void
    {
        $this->createLoginableUser();

        foreach ([null, 'https://evil.example'] as $origin) {
            $response = $this->send('POST', '/api/auth/login', $this->credentials(), headers: $this->webHeaders($origin));

            $response->assertForbidden();
            $this->assertNoCookies($response);
        }

        $this->assertDatabaseCount('user_seasons', 0);
    }

    public function test_suspended_user_stopped_by_middleware_also_loses_the_cookie(): void
    {
        $user = User::factory()->create();
        ['token' => $access, 'refresh_token' => $refresh] = $this->signIn($user);
        $user->update(['status' => UserStatus::Banned]);

        // With a Bearer token EnsureUserIsActive answers before the controller.
        $response = $this->webRefresh($refresh, bearer: $access);

        $response->assertStatus(403)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertRefreshCookieCleared($response);
    }

    public function test_web_refresh_rejects_a_refresh_token_in_the_body(): void
    {
        $user = User::factory()->create();
        $refresh = $this->issueSession($user);

        foreach ([$refresh, '', null] as $body) {
            $response = $this->webRefresh($refresh, data: ['refresh_token' => $body]);

            $response->assertStatus(400)->assertJsonStructure(['data' => ['refresh_token']]);
            $this->assertNoCookies($response);
        }

        $this->assertSessions($user, [$refresh]);
    }

    public function test_web_refresh_does_not_read_the_body_instead_of_a_missing_cookie(): void
    {
        $user = User::factory()->create();
        $refresh = $this->issueSession($user);

        $this->webRefresh(null, data: ['refresh_token' => $refresh])->assertStatus(400);

        $this->assertSessions($user, [$refresh]);
    }

    public function test_throttled_web_refresh_keeps_the_cookie(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->webRefresh('not-a-jwt')->assertStatus(401);
        }

        $response = $this->webRefresh('not-a-jwt');

        $response->assertStatus(429)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertNoCookies($response);
    }

    // ---------------------------------------------------------------------
    // CSRF layers
    // ---------------------------------------------------------------------

    public function test_web_refresh_from_a_disallowed_origin_is_forbidden_and_touches_nothing(): void
    {
        $user = User::factory()->create();
        $refresh = $this->issueSession($user);

        foreach ([null, 'null', 'https://evil.example', 'https://evil.uangku.id', 'http://app.uangku.id'] as $origin) {
            $response = $this->webRefresh($refresh, origin: $origin);

            $response->assertStatus(403)->assertJson(['message' => 'Origin not allowed', 'data' => null]);
            $this->assertNoCookies($response);
        }

        $this->assertSessions($user, [$refresh]);
        // Nothing was rotated or blacklisted either.
        $this->webRefresh($refresh)->assertStatus(200);
    }

    public function test_disallowed_origin_cannot_trigger_reuse_detection(): void
    {
        $user = User::factory()->create();
        $old = $this->issueSession($user);
        $current = $this->webRefresh($old)->assertStatus(200)->getCookie(self::COOKIE, decrypt: false)->getValue();

        $this->webRefresh($old, origin: 'https://evil.example')->assertStatus(403);

        $this->assertSessions($user, [$current]);
    }

    public function test_empty_allowlist_rejects_every_web_refresh(): void
    {
        config(['auth_web.allowed_origins' => []]);

        $this->webRefresh($this->issueSession(User::factory()->create()))->assertStatus(403);
    }

    public function test_web_logout_from_a_disallowed_origin_is_forbidden_and_touches_nothing(): void
    {
        $user = User::factory()->create();
        ['token' => $access, 'refresh_token' => $refresh] = $this->signIn($user);

        foreach ([null, 'https://evil.example'] as $origin) {
            $response = $this->webLogout($access, $refresh, origin: $origin);

            $response->assertStatus(403);
            $this->assertNoCookies($response);
        }

        $this->assertSessions($user, [$refresh]);
        $this->send('GET', '/api/user', bearer: $access)->assertStatus(200);
    }

    /**
     * The custom client header only protects against cross-origin pages as long
     * as CORS never allows them to send credentials.
     */
    public function test_cors_never_allows_credentials_by_default(): void
    {
        $response = $this->send('OPTIONS', '/api/auth/refresh-token', headers: [
            'Origin' => 'https://evil.example',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'x-client-type',
        ]);

        $response->assertHeaderMissing('Access-Control-Allow-Credentials');
        $this->assertNotSame('https://evil.example', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertFalse(config('cors.supports_credentials'));
    }

    /**
     * A web client on another origin of the same site gets credentials, and
     * only its own exact origin does.
     */
    public function test_cors_allows_credentials_only_for_the_listed_origins(): void
    {
        $_ENV['CORS_ALLOWED_ORIGINS'] = $_SERVER['CORS_ALLOWED_ORIGINS'] = ' HTTP://localhost:5173/ ,';
        try {
            config(['cors' => require config_path('cors.php')]);
        } finally {
            $_ENV['CORS_ALLOWED_ORIGINS'] = $_SERVER['CORS_ALLOWED_ORIGINS'] = '';
        }

        $preflight = fn (string $origin) => $this->send('OPTIONS', '/api/auth/refresh-token', headers: [
            'Origin' => $origin,
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'x-client-type',
        ]);

        $listed = $preflight('http://localhost:5173');
        $listed->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');
        $listed->assertHeader('Access-Control-Allow-Credentials', 'true');

        $other = $preflight('https://evil.example');
        $this->assertNotSame('https://evil.example', $other->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('*', $other->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_api_group_does_not_encrypt_cookies(): void
    {
        $group = app(Router::class)->getMiddlewareGroups()['api'];

        $this->assertNotContains(EncryptCookies::class, $group);
    }

    public function test_refresh_cookie_is_not_accepted_as_authentication(): void
    {
        $user = User::factory()->create();
        $refresh = $this->issueSession($user);
        $headers = ['X-Client-Type' => 'web', 'Origin' => self::ORIGIN];

        // Neither the cookie by itself, nor its value as a Bearer token.
        $this->send('GET', '/api/user', headers: $headers, cookie: $refresh)->assertStatus(401);
        $this->send('GET', '/api/user', bearer: $refresh, headers: $headers)->assertStatus(401);
        // Access tokens are not read from cookies either.
        $this->send('GET', '/api/user', headers: $headers, cookie: $this->signIn($user)['token'])->assertStatus(401);
    }

    // ---------------------------------------------------------------------
    // Web mode: logout
    // ---------------------------------------------------------------------

    public function test_web_logout_revokes_the_session_and_clears_the_cookie(): void
    {
        $user = User::factory()->create();
        ['token' => $access, 'refresh_token' => $refresh] = $this->signIn($user);
        $otherDevice = $this->issueSession($user);

        $response = $this->webLogout($access, $refresh);

        $response->assertStatus(200);
        $this->assertRefreshCookieCleared($response);
        $this->assertSessions($user, [$otherDevice]);
        $this->send('GET', '/api/user', bearer: $access)->assertStatus(401);
    }

    public function test_web_logout_with_another_users_cookie_is_forbidden(): void
    {
        $attacker = User::factory()->create();
        $victim = User::factory()->create();
        $access = $this->signIn($attacker)['token'];
        $victimRefresh = $this->issueSession($victim);

        $response = $this->webLogout($access, $victimRefresh);

        $response->assertStatus(403);
        // The cookie belongs to a session this caller may not end.
        $this->assertNoCookies($response);
        $this->assertSessions($victim, [$victimRefresh]);
        $this->send('GET', '/api/user', bearer: $access)->assertStatus(200);
    }

    public function test_web_logout_still_requires_an_access_token(): void
    {
        $user = User::factory()->create();
        $refresh = $this->issueSession($user);

        foreach ([null, $refresh] as $bearer) {
            $response = $this->webLogout($bearer, $refresh);

            $response->assertStatus(401);
            // Kept, so the client can refresh and then log out properly.
            $this->assertNoCookies($response);
        }

        $this->assertSessions($user, [$refresh]);
    }

    public function test_web_logout_without_a_cookie_is_unauthenticated(): void
    {
        $access = $this->signIn(User::factory()->create())['token'];

        $this->webLogout($access, null)->assertStatus(401);
    }

    public function test_web_logout_rejects_a_refresh_token_in_the_body(): void
    {
        $user = User::factory()->create();
        ['token' => $access, 'refresh_token' => $refresh] = $this->signIn($user);

        $this->webLogout($access, $refresh, data: ['refresh_token' => $refresh])->assertStatus(400);

        $this->assertSessions($user, [$refresh]);
    }

    // ---------------------------------------------------------------------
    // Password change and reset: every session is revoked
    // ---------------------------------------------------------------------

    public function test_password_change_clears_the_refresh_cookie(): void
    {
        $user = User::factory()->create();
        ['token' => $access, 'refresh_token' => $refresh] = $this->signIn($user);
        $this->mockCredentialChange($user);

        // No X-Client-Type on purpose: the cookie alone decides.
        $response = $this->send('POST', '/api/auth/change-password', $this->changePasswordBody(), $access, cookie: $refresh);

        $response->assertStatus(200);
        $this->assertRefreshCookieCleared($response);
        $this->assertSessions($user, []);
    }

    public function test_password_reset_clears_the_refresh_cookie(): void
    {
        $user = User::factory()->create();
        ['token' => $access, 'refresh_token' => $refresh] = $this->signIn($user);
        $this->mockCredentialChange($user);

        $response = $this->send('POST', '/api/auth/reset-password', $this->resetPasswordBody(), headers: $this->webHeaders(self::ORIGIN), cookie: $refresh);

        $response->assertStatus(200);
        $this->assertRefreshCookieCleared($response);
        $this->assertSessions($user, []);
    }

    public function test_password_change_and_reset_without_a_cookie_set_no_cookie(): void
    {
        $user = User::factory()->create();
        $this->mockCredentialChange($user);

        $this->assertNoCookies(
            $this->send('POST', '/api/auth/change-password', $this->changePasswordBody(), $this->signIn($user)['token'])->assertStatus(200)
        );
        $this->assertNoCookies(
            $this->send('POST', '/api/auth/reset-password', $this->resetPasswordBody())->assertStatus(200)
        );
    }

    public function test_failed_password_change_and_reset_keep_the_refresh_cookie(): void
    {
        $user = User::factory()->create();
        ['token' => $access, 'refresh_token' => $refresh] = $this->signIn($user);

        $this->assertNoCookies(
            $this->send('POST', '/api/auth/change-password', [], $access, cookie: $refresh)->assertStatus(400)
        );
        $this->assertNoCookies(
            $this->send('POST', '/api/auth/reset-password', [], cookie: $refresh)->assertStatus(400)
        );
        $this->assertSessions($user, [$refresh]);
    }

    // ---------------------------------------------------------------------
    // Caching
    // ---------------------------------------------------------------------

    public function test_every_auth_response_forbids_caching(): void
    {
        $user = $this->createLoginableUser();
        $web = $this->webHeaders(self::ORIGIN);
        $signedIn = $this->signIn($user);

        $responses = [
            'mobile login' => $this->send('POST', '/api/auth/login', $this->credentials()),
            'web login' => $this->send('POST', '/api/auth/login', $this->credentials(), headers: $web),
            'salt' => $this->send('POST', '/api/auth/salt', ['email' => 'web@example.com']),
            'validation error' => $this->send('POST', '/api/auth/login'),
            'mobile refresh' => $this->send('POST', '/api/auth/refresh-token', ['refresh_token' => $this->issueSession($user)]),
            'web refresh' => $this->webRefresh($this->issueSession($user)),
            'rejected origin' => $this->webRefresh('x', origin: null),
            'unauthenticated logout' => $this->send('POST', '/api/auth/logout'),
            'logout' => $this->webLogout($signedIn['token'], $signedIn['refresh_token']),
        ];

        foreach ($responses as $label => $response) {
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $label);
        }
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function createLoginableUser(): User
    {
        $user = User::factory()->forEmail('web@example.com')->withAuthKey(self::AUTH_KEY)->create();
        UserKey::factory()->create(['users' => $user->id]);

        return $user;
    }

    /**
     * @return array<string, string>
     */
    private function credentials(): array
    {
        return ['email' => 'web@example.com', 'auth_key' => self::AUTH_KEY];
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function register(array $headers): TestResponse
    {
        $this->mock(RedisRepository::class, function ($mock) {
            $mock->shouldReceive('getRedis')
                ->with(OtpType::Register->value.':new@example.com')
                ->andReturn(json_encode(['otp' => '123456', 'uuid' => 'test-uuid']));
            $mock->shouldReceive('deleteRedis')->with(Mockery::any())->andReturn(true);
            // Register takes guess slot 1 (OtpAttempts::reserve), then claims the OTP session
            // atomically before writing (OtpAttempts::consume). Both answer 1.
            $mock->shouldReceive('evalRedis')
                ->with(Mockery::any(), Mockery::on(fn (array $keys) => $keys[0] === OtpType::Register->value.':new@example.com'), Mockery::any())
                ->andReturn(1);
        });

        return $this->send('POST', '/api/auth/register', [
            'name' => 'New User',
            'email' => 'new@example.com',
            'otp' => '123456',
            'uuid' => 'test-uuid',
            'salt' => self::rawSalt(),
            'auth_key' => self::AUTH_KEY,
            'public_key' => self::rsaPublicKey(),
            'wrapped_private_key' => 'wrapped-private-key',
            'sign_public_key' => self::ecPublicKey(),
            'wrapped_sign_private_key' => 'wrapped-sign-private-key',
        ], headers: $headers);
    }

    /**
     * Skip the OTP and key checks: these tests are about the cookie. Session
     * revocation still runs for real.
     */
    private function mockCredentialChange(User $user): void
    {
        // Changed with the contract: ending every session is now part of the credential
        // change itself (AuthService, inside its transaction), no longer the controller's
        // job, so the double does it too. The real cleanup is covered by AuthOtpTest.
        $endSessions = function () use ($user) {
            UserSeasons::where('users', $user->id)->delete();

            return $user;
        };
        $this->mock(AuthService::class, function ($mock) use ($endSessions) {
            $mock->shouldReceive('changeCredentials')->andReturnUsing($endSessions);
            $mock->shouldReceive('resetCredentials')->andReturnUsing($endSessions);
        });
    }

    /**
     * @return array<string, string>
     */
    private function changePasswordBody(): array
    {
        return [
            'old_auth_key' => self::AUTH_KEY,
            'new_salt' => self::rawSalt(),
            'new_auth_key' => 'new-auth-key',
            'new_wrapped_private_key' => 'new-wrapped-private-key',
            'new_wrapped_sign_private_key' => 'new-wrapped-sign-private-key',
            'otp' => '123456',
            'uuid' => 'test-uuid',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function resetPasswordBody(): array
    {
        return [
            'email' => 'web@example.com',
            'otp' => '123456',
            'uuid' => 'test-uuid',
            'new_salt' => self::rawSalt(),
            'new_auth_key' => 'new-auth-key',
            'new_public_key' => self::rsaPublicKey(),
            'new_wrapped_private_key' => 'new-wrapped-private-key',
            'new_sign_public_key' => self::ecPublicKey(),
            'new_wrapped_sign_private_key' => 'new-wrapped-sign-private-key',
        ];
    }

    private function issueSession(User $user): string
    {
        return $this->signIn($user)['refresh_token'];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function webRefresh(
        ?string $cookie,
        ?string $origin = self::ORIGIN,
        array $data = [],
        ?string $bearer = null,
    ): TestResponse {
        return $this->send('POST', '/api/auth/refresh-token', $data, $bearer, $this->webHeaders($origin), $cookie);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function webLogout(
        ?string $accessToken,
        ?string $cookie,
        ?string $origin = self::ORIGIN,
        array $data = [],
    ): TestResponse {
        return $this->send('POST', '/api/auth/logout', $data, $accessToken, $this->webHeaders($origin), $cookie);
    }

    /**
     * @return array<string, string>
     */
    private function webHeaders(?string $origin): array
    {
        return array_filter(['X-Client-Type' => 'web', 'Origin' => $origin], fn ($value) => $value !== null);
    }

    /**
     * Send a request with clean authentication, header and cookie state (see
     * JwtHardeningTest::send).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    private function send(
        string $method,
        string $uri,
        array $data = [],
        ?string $bearer = null,
        array $headers = [],
        ?string $cookie = null,
    ): TestResponse {
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();
        Facade::clearResolvedInstance('tymon.jwt.auth');
        $this->flushHeaders();
        $this->withCredentials();
        $this->unencryptedCookies = $cookie === null ? [] : [config('auth_web.cookie.name') => $cookie];

        if ($bearer !== null) {
            $this->withToken($bearer);
        }

        return $this->withHeaders($headers)->json($method, $uri, $data);
    }

    /**
     * Assert the response sets the refresh cookie correctly and return its value.
     */
    private function assertRefreshCookieSet(TestResponse $response): string
    {
        $this->assertCount(1, $response->headers->getCookies());
        $cookie = $response->getCookie(self::COOKIE, decrypt: false);
        $this->assertNotNull($cookie, 'Refresh cookie is missing');

        $this->assertCookieAttributes($cookie);
        $this->assertEqualsWithDelta(7 * 86400, $cookie->getMaxAge(), 5);
        $this->assertSame('refresh', TokenHelper::decode($cookie->getValue(), TokenType::Refresh)->get('typ'));

        return $cookie->getValue();
    }

    private function assertRefreshCookieCleared(TestResponse $response): void
    {
        $cookie = $response->getCookie(self::COOKIE, decrypt: false);
        $this->assertNotNull($cookie, 'Response does not clear the refresh cookie');

        $this->assertCookieAttributes($cookie);
        $this->assertEmpty($cookie->getValue());
        $this->assertSame(0, $cookie->getMaxAge());
        $this->assertStringContainsString('Max-Age=0', (string) $cookie);
    }

    private function assertCookieAttributes(Cookie $cookie): void
    {
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
    }

    private function assertNoCookies(TestResponse $response): void
    {
        $this->assertSame([], $response->headers->getCookies());
    }

    /**
     * @param  list<string>  $refreshTokens  exactly the sessions the user must have
     */
    private function assertSessions(User $user, array $refreshTokens): void
    {
        $this->assertEqualsCanonicalizing(
            array_map(fn (string $token) => hash('sha256', $token), $refreshTokens),
            UserSeasons::where('users', $user->id)->whereNull('revoked_at')->pluck('refresh_token_hash')->all(),
        );
    }
}
