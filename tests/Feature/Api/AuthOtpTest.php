<?php

namespace Tests\Feature\Api;

use App\Helpers\EncryptionHelper;
use App\Helpers\OtpAttempts;
use App\Helpers\TokenHelper;
use App\Models\PinUnlock;
use App\Models\User;
use App\Models\UserKey;
use App\Repositories\Otp\OtpRepository;
use App\Repositories\Redis\RedisRepository;
use App\Repositories\Redis\RedisRepositoryImplement;
use App\Services\Auth\AuthServiceImplement;
use App\Services\UserSession\UserSessionService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * OTP checks of the auth flows (register, reset password, change password) and
 * the rate limits of those routes and of /api/otp/send/*: a session without an
 * issued OTP is a clean 400, the OTP is compared strictly, and neither guessing
 * nor sending can be repeated without bound.
 */
class AuthOtpTest extends TestCase
{
    use CryptoFixtures;
    use RefreshDatabase;

    private const OTP = '111111';

    private const UUID = 'uuid-auth-otp-1';

    private const OLD_AUTH_KEY = 'old-auth-key-otp';

    private const NEW_AUTH_KEY = 'new-auth-key-otp';

    private const REGISTER = '/api/auth/register';

    private const RESET = '/api/auth/reset-password';

    private const CHANGE = '/api/auth/change-password';

    private User $user;

    private string $email;

    private string $newEmail;

    private string $token;

    /** @var list<string> */
    private array $redisKeys = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->email = 'auth-otp-'.uniqid().'@example.com';
        $this->newEmail = 'auth-otp-new-'.uniqid().'@example.com';
        $this->user = User::factory()->forEmail($this->email)->create([
            'password' => EncryptionHelper::hashSecret(self::OLD_AUTH_KEY),
        ]);
        UserKey::factory()->create(['users' => $this->user->id]);

