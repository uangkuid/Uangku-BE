<?php

namespace App\Services\Pin;

use App\Enums\OtpType;
use App\Exceptions\AuthException;
use App\Exceptions\PinException;
use App\Exceptions\SecurityException;
use App\Helpers\EncryptionHelper;
use App\Helpers\OtpAttempts;
use App\Models\User;
use App\Repositories\Pin\PinRepository;
use App\Repositories\Redis\RedisRepository;
use App\Repositories\User\UserRepository;
use App\Repositories\UserConfig\UserConfigRepository;
use LaravelEasyRepository\Service;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

class PinServiceImplement extends Service implements PinService
{
    /**
     * don't change $this->mainRepository variable name
     * because used in extends service class
     */
    protected PinRepository $mainRepository;

    private UserConfigRepository $userConfigRepository;

    private RedisRepository $redisRepository;

    private UserRepository $userRepository;

    public function __construct(
        PinRepository $mainRepository,
        UserConfigRepository $userConfigRepository,
        RedisRepository $redisRepository,
        UserRepository $userRepository
    ) {
        $this->mainRepository = $mainRepository;
        $this->userConfigRepository = $userConfigRepository;
        $this->redisRepository = $redisRepository;
        $this->userRepository = $userRepository;
    }

    /**
     * Check if pin is enabled for the user
     *
     * @throws AuthException
     */
    public function isPinEnable(string $token): bool
    {
        $user = JWTAuth::setToken($token)->toUser();
        $userConfig = $this->userConfigRepository->getUserConfig($user->id);

        if ($userConfig == null) {
            throw new AuthException('User Config not found');
        }

        return $userConfig->is_pin_enabled;
    }

    /**
     * Init PIN session for the user, active for 5 minutes and automatically deleted when expired
     *
     * @throws SecurityException
     * @throws PinException
     */
    public function initPin(string $token): void
    {
        $user = JWTAuth::setToken($token)->toUser();
        $otpKey = OtpType::Pin;

        $email = EncryptionHelper::decryptEmail($user->email);

        $isExist = $this->redisRepository->getRedis("{$otpKey->value}:$email");

        if ($isExist) {
            throw new PinException('PIN session already exist');
        }

        $this->redisRepository->storeRedis(
            key: "{$otpKey->value}:$email",
            value: json_encode([
                'email' => $email,
                'created_at' => now(),
            ]),
            expire: 300
        );
    }

    /**
     * @throws SecurityException|AuthException
     */
    public function createPin(string $token, string $pin, string $uuid, string $otp): void
    {
        $user = JWTAuth::setToken($token)->toUser();
        $otpKey = OtpType::Pin;
        $email = EncryptionHelper::decryptEmail($user->email);

        $isExist = $this->redisRepository->getRedis("{$otpKey->value}:$email");

        if (! $isExist) {
            throw new AuthException('PIN session expired please try again!');
        }

        $otpData = json_decode($isExist, true);

        if ($otpData['email'] != $email) {
            throw new AuthException('Invalid OTP');
        }

        // A session created by initPin() holds no OTP until /otp/send/pin is called.
        $this->assertValidOtp("{$otpKey->value}:$email", $isExist, $otp, $uuid, 'Invalid OTP');

        if (! OtpAttempts::consume($this->redisRepository, "{$otpKey->value}:$email", $isExist)) {
            throw new AuthException(OtpAttempts::CONSUMED_MESSAGE);
        }

        $userConfig = $this->userConfigRepository->getUserConfig($user->id);
        $userKey = $this->userRepository->getUserKey($user->id);

        if ($userKey == null) {
            throw new AuthException('User Key not found');
        }

        if ($userConfig == null) {
            throw new AuthException('User Config not found');
        }

        $userKey->hashed_pin = EncryptionHelper::hashSecret($pin);
        $userKey->save();

        $userConfig->is_pin_enabled = true;
        $userConfig->save();
    }

    /**
     * Delete Pin and disable PIN for the user. Requires both the e-mailed OTP
     * (with its uuid) and the current PIN.
     *
     * The PIN is only evaluated once the OTP is valid, and the OTP session is
     * only consumed on success so a mistyped PIN can be retried with the same
     * OTP. PIN guesses are bounded per session (OtpAttempts::KIND_PIN) and do
     * not use up the OTP guess budget.
     *
     * @throws AuthException|SecurityException
     */
    public function deletePin(string $token, string $pin, string $uuid, string $otp): void
    {
        $user = JWTAuth::setToken($token)->toUser();
        $otpKey = OtpType::Pin;
        $email = EncryptionHelper::decryptEmail($user->email);

        $isExist = $this->redisRepository->getRedis("{$otpKey->value}:$email");

        if (! $isExist) {
            throw new AuthException('PIN session expired please try again!');
        }

        // A session created by initPin() holds no OTP until /otp/send/pin is called.
        $this->assertValidOtp("{$otpKey->value}:$email", $isExist, $otp, $uuid, 'Invalid OTP');

        $userConfig = $this->userConfigRepository->getUserConfig($user->id);

        if ($userConfig == null) {
            throw new AuthException('User Config not found');
        }

        $userKey = $this->userRepository->getUserKey($user->id);

        if ($userKey == null) {
            throw new AuthException('User Key not found');
        }

        $sessionKey = "{$otpKey->value}:$email";

        // The PIN guesses have their own budget on this OTP session, reserved before the PIN
        // is compared, so a stolen OTP never buys unlimited PIN guesses.
        $pinSlot = OtpAttempts::reserve($this->redisRepository, $sessionKey, $isExist, OtpAttempts::KIND_PIN);

        if ($pinSlot === OtpAttempts::STALE) {
            throw new AuthException(OtpAttempts::CONSUMED_MESSAGE);
        }

        if ($pinSlot === OtpAttempts::BURNED) {
            throw new AuthException(OtpAttempts::PIN_BURNED_MESSAGE);
        }

        // The flag can be on without a hash on accounts reset by an older admin "Reset PIN".
        if ($userKey->hashed_pin === null || ! EncryptionHelper::validateSecret($pin, $userKey->hashed_pin)) {
            // The OTP was right: hand its slot back, so correcting a mistyped PIN never eats
            // the OTP budget. The PIN failure is charged to the PIN budget instead.
            OtpAttempts::release($this->redisRepository, $sessionKey, $isExist);

            if (OtpAttempts::recordFailure($this->redisRepository, $sessionKey, $isExist, $pinSlot, OtpAttempts::KIND_PIN)) {
                throw new AuthException(OtpAttempts::PIN_BURNED_MESSAGE);
            }

            throw new AuthException('Invalid PIN');
        }

        if (! OtpAttempts::consume($this->redisRepository, "{$otpKey->value}:$email", $isExist)) {
            throw new AuthException(OtpAttempts::CONSUMED_MESSAGE);
        }

        $userConfig->is_pin_enabled = false;
        $userConfig->save();

        $userKey->hashed_pin = null;
        $userKey->save();
    }

