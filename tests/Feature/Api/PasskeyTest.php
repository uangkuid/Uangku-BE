<?php

namespace Tests\Feature\Api;

use App\Enums\UserStatus;
use App\Exceptions\ConfigurationException;
use App\Exceptions\PasskeyException;
use App\Exceptions\SessionException;
use App\Helpers\EncryptionHelper;
use App\Helpers\WebAuthn;
use App\Models\Passkey;
use App\Models\User;
use App\Models\UserConfig;
use App\Models\UserKey;
use App\Models\UserSeasons;
use App\Repositories\Otp\OtpRepository;
use App\Repositories\Redis\RedisRepository;
use App\Repositories\S3\S3Repository;
use App\Services\Passkey\PasskeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\CryptoFixtures;
use Tests\Concerns\FakePasskey;
use Tests\TestCase;

/**
 * Passkeys (docs/encryption.md §11.2): adding one takes the password and an e-mailed code, removing
 * one the code, and using one signs in or unlocks with the keys sealed for it.
 */
class PasskeyTest extends TestCase
{
    use CryptoFixtures;
    use RefreshDatabase;

    private const AUTH_KEY = 'auth-key-passkey';

    private const WEB_ORIGIN = 'https://app.orata.id';

    private User $user;

    private string $email;

    private string $token;

    private string $wrappedKey;

    private string $wrappedSignKey;