        $this->token = auth('api')->login($this->user);
    }

    protected function tearDown(): void
    {
        $redis = app(RedisRepository::class);

        foreach (['register', 'forgot-password', 'change-password', 'pin', 'forgot-pin'] as $prefix) {
            foreach ([$this->email, $this->newEmail] as $email) {
                // Guess counters are named after the session they count (OtpAttempts::key()) and
                // expire with it; the emails are unique per test, so none is ever shared.
                $redis->deleteRedis("{$prefix}:{$email}");
            }
        }

        foreach ($this->redisKeys as $key) {
            $redis->deleteRedis($key);
        }

        parent::tearDown();
    }

    /**
     * `rejected` is the status of a wrong OTP: register has always answered 409
     * for it, the two password flows 400.
     *
     * @return array<string, array{0: string, 1: int, 2: int}> [endpoint, success, rejected]
     */
    public static function endpoints(): array
    {
        return [
            'register' => [self::REGISTER, 201, 409],
            'reset password' => [self::RESET, 200, 400],
            'change password' => [self::CHANGE, 200, 400],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function paths(): array
    {
        return array_map(fn (array $case): array => [$case[0]], self::endpoints());
    }

    /** @return array<string, array{0: string}> */
    public static function publicEndpoints(): array
    {
        return [
            'register' => [self::REGISTER],
            'reset password' => [self::RESET],
        ];
    }

    private function sessionKey(string $endpoint): string
    {
        return match ($endpoint) {
            self::REGISTER => "register:{$this->newEmail}",
            self::RESET => "forgot-password:{$this->email}",
            self::CHANGE => "change-password:{$this->email}",
        };
    }

    /**
     * Same shape OtpServiceImplement::sendEmail() stores: {email, otp, uuid}.
     */
    private function seedOtpSession(string $endpoint, string $otp = self::OTP): void
    {
        app(RedisRepository::class)->storeRedis(
            $this->sessionKey($endpoint),
            json_encode(['email' => $this->email, 'otp' => $otp, 'uuid' => self::UUID]),
            300
        );
    }

    private function submit(string $endpoint, array $overrides = []): TestResponse
    {
        $payload = match ($endpoint) {
            self::REGISTER => [
                'name' => 'New User',
                'email' => $this->newEmail,
                'salt' => base64_encode(random_bytes(16)),
                'auth_key' => self::NEW_AUTH_KEY,
                'public_key' => self::rsaPublicKey(),
                'wrapped_private_key' => 'ciphertext',
                'sign_public_key' => self::ecPublicKey(),
                'wrapped_sign_private_key' => 'ciphertext',
            ],
            self::RESET => [
                'email' => $this->email,
                'new_salt' => base64_encode(random_bytes(16)),
                'new_auth_key' => self::NEW_AUTH_KEY,
                'new_public_key' => self::rsaPublicKey(),
                'new_wrapped_private_key' => 'ciphertext',
                'new_sign_public_key' => self::ecPublicKey(),
                'new_wrapped_sign_private_key' => 'ciphertext',
            ],
            self::CHANGE => [
                'old_auth_key' => self::OLD_AUTH_KEY,
                'new_salt' => base64_encode(random_bytes(16)),
                'new_auth_key' => self::NEW_AUTH_KEY,
                'new_wrapped_private_key' => 'ciphertext',
                'new_wrapped_sign_private_key' => 'ciphertext',
            ],
        };

        if ($endpoint === self::CHANGE) {
            $this->withToken($this->token);
        }

        return $this->postJson($endpoint, array_merge($payload, [
            'otp' => self::OTP,
            'uuid' => self::UUID,
        ], $overrides));
    }

    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    private function assertNothingChanged(): void
    {
        $this->assertSame(1, User::count());
        $this->assertTrue(EncryptionHelper::validateSecret(self::OLD_AUTH_KEY, $this->user->fresh()->password));
    }

    private function assertApplied(string $endpoint): void
    {
        if ($endpoint === self::REGISTER) {
            $this->assertSame(2, User::count());

            return;
        }

        $this->assertTrue(EncryptionHelper::validateSecret(self::NEW_AUTH_KEY, $this->user->fresh()->password));
    }

    public function test_register_with_a_session_from_pre_register_alone_is_a_400(): void
    {
        $this->postJson('/api/auth/pre-register', ['email' => $this->newEmail])->assertStatus(200);

        $this->submit(self::REGISTER)
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invalid OTP!');

        $this->assertNothingChanged();
    }

    public function test_reset_with_a_session_from_forgot_password_alone_is_a_400(): void
    {
        $this->postJson('/api/auth/forgot-password', ['email' => $this->email])->assertStatus(200);

        $this->submit(self::RESET)
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invalid OTP!');

        $this->assertNothingChanged();
    }

    public function test_change_with_a_session_from_pre_change_password_alone_is_a_400(): void
    {
        $this->withToken($this->token)->postJson('/api/auth/pre-change-password')->assertStatus(200);

        $this->submit(self::CHANGE)
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invalid OTP!');

        $this->assertNothingChanged();
    }

    #[DataProvider('endpoints')]
    public function test_the_correct_otp_is_applied_and_consumes_the_session(string $endpoint, int $success, int $rejected): void
    {
        $this->seedOtpSession($endpoint);

        $this->submit($endpoint)->assertStatus($success);

        $this->assertApplied($endpoint);
        $this->assertNull(app(RedisRepository::class)->getRedis($this->sessionKey($endpoint)));
    }

    /**
     * Two requests read the same session: only the one that claims it may write. The other
     * (here: the session was claimed, or burned, between its read and its write) changes nothing.
     */
    #[DataProvider('endpoints')]
    public function test_a_correct_otp_whose_session_was_claimed_meanwhile_changes_nothing(string $endpoint, int $success, int $rejected): void
    {
        $this->seedOtpSession($endpoint);
        $replacement = json_encode(['email' => 'x', 'otp' => '999999', 'uuid' => 'newer-session']);
        $this->app->instance(RedisRepository::class, new class($replacement) extends RedisRepositoryImplement
        {
            public function __construct(private string $replacement) {}

            public function evalRedis(string $script, array $keys, array $args = []): mixed
            {
                // The guess reserved its slot and matched. Between that and its claim, the
                // session it validated was consumed and a newer OTP session was written under
                // the same key. Only the claim script deletes every key it is given.
                if (str_contains($script, 'unpack(KEYS)')) {
                    $this->storeRedis($keys[0], $this->replacement, 300);
                }

                return parent::evalRedis($script, $keys, $args);
            }
        });

        $this->submit($endpoint)
            ->assertStatus($rejected)
            ->assertJsonPath('message', OtpAttempts::CONSUMED_MESSAGE);

        // The stale claim must not delete the newer session.
        $this->assertSame($replacement, app(RedisRepository::class)->getRedis($this->sessionKey($endpoint)));

        $this->assertNothingChanged();
    }

    /** A wrong guess as a concurrent request makes it: a reserved slot, then the failure. */
    private static function wrongGuess(RedisRepository $redis, string $sessionKey): void
    {
        $session = (string) $redis->getRedis($sessionKey);
        $slot = OtpAttempts::reserve($redis, $sessionKey, $session);
        if ($slot > 0) {
            OtpAttempts::recordFailure($redis, $sessionKey, $session, $slot);
        }
    }

    /**
     * A correct request read the session, then a concurrent fifth wrong guess burned it before
     * the correct one took its slot. The burn deletes the session atomically, so the correct
     * request, though its stale copy matches, has nothing left to claim and writes nothing.
     */
    #[DataProvider('endpoints')]
    public function test_a_correct_otp_cannot_claim_a_session_burned_after_it_was_read(string $endpoint, int $success, int $rejected): void
    {
        $this->seedOtpSession($endpoint);
        $redis = app(RedisRepository::class);
        for ($guess = 1; $guess < OtpAttempts::MAX_FAILURES; $guess++) {
            self::wrongGuess($redis, $this->sessionKey($endpoint));
        }

        $this->app->instance(RedisRepository::class, new class extends RedisRepositoryImplement
        {
            private bool $raced = false;

            public function evalRedis(string $script, array $keys, array $args = []): mixed
            {
                if (! $this->raced && str_contains($script, 'INCR')) {
                    // The concurrent fifth wrong guess lands right before this request's slot.
                    $this->raced = true;
                    $session = (string) $this->getRedis($keys[0]);
                    $slot = OtpAttempts::reserve($this, $keys[0], $session);
                    if ($slot > 0) {
                        OtpAttempts::recordFailure($this, $keys[0], $session, $slot);
                    }
                }

                return parent::evalRedis($script, $keys, $args);
            }
        });

        $this->submit($endpoint)
            ->assertStatus($rejected)
            ->assertJsonPath('message', OtpAttempts::CONSUMED_MESSAGE);

        $this->assertNull($redis->getRedis($this->sessionKey($endpoint)));
        $this->assertNothingChanged();
    }

    /**
     * The other order: four failures are counted and a fifth wrong request holds its slot but
     * has not reported its failure yet. A correct sixth guess must still be refused, without
     * being compared: the budget counts guesses evaluated, not failures reported.
     */
    #[DataProvider('endpoints')]
    public function test_a_sixth_guess_is_refused_while_the_fifth_is_still_in_flight(string $endpoint, int $success, int $rejected): void
    {
        $this->seedOtpSession($endpoint);
        $redis = app(RedisRepository::class);
        for ($guess = 1; $guess < OtpAttempts::MAX_FAILURES; $guess++) {
            self::wrongGuess($redis, $this->sessionKey($endpoint));
        }
        $session = (string) $redis->getRedis($this->sessionKey($endpoint));
        $this->assertSame(5, OtpAttempts::reserve($redis, $this->sessionKey($endpoint), $session)); // fifth, in flight

        $this->submit($endpoint)
            ->assertStatus($rejected)
            ->assertJsonPath('message', OtpAttempts::BURNED_MESSAGE);

        $this->assertNull($redis->getRedis($this->sessionKey($endpoint)));
        $this->assertNothingChanged();
    }

    /**
     * Only the guess holding the last slot may burn the session. Here a wrong fourth guess
     * reports its failure after a correct request took slot five: the correct one still wins.
     */
    #[DataProvider('endpoints')]
    public function test_a_late_failure_from_an_earlier_slot_does_not_burn_a_correct_fifth_guess(string $endpoint, int $success, int $rejected): void
    {
        $this->seedOtpSession($endpoint);
        $redis = app(RedisRepository::class);
        $sessionKey = $this->sessionKey($endpoint);
        $session = (string) $redis->getRedis($sessionKey);
        for ($guess = 1; $guess < 4; $guess++) {
            self::wrongGuess($redis, $sessionKey);
        }
        $this->assertSame(4, OtpAttempts::reserve($redis, $sessionKey, $session)); // fourth, wrong, in flight

        $this->app->instance(RedisRepository::class, new class($session) extends RedisRepositoryImplement
        {
            private bool $reported = false;

            public function __construct(private string $session) {}

            public function evalRedis(string $script, array $keys, array $args = []): mixed
            {
                $result = parent::evalRedis($script, $keys, $args);

                if (! $this->reported && str_contains($script, 'INCR')) {
                    // This request now holds slot five; the fourth reports its failure late.
                    $this->reported = true;
                    OtpAttempts::recordFailure($this, $keys[0], $this->session, 4);
                }

                return $result;
            }
        });

        $this->submit($endpoint)->assertStatus($success);
        $this->assertApplied($endpoint);
    }

    /**
     * A resend replaces the OTP while requests against the old one are still in flight, with the
     * old budget already used up. The new OTP starts with a fresh budget at once, and the old
     * requests can neither charge it nor burn it.
     */
    #[DataProvider('endpoints')]
    public function test_a_replaced_otp_is_untouched_by_requests_against_the_old_one(string $endpoint, int $success, int $rejected): void
    {
        $this->seedOtpSession($endpoint);
        $redis = app(RedisRepository::class);
        $sessionKey = $this->sessionKey($endpoint);
        $old = (string) $redis->getRedis($sessionKey);
        for ($guess = 1; $guess < OtpAttempts::MAX_FAILURES; $guess++) {
            self::wrongGuess($redis, $sessionKey);
        }
        $this->assertSame(5, OtpAttempts::reserve($redis, $sessionKey, $old)); // last slot, in flight

        $this->seedOtpSession($endpoint, '333333'); // the resend
        $new = (string) $redis->getRedis($sessionKey);

        $this->assertFalse(OtpAttempts::recordFailure($redis, $sessionKey, $old, 5));
        $this->assertSame(OtpAttempts::STALE, OtpAttempts::reserve($redis, $sessionKey, $old));
        $this->assertSame($new, $redis->getRedis($sessionKey));

        $this->submit($endpoint, ['otp' => '333333'])->assertStatus($success);
        $this->assertApplied($endpoint);
    }

    /** @return array<string, array{0: string}> */
    public static function credentialChanges(): array
    {
        return [
            'reset password' => [self::RESET],
            'change password' => [self::CHANGE],
        ];
    }

    /**
     * New credentials end every session: a device that knew the old password (or
     * stole a refresh token) must not stay logged in. The device that made the
     * change logs in again too.
     */
    #[DataProvider('credentialChanges')]
    public function test_changing_credentials_revokes_every_session(string $endpoint): void
    {
        $sessions = [$this->issueSession(), $this->issueSession()];
        $otherDevice = auth('api')->login($this->user);
        PinUnlock::create(['users' => $this->user->id, 'secret' => 'sealed', 'expires_at' => now()->addDay()]);
        $this->withCleanAuth()->withToken($otherDevice)->getJson('/api/user')->assertOk();
        $this->seedOtpSession($endpoint);

        $this->withCleanAuth()->submit($endpoint)->assertStatus(200);

        $this->assertDatabaseMissing('user_seasons', ['users' => $this->user->id]);
        // PIN unlock holds the old unlockKey, so it goes too.
        $this->assertDatabaseMissing('pin_unlocks', ['users' => $this->user->id]);

        // Another device's access token, still within its lifetime, stops working at once.
        $this->withCleanAuth()->withToken($otherDevice)->getJson('/api/user')->assertStatus(401);

        foreach ($sessions as $refreshToken) {
            $this->withCleanAuth()
                ->postJson('/api/auth/refresh-token', ['refresh_token' => $refreshToken])
                ->assertStatus(401);
        }
    }

    /**
     * A change authorized against the old credentials, with a reset committing before its
     * writes (between the OTP claim and the key update): the change must not write the re-wrap
     * of the old signing key over the keys the reset installed.
     */
    public function test_a_change_does_not_overwrite_the_keys_of_a_reset_that_committed_meanwhile(): void
    {
        $this->seedOtpSession(self::CHANGE);
        $userId = $this->user->id;
        $this->app->instance(RedisRepository::class, new class($userId) extends RedisRepositoryImplement
        {
            public function __construct(private string $userId) {}

            public function evalRedis(string $script, array $keys, array $args = []): mixed
            {
                $result = parent::evalRedis($script, $keys, $args);

                // Right after the change claimed its OTP: what a concurrent reset commits.
                if (str_contains($script, 'unpack(KEYS)')) {
                    UserKey::where('users', $this->userId)->update([
                        'sign_public_key' => 'reset-sign-public-key',
                        'wrapped_sign_private_key' => 'reset-wrapped-sign-key',
                    ]);
                    User::whereKey($this->userId)->update(['password' => EncryptionHelper::hashSecret('reset-auth-key')]);
                    User::find($this->userId)->revokeAccessTokens();
                }

                return $result;
            }
        });

        $this->submit(self::CHANGE)
            ->assertStatus(400)
            ->assertJsonPath('message', AuthServiceImplement::CREDENTIALS_CHANGED_MESSAGE);

        $userKey = UserKey::where('users', $userId)->first();
        $this->assertSame('reset-sign-public-key', $userKey->sign_public_key);
        $this->assertSame('reset-wrapped-sign-key', $userKey->wrapped_sign_private_key);
        $this->assertTrue(EncryptionHelper::validateSecret('reset-auth-key', $this->user->fresh()->password));
    }

    /**
     * The session cleanup runs inside the credential transaction, under the users row lock,
     * not after it commits: otherwise a login storing a session with the NEW version between
     * the commit and the cleanup would be signed out by it.
     */
    #[DataProvider('credentialChanges')]
    public function test_sessions_are_ended_inside_the_credential_transaction(string $endpoint): void
    {
        $this->issueSession();
        $this->seedOtpSession($endpoint);
        $outside = DB::transactionLevel();
        $levels = [];
        DB::listen(function (QueryExecuted $query) use (&$levels) {
            if (preg_match('/^delete from [`"]user_seasons[`"] where [`"]users[`"] = \?/i', $query->sql)) {
                $levels[] = DB::transactionLevel();
            }
        });

        $this->withCleanAuth()->submit($endpoint)->assertStatus(200);

        $this->assertNotEmpty($levels, 'no session cleanup ran');
        foreach ($levels as $level) {
            $this->assertGreaterThan($outside, $level);
        }
        $this->assertDatabaseMissing('user_seasons', ['users' => $this->user->id]);
    }

    private function issueSession(): string
    {
        $refreshToken = TokenHelper::generateRefreshToken($this->user);
        app(UserSessionService::class)->create(['users' => $this->user->id, 'refresh_token' => $refreshToken]);

        return $refreshToken;
    }

    /** The guard and JWT instances otherwise remember the previous request's token. */
    private function withCleanAuth(): static
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();
        Facade::clearResolvedInstance('tymon.jwt.auth');
        $this->flushHeaders();

        return $this;
    }

    #[DataProvider('endpoints')]
    public function test_a_wrong_otp_or_uuid_is_rejected(string $endpoint, int $success, int $rejected): void
    {
        $this->seedOtpSession($endpoint);

        $this->submit($endpoint, ['otp' => '222222'])->assertStatus($rejected);
        $this->submit($endpoint, ['uuid' => 'another-uuid'])->assertStatus($rejected);

        $this->assertNothingChanged();
        $this->assertNotNull(app(RedisRepository::class)->getRedis($this->sessionKey($endpoint)));
    }

    /**
     * "1.0e05" == "100000" in PHP: a loose comparison treats two numeric strings
     * as numbers. Only the exact six digits may pass.
     */
    #[DataProvider('paths')]
    public function test_a_numerically_equal_otp_is_rejected(string $endpoint): void
    {
        $this->seedOtpSession($endpoint, '100000');

        $this->submit($endpoint, ['otp' => '1.0e05'])->assertStatus(400);

        $this->assertNothingChanged();
    }

    /**
     * An array would reach the string-typed service parameter and end in a 500.
     */
    #[DataProvider('paths')]
    public function test_a_non_string_uuid_or_otp_is_a_validation_error(string $endpoint): void
    {
        $this->seedOtpSession($endpoint);

        $this->submit($endpoint, ['uuid' => ['x']])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['uuid']]);
        $this->submit($endpoint, ['otp' => ['1', '1', '1', '1', '1', '1']])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['otp']]);

        $this->assertNothingChanged();
    }

    #[DataProvider('endpoints')]
    public function test_otp_guessing_is_rate_limited(string $endpoint, int $success, int $rejected): void
    {
        $this->seedOtpSession($endpoint);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->submit($endpoint, ['otp' => '222222'])->assertStatus($rejected);
        }

        // Even the right OTP is refused once the budget is spent.
        $this->submit($endpoint)->assertStatus(429);

        $this->assertNothingChanged();
    }

    /**
     * The route throttle only slows guessing down; on its own it lets a
     * patient attacker grind one OTP session after another. The fifth wrong
     * guess burns the session, so waiting out the throttle is not enough:
     * the right OTP of the burned session no longer works either.
     */
    #[DataProvider('endpoints')]
    public function test_the_fifth_wrong_guess_burns_the_otp_session(string $endpoint, int $success, int $rejected): void
    {
        $this->seedOtpSession($endpoint);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->submit($endpoint, ['otp' => '222222'])
                ->assertStatus($rejected)
                ->assertJsonPath('message', 'Invalid OTP!');
        }

        $this->submit($endpoint, ['uuid' => 'another-uuid'])
            ->assertStatus($rejected)
            ->assertJsonPath('message', OtpAttempts::BURNED_MESSAGE);

        $this->assertNull(app(RedisRepository::class)->getRedis($this->sessionKey($endpoint)));

        $this->travel(61)->seconds();
        $this->submit($endpoint)->assertStatus($endpoint === self::REGISTER ? 409 : 400);
        $this->assertNothingChanged();
    }

    #[DataProvider('endpoints')]
    public function test_a_new_otp_gets_a_fresh_guess_budget(string $endpoint, int $success, int $rejected): void
    {
        $this->seedOtpSession($endpoint);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->submit($endpoint, ['otp' => '222222'])->assertStatus($rejected);
        }

        // What /otp/send/* does when it issues a new OTP: store a new session. Changed with the
        // contract: there is no separate reset any more, the counter is bound to the session.
        $this->seedOtpSession($endpoint, '333333');
        $this->travel(61)->seconds();

        $this->submit($endpoint, ['otp' => '222222'])
            ->assertStatus($rejected)
            ->assertJsonPath('message', 'Invalid OTP!');
        $this->submit($endpoint, ['otp' => '333333'])->assertStatus($success);
        $this->assertApplied($endpoint);
    }

    public function test_forgot_password_answers_the_same_for_an_unknown_email(): void
    {
        $sent = $this->mock(OtpRepository::class);
        $sent->shouldReceive('sendEmail')->once()->withArgs(fn (string $email) => $email === $this->email);

        $unknown = 'nobody-'.uniqid().'@example.com';
        $this->redisKeys[] = "forgot-password:{$unknown}";

        $known = $this->postJson('/api/auth/forgot-password', ['email' => $this->email]);
        $ghost = $this->postJson('/api/auth/forgot-password', ['email' => $unknown]);

        $known->assertStatus(200);
        $ghost->assertStatus(200);
        $this->assertSame($known->json('message'), $ghost->json('message'));

        // The OTP step answers alike too; only the known address gets mail.
        $knownSend = $this->postJson('/api/otp/send/forgot-password', ['email' => $this->email]);
        $ghostSend = $this->postJson('/api/otp/send/forgot-password', ['email' => $unknown]);

        $knownSend->assertStatus(200);
        $ghostSend->assertStatus(200);
        $this->assertSame(array_keys($knownSend->json('data')), array_keys($ghostSend->json('data')));

        // A resend keeps the ghost a ghost (still only the one mail above).
        $this->postJson('/api/otp/send/forgot-password', ['email' => $unknown])->assertStatus(200);
    }

    #[DataProvider('publicEndpoints')]
    public function test_guessing_one_email_is_limited_across_ip_addresses(string $endpoint): void
    {
        $this->seedOtpSession($endpoint);
        $email = $endpoint === self::REGISTER ? $this->newEmail : $this->email;

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            // Letter case must not open a new budget.
            $this->fromIp("10.0.0.{$attempt}")
                ->submit($endpoint, ['otp' => '222222', 'email' => $attempt % 2 ? $email : strtoupper($email)]);
        }

        $this->fromIp('10.0.0.99')->submit($endpoint)->assertStatus(429);

        $this->assertNothingChanged();
    }

    #[DataProvider('publicEndpoints')]
    public function test_one_ip_address_is_limited_across_emails(string $endpoint): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $response = $this->submit($endpoint, ['email' => "someone-{$attempt}@example.com"]);
            $this->assertNotSame(429, $response->status(), "Attempt {$attempt} was throttled too early");
        }

        $this->submit($endpoint, ['email' => 'someone-11@example.com'])->assertStatus(429);

        // Another address is unaffected.
        $this->seedOtpSession($endpoint);
        $this->assertNotSame(429, $this->fromIp('10.0.0.2')->submit($endpoint)->status());
    }

    public function test_register_reset_change_and_send_do_not_share_a_rate_limit(): void
    {
        $this->mock(OtpRepository::class);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->submit(self::RESET, ['email' => $this->email])->assertStatus(400);
        }
        $this->submit(self::RESET)->assertStatus(429);

        // Same email and IP, but each route has its own budget.
        $this->submit(self::REGISTER, ['email' => $this->email])->assertStatus(409);
        $this->submit(self::CHANGE)->assertStatus(400);
        // 400 "expired", not 429.
        $this->postJson('/api/otp/send/forgot-password', ['email' => $this->email])->assertStatus(400);
        $this->withToken($this->token)->postJson('/api/otp/send/change-password')->assertStatus(400);
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> [endpoint, Redis key prefix, public] */
    public static function sendEndpoints(): array
    {
        return [
            'register' => ['/api/otp/send/register', 'register', true],
            'forgot password' => ['/api/otp/send/forgot-password', 'forgot-password', true],
            'change password' => ['/api/otp/send/change-password', 'change-password', false],
            'pin' => ['/api/otp/send/pin', 'pin', false],
            'forgot pin' => ['/api/otp/send/forgot-pin', 'forgot-pin', false],
        ];
    }

    #[DataProvider('sendEndpoints')]
    public function test_sending_an_otp_is_rate_limited(string $endpoint, string $prefix, bool $public): void
    {
        $this->mock(OtpRepository::class)->shouldReceive('sendEmail')->times(5);
        app(RedisRepository::class)->storeRedis("{$prefix}:{$this->email}", json_encode(['email' => $this->email]), 300);

        if (! $public) {
            $this->withToken($this->token);
        }

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson($endpoint, ['email' => $this->email])->assertStatus(200);
        }

        $this->postJson($endpoint, ['email' => $this->email])->assertStatus(429);

        // A public route also counts per email, whatever the address it comes from.
        if ($public) {
            $this->fromIp('10.0.0.99')->postJson($endpoint, ['email' => $this->email])->assertStatus(429);
        }
    }

    #[DataProvider('publicSendEndpoints')]
    public function test_one_ip_address_cannot_send_to_unlimited_emails(string $endpoint): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->postJson($endpoint, ['email' => "someone-{$attempt}@example.com"])->assertStatus(400);
        }

        $this->postJson($endpoint, ['email' => 'someone-11@example.com'])->assertStatus(429);
    }

    #[DataProvider('publicSendEndpoints')]
    public function test_sending_to_a_non_string_email_is_a_validation_error(string $endpoint): void
    {
        $this->postJson($endpoint, ['email' => ['x']])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['email']]);
    }

    /** @return array<string, array{0: string}> */
    public static function publicSendEndpoints(): array
    {
        return [
            'register' => ['/api/otp/send/register'],
            'forgot password' => ['/api/otp/send/forgot-password'],
        ];
    }
}