    /**
     * Forgot Pin for the user, active for 5 minutes and automatically deleted when expired.
     * $authKey proves the caller currently holds valid password+secret-key
     * credentials (users.password stores bcrypt(authKey), not a raw password).
     *
     * @throws PinException|SecurityException|AuthException
     */
    public function forgotPin(string $token, string $authKey): void
    {
        $user = JWTAuth::setToken($token)->toUser();
        $otpKey = OtpType::ForgotPin;
        $email = EncryptionHelper::decryptEmail($user->email);

        $isExist = $this->redisRepository->getRedis("{$otpKey->value}:$email");

        if ($isExist) {
            throw new PinException('Forgot PIN session already exist');
        }

        if (! EncryptionHelper::validateSecret($authKey, $user->password)) {
            throw new AuthException('Invalid credentials');
        }

        $this->redisRepository->storeRedis(
            key: "{$otpKey->value}:$email",
            value: json_encode([
                'email' => $email,
                'created_at' => now(),
            ]),
            expire: 300
        );
    }

    /**
     * Reset Pin for the user
     *
     * @throws AuthException
     * @throws SecurityException
     */
    public function resetPin(string $token, string $pin, string $uuid, string $otp): void
    {
        $otpKey = OtpType::ForgotPin;
        $user = JWTAuth::setToken($token)->toUser();
        $email = EncryptionHelper::decryptEmail($user->email);
        $isExist = $this->redisRepository->getRedis("{$otpKey->value}:$email");

        if ($user == null) {
            throw new AuthException('User not found');
        }

        if (! $isExist) {
            throw new AuthException('Forgot PIN session expired please try again!');
        }

        // A session created by forgotPin() holds no OTP until /otp/send/forgot-pin is called.
        $this->assertValidOtp("{$otpKey->value}:$email", $isExist, $otp, $uuid, 'Invalid OTP!');

        if (! OtpAttempts::consume($this->redisRepository, "{$otpKey->value}:$email", $isExist)) {
            throw new AuthException(OtpAttempts::CONSUMED_MESSAGE);
        }

        $userKey = $this->userRepository->getUserKey($user->id);

        $userKey->hashed_pin = EncryptionHelper::hashSecret($pin);
        $userKey->save();
    }

    /**
     * Check a submitted OTP against its session. Wrong guesses are counted and
     * burn the session at OtpAttempts::MAX_FAILURES (see OtpAttempts).
     *
     * @throws AuthException
     */
    private function assertValidOtp(string $sessionKey, string $session, string $otp, string $uuid, string $invalidMessage): void
    {
        $otpData = json_decode($session, true);

        if (! isset($otpData['otp'], $otpData['uuid'])) {
            throw new AuthException($invalidMessage);
        }

        // Every guess takes a slot of this exact session before it is compared, so concurrent
        // requests can never get more than OtpAttempts::MAX_FAILURES guesses evaluated.
        $slot = OtpAttempts::reserve($this->redisRepository, $sessionKey, $session);

        if ($slot === OtpAttempts::STALE) {
            throw new AuthException(OtpAttempts::CONSUMED_MESSAGE);
        }

        if ($slot === OtpAttempts::BURNED) {
            throw new AuthException(OtpAttempts::BURNED_MESSAGE);
        }

        $otpMatches = hash_equals((string) $otpData['otp'], $otp);
        $uuidMatches = hash_equals((string) $otpData['uuid'], $uuid);

        if ($otpMatches && $uuidMatches) {
            // The counter is cleared only by OtpAttempts::consume(), atomically with the claim.
            return;
        }

        if (OtpAttempts::recordFailure($this->redisRepository, $sessionKey, $session, $slot)) {
            throw new AuthException(OtpAttempts::BURNED_MESSAGE);
        }

        throw new AuthException($otpMatches ? 'Illegal OTP access!' : $invalidMessage);
    }

    /**
     * Verify Pin for the user
     *
     * @throws AuthException
     */
    public function verifyPin(string $token, string $pin): void
    {
        $user = JWTAuth::setToken($token)->toUser();

        if ($user == null) {
            throw new AuthException('User not found');
        }

        $userKey = $this->userRepository->getUserKey($user->id);

        if ($userKey == null) {
            throw new AuthException('User Key not found');
        }

        // The flag can be on without a hash on accounts reset by an older admin "Reset PIN".
        if ($userKey->hashed_pin === null || ! EncryptionHelper::validateSecret($pin, $userKey->hashed_pin)) {
            throw new AuthException('Invalid PIN');
        }
    }
}