    /** @var list<array{email: string, subject: string, content: string}> */
    private array $mails = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['passkey.rp_id' => 'orata.id', 'passkey.allowed_origins' => [self::WEB_ORIGIN]]);
        $this->withoutDefer();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->mock(OtpRepository::class)->shouldReceive('sendEmail')->andReturnUsing(
            function (string $email, string $subject, string $content): void {
                $this->mails[] = compact('email', 'subject', 'content');
            }
        );

        $this->email = 'passkey-'.uniqid().'@example.com';
        $this->user = $this->makeUser($this->email);
        $this->token = $this->actingWithToken($this->user);
        $this->wrappedKey = EncryptionHelper::aesGcmEncrypt('rsa private key', random_bytes(32));
        $this->wrappedSignKey = EncryptionHelper::aesGcmEncrypt('signing private key', random_bytes(32));
    }

    protected function tearDown(): void
    {
        foreach (['passkey-add', 'passkey-remove', 'forgot-password'] as $prefix) {
            app(RedisRepository::class)->deleteRedis("{$prefix}:{$this->email}");
        }

        parent::tearDown();
    }

    private function makeUser(string $email): User
    {
        $user = User::factory()->forEmail($email)->withAuthKey(self::AUTH_KEY)->create();
        UserKey::factory()->create(['users' => $user->id]);
        UserConfig::create(['users' => $user->id, 'is_pin_enabled' => false, 'start_date_month' => null]);

        return $user->fresh();
    }

    /** The guard keeps the user and token of the request before it, which a real request never sees. */
    private function forgetRequest(): void
    {
        app('tymon.jwt')->unsetToken();
        app('tymon.jwt.auth')->unsetToken();
        app('auth')->forgetGuards();
        $this->flushHeaders();
    }

    private function api(string $method, string $uri, array $body = [], ?string $token = null): TestResponse
    {
        $this->forgetRequest();

        return $this->withToken($token ?? $this->token)->json($method, "/api/{$uri}", $body);
    }

    /** The code of the last issued session, read where the server keeps it. */
    private function code(string $type): array
    {
        $session = json_decode(app(RedisRepository::class)->getRedis("{$type}:{$this->email}"), true);

        return ['otp' => $session['otp'], 'uuid' => $session['uuid']];
    }

    private function creationOptions(?string $token = null): array
    {
        $this->api('POST', 'user/passkeys/code', ['auth_key' => self::AUTH_KEY], $token)->assertOk();

        return $this->api('POST', 'user/passkeys/options', $this->code('passkey-add'), $token)->assertOk()->json('data');
    }

    private function register(FakePasskey $passkey, array $creation, array $change = []): TestResponse
    {
        return $this->api('POST', 'user/passkeys', [
            'challenge_id' => $creation['challenge_id'],
            'credential' => $passkey->create($creation['options']),
            'name' => 'Windows Hello',
            'wrapped_private_key' => $this->wrappedKey,
            'wrapped_sign_private_key' => $this->wrappedSignKey,
            ...$change,
        ]);
    }

    private function addPasskey(): FakePasskey
    {
        $passkey = new FakePasskey;
        $this->register($passkey, $this->creationOptions())->assertOk();

        return $passkey;
    }

    private function login(FakePasskey $passkey, array $change = [], array $headers = []): TestResponse
    {
        $this->forgetRequest();
        $start = $this->postJson('/api/auth/passkey/login/options')->assertOk()->json('data');

        return $this->postJson('/api/auth/passkey/login', [
            'challenge_id' => $start['challenge_id'],
            'credential' => $passkey->get($start['options']),
            'can_unlock' => true,
            ...$change,
        ], $headers);
    }

    private function startRemoving(): Passkey
    {
        $passkey = Passkey::where('users', $this->user->id)->firstOrFail();
        $this->api('POST', "user/passkeys/{$passkey->id}/code")->assertOk()->assertJsonPath('data.email', $this->email);

        return $passkey;
    }

    private function resetPassword(): void
    {
        $code = ['otp' => '111111', 'uuid' => 'uuid-reset'];
        app(RedisRepository::class)->storeRedis("forgot-password:{$this->email}", json_encode(['email' => $this->email, ...$code]), 300);

        $this->postJson('/api/auth/reset-password', [
            'email' => $this->email,
            'new_salt' => self::rawSalt(),
            'new_auth_key' => 'new-auth-key',
            'new_public_key' => self::rsaPublicKey(),
            'new_wrapped_private_key' => 'new-wrapped',
            'new_sign_public_key' => self::ecPublicKey(),
            'new_wrapped_sign_private_key' => 'new-wrapped-sign',
            ...$code,
        ])->assertOk();
    }

    public function test_a_passkey_can_be_added_and_the_owner_is_told_by_email(): void
    {
        $passkey = new FakePasskey;
        $creation = $this->creationOptions();

        $response = $this->register($passkey, $creation, ['name' => '<b>Laptop</b>'])->assertOk();

        $this->assertSame('required', $creation['options']['authenticatorSelection']['userVerification']);
        $this->assertSame('required', $creation['options']['authenticatorSelection']['residentKey']);
        $this->assertSame('none', $creation['options']['attestation']);
        $this->assertSame(['id' => 'orata.id', 'name' => 'Orata'], $creation['options']['rp']);
        $this->assertSame(['id', 'credential_id', 'name', 'created_at', 'last_used_at'], array_keys($response->json('data')));
        $this->assertNull($response->json('data.last_used_at'));
        $this->assertDatabaseHas('passkeys', [
            'id' => $response->json('data.id'),
            'users' => $this->user->id,
            'wrapped_private_key' => $this->wrappedKey,
            'wrapped_sign_private_key' => $this->wrappedSignKey,
        ]);

        $notice = end($this->mails);
        $this->assertSame($this->email, $notice['email']);
        $this->assertStringContainsString('A passkey was added', $notice['subject']);
        $this->assertStringContainsString('&lt;b&gt;Laptop&lt;/b&gt;', $notice['content']);
    }

    public function test_list_shows_only_own_passkeys_and_the_profile_counts_them(): void
    {
        $this->addPasskey();
        $otherToken = $this->signIn($this->makeUser('other-'.uniqid().'@example.com'))['token'];

        $this->api('GET', 'user/passkeys')->assertOk()
            ->assertJsonCount(1, 'data.passkeys')
            ->assertJsonPath('data.passkeys.0.name', 'Windows Hello')
            ->assertJsonPath('data.max', 10)
            ->assertJsonMissingPath('data.passkeys.0.wrapped_private_key');
        $this->api('GET', 'user')->assertOk()->assertJsonPath('data.config.passkey_count', 1);
        $this->api('GET', 'user/passkeys', token: $otherToken)->assertOk()->assertJsonCount(0, 'data.passkeys');
    }

    public function test_the_code_is_only_sent_for_the_right_password(): void
    {
        $this->api('POST', 'user/passkeys/code', ['auth_key' => 'wrong'])
            ->assertBadRequest()->assertJsonPath('data.reason', 'invalid_credentials');

        $this->assertSame([], $this->mails);
        $this->assertNull(app(RedisRepository::class)->getRedis("passkey-add:{$this->email}"));
    }

    public function test_sending_codes_is_limited_per_account(): void
    {
        $this->withMiddleware(ThrottleRequests::class);

        for ($i = 0; $i < 5; $i++) {
            $this->api('POST', 'user/passkeys/code', ['auth_key' => 'wrong'])->assertBadRequest();
        }

        $this->api('POST', 'user/passkeys/code', ['auth_key' => self::AUTH_KEY])->assertTooManyRequests();
    }

    public function test_adding_is_refused_without_a_code(): void
    {
        $this->api('POST', 'user/passkeys/options')->assertBadRequest();
        $this->api('POST', 'user/passkeys/options', ['otp' => '123456', 'uuid' => 'x'])
            ->assertBadRequest()->assertJsonPath('data.reason', 'code_expired');
        $this->api('POST', 'user/passkeys/options', ['grant' => Str::uuid()->toString()])
            ->assertBadRequest()->assertJsonPath('data.reason', 'code_expired');
    }

    public function test_the_fifth_wrong_code_burns_it(): void
    {
        $this->api('POST', 'user/passkeys/code', ['auth_key' => self::AUTH_KEY])->assertOk();
        $code = $this->code('passkey-add');

        for ($i = 0; $i < 4; $i++) {
            $this->api('POST', 'user/passkeys/options', [...$code, 'otp' => '000000'])
                ->assertBadRequest()->assertJsonPath('data.reason', 'code_invalid');
        }
        $this->api('POST', 'user/passkeys/options', [...$code, 'otp' => '000000'])
            ->assertBadRequest()->assertJsonPath('data.reason', 'code_burned');
        $this->api('POST', 'user/passkeys/options', $code)
            ->assertBadRequest()->assertJsonPath('data.reason', 'code_expired');
    }

    public function test_a_code_only_works_in_the_session_it_was_sent_to(): void
    {
        $this->api('POST', 'user/passkeys/code', ['auth_key' => self::AUTH_KEY])->assertOk();
        $otherSession = $this->signIn($this->user)['token'];

        $this->api('POST', 'user/passkeys/options', $this->code('passkey-add'), $otherSession)
            ->assertBadRequest()->assertJsonPath('data.reason', 'code_expired');
    }

    public function test_the_grant_allows_another_try_without_a_new_code_for_five_minutes(): void
    {
        $first = $this->creationOptions();

        $second = $this->api('POST', 'user/passkeys/options', ['grant' => $first['grant']])->assertOk()->json('data');
        $this->assertNotSame($first['challenge_id'], $second['challenge_id']);

        $this->travel(301)->seconds();
        $this->api('POST', 'user/passkeys/options', ['grant' => $first['grant']])
            ->assertBadRequest()->assertJsonPath('data.reason', 'code_expired');
    }

    public function test_one_code_adds_one_passkey(): void
    {
        $first = $this->creationOptions();
        $second = $this->api('POST', 'user/passkeys/options', ['grant' => $first['grant']])->json('data');
        $this->register(new FakePasskey, $first)->assertOk();

        $this->register(new FakePasskey, $second)->assertBadRequest()->assertJsonPath('data.reason', 'code_expired');

        $this->assertDatabaseCount('passkeys', 1);
    }

    public function test_the_same_credential_cannot_be_added_twice(): void
    {
        $passkey = $this->addPasskey();
        $creation = $this->creationOptions();

        $this->assertCount(1, $creation['options']['excludeCredentials']);
        $this->register($passkey, $creation)->assertConflict()->assertJsonPath('data.reason', 'passkey_exists');
    }

    public function test_an_account_holds_at_most_ten_passkeys(): void
    {
        config(['passkey.max_per_user' => 1]);
        $late = $this->creationOptions();
        $this->addPasskey();

        $this->register(new FakePasskey, $late)->assertConflict()->assertJsonPath('data.reason', 'passkey_limit');
        $this->api('POST', 'user/passkeys/code', ['auth_key' => self::AUTH_KEY])
            ->assertConflict()->assertJsonPath('data.reason', 'passkey_limit');
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function untrustedCeremonies(): array
    {
        return [
            'another origin' => ['origin', 'https://evil.example'],
            'another subdomain' => ['origin', 'https://blog.orata.id'],
            'another domain id' => ['rpId', 'evil.example'],
            'no user verification' => ['userVerified', false],
        ];
    }

    #[DataProvider('untrustedCeremonies')]
    public function test_untrusted_ceremonies_are_refused(string $property, mixed $value): void
    {
        $untrusted = new FakePasskey;
        $untrusted->{$property} = $value;
        $this->register($untrusted, $this->creationOptions())
            ->assertBadRequest()->assertJsonPath('data.reason', 'passkey_invalid');
        $this->assertDatabaseCount('passkeys', 0);

        $passkey = $this->addPasskey();
        $passkey->{$property} = $value;
        $this->login($passkey)->assertBadRequest()->assertJsonPath('data.reason', 'passkey_invalid');
        $this->assertNull(Passkey::first()->last_used_at);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function prfResults(): array
    {
        $prf = ['prf' => ['enabled' => true, 'results' => ['first' => 'secret']]];

        return [
            'where browsers put it' => [['clientExtensionResults' => $prf]],
            'in a list' => [['clientExtensionResults' => [$prf]]],
            'in the response' => [['response' => ['clientExtensionResults' => $prf]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $leak
     */
    #[DataProvider('prfResults')]
    public function test_the_prf_result_is_never_accepted(array $leak): void
    {
        $passkey = new FakePasskey;
        $creation = $this->creationOptions();
        $credential = $passkey->create($creation['options']);

        $this->register($passkey, $creation, ['credential' => array_replace_recursive($credential, $leak)])
            ->assertBadRequest()->assertJsonStructure(['data' => ['credential']]);

        $this->assertDatabaseCount('passkeys', 0);
    }

    public function test_wrapped_keys_must_be_sealed(): void
    {
        $this->register(new FakePasskey, $this->creationOptions(), ['wrapped_private_key' => base64_encode('plain')])
            ->assertBadRequest()->assertJsonStructure(['data' => ['wrapped_private_key']]);
    }

    public function test_login_starts_a_session_and_returns_the_keys_sealed_for_the_passkey(): void
    {
        $passkey = $this->addPasskey();
        $userKey = UserKey::where('users', $this->user->id)->first();

        $response = $this->login($passkey)->assertOk()
            ->assertJsonPath('data.id', $this->user->id)
            ->assertJsonPath('data.passkey_wrapped_private_key', $this->wrappedKey)
            ->assertJsonPath('data.passkey_wrapped_sign_private_key', $this->wrappedSignKey)
            ->assertJsonPath('data.wrapped_private_key', $userKey->private_key)
            ->assertJsonPath('data.salt', $userKey->salt)
            ->assertJsonPath('data.iterations', $userKey->iterations);

        $this->assertNotEmpty($response->json('data.refresh_token'));
        $this->api('GET', 'user/passkeys', token: $response->json('data.token'))->assertOk();
        $this->assertNotNull(Passkey::first()->last_used_at);
    }

    public function test_a_failing_avatar_leaves_the_sessions_as_they_were(): void
    {
        // Before the first request: the route keeps the controller that one built.
        $this->mock(S3Repository::class)->shouldReceive('getData')->andThrow(new RuntimeException('Redis is down'));
        $passkey = $this->addPasskey();
        $this->user->forceFill(['avatar' => 'photo.jpg'])->save();
        $sessions = UserSeasons::count();

        $this->login($passkey)->assertStatus(500);

        $this->assertSame($sessions, UserSeasons::count());
    }

    public function test_web_login_gets_the_refresh_token_only_as_a_cookie(): void
    {
        config(['auth_web.allowed_origins' => [self::WEB_ORIGIN]]);
        $passkey = $this->addPasskey();

        $this->login($passkey, headers: ['X-Client-Type' => 'web', 'Origin' => self::WEB_ORIGIN])->assertOk()
            ->assertJsonMissingPath('data.refresh_token')
            ->assertCookie(config('auth_web.cookie.name'), null, false);
        $this->login($passkey, headers: ['X-Client-Type' => 'web', 'Origin' => 'https://evil.example'])->assertForbidden();
    }

    public function test_a_client_that_cannot_unlock_only_learns_the_email(): void
    {
        $passkey = $this->addPasskey();
        $sessions = UserSeasons::count();

        $response = $this->login($passkey, ['can_unlock' => false])->assertOk();

        $this->assertSame(['email' => $this->email], $response->json('data'));
        $this->assertSame($sessions, UserSeasons::count());
    }

    public function test_an_unknown_passkey_cannot_sign_in(): void
    {
        $this->login(new FakePasskey)->assertStatus(410)->assertJsonPath('data.reason', 'passkey_unknown');
    }

    public function test_a_blocked_account_cannot_sign_in(): void
    {
        $passkey = $this->addPasskey();
        $this->user->update(['status' => UserStatus::Banned]);
        $sessions = UserSeasons::count();

        $this->login($passkey)->assertBadRequest()->assertJsonMissingPath('data.token');

        $this->assertSame($sessions, UserSeasons::count());
    }

    public function test_a_challenge_answers_one_request_of_its_own_kind(): void
    {
        $passkey = $this->addPasskey();
        $start = $this->postJson('/api/auth/passkey/login/options')->json('data');
        $body = ['challenge_id' => $start['challenge_id'], 'credential' => $passkey->get($start['options']), 'can_unlock' => true];

        $this->api('POST', 'auth/passkey/unlock', $body)->assertBadRequest()->assertJsonPath('data.reason', 'passkey_invalid');
        $this->postJson('/api/auth/passkey/login', $body)->assertOk();
        $this->postJson('/api/auth/passkey/login', $body)->assertBadRequest()->assertJsonPath('data.reason', 'passkey_invalid');
    }

    public function test_a_signature_of_another_key_is_refused(): void
    {
        $passkey = $this->addPasskey();
        $forged = new FakePasskey;
        $forged->create(['user' => ['id' => rtrim(strtr(base64_encode($this->user->id), '+/', '-_'), '=')], 'challenge' => 'x']);
        $forged->id = $passkey->id;

        $this->login($forged)->assertBadRequest()->assertJsonPath('data.reason', 'passkey_invalid');
    }

    public function test_a_counter_that_does_not_rise_is_refused(): void
    {
        $passkey = $this->addPasskey();
        $passkey->counter = 5;
        $this->login($passkey)->assertOk();

        $this->login($passkey)->assertBadRequest()->assertJsonPath('data.reason', 'passkey_invalid');
        $passkey->counter = 6;
        $this->login($passkey)->assertOk();
    }

    public function test_malformed_credentials_are_refused(): void
    {
        $start = $this->postJson('/api/auth/passkey/login/options')->json('data');

        $this->postJson('/api/auth/passkey/login', [
            'challenge_id' => $start['challenge_id'],
            'credential' => ['id' => ['x'], 'rawId' => 1, 'type' => 'public-key', 'response' => 'x'],
            'can_unlock' => true,
        ])->assertBadRequest()->assertJsonPath('data.reason', 'passkey_invalid');
    }

    public function test_unlock_returns_the_keys_and_keeps_the_session(): void
    {
        $passkey = $this->addPasskey();
        $sessions = UserSeasons::count();
        $start = $this->api('POST', 'auth/passkey/unlock/options')->assertOk()->json('data');

        $this->assertCount(1, $start['options']['allowCredentials']);
        $this->api('POST', 'auth/passkey/unlock', [
            'challenge_id' => $start['challenge_id'],
            'credential' => $passkey->get($start['options']),
        ])->assertOk()
            ->assertJsonPath('data.passkey_wrapped_private_key', $this->wrappedKey)
            ->assertJsonMissingPath('data.token');
        $this->assertSame($sessions, UserSeasons::count());
    }

    public function test_a_passkey_of_another_account_does_not_unlock_this_one(): void
    {
        $foreign = $this->addPasskey();
        $this->email = 'second-'.uniqid().'@example.com';
        $this->token = $this->actingWithToken($this->makeUser($this->email));
        $this->api('POST', 'auth/passkey/unlock/options')->assertStatus(410);
        $this->addPasskey();
        $start = $this->api('POST', 'auth/passkey/unlock/options')->assertOk()->json('data');

        $this->api('POST', 'auth/passkey/unlock', [
            'challenge_id' => $start['challenge_id'],
            'credential' => $foreign->get($start['options']),
        ])->assertStatus(410)->assertJsonPath('data.reason', 'passkey_unknown');
    }

    public function test_a_passkey_can_be_renamed_by_its_owner_only(): void
    {
        $this->addPasskey();
        $id = Passkey::first()->id;
        $otherToken = $this->signIn($this->makeUser('other-'.uniqid().'@example.com'))['token'];

        $this->api('PUT', "user/passkeys/{$id}", ['name' => str_repeat('a', 41)])->assertBadRequest();
        $this->api('PUT', "user/passkeys/{$id}", ['name' => 'Stolen'], $otherToken)->assertStatus(410);
        $this->api('PUT', "user/passkeys/{$id}", ['name' => 'Work laptop'])->assertOk()->assertJsonPath('data.name', 'Work laptop');

        $this->assertDatabaseHas('passkeys', ['id' => $id, 'name' => 'Work laptop']);
    }

    public function test_removing_needs_the_emailed_code(): void
    {
        $passkey = $this->addPasskey();
        $id = Passkey::first()->id;

        $this->api('DELETE', "user/passkeys/{$id}")->assertBadRequest();
        $this->api('DELETE', "user/passkeys/{$id}", ['otp' => '123456', 'uuid' => 'x'])
            ->assertBadRequest()->assertJsonPath('data.reason', 'code_expired');
        $this->startRemoving();
        $code = $this->code('passkey-remove');
        $this->api('DELETE', "user/passkeys/{$id}", [...$code, 'otp' => '000000'])
            ->assertBadRequest()->assertJsonPath('data.reason', 'code_invalid');
        $this->assertDatabaseCount('passkeys', 1);

        $this->api('DELETE', "user/passkeys/{$id}", $code)->assertOk();
        $this->assertDatabaseCount('passkeys', 0);
        $this->api('DELETE', "user/passkeys/{$id}", $code)->assertOk();
        $this->login($passkey)->assertStatus(410);
    }

    public function test_a_removal_code_only_works_for_the_passkey_it_was_sent_for(): void
    {
        $this->addPasskey();
        $this->startRemoving();
        $first = Passkey::first()->id;
        $code = $this->code('passkey-remove');
        $this->addPasskey();
        $second = Passkey::where('id', '!=', $first)->first()->id;

        $this->api('DELETE', "user/passkeys/{$second}", $code)
            ->assertBadRequest()->assertJsonPath('data.reason', 'code_expired');

        $this->assertDatabaseCount('passkeys', 2);
    }

    public function test_a_passkey_of_another_account_cannot_be_removed(): void
    {
        $this->addPasskey();
        $id = Passkey::first()->id;
        $otherToken = $this->signIn($this->makeUser('other-'.uniqid().'@example.com'))['token'];

        $this->api('POST', "user/passkeys/{$id}/code", token: $otherToken)->assertStatus(410);
        $this->api('DELETE', "user/passkeys/{$id}", ['otp' => '1', 'uuid' => 'x'], $otherToken)->assertOk();

        $this->assertDatabaseCount('passkeys', 1);
    }

    public function test_a_password_reset_drops_every_passkey(): void
    {
        $passkey = $this->addPasskey();

        $this->resetPassword();

        $this->assertDatabaseCount('passkeys', 0);
        $this->login($passkey)->assertStatus(410);
    }

    /**
     * The race a request loses when the credentials change, or its session is signed out, after
     * token.access let it in: the service still holds the user as it was then.
     */
    #[TestWith(['credentials'])]
    #[TestWith(['session'])]
    public function test_a_passkey_is_not_stored_once_the_account_changed(string $change): void
    {
        $creation = $this->creationOptions();
        $user = $this->user->fresh();
        $sessionId = UserSeasons::where('users', $user->id)->first()->session_id;
        $change === 'credentials'
            ? DB::table('users')->where('id', $user->id)->increment('token_version')
            : UserSeasons::where('session_id', $sessionId)->update(['revoked_at' => now()]);

        try {
            app(PasskeyService::class)->register(
                $user, $sessionId, $creation['challenge_id'], (new FakePasskey)->create($creation['options']),
                'Late', $this->wrappedKey, $this->wrappedSignKey,
            );
            $this->fail('The passkey was stored.');
        } catch (SessionException) {
            $this->assertDatabaseCount('passkeys', 0);
        }
    }

    public function test_passkeys_are_off_without_an_allowed_origin(): void
    {
        config(['passkey.allowed_origins' => []]);

        $this->postJson('/api/auth/passkey/login/options')
            ->assertStatus(503)->assertJsonPath('data.reason', 'passkey_unavailable');
        $this->expectException(PasskeyException::class);
        WebAuthn::verifyCreation(
            WebAuthn::parse((new FakePasskey)->create(['user' => ['id' => 'eA'], 'challenge' => 'eA'])),
            WebAuthn::creationOptions($this->user, $this->email, 'x'),
        );
    }

    #[TestWith(['orata.id', 'https://evil.example'])]
    #[TestWith(['orata.id', 'https://evilorata.id'])]
    #[TestWith(['orata.id', 'http://app.orata.id'])]
    #[TestWith(['orata.id', 'https://app.orata.id/path'])]
    #[TestWith(['https://orata.id', 'https://app.orata.id'])]
    public function test_unsafe_configuration_is_refused_at_boot(string $rpId, string $origin): void
    {
        config(['passkey.rp_id' => $rpId, 'passkey.allowed_origins' => [$origin]]);

        $this->expectException(ConfigurationException::class);

        WebAuthn::assertValidConfig();
    }

    public function test_local_development_configuration_is_accepted(): void
    {
        config(['passkey.rp_id' => 'localhost', 'passkey.allowed_origins' => ['http://localhost:5173']]);

        $this->expectNotToPerformAssertions();

        WebAuthn::assertValidConfig();
    }
}
