<?php

namespace Tests\Feature\Api;

use App\Exceptions\PinRejectedException;
use App\Helpers\EncryptionHelper;
use App\Helpers\OtpAttempts;
use App\Models\User;
use App\Models\UserConfig;
use App\Models\UserKey;
use App\Repositories\Otp\OtpRepository;
use App\Repositories\Redis\RedisRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * DELETE /api/auth/pin disables the PIN only when the caller proves both the
 * e-mailed OTP (with its uuid) and the current PIN. An access token alone must
 * never be enough.
 */
class PinDisableTest extends TestCase
{
    use RefreshDatabase;

    private const PIN = '123456';

    private const OTP = '111111';

    private const UUID = 'uuid-disable-1';

    private User $user;

    private string $email;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->email = 'pin-disable-'.uniqid().'@example.com';
        $this->user = User::factory()->forEmail($this->email)->create();
        UserKey::factory()->create([
            'users' => $this->user->id,
            'hashed_pin' => EncryptionHelper::hashSecret(self::PIN),
        ]);
        UserConfig::create([
            'users' => $this->user->id,
            'is_pin_enabled' => true,
            'start_date_month' => null,
        ]);

        $this->token = $this->actingWithToken($this->user);
    }

    protected function tearDown(): void
    {
        app(RedisRepository::class)->deleteRedis("pin:{$this->email}");

        parent::tearDown();
    }

    /**
     * Same shape OtpServiceImplement::sendEmail() stores: {email, otp, uuid}.
     */
    private function seedPinOtpSession(): void
    {
        app(RedisRepository::class)->storeRedis(
            "pin:{$this->email}",
            json_encode(['email' => $this->email, 'otp' => self::OTP, 'uuid' => self::UUID]),
            300
        );
    }

    private function disablePin(array $overrides = []): TestResponse
    {
        return $this->withToken($this->token)->deleteJson('/api/auth/pin', array_merge([
            'otp' => self::OTP,
            'uuid' => self::UUID,
            'pin' => self::PIN,
        ], $overrides));
    }

    private function assertPinStillEnabled(): void
    {
        $this->assertTrue((bool) UserConfig::where('users', $this->user->id)->value('is_pin_enabled'));
        $this->assertTrue(EncryptionHelper::validateSecret(
            self::PIN,
            UserKey::where('users', $this->user->id)->value('hashed_pin')
        ));
    }

    private function assertPinDisabled(): void
    {
        $this->assertFalse((bool) UserConfig::where('users', $this->user->id)->value('is_pin_enabled'));
        $this->assertNull(UserKey::where('users', $this->user->id)->value('hashed_pin'));
    }

    public function test_full_flow_with_emailed_otp_and_current_pin_disables_pin(): void
    {
        $this->mock(OtpRepository::class)->shouldReceive('sendEmail')->once();

        $this->withToken($this->token)->postJson('/api/auth/pin/init')->assertStatus(200);

        $uuid = $this->withToken($this->token)
            ->postJson('/api/otp/send/pin')
            ->assertStatus(200)
            ->json('data.uuid');

        $session = json_decode(app(RedisRepository::class)->getRedis("pin:{$this->email}"), true);

        $this->disablePin(['otp' => $session['otp'], 'uuid' => $uuid])->assertStatus(200);

        $this->assertPinDisabled();
    }

    public function test_session_from_init_alone_cannot_disable_pin(): void
    {
        $this->withToken($this->token)->postJson('/api/auth/pin/init')->assertStatus(200);

        // Empty body: the request that used to succeed.
        $this->withToken($this->token)->deleteJson('/api/auth/pin')->assertStatus(400);

        // A session without an issued OTP must be a clean 400, not a 500.
        $this->disablePin()->assertStatus(400);

        $this->assertPinStillEnabled();
    }

    public static function requiredFields(): array
    {
        return [['otp'], ['uuid'], ['pin']];
    }

    #[DataProvider('requiredFields')]
    public function test_each_field_is_required(string $field): void
    {
        $this->seedPinOtpSession();

        $this->disablePin([$field => null])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => [$field]]);

        $this->assertPinStillEnabled();
    }

    public function test_non_string_uuid_is_rejected_as_validation_error(): void
    {
        $this->seedPinOtpSession();

        $this->disablePin(['uuid' => ['x']])->assertStatus(400);

        $this->assertPinStillEnabled();
    }

    public static function wrongFactors(): array
    {
        return [
            'wrong otp' => ['otp', '222222', 'Invalid OTP'],
            'wrong uuid' => ['uuid', 'another-uuid', 'Illegal OTP access!'],
            'wrong pin' => ['pin', '000000', 'Invalid PIN'],
        ];
    }

    #[DataProvider('wrongFactors')]
    public function test_a_wrong_factor_keeps_pin_enabled(string $field, string $value, string $message): void
    {
        $this->seedPinOtpSession();

        $this->disablePin([$field => $value])
            ->assertStatus(400)
            ->assertJsonPath('message', $message);

        $this->assertPinStillEnabled();
    }

    public function test_pin_is_not_evaluated_while_the_otp_is_wrong(): void
    {
        $this->seedPinOtpSession();

        $this->disablePin(['otp' => '222222', 'pin' => '000000'])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invalid OTP');
    }

    public function test_without_a_pin_session_is_rejected(): void
    {
        $this->disablePin()->assertStatus(400);

        $this->assertPinStillEnabled();
    }

    public function test_otp_survives_a_wrong_pin_so_the_user_can_retry(): void
    {
        $this->seedPinOtpSession();

        $this->disablePin(['pin' => '000000'])->assertStatus(400);
        $this->disablePin()->assertStatus(200);

        $this->assertPinDisabled();
    }

    /**
     * A correct OTP does not use up the OTP guess budget when the PIN is mistyped: the user who
     * got the OTP right on the last guess can still correct the PIN with the same OTP.
     */
    public function test_a_mistyped_pin_after_the_last_otp_guess_can_still_be_corrected(): void
    {
        $this->seedPinOtpSession();

        for ($attempt = 1; $attempt < OtpAttempts::MAX_FAILURES; $attempt++) {
            $this->disablePin(['otp' => '222222'])
                ->assertStatus(400)
                ->assertJsonPath('message', 'Invalid OTP');
        }
        $this->disablePin(['pin' => '000000'])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invalid PIN');

        $this->travel(61)->seconds();
        $this->disablePin()->assertStatus(200);

        $this->assertPinDisabled();
    }

    /** The fifth wrong PIN burns the OTP session and blocks the PIN of the account. */
    public function test_the_fifth_wrong_pin_burns_the_otp_session(): void
    {
        $this->seedPinOtpSession();

        for ($attempt = 1; $attempt < OtpAttempts::MAX_FAILURES; $attempt++) {
            $this->disablePin(['pin' => '000000'])
                ->assertStatus(400)
                ->assertJsonPath('message', 'Invalid PIN');
        }
        $this->disablePin(['pin' => '000000'])
            ->assertStatus(400)
            ->assertJsonPath('message', PinRejectedException::BLOCKED_MESSAGE);
        $this->assertNull(app(RedisRepository::class)->getRedis("pin:{$this->email}"));

        $this->travel(61)->seconds();
        $this->disablePin()->assertStatus(400);

        $this->assertPinStillEnabled();
    }

    public function test_otp_session_is_consumed_on_success(): void
    {
        $this->seedPinOtpSession();

        $this->disablePin()->assertStatus(200);

        $this->assertNull(app(RedisRepository::class)->getRedis("pin:{$this->email}"));
    }

    /**
     * An admin "Reset PIN" nulls the hash but leaves the PIN flag on.
     */
    public function test_missing_pin_hash_is_rejected_cleanly(): void
    {
        UserKey::where('users', $this->user->id)->update(['hashed_pin' => null]);
        $this->seedPinOtpSession();

        $this->disablePin()
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invalid PIN');
    }

    public function test_already_disabled_pin_is_rejected(): void
    {
        UserConfig::where('users', $this->user->id)->update(['is_pin_enabled' => false]);
        $this->seedPinOtpSession();

        $this->disablePin()
            ->assertStatus(400)
            ->assertJsonPath('message', 'PIN is already disabled');
    }

    public function test_attempts_are_rate_limited(): void
    {
        $this->seedPinOtpSession();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->disablePin(['pin' => '000000'])->assertStatus(400);
        }

        $this->disablePin()->assertStatus(429);

        $this->assertPinStillEnabled();
    }
}
