<?php

namespace Tests\Feature\Api;

use App\Enums\UserStatus;
use App\Exceptions\AuthException;
use App\Helpers\TokenHelper;
use App\Models\User;
use App\Models\UserKey;
use App\Models\UserSeasons;
use App\Repositories\UserSession\UserSessionRepository;
use App\Repositories\UserSession\UserSessionRepositoryImplement;
use App\Services\UserSession\UserSessionService;
use App\Services\UserSession\UserSessionServiceImplement;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPOpenSourceSaver\JWTAuth\Http\Parser\AuthHeaders;
use Tests\TestCase;

class JwtHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_access_and_refresh_tokens_carry_their_own_type(): void
    {
        $user = User::factory()->create();

        // Order matters: an access token issued AFTER a refresh token must not
        // inherit its claims.
        $first = JWTAuth::fromUser($user);
        $refresh = TokenHelper::generateRefreshToken($user);
        $second = JWTAuth::fromUser($user);
        $viaGuard = auth('api')->login($user);

        $this->assertSame('refresh', $this->claims($refresh)['typ']);

        foreach ([$first, $second, $viaGuard] as $access) {
            $claims = $this->claims($access);
            $this->assertSame('access', $claims['typ']);
            $this->assertSame(config('jwt.ttl') * 60, $claims['exp'] - $claims['iat']);
        }
    }

    public function test_refresh_token_lifetime_comes_from_config(): void
    {
        config(['jwt.refresh_token_ttl_days' => 3]);

        $claims = $this->claims(TokenHelper::generateRefreshToken(User::factory()->create()));

        $this->assertEqualsWithDelta(3 * 86400, $claims['exp'] - $claims['iat'], 5);
    }

    public function test_access_token_is_accepted_on_protected_route(): void
    {
        $user = User::factory()->create();

        $this->send('GET', '/api/user', bearer: JWTAuth::fromUser($user))->assertStatus(200);
    }

    public function test_refresh_token_is_rejected_as_bearer(): void
    {
        $user = User::factory()->create();

        $this->send('GET', '/api/user', bearer: TokenHelper::generateRefreshToken($user))
            ->assertStatus(401)
            ->assertJson(['status' => 401, 'data' => null]);
    }

    public function test_token_without_type_claim_is_rejected(): void
    {
        $user = User::factory()->create();

        // Same shape as the tokens issued before `typ` existed: validly signed,
        // claim absent altogether.
        $claims = $this->claims(JWTAuth::fromUser($user));
        unset($claims['typ']);
        $legacy = JWTAuth::manager()->getJWTProvider()->encode($claims);

        $this->assertArrayNotHasKey('typ', $this->claims($legacy));
        $this->send('GET', '/api/user', bearer: $legacy)->assertStatus(401);
    }

    public function test_every_auth_api_route_requires_an_access_token(): void
    {
        $user = User::factory()->create();
        $refresh = TokenHelper::generateRefreshToken($user);
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();

            if (! in_array('auth:api', $middleware, true)) {
                continue;
            }

            $label = $route->methods()[0].' '.$route->uri();
            $this->assertContains('token.access', $middleware, "{$label} is missing token.access");

            $uri = '/'.preg_replace('/\{[^}]+\}/', (string) Str::uuid(), $route->uri());
            $response = $this->send($route->methods()[0], $uri, bearer: $refresh);

            $this->assertSame(401, $response->getStatusCode(), "{$label} accepted a refresh token");
            $checked++;
        }

        $this->assertGreaterThan(30, $checked);
    }

    public function test_refresh_works_without_a_bearer_token(): void
    {
        $user = User::factory()->create();
        $old = $this->issueSession($user);

        $response = $this->refresh($old);

        $response->assertStatus(200)->assertJsonStructure(['data' => ['token', 'refresh_token']]);
        $new = $response->json('data.refresh_token');
        $this->assertNotSame($old, $new);
        $this->assertSame('refresh', $this->claims($new)['typ']);
        $this->assertSame('access', $this->claims($response->json('data.token'))['typ']);
        $this->assertSame(1, UserSeasons::where('users', $user->id)->count());

        // Both halves of the new pair work.
        $this->send('GET', '/api/user', bearer: $response->json('data.token'))->assertStatus(200);
        $this->refresh($new)->assertStatus(200);
    }

    public function test_refresh_works_with_an_expired_access_token(): void
    {
        $user = User::factory()->create();
        $refresh = $this->issueSession($user);
        $access = JWTAuth::fromUser($user);

        $this->travel(config('jwt.ttl') + 5)->minutes();

        $this->send('GET', '/api/user', bearer: $access)->assertStatus(401);
        $this->refresh($refresh, bearer: $access)->assertStatus(200);
    }

    public function test_refresh_blacklists_the_bearer_access_token_sent_along(): void
    {
        $user = User::factory()->create();
        $access = JWTAuth::fromUser($user);

        $this->refresh($this->issueSession($user), bearer: $access)->assertStatus(200);

        $this->send('GET', '/api/user', bearer: $access)->assertStatus(401);
    }

    public function test_refresh_leaves_another_users_access_token_alone(): void
    {
        $other = JWTAuth::fromUser(User::factory()->create());

        $this->refresh($this->issueSession(User::factory()->create()), bearer: $other)->assertStatus(200);

        $this->send('GET', '/api/user', bearer: $other)->assertStatus(200);
    }

    public function test_refresh_ignores_an_unusable_bearer_token(): void
    {
        $this->refresh($this->issueSession(User::factory()->create()), bearer: 'garbage')
            ->assertStatus(200);
    }

    public function test_access_token_cannot_be_used_to_refresh(): void
    {
        $user = User::factory()->create();
        $access = JWTAuth::fromUser($user);
        // Even with a matching session row, the type alone must reject it.
        app(UserSessionService::class)->create(['users' => $user->id, 'refresh_token' => $access]);

        $this->refresh($access)->assertStatus(401);

        $this->assertSame(1, UserSeasons::where('users', $user->id)->count());
    }

    public function test_reusing_a_rotated_refresh_token_revokes_every_session(): void
    {
        $user = User::factory()->create();
        $bystander = User::factory()->create();
        $stolen = $this->issueSession($user);
        $otherDevice = $this->issueSession($user);
        $this->issueSession($bystander);

        $rotated = $this->refresh($stolen)->assertStatus(200)->json('data.refresh_token');
        $this->travel(config('jwt.refresh_token_grace_seconds') + 1)->seconds();

        $this->refresh($stolen)->assertStatus(401);

        $this->assertSame(0, UserSeasons::where('users', $user->id)->count());
        $this->assertSame(1, UserSeasons::where('users', $bystander->id)->count());
        $this->refresh($rotated)->assertStatus(401);
        $this->refresh($otherDevice)->assertStatus(401);
    }

    public function test_a_client_that_missed_the_answer_can_refresh_again(): void
    {
        $user = User::factory()->create();
        $old = $this->issueSession($user);
        $otherDevice = $this->issueSession($user);

        $this->refresh($old)->assertStatus(200);
        $this->travel(50)->seconds();
        $second = $this->refresh($old)->assertStatus(200);

        // The session that was missed is replaced, not joined, by the new one.
        $this->assertSame(2, UserSeasons::where('users', $user->id)->count());
        $this->send('GET', '/api/user', bearer: $second->json('data.token'))->assertStatus(200);
        $this->refresh($second->json('data.refresh_token'))->assertStatus(200);
        $this->refresh($otherDevice)->assertStatus(200);
    }

    public function test_refreshing_again_does_not_extend_the_grace_period(): void
    {
        $user = User::factory()->create();
        $old = $this->issueSession($user);

        $this->refresh($old)->assertStatus(200);
        $this->travel(40)->seconds();
        $this->refresh($old)->assertStatus(200);
        $this->travel(40)->seconds();

        $this->refresh($old)->assertStatus(401);
        $this->assertSame(0, UserSeasons::where('users', $user->id)->count());
    }

    public function test_retries_replace_only_the_missed_session_for_each_device(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $firstDevice = $this->issueSession($user);
        $secondDevice = $this->issueSession($user);
        $firstMissed = $this->refresh($firstDevice)->assertStatus(200)->json('data.refresh_token');
        $secondMissed = $this->refresh($secondDevice)->assertStatus(200)->json('data.refresh_token');

        $secondReplacement = $this->refresh($secondDevice)->assertStatus(200)->json('data.refresh_token');

        $this->assertDatabaseHas('user_seasons', [
            'users' => $user->id,
            'refresh_token_hash' => hash('sha256', $firstMissed),
        ]);
        $this->assertDatabaseMissing('user_seasons', [
            'users' => $user->id,
            'refresh_token_hash' => hash('sha256', $secondMissed),
        ]);
        $this->refresh($secondReplacement)->assertStatus(200);
        $this->refresh($firstDevice)->assertStatus(200);
        $this->assertSame(2, UserSeasons::where('users', $user->id)->count());
    }

    public function test_a_retry_at_the_configured_grace_cutoff_replaces_the_missed_session(): void
    {
        config(['jwt.refresh_token_grace_seconds' => 10]);
        $this->travelTo(now()->startOfSecond());
        $user = User::factory()->create();
        $original = $this->issueSession($user);
        $missed = $this->refresh($original)->assertStatus(200)->json('data.refresh_token');
        $this->travel(10)->seconds();

        $replacement = $this->refresh($original)->assertStatus(200)->json('data.refresh_token');

        $this->assertNotSame($missed, $replacement);
        $this->assertSame(
            [hash('sha256', $replacement)],
            UserSeasons::where('users', $user->id)->pluck('refresh_token_hash')->all(),
        );
    }

    public function test_a_retry_one_second_past_the_configured_grace_cutoff_returns_401(): void
    {
        config(['jwt.refresh_token_grace_seconds' => 10]);
        $this->travelTo(now()->startOfSecond());
        $user = User::factory()->create();
        $original = $this->issueSession($user);
        $this->issueSession($user);
        $this->refresh($original)->assertStatus(200);
        $this->travel(11)->seconds();

        $this->refresh($original)->assertStatus(401);

        $this->assertSame(0, UserSeasons::where('users', $user->id)->count());
    }

    public function test_a_rotated_token_is_reuse_as_soon_as_its_successor_was_used(): void
    {
        $user = User::factory()->create();
        $stolen = $this->issueSession($user);
        $this->issueSession($user);

        $rotated = $this->refresh($stolen)->assertStatus(200)->json('data.refresh_token');
        $this->refresh($rotated)->assertStatus(200);

        $this->refresh($stolen)->assertStatus(401);
        $this->assertSame(0, UserSeasons::where('users', $user->id)->count());
    }

    /**
     * Someone else presents the stolen token within the grace period. The owner holds the session
     * that this replaced, and their next refresh gives the thief away, however late it comes.
     */
    public function test_a_theft_within_the_grace_period_is_found_out_by_the_owner(): void
    {
        $user = User::factory()->create();
        $stolen = $this->issueSession($user);

        $owner = $this->refresh($stolen)->assertStatus(200)->json('data.refresh_token');
        $thief = $this->refresh($stolen)->assertStatus(200)->json('data.refresh_token');

        $this->refresh($owner)->assertStatus(401);
        $this->assertSame(0, UserSeasons::where('users', $user->id)->count());
        $this->refresh($thief)->assertStatus(401);
    }

    public function test_the_grace_period_does_not_bring_back_a_session_that_was_signed_out(): void
    {
        $user = User::factory()->create();
        $old = $this->issueSession($user);
        $tokens = $this->refresh($old)->assertStatus(200)->json('data');

        $this->logout($tokens['token'], $tokens['refresh_token'])->assertStatus(200);

        $this->refresh($old)->assertStatus(401);
    }

    public function test_a_sign_out_racing_a_repeated_refresh_leaves_no_session(): void
    {
        $user = User::factory()->create();
        $old = $this->issueSession($user);

        // The sign-out lands right after the repeated refresh has read the successor.
        $this->app->instance(UserSessionRepository::class, new class(new UserSeasons) extends UserSessionRepositoryImplement
        {
            public function findUnusedSuccessor(string $userId, string $refreshToken, CarbonInterface $since): ?UserSeasons
            {
                $successor = parent::findUnusedSuccessor($userId, $refreshToken, $since);

                if (DB::transactionLevel() > 1) {
                    UserSeasons::whereKey($successor?->getKey())->delete();
                }

                return $successor;
            }
        });

        $this->refresh($old)->assertStatus(200);
        $this->refresh($old)->assertStatus(401);
        $this->assertSame(0, UserSeasons::where('users', $user->id)->count());
    }

    public function test_the_grace_period_is_not_cut_short_by_whole_second_timestamps(): void
    {
        $user = User::factory()->create();
        $old = $this->issueSession($user);

        $this->travelTo(now()->startOfSecond()->addMilliseconds(900));
        $this->refresh($old)->assertStatus(200);
        $this->travel(config('jwt.refresh_token_grace_seconds') * 1000 - 500)->milliseconds();

        $this->refresh($old)->assertStatus(200);
    }

    public function test_the_grace_period_does_not_outlive_a_credential_change(): void
    {
        $user = User::factory()->create();
        $old = $this->issueSession($user);
        $this->refresh($old)->assertStatus(200);
        $user->revokeAccessTokens();
        $current = $this->issueSession($user);

        $this->refresh($old)->assertStatus(401);

        $this->refresh($current)->assertStatus(200);
    }

    public function test_a_suspended_user_cannot_use_the_grace_period(): void
    {
        $user = User::factory()->create();
        $old = $this->issueSession($user);
        $this->refresh($old)->assertStatus(200);
        $user->update(['status' => UserStatus::Suspended]);

        $this->refresh($old)->assertStatus(403);

        $this->assertSame(0, UserSeasons::where('users', $user->id)->count());
    }

    public function test_the_grace_period_can_be_turned_off(): void
    {
        config(['jwt.refresh_token_grace_seconds' => 0]);
        $user = User::factory()->create();
        $old = $this->issueSession($user);

        $this->refresh($old)->assertStatus(200);

        $this->refresh($old)->assertStatus(401);
        $this->assertSame(0, UserSeasons::where('users', $user->id)->count());
    }

    public function test_refresh_token_issued_before_a_credential_change_is_rejected(): void
    {
        $user = User::factory()->create();
        $stale = $this->issueSession($user);
        // What a credential change or reset does to the version (its session cleanup aside):
        // a session that slipped in around the cleanup must still be useless.
        $user->revokeAccessTokens();
        $current = $this->issueSession($user);

        $this->refresh($stale)->assertStatus(401);
        // A retry finds no row left; it must not be taken for reuse of a rotated token.
        $this->refresh($stale)->assertStatus(401);

        // Only the stale session is dropped; the session issued after the change still works.
        $this->assertSame(1, UserSeasons::where('users', $user->id)->count());
        $this->refresh($current)->assertStatus(200);
    }

    /**
     * The interleaving a sequential retry cannot show: the refresh passed the version check,
     * then a credential change dropped its session and a new login stored one, before the
     * refresh looked its row up. The missing row is not reuse: the new session survives.
     */
    public function test_a_credential_change_racing_a_refresh_does_not_revoke_the_new_session(): void
    {
        $user = User::factory()->create();
        $raced = $this->issueSession($user);
        $newSession = null;

        $this->app->instance(UserSessionRepository::class, new class($user, $newSession) extends UserSessionRepositoryImplement
        {
            private bool $done = false;

            public function __construct(private User $user, private ?string &$newSession)
            {
                parent::__construct(new UserSeasons);
            }

            public function isRefreshTokenExist($refreshToken): bool
            {
                if (! $this->done) {
                    $this->done = true;
                    // The credential change commits, then a new login stores its session.
                    $this->deleteAllSession($this->user->id);
                    $this->user->revokeAccessTokens();
                    $this->newSession = TokenHelper::generateRefreshToken($this->user);
                    $this->create(['users' => $this->user->id, 'refresh_token' => $this->newSession]);
                }

                return parent::isRefreshTokenExist($refreshToken);
            }
        });

        $this->refresh($raced)->assertStatus(401);

        $this->app->forgetInstance(UserSessionRepository::class);
        $this->assertSame(1, UserSeasons::where('users', $user->id)->count());
        $this->refresh($newSession)->assertStatus(200);
    }

    /**
     * A refresh locks the users row before it deletes its session, the order reuse detection,
     * session creation and credential changes use, so none of them can deadlock with it.
     */
    public function test_a_refresh_locks_the_user_before_deleting_its_session(): void
    {
        $user = User::factory()->create();
        $refresh = $this->issueSession($user);
        $order = [];
        DB::listen(function ($query) use (&$order) {
            if (preg_match('/^select [`"]token_version[`"] from [`"]users[`"] where [`"]id[`"] = \? limit 1( for update)?$/i', $query->sql)) {
                $order[] = 'users';
            } elseif (preg_match('/^delete from [`"]user_seasons[`"]/i', $query->sql)) {
                $order[] = 'session';
            }
        });

        $this->refresh($refresh)->assertStatus(200);

        $this->assertSame(['users', 'session'], array_slice($order, 0, 2));
    }

    public function test_a_session_is_not_stored_for_a_token_issued_before_a_credential_change(): void
    {
        $user = User::factory()->create();
        $stale = TokenHelper::generateRefreshToken($user);
        $user->revokeAccessTokens();

        try {
            app(UserSessionService::class)->create(['users' => $user->id, 'refresh_token' => $stale]);
            $this->fail('A session was stored for a refresh token older than the credentials');
        } catch (AuthException $e) {
            $this->assertSame(UserSessionServiceImplement::CREDENTIALS_CHANGED_MESSAGE, $e->getMessage());
        }

        $this->assertSame(0, UserSeasons::where('users', $user->id)->count());
    }

    public function test_expired_refresh_token_is_rejected(): void
    {
        $user = User::factory()->create();
        $refresh = $this->issueSession($user);

        $this->travel(config('jwt.refresh_token_ttl_days') * 24 + 1)->hours();

        $this->refresh($refresh)
            ->assertStatus(401)
            ->assertJson(['message' => 'Refresh token expired']);
    }

    public function test_refresh_token_with_a_forged_signature_revokes_nothing(): void
    {
        $user = User::factory()->create();
        $refresh = $this->issueSession($user);
        [$header, $payload] = explode('.', TokenHelper::generateRefreshToken($user));

        $this->refresh("{$header}.{$payload}.forged-signature")->assertStatus(401);

        $this->refresh($refresh)->assertStatus(200);
    }

    public function test_suspended_user_cannot_refresh(): void
    {
        $user = User::factory()->create();
        $refresh = $this->issueSession($user);
        $user->update(['status' => UserStatus::Suspended]);

        $this->refresh($refresh)->assertStatus(403);

        $this->assertSame(0, UserSeasons::where('users', $user->id)->count());
    }

    public function test_deleted_user_cannot_refresh(): void
    {
        $user = User::factory()->create();
        $refresh = $this->issueSession($user);
        $user->delete();

        $this->refresh($refresh)->assertStatus(401);
    }

    public function test_refresh_token_endpoint_is_throttled(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->refresh('not-a-jwt')->assertStatus(401);
        }

        $this->refresh('not-a-jwt')->assertStatus(429);
    }

    public function test_only_the_hash_of_a_refresh_token_is_stored(): void
    {
        $authKey = 'client-derived-auth-key';
        $user = User::factory()->forEmail('hash-only@example.com')->withAuthKey($authKey)->create();
        UserKey::factory()->create(['users' => $user->id]);

        $login = $this->send('POST', '/api/auth/login', [
            'email' => 'hash-only@example.com',
            'auth_key' => $authKey,
        ])->assertStatus(200)->json('data.refresh_token');

        $this->assertFalse(Schema::hasColumn('user_seasons', 'refresh_token'));
        $this->assertSame([hash('sha256', $login)], DB::table('user_seasons')->pluck('refresh_token_hash')->all());
        $this->assertNull(DB::table('user_seasons')->value('previous_refresh_token_hash'));

        $rotated = $this->refresh($login)->assertStatus(200)->json('data.refresh_token');

        $this->assertSame([hash('sha256', $rotated)], DB::table('user_seasons')->pluck('refresh_token_hash')->all());
        $this->assertSame(hash('sha256', $login), DB::table('user_seasons')->value('previous_refresh_token_hash'));
        $this->assertStringNotContainsString($login, json_encode(DB::table('user_seasons')->get()));
        $this->assertStringNotContainsString($rotated, json_encode(DB::table('user_seasons')->get()));
    }

    public function test_only_the_authorization_header_parser_is_registered(): void
    {
        $chain = array_map('get_class', $this->app['tymon.jwt.parser']->getChain());

        $this->assertSame([AuthHeaders::class], $chain);
    }

    public function test_token_in_query_string_is_ignored(): void
    {
        $access = JWTAuth::fromUser(User::factory()->create());

        $this->send('GET', "/api/user?token={$access}")->assertStatus(401);
    }

    public function test_token_in_request_body_is_ignored(): void
    {
        $access = JWTAuth::fromUser(User::factory()->create());

        $this->send('PUT', '/api/user', ['token' => $access])->assertStatus(401);
    }

    public function test_token_in_cookie_is_ignored(): void
    {
        $access = JWTAuth::fromUser(User::factory()->create());

        $this->withCredentials()
            ->withUnencryptedCookie('token', $access)
            ->getJson('/api/user')
            ->assertStatus(401);
    }

    public function test_refresh_token_is_not_read_from_the_query_string(): void
    {
        $refresh = $this->issueSession(User::factory()->create());

        $this->send('POST', "/api/auth/refresh-token?refresh_token={$refresh}")->assertStatus(400);
    }

    public function test_logout_revokes_both_tokens_of_the_user(): void
    {
        $user = User::factory()->create();
        $refresh = $this->issueSession($user);
        $access = JWTAuth::fromUser($user);

        $this->logout($access, $refresh)->assertStatus(200);

        $this->assertSame(0, UserSeasons::where('users', $user->id)->count());
        $this->send('GET', '/api/user', bearer: $access)->assertStatus(401);
        $this->refresh($refresh)->assertStatus(401);
    }

    public function test_logout_with_another_users_refresh_token_is_forbidden(): void
    {
        $attacker = User::factory()->create();
        $victim = User::factory()->create();
        $access = JWTAuth::fromUser($attacker);
        $this->issueSession($attacker);
        $victimRefresh = $this->issueSession($victim);

        $this->logout($access, $victimRefresh)
            ->assertStatus(403)
            ->assertJson(['status' => 403, 'data' => null]);

        // Nothing was revoked: both sessions and both tokens still work.
        $this->assertSame(1, UserSeasons::where('users', $attacker->id)->count());
        $this->assertSame(1, UserSeasons::where('users', $victim->id)->count());
        $this->send('GET', '/api/user', bearer: $access)->assertStatus(200);
        $this->refresh($victimRefresh)->assertStatus(200);
    }

    public function test_logout_rejects_an_access_token_as_refresh_token(): void
    {
        $user = User::factory()->create();
        $access = JWTAuth::fromUser($user);

        $this->logout($access, $access)->assertStatus(401);

        $this->send('GET', '/api/user', bearer: $access)->assertStatus(200);
    }

    public function test_logout_rejects_an_unusable_refresh_token(): void
    {
        $user = User::factory()->create();
        $access = JWTAuth::fromUser($user);
        $withoutSession = TokenHelper::generateRefreshToken($user);

        $this->logout($access, 'not-a-jwt')->assertStatus(401);
        $this->logout($access, $withoutSession)->assertStatus(401);

        $this->send('GET', '/api/user', bearer: $access)->assertStatus(200);
    }

    private function logout(string $accessToken, string $refreshToken): TestResponse
    {
        return $this->send('POST', '/api/auth/logout', ['refresh_token' => $refreshToken], $accessToken);
    }

    private function issueSession(User $user): string
    {
        $refreshToken = TokenHelper::generateRefreshToken($user);
        app(UserSessionService::class)->create(['users' => $user->id, 'refresh_token' => $refreshToken]);

        return $refreshToken;
    }

    private function refresh(string $refreshToken, ?string $bearer = null): TestResponse
    {
        return $this->send('POST', '/api/auth/refresh-token', ['refresh_token' => $refreshToken], $bearer);
    }

    /**
     * Send a request with a clean authentication state. The guard and the JWT
     * instances otherwise remember the previous request's token and user for
     * the whole test.
     *
     * @param  array<string, mixed>  $data
     */
    private function send(string $method, string $uri, array $data = [], ?string $bearer = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();
        Facade::clearResolvedInstance('tymon.jwt.auth');
        $this->flushHeaders();

        if ($bearer !== null) {
            $this->withToken($bearer);
        }

        return $this->json($method, $uri, $data);
    }

    /**
     * @return array<string, mixed>
     */
    private function claims(string $token): array
    {
        return json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
    }
}
