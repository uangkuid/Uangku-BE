<?php

namespace Tests\Feature\Api;

use App\Helpers\EncryptionHelper;
use App\Helpers\OtpAttempts;
use App\Models\User;
use App\Models\UserConfig;
use App\Models\UserKey;
use App\Repositories\Redis\RedisRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * OTP checks of POST /api/auth/pin (create) and POST /api/auth/pin/reset:
 * a session without an issued OTP is a clean 400, and the 6-digit OTP cannot
 * be guessed repeatedly.
 */
class PinOtpTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_PIN = '123456';

    private const NEW_PIN = '654321';

    private const OTP = '111111';

    private const UUID = 'uuid-pin-otp-1';

    private const AUTH_KEY = 'auth-key-pin-otp';

    private User $user;

    private string $email;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->email = 'pin-otp-'.uniqid().'@example.com';
        $this->user = User::factory()->forEmail($this->email)->create([
            'password' => EncryptionHelper::hashSecret(self::AUTH_KEY),
        ]);
        UserKey::factory()->create(['users' => $this->user->id]);
        UserConfig::create([
            'users' => $this->user->id,
            'is_pin_enabled' => false,
            'start_date_month' => null,
        ]);

        $this->token = $this->actingWithToken($this->user);
    }

    protected function tearDown(): void
    {
        foreach (['pin', 'forgot-pin'] as $prefix) {
            // Guess counters are bound to their session (OtpAttempts::key()) and expire with it.
            app(RedisRepository::class)->deleteRedis("{$prefix}:{$this->email}");
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: string}> [endpoint, Redis key prefix]
     */
    public static function endpoints(): array
    {
        return [
            'create' => ['/api/auth/pin', 'pin'],
            'reset' => ['/api/auth/pin/reset', 'forgot-pin'],
        ];
    }

    /** Puts the account in the state the endpoint expects: reset needs an existing PIN. */
    private function prepareAccount(string $prefix): void
    {
        if ($prefix !== 'forgot-pin') {
            return;
        }

        UserKey::where('users', $this->user->id)->update(['hashed_pin' => EncryptionHelper::hashSecret(self::OLD_PIN)]);
        UserConfig::where('users', $this->user->id)->update(['is_pin_enabled' => true]);
    }

    /**
     * Same shape OtpServiceImplement::sendEmail() stores: {email, otp, uuid}.
     */
    private function seedOtpSession(string $prefix): void
    {
        app(RedisRepository::class)->storeRedis(
            "{$prefix}:{$this->email}",
            json_encode(['email' => $this->email, 'otp' => self::OTP, 'uuid' => self::UUID]),
            300
        );
    }

    private function submit(string $endpoint, array $overrides = []): TestResponse
    {
        return $this->withToken($this->token)->postJson($endpoint, array_merge([
            'pin' => self::NEW_PIN,
            'pin_confirmation' => self::NEW_PIN,
            'uuid' => self::UUID,
            'otp' => self::OTP,
        ], $overrides));
    }

    private function assertNothingChanged(string $prefix): void
    {
        $hash = UserKey::where('users', $this->user->id)->value('hashed_pin');
        $enabled = (bool) UserConfig::where('users', $this->user->id)->value('is_pin_enabled');

        if ($prefix === 'forgot-pin') {
            $this->assertTrue($enabled);
            $this->assertTrue(EncryptionHelper::validateSecret(self::OLD_PIN, $hash));

            return;
        }

        $this->assertFalse($enabled);
        $this->assertNull($hash);
    }

    private function assertNewPinStored(): void
    {
        $this->assertTrue((bool) UserConfig::where('users', $this->user->id)->value('is_pin_enabled'));
        $this->assertTrue(EncryptionHelper::validateSecret(
            self::NEW_PIN,
            UserKey::where('users', $this->user->id)->value('hashed_pin')
        ));
    }

    public function test_create_with_a_session_from_init_alone_is_a_400(): void
    {
        $this->withToken($this->token)->postJson('/api/auth/pin/init')->assertStatus(200);

        $this->submit('/api/auth/pin')
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invalid OTP');

        $this->assertNothingChanged('pin');
    }

    public function test_reset_with_a_session_from_forgot_alone_is_a_400(): void
    {
        $this->prepareAccount('forgot-pin');
        $this->withToken($this->token)
            ->postJson('/api/auth/pin/forgot', ['auth_key' => self::AUTH_KEY])
            ->assertStatus(200);

        $this->submit('/api/auth/pin/reset')
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invalid OTP!');

        $this->assertNothingChanged('forgot-pin');
    }

    #[DataProvider('endpoints')]
    public function test_the_correct_otp_stores_the_pin_and_consumes_the_session(string $endpoint, string $prefix): void
    {
        $this->prepareAccount($prefix);
        $this->seedOtpSession($prefix);

        $this->submit($endpoint)->assertStatus(200);

        $this->assertNewPinStored();
        $this->assertNull(app(RedisRepository::class)->getRedis("{$prefix}:{$this->email}"));
    }

    #[DataProvider('endpoints')]
    public function test_without_a_session_is_a_400(string $endpoint, string $prefix): void
    {
        $this->prepareAccount($prefix);

        $this->submit($endpoint)->assertStatus(400);

        $this->assertNothingChanged($prefix);
    }

    #[DataProvider('endpoints')]
    public function test_a_wrong_otp_or_uuid_is_a_400(string $endpoint, string $prefix): void
    {
        $this->prepareAccount($prefix);
        $this->seedOtpSession($prefix);

        $this->submit($endpoint, ['otp' => '222222'])->assertStatus(400);
        $this->submit($endpoint, ['uuid' => 'another-uuid'])->assertStatus(400);

        $this->assertNothingChanged($prefix);
    }

    /**
     * An array would reach the string-typed service parameter and end in a 500.
     */
    #[DataProvider('endpoints')]
    public function test_a_non_string_uuid_is_a_validation_error(string $endpoint, string $prefix): void
    {
        $this->prepareAccount($prefix);
        $this->seedOtpSession($prefix);

        $this->submit($endpoint, ['uuid' => ['x']])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['uuid']]);

        $this->assertNothingChanged($prefix);
    }

    #[DataProvider('endpoints')]
    public function test_otp_guessing_is_rate_limited(string $endpoint, string $prefix): void
    {
        $this->prepareAccount($prefix);
        $this->seedOtpSession($prefix);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->submit($endpoint, ['otp' => '222222'])->assertStatus(400);
        }

        // Even the right OTP is refused once the budget is spent.
        $this->submit($endpoint)->assertStatus(429);

        $this->assertNothingChanged($prefix);
    }

    /**
     * The fifth wrong guess burns the session, so outwaiting the throttle
     * does not help: a new OTP has to be requested.
     */
    #[DataProvider('endpoints')]
    public function test_the_fifth_wrong_guess_burns_the_otp_session(string $endpoint, string $prefix): void
    {
        $this->prepareAccount($prefix);
        $this->seedOtpSession($prefix);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->submit($endpoint, ['otp' => '222222'])->assertStatus(400);
        }

        $this->submit($endpoint, ['otp' => '222222'])
            ->assertStatus(400)
            ->assertJsonPath('message', OtpAttempts::BURNED_MESSAGE);
        $this->assertNull(app(RedisRepository::class)->getRedis("{$prefix}:{$this->email}"));

        $this->travel(61)->seconds();
        $this->submit($endpoint)->assertStatus(400);
        $this->assertNothingChanged($prefix);

        // A freshly issued OTP works again.
        $this->seedOtpSession($prefix);
        $this->submit($endpoint)->assertStatus(200);
        $this->assertNewPinStored();
    }

    public function test_create_reset_and_verify_do_not_share_a_rate_limit(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->submit('/api/auth/pin')->assertStatus(400);
        }
        $this->submit('/api/auth/pin')->assertStatus(429);

        // 400 "PIN is currently disabled", not 429: each has its own budget.
        $this->submit('/api/auth/pin/reset')->assertStatus(400);
        $this->withToken($this->token)
            ->postJson('/api/auth/pin/verify', ['pin' => self::OLD_PIN])
            ->assertStatus(400);
    }
}
