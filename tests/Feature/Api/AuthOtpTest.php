<?php

namespace Tests\Feature\Api;

use App\Helpers\EncryptionHelper;
use App\Models\User;
use App\Models\UserKey;
use App\Repositories\Otp\OtpRepository;
use App\Repositories\Redis\RedisRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * OTP checks of the auth flows (register, reset password, change password) and
 * the rate limits of those routes and of /api/otp/send/*: a session without an
 * issued OTP is a clean 400, the OTP is compared strictly, and neither guessing
 * nor sending can be repeated without bound.
 */
class AuthOtpTest extends TestCase
{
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
            $redis->deleteRedis("{$prefix}:{$this->email}");
            $redis->deleteRedis("{$prefix}:{$this->newEmail}");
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
                'public_key' => base64_encode('public-key'),
                'wrapped_private_key' => 'ciphertext',
            ],
            self::RESET => [
                'email' => $this->email,
                'new_salt' => base64_encode(random_bytes(16)),
                'new_auth_key' => self::NEW_AUTH_KEY,
                'new_public_key' => base64_encode('public-key'),
                'new_wrapped_private_key' => 'ciphertext',
            ],
            self::CHANGE => [
                'old_auth_key' => self::OLD_AUTH_KEY,
                'new_salt' => base64_encode(random_bytes(16)),
                'new_auth_key' => self::NEW_AUTH_KEY,
                'new_wrapped_private_key' => 'ciphertext',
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

        $this->travel(61)->seconds();
        $this->submit($endpoint)->assertStatus($success);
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
