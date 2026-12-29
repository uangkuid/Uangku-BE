<?php

namespace Tests\Feature\Api;

use App\Exceptions\PinRejectedException;
use App\Helpers\EncryptionHelper;
use App\Models\PinUnlock;
use App\Models\User;
use App\Models\UserConfig;
use App\Models\UserKey;
use App\Repositories\Redis\RedisRepository;
use App\Repositories\Redis\RedisRepositoryImplement;
use App\Repositories\S3\S3Repository;
use App\Services\Pin\PinServiceImplement;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * /api/auth/pin/devices: a device keeps its unlockKey sealed with a secret only the server holds,
 * and gets that secret back for a correct PIN. Wrong PINs are counted per account.
 */
class PinUnlockTest extends TestCase
{
    use RefreshDatabase;

    private const PIN = '123456';

    private const WRONG_PIN = '000000';

    private const AUTH_KEY = 'auth-key-pin-unlock';

    private const OTP = '111111';

    private const UUID = 'uuid-pin-unlock-1';

    private User $user;

    private UserKey $userKey;

    private string $email;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->email = 'pin-unlock-'.uniqid().'@example.com';
        $this->user = User::factory()->forEmail($this->email)->withAuthKey(self::AUTH_KEY)->create();
        $this->userKey = $this->givePin($this->user);
        $this->token = $this->actingWithToken($this->user);
    }

    protected function tearDown(): void
    {
        foreach (['pin', 'forgot-pin'] as $prefix) {
            app(RedisRepository::class)->deleteRedis("{$prefix}:{$this->email}");
        }

        parent::tearDown();
    }

    private function givePin(User $user): UserKey
    {
        UserConfig::create(['users' => $user->id, 'is_pin_enabled' => true, 'start_date_month' => null]);

        return UserKey::factory()->create([
            'users' => $user->id,
            'hashed_pin' => EncryptionHelper::hashSecret(self::PIN),
        ]);
    }

    private function register(string $pin = self::PIN): TestResponse
    {
        return $this->withToken($this->token)->postJson('/api/auth/pin/devices', ['pin' => $pin]);
    }

    private function unlock(string $id, string $pin = self::PIN): TestResponse
    {
        return $this->withToken($this->token)->postJson("/api/auth/pin/devices/{$id}/unlock", ['pin' => $pin]);
    }

    private function verify(string $pin): TestResponse
    {
        return $this->withToken($this->token)->postJson('/api/auth/pin/verify', ['pin' => $pin]);
    }

    private function useUpAttempts(int $attempts): void
    {
        $this->userKey->update(['pin_failed_attempts' => $attempts]);
    }

    private function failedAttempts(): int
    {
        return $this->userKey->fresh()->pin_failed_attempts;
    }

    private function seedOtpSession(string $prefix): void
    {
        app(RedisRepository::class)->storeRedis(
            "{$prefix}:{$this->email}",
            json_encode(['email' => $this->email, 'otp' => self::OTP, 'uuid' => self::UUID]),
            300
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function routes(): array
    {
        $device = '/api/auth/pin/devices/0197a1f0-0000-7000-8000-000000000000';

        return [
            'register' => ['POST', '/api/auth/pin/devices'],
            'unlock' => ['POST', "{$device}/unlock"],
            'remove' => ['DELETE', $device],
        ];
    }

    #[DataProvider('routes')]
    public function test_requires_authentication(string $method, string $uri): void
    {
        // setUp() logged in, and the JWT singletons remember that token.
        app('tymon.jwt')->unsetToken();
        app('tymon.jwt.auth')->unsetToken();
        app('auth')->forgetGuards();

        $this->json($method, $uri, ['pin' => self::PIN])->assertStatus(401);
    }

    public function test_a_correct_pin_returns_the_same_secret_and_the_wrapped_keys(): void
    {
        $device = $this->register()->assertStatus(200)->json('data');

        $this->assertSame(32, strlen(base64_decode($device['secret'], true)));
        $this->assertStringNotContainsString($device['secret'], PinUnlock::findOrFail($device['id'])->secret);

        $this->unlock($device['id'])
            ->assertStatus(200)
            ->assertExactJson([
                'status' => 200,
                'message' => 'Unlock with PIN success',
                'data' => [
                    'secret' => $device['secret'],
                    'public_key' => $this->userKey->public_key,
                    'wrapped_private_key' => $this->userKey->private_key,
                    'sign_public_key' => $this->userKey->sign_public_key,
                    'wrapped_sign_private_key' => $this->userKey->wrapped_sign_private_key,
                ],
            ]);
    }

    public function test_every_device_gets_its_own_secret(): void
    {
        $this->assertNotSame($this->register()->json('data.secret'), $this->register()->json('data.secret'));
    }

    public function test_the_pin_must_be_six_digits(): void
    {
        $id = $this->register()->json('data.id');

        $this->register('12345')->assertStatus(400)->assertJsonStructure(['data' => ['pin']]);
        $this->unlock($id, '12345')->assertStatus(400)->assertJsonStructure(['data' => ['pin']]);

        $this->assertSame(0, $this->failedAttempts());
    }

    public function test_a_wrong_pin_enrols_nothing_and_counts(): void
    {
        $this->register(self::WRONG_PIN)
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invalid PIN')
            ->assertJsonPath('data', ['reason' => 'invalid_pin', 'attempts_left' => 4]);

        $this->assertSame(0, PinUnlock::count());
        $this->assertSame(1, $this->failedAttempts());
    }

    public function test_enrolling_needs_an_enabled_pin(): void
    {
        UserConfig::where('users', $this->user->id)->update(['is_pin_enabled' => false]);

        $this->register()->assertStatus(400)->assertJsonPath('message', 'PIN is currently disabled');

        $this->assertSame(0, PinUnlock::count());
    }

    public function test_the_fifth_wrong_pin_drops_every_device_and_blocks_the_pin(): void
    {
        $id = $this->register()->json('data.id');
        $this->register();

        foreach ([4, 3, 2, 1] as $attemptsLeft) {
            $this->unlock($id, self::WRONG_PIN)
                ->assertStatus(400)
                ->assertJsonPath('data', ['reason' => 'invalid_pin', 'attempts_left' => $attemptsLeft]);
        }
        $this->unlock($id, self::WRONG_PIN)
            ->assertStatus(410)
            ->assertJsonPath('message', PinRejectedException::BLOCKED_MESSAGE)
            ->assertJsonPath('data', ['reason' => 'pin_blocked', 'attempts_left' => 0]);

        $this->assertSame(0, PinUnlock::count());

        // Not even the correct PIN is looked at any more, on any endpoint.
        $this->unlock($id)->assertStatus(410);
        $this->register()->assertStatus(400)->assertJsonPath('data.reason', 'pin_blocked');
        $this->verify(self::PIN)->assertStatus(400)->assertJsonPath('data.reason', 'pin_blocked');
    }

    public function test_guesses_on_verify_and_disable_share_the_budget(): void
    {
        $this->register();
        $this->useUpAttempts(PinServiceImplement::MAX_PIN_FAILURES - 2);

        $this->verify(self::WRONG_PIN)->assertStatus(400)->assertJsonPath('data.attempts_left', 1);

        $this->seedOtpSession('pin');
        $this->withToken($this->token)
            ->deleteJson('/api/auth/pin', ['pin' => self::WRONG_PIN, 'otp' => self::OTP, 'uuid' => self::UUID])
            ->assertStatus(400)
            ->assertJsonPath('data.reason', 'pin_blocked');

        $this->assertSame(0, PinUnlock::count());
    }

    public function test_a_blocked_pin_cannot_be_disabled_even_with_the_correct_pin(): void
    {
        $this->useUpAttempts(PinServiceImplement::MAX_PIN_FAILURES);
        $this->seedOtpSession('pin');

        $this->withToken($this->token)
            ->deleteJson('/api/auth/pin', ['pin' => self::PIN, 'otp' => self::OTP, 'uuid' => self::UUID])
            ->assertStatus(400)
            ->assertJsonPath('data.reason', 'pin_blocked');

        $this->assertNotNull($this->userKey->fresh()->hashed_pin);
    }

    public function test_a_correct_pin_clears_the_wrong_ones(): void
    {
        $this->useUpAttempts(PinServiceImplement::MAX_PIN_FAILURES - 1);

        $this->verify(self::PIN)->assertStatus(200);

        $this->assertSame(0, $this->failedAttempts());
    }

    public function test_only_a_correct_password_login_lifts_the_block(): void
    {
        $this->useUpAttempts(PinServiceImplement::MAX_PIN_FAILURES);

        $this->postJson('/api/auth/login', ['email' => $this->email, 'auth_key' => 'wrong'])->assertStatus(400);
        $this->assertSame(PinServiceImplement::MAX_PIN_FAILURES, $this->failedAttempts());

        $this->postJson('/api/auth/login', ['email' => $this->email, 'auth_key' => self::AUTH_KEY])->assertStatus(200);
        $this->verify(self::PIN)->assertStatus(200);
    }

    public function test_a_login_refused_for_a_concurrent_credential_change_keeps_the_block(): void
    {
        $this->useUpAttempts(PinServiceImplement::MAX_PIN_FAILURES);
        $this->user->forceFill(['avatar' => 'avatar.png'])->save();
        // The last step before the session is stored: what a concurrent credential change commits.
        $this->mock(S3Repository::class)->shouldReceive('getData')->once()->andReturnUsing(function (): string {
            User::whereKey($this->user->id)->increment('token_version');

            return 'avatar-url';
        });

        $this->postJson('/api/auth/login', ['email' => $this->email, 'auth_key' => self::AUTH_KEY])->assertStatus(400);

        $this->assertSame(PinServiceImplement::MAX_PIN_FAILURES, $this->failedAttempts());
    }

    public function test_a_guess_that_raced_a_pin_reset_is_not_charged_to_the_new_pin(): void
    {
        $id = $this->register()->json('data.id');
        // As the unlock starts its transaction: what a concurrent reset has committed.
        Event::listen(TransactionBeginning::class, function (): void {
            $this->userKey->newQuery()->update(['hashed_pin' => EncryptionHelper::hashSecret('654321')]);
            PinUnlock::query()->delete();
        });

        $this->unlock($id)->assertStatus(410)->assertJsonPath('data.reason', 'device_gone');

        $this->assertSame(0, $this->failedAttempts());
    }

    public function test_disabling_the_pin_keeps_a_pin_that_was_reset_meanwhile(): void
    {
        $this->register();
        $this->seedOtpSession('pin');
        $newHash = EncryptionHelper::hashSecret('654321');
        $this->app->instance(RedisRepository::class, new class($this->user->id, $newHash) extends RedisRepositoryImplement
        {
            public function __construct(private string $userId, private string $newHash) {}

            public function evalRedis(string $script, array $keys, array $args = []): mixed
            {
                $result = parent::evalRedis($script, $keys, $args);

                // Right after the disable claimed its OTP: what a concurrent reset commits.
                if (str_contains($script, 'unpack(KEYS)')) {
                    UserKey::where('users', $this->userId)->update(['hashed_pin' => $this->newHash]);
                }

                return $result;
            }
        });

        $this->withToken($this->token)
            ->deleteJson('/api/auth/pin', ['pin' => self::PIN, 'otp' => self::OTP, 'uuid' => self::UUID])
            ->assertStatus(400)
            ->assertJsonPath('message', PinServiceImplement::PIN_CHANGED_MESSAGE);

        $this->assertSame($newHash, $this->userKey->fresh()->hashed_pin);
        $this->assertSame(1, PinUnlock::count());
    }

    public function test_an_expired_device_is_gone_without_costing_a_guess(): void
    {
        $id = $this->register()->json('data.id');

        PinUnlock::whereKey($id)->update(['expires_at' => now()->subSecond()]);

        $this->unlock($id, self::WRONG_PIN)->assertStatus(410)->assertJsonPath('data.reason', 'device_gone');
        $this->assertSame(0, $this->failedAttempts());

        // The next enrolment clears it out.
        $this->register()->assertStatus(200);
        $this->assertNull(PinUnlock::find($id));
    }

    public function test_a_device_works_for_thirty_days(): void
    {
        $this->freezeSecond();

        $device = $this->register()->json('data');

        $this->assertTrue(now()->addDays(30)->equalTo($device['expires_at']));
    }

    public function test_the_device_of_another_user_can_be_neither_unlocked_nor_removed(): void
    {
        $other = User::factory()->create();
        $this->givePin($other);
        $device = PinUnlock::create([
            'users' => $other->id,
            'secret' => EncryptionHelper::encryptSystem('other-secret'),
            'expires_at' => now()->addDay(),
        ]);

        $this->unlock($device->id)->assertStatus(410)->assertJsonPath('data.reason', 'device_gone');
        $this->withToken($this->token)->deleteJson("/api/auth/pin/devices/{$device->id}")->assertStatus(200);

        $this->assertModelExists($device);
    }

    public function test_removing_a_device_leaves_the_others(): void
    {
        $removed = $this->register()->json('data.id');
        $kept = $this->register()->json('data.id');

        $this->withToken($this->token)->deleteJson("/api/auth/pin/devices/{$removed}")->assertStatus(200);

        $this->unlock($removed)->assertStatus(410);
        $this->unlock($kept)->assertStatus(200);
    }

    public function test_disabling_the_pin_drops_every_device(): void
    {
        $this->register();
        $this->seedOtpSession('pin');

        $this->withToken($this->token)
            ->deleteJson('/api/auth/pin', ['pin' => self::PIN, 'otp' => self::OTP, 'uuid' => self::UUID])
            ->assertStatus(200);

        $this->assertSame(0, PinUnlock::count());
    }

    /** The reset needs the auth key (/auth/pin/forgot), so it lifts the block as well. */
    public function test_resetting_the_pin_drops_every_device_and_lifts_the_block(): void
    {
        $this->register();
        $this->useUpAttempts(PinServiceImplement::MAX_PIN_FAILURES);
        $this->seedOtpSession('forgot-pin');

        $this->withToken($this->token)->postJson('/api/auth/pin/reset', [
            'pin' => '654321', 'pin_confirmation' => '654321', 'otp' => self::OTP, 'uuid' => self::UUID,
        ])->assertStatus(200);

        $this->assertSame(0, PinUnlock::count());
        $this->verify('654321')->assertStatus(200);
    }
}
