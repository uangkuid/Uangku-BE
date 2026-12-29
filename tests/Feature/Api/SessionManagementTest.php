<?php

namespace Tests\Feature\Api;

use App\Filament\Resources\Users\Pages\ListUsers;
use App\Helpers\EncryptionHelper;
use App\Models\PinUnlock;
use App\Models\StaffAccount;
use App\Models\User;
use App\Models\UserConfig;
use App\Models\UserKey;
use App\Models\UserSeasons;
use App\Services\UserSession\UserSessionService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * /api/user/sessions: the devices signed in to an account, and signing them out.
 */
class SessionManagementTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://app.uangku.test';

    private const COOKIE = '__Host-uangku_rt';

    private const EMAIL = 'sessions@example.com';

    private const AUTH_KEY = 'auth-key-sessions';

    private const PIN = '123456';

    private const CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';

    private const SAFARI_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'auth_web.cookie.name' => self::COOKIE,
            'auth_web.cookie.secure' => true,
            'auth_web.allowed_origins' => [self::ORIGIN],
            'jwt.refresh_token_ttl_days' => 7,
            'jwt.refresh_token_grace_seconds' => 60,
        ]);

        $this->user = User::factory()->forEmail(self::EMAIL)->withAuthKey(self::AUTH_KEY)->create();
        UserKey::factory()->create(['users' => $this->user->id, 'hashed_pin' => EncryptionHelper::hashSecret(self::PIN)]);
        UserConfig::create(['users' => $this->user->id, 'is_pin_enabled' => true, 'start_date_month' => null]);
    }

    public function test_lists_the_active_devices_with_this_one_first(): void
    {
        $this->travelTo('2026-03-01 10:00:00');
        $phone = $this->login(self::SAFARI_IPHONE);
        $this->travelTo('2026-03-01 10:10:00');
        $laptop = $this->login(self::CHROME_WINDOWS);
        $this->travelTo('2026-03-01 10:30:00');

        $response = $this->send('GET', '/api/user/sessions', bearer: $phone['token']);

        $response->assertOk()->assertExactJson([
            'status' => 200,
            'message' => 'Success get sessions',
            'data' => [
                [
                    'id' => $this->sessionId($phone),
                    'device_name' => 'Safari on iPhone',
                    'device_type' => 'phone',
                    'is_current' => true,
                    'signed_in_at' => '2026-03-01T17:00:00+07:00',
                    'last_active_at' => '2026-03-01T17:30:00+07:00',
                ],
                [
                    'id' => $this->sessionId($laptop),
                    'device_name' => 'Chrome on Windows',
                    'device_type' => 'computer',
                    'is_current' => false,
                    'signed_in_at' => '2026-03-01T17:10:00+07:00',
                    'last_active_at' => '2026-03-01T17:10:00+07:00',
                ],
            ],
        ]);
    }

    public function test_lists_neither_signed_out_nor_expired_sessions_nor_other_users(): void
    {
        $this->signIn(User::factory()->create());
        $expired = $this->login();
        $signedOut = $this->login();
        $current = $this->login();
        UserSeasons::where('session_id', $this->sessionId($expired))->update(['expires_at' => now()->subMinute()]);
        $this->signOut($current, $this->sessionId($signedOut))->assertOk();

        $response = $this->send('GET', '/api/user/sessions', bearer: $current['token']);

        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->sessionId($current));
    }

    public function test_the_last_active_time_is_written_at_most_every_five_minutes(): void
    {
        $this->travelTo('2026-03-01 10:00:00');
        $session = $this->login();

        $this->travelTo('2026-03-01 10:04:00');
        $this->send('GET', '/api/user', bearer: $session['token'])->assertOk();
        $this->assertSame('10:00:00', $this->row($session)->last_used_at->format('H:i:s'));

        $this->travelTo('2026-03-01 10:06:00');
        $this->send('GET', '/api/user', bearer: $session['token'])->assertOk();
        $this->assertSame('10:06:00', $this->row($session)->last_used_at->format('H:i:s'));
    }

    public function test_a_signed_out_device_loses_access_at_once_and_the_others_stay(): void
    {
        $lost = $this->login();
        $current = $this->login();
        $other = $this->login();

        $this->signOut($current, $this->sessionId($lost))->assertOk();

        $this->send('GET', '/api/user', bearer: $lost['token'])->assertUnauthorized();
        // Its refresh token is refused, and presenting it is not treated as theft.
        $this->refresh($lost['refresh_token'])->assertUnauthorized();
        $this->refresh($lost['refresh_token'])->assertUnauthorized();
        $this->send('GET', '/api/user', bearer: $current['token'])->assertOk();
        $this->refresh($other['refresh_token'])->assertOk();
    }

    public function test_a_token_replaced_just_before_the_sign_out_does_not_revive_the_session(): void
    {
        $lost = $this->login();
        $current = $this->login();
        $rotated = $this->refresh($lost['refresh_token'])->assertOk()->json('data');
        $this->signOut($current, $this->sessionId($lost))->assertOk();

        // Both still within the grace period.
        $this->refresh($lost['refresh_token'])->assertUnauthorized();
        $this->refresh($rotated['refresh_token'])->assertUnauthorized();

        $this->send('GET', '/api/user', bearer: $current['token'])->assertOk();
        $this->assertSame(1, $this->activeSessions());
    }

    public function test_signing_out_a_device_twice_succeeds(): void
    {
        $other = $this->login();
        $current = $this->login();

        $this->signOut($current, $this->sessionId($other))->assertOk();
        $this->signOut($current, $this->sessionId($other))->assertOk();
    }

    public function test_this_device_cannot_be_signed_out_from_the_list(): void
    {
        $current = $this->login();

        $this->signOut($current, strtoupper($this->sessionId($current)))->assertBadRequest();

        $this->send('GET', '/api/user', bearer: $current['token'])->assertOk();
    }

    public function test_another_users_device_cannot_be_signed_out(): void
    {
        $victim = $this->signIn(User::factory()->create());
        $current = $this->login();

        $this->signOut($current, $this->sessionId($victim))->assertOk();

        $this->send('GET', '/api/user', bearer: $victim['token'])->assertOk();
    }

    public function test_signing_out_all_other_devices_keeps_this_one(): void
    {
        $first = $this->login();
        $second = $this->login();
        $current = $this->login();
        $stranger = $this->signIn(User::factory()->create());

        $response = $this->send('DELETE', '/api/user/sessions', bearer: $current['token']);

        $response->assertOk()->assertJsonPath('data.revoked', 2);
        $this->send('GET', '/api/user', bearer: $first['token'])->assertUnauthorized();
        $this->refresh($second['refresh_token'])->assertUnauthorized();
        $this->send('GET', '/api/user', bearer: $stranger['token'])->assertOk();
        $this->refresh($current['refresh_token'])->assertOk();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function routes(): array
    {
        return [
            'list' => ['GET', '/api/user/sessions'],
            'sign out one' => ['DELETE', '/api/user/sessions/0197a1f0-0000-7000-8000-000000000000'],
            'sign out others' => ['DELETE', '/api/user/sessions'],
        ];
    }

    #[DataProvider('routes')]
    public function test_requires_an_access_token(string $method, string $uri): void
    {
        $this->send($method, $uri)->assertUnauthorized();
    }

    public function test_an_access_token_that_names_no_session_is_rejected(): void
    {
        $this->login();

        $this->send('GET', '/api/user', bearer: JWTAuth::fromUser($this->user))->assertUnauthorized();
    }

    public function test_a_refresh_keeps_the_device_and_the_sign_in_time(): void
    {
        $this->travelTo('2026-03-01 10:00:00');
        $session = $this->login(self::CHROME_WINDOWS);
        $this->travelTo('2026-03-02 10:00:00');

        $rotated = $this->refresh($session['refresh_token'])->assertOk()->json('data');

        $this->assertSame($this->sessionId($session), $this->sessionId($rotated));
        $row = $this->row($rotated);
        $this->assertSame('Chrome on Windows', $row->device_name);
        $this->assertSame('2026-03-01 10:00:00', $row->signed_in_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-09 10:00:00', $row->expires_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, $this->activeSessions());
    }

    public function test_logging_out_ends_the_access_token_too(): void
    {
        $session = $this->login();

        $this->send('POST', '/api/auth/logout', ['refresh_token' => $session['refresh_token']], $session['token'])->assertOk();

        $this->send('GET', '/api/user', bearer: $session['token'])->assertUnauthorized();
    }

    public function test_a_logged_out_refresh_token_does_not_sign_the_other_devices_out(): void
    {
        $left = $this->login();
        $other = $this->login();
        $this->send('POST', '/api/auth/logout', ['refresh_token' => $left['refresh_token']], $left['token'])->assertOk();

        $this->refresh($left['refresh_token'])->assertUnauthorized();
        $this->refresh($left['refresh_token'])->assertUnauthorized();

        $this->send('GET', '/api/user', bearer: $other['token'])->assertOk();
        $this->refresh($other['refresh_token'])->assertOk();
    }

    public function test_a_sign_out_reaches_a_token_that_is_only_accepted_by_the_leeway(): void
    {
        $this->allowLeeway(60);
        $this->travelTo('2026-03-01 10:00:00');
        $session = $this->login();
        $this->travelTo('2026-03-08 10:00:30');

        app(UserSessionService::class)->signOutAllSessions($this->user);

        $this->refresh($session['refresh_token'])->assertUnauthorized();
        $this->assertSame(0, $this->activeSessions());
    }

    public function test_a_login_keeps_a_signed_out_session_while_the_leeway_accepts_its_token(): void
    {
        $this->allowLeeway(60);
        $this->travelTo('2026-03-01 10:00:00');
        $lost = $this->login();
        app(UserSessionService::class)->signOutAllSessions($this->user);
        $this->travelTo('2026-03-08 10:00:30');
        $current = $this->login();
        $this->travelTo('2026-03-08 10:00:40');

        $this->refresh($lost['refresh_token'])->assertUnauthorized();

        $this->send('GET', '/api/user', bearer: $current['token'])->assertOk();
    }

    public function test_a_web_login_with_the_browsers_own_cookie_goes_on_with_its_session(): void
    {
        $first = $this->webLogin();

        $second = $this->webLogin($first['cookie']);

        $this->assertSame($this->sessionId($first), $this->sessionId($second));
        $this->assertSame(1, $this->activeSessions());
    }

    public function test_a_web_login_with_a_signed_out_cookie_opens_a_new_session(): void
    {
        $first = $this->webLogin();
        $current = $this->login();
        $this->signOut($current, $this->sessionId($first))->assertOk();

        $second = $this->webLogin($first['cookie']);

        $this->assertNotSame($this->sessionId($first), $this->sessionId($second));
        $this->send('GET', '/api/user', bearer: $second['token'])->assertOk();
    }

    public function test_a_web_login_leaves_another_accounts_session_alone(): void
    {
        $stranger = $this->signIn(User::factory()->create());

        $session = $this->webLogin($stranger['refresh_token']);

        $this->assertNotSame($this->sessionId($stranger), $this->sessionId($session));
        $this->send('GET', '/api/user', bearer: $stranger['token'])->assertOk();
    }

    public function test_a_login_drops_the_expired_sessions(): void
    {
        $old = $this->login();
        UserSeasons::where('session_id', $this->sessionId($old))->update(['expires_at' => now()->subMinute()]);

        $this->login();

        $this->assertSame(1, UserSeasons::where('users', $this->user->id)->count());
    }

    public function test_signing_out_a_device_ends_its_pin_unlock_only(): void
    {
        $lost = $this->login();
        $current = $this->login();
        $lostDevice = $this->enrolPin($lost);
        $currentDevice = $this->enrolPin($current);

        $this->signOut($current, $this->sessionId($lost))->assertOk();

        $this->assertNull(PinUnlock::find($lostDevice));
        $this->assertNotNull(PinUnlock::find($currentDevice));
    }

    public function test_a_pin_unlock_moves_the_enrolment_to_the_session_that_used_it(): void
    {
        $enrolled = $this->login();
        $unlockedIn = $this->login();
        $current = $this->login();
        $device = $this->enrolPin($enrolled);
        $this->send('POST', "/api/auth/pin/devices/{$device}/unlock", ['pin' => self::PIN], $unlockedIn['token'])->assertOk();

        $this->signOut($current, $this->sessionId($unlockedIn))->assertOk();

        $this->assertNull(PinUnlock::find($device));
    }

    public function test_signing_out_all_other_devices_ends_every_pin_unlock_not_of_this_one(): void
    {
        $other = $this->login();
        $current = $this->login();
        $otherDevice = $this->enrolPin($other);
        $currentDevice = $this->enrolPin($current);
        // Enrolled before enrolments were tied to a session.
        $untied = PinUnlock::create(['users' => $this->user->id, 'secret' => 'sealed', 'expires_at' => now()->addDay()]);

        $this->send('DELETE', '/api/user/sessions', bearer: $current['token'])->assertOk();

        $this->assertNull(PinUnlock::find($otherDevice));
        $this->assertNull(PinUnlock::find($untied->id));
        $this->assertNotNull(PinUnlock::find($currentDevice));
    }

    /** @return array<string, array{0: bool}> */
    public static function pinDeviceRequests(): array
    {
        return ['enrolling' => [false], 'unlocking' => [true]];
    }

    #[DataProvider('pinDeviceRequests')]
    public function test_a_sign_out_that_raced_a_pin_request_leaves_no_enrolment_behind(bool $unlocking): void
    {
        $current = $this->login();
        $lost = $this->login();
        $device = $unlocking ? $this->enrolPin($current) : null;
        $uri = $unlocking ? "/api/auth/pin/devices/{$device}/unlock" : '/api/auth/pin/devices';
        $lostId = $this->sessionId($lost);
        // As the PIN transaction begins, after token.access let the request in.
        Event::listen(TransactionBeginning::class, function () use ($lostId): void {
            UserSeasons::where('session_id', $lostId)->update(['revoked_at' => now()]);
        });

        $this->send('POST', $uri, ['pin' => '000000'], $lost['token'])->assertUnauthorized();

        $this->assertSame(0, PinUnlock::where('session_id', $lostId)->count());
        // Refused before the PIN is looked at, so the guess is not counted.
        $this->assertSame(0, UserKey::where('users', $this->user->id)->value('pin_failed_attempts'));
    }

    public function test_force_logout_by_staff_signs_every_device_out_quietly(): void
    {
        $session = $this->login();
        $staff = StaffAccount::create(['name' => 'Staff', 'email' => 'staff@uangku.test', 'password' => bcrypt('password')]);
        $role = Role::findOrCreate('session-support', 'web');
        foreach (['ViewAny:User', 'User:ForceLogout'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $staff->assignRole($role);
        $this->actingAs($staff, 'web');
        Filament::setCurrentPanel(Filament::getPanel('staffsus'));

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('forceLogout')->table($this->user))
            ->assertHasNoActionErrors();

        $this->assertSame(0, $this->activeSessions());
        // Kept as signed out, so that the device's refresh is not taken for theft later.
        $this->assertNotNull($this->row($session)->revoked_at);
    }

    private function allowLeeway(int $seconds): void
    {
        config(['jwt.leeway' => $seconds]);
        app('tymon.jwt.claim.factory')->setLeeway($seconds);
    }

    /**
     * @return array{token: string, refresh_token: string}
     */
    private function login(?string $userAgent = null): array
    {
        return $this->send(
            'POST',
            '/api/auth/login',
            ['email' => self::EMAIL, 'auth_key' => self::AUTH_KEY],
            headers: array_filter(['User-Agent' => $userAgent]),
        )->assertOk()->json('data');
    }

    /**
     * @return array{token: string, cookie: string}
     */
    private function webLogin(?string $cookie = null): array
    {
        $response = $this->send(
            'POST',
            '/api/auth/login',
            ['email' => self::EMAIL, 'auth_key' => self::AUTH_KEY],
            headers: ['X-Client-Type' => 'web', 'Origin' => self::ORIGIN],
            cookie: $cookie,
        )->assertOk();

        return ['token' => $response->json('data.token'), 'cookie' => $response->getCookie(self::COOKIE, decrypt: false)->getValue()];
    }

    private function refresh(string $refreshToken): TestResponse
    {
        return $this->send('POST', '/api/auth/refresh-token', ['refresh_token' => $refreshToken]);
    }

    /**
     * @param  array{token: string}  $session  who signs out
     */
    private function signOut(array $session, string $sessionId): TestResponse
    {
        return $this->send('DELETE', "/api/user/sessions/{$sessionId}", bearer: $session['token']);
    }

    /**
     * @param  array{token: string}  $session
     * @return string the id of the enrolment
     */
    private function enrolPin(array $session): string
    {
        return $this->send('POST', '/api/auth/pin/devices', ['pin' => self::PIN], $session['token'])->assertOk()->json('data.id');
    }

    /**
     * Read without verifying, as some tests travel past the token's expiry.
     *
     * @param  array{token: string}  $session
     */
    private function sessionId(array $session): string
    {
        return json_decode(base64_decode(strtr(explode('.', $session['token'])[1], '-_', '+/')), true)['sid'];
    }

    /**
     * @param  array{token: string}  $session
     */
    private function row(array $session): UserSeasons
    {
        return UserSeasons::where('session_id', $this->sessionId($session))->sole();
    }

    private function activeSessions(): int
    {
        return UserSeasons::where('users', $this->user->id)->whereNull('revoked_at')->count();
    }

    /**
     * Send a request with clean authentication, header and cookie state, as separate requests
     * from separate devices have (see JwtHardeningTest::send).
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
        $this->unencryptedCookies = $cookie === null ? [] : [self::COOKIE => $cookie];

        if ($bearer !== null) {
            $this->withToken($bearer);
        }

        return $this->withHeaders($headers)->json($method, $uri, $data);
    }
}
