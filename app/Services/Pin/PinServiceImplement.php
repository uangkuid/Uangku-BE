<?php

namespace App\Services\Pin;

use App\Enums\OtpType;
use App\Exceptions\AuthException;
use App\Exceptions\EncryptionException;
use App\Exceptions\PinException;
use App\Exceptions\PinRejectedException;
use App\Exceptions\PinUnlockGoneException;
use App\Exceptions\SecurityException;
use App\Exceptions\SessionException;
use App\Helpers\EncryptionHelper;
use App\Helpers\OtpAttempts;
use App\Models\PinUnlock;
use App\Models\User;
use App\Models\UserConfig;
use App\Models\UserKey;
use App\Repositories\Pin\PinRepository;
use App\Repositories\PinUnlock\PinUnlockRepository;
use App\Repositories\Redis\RedisRepository;
use App\Repositories\User\UserRepository;
use App\Repositories\UserConfig\UserConfigRepository;
use App\Repositories\UserSession\UserSessionRepository;
use Illuminate\Support\Facades\DB;
use LaravelEasyRepository\Service;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use SensitiveParameter;

class PinServiceImplement extends Service implements PinService
{
    /** Wrong PINs in a row, over every endpoint and device of the account, before it is blocked. */
    public const MAX_PIN_FAILURES = 5;

    public const PIN_CHANGED_MESSAGE = 'PIN changed in the meantime, please try again';

    private const UNLOCK_SECRET_BYTES = 32;

    /**
     * don't change $this->mainRepository variable name
     * because used in extends service class
     */
    protected PinRepository $mainRepository;

    private UserConfigRepository $userConfigRepository;

    private RedisRepository $redisRepository;

    private UserRepository $userRepository;

    private PinUnlockRepository $pinUnlockRepository;

    private UserSessionRepository $userSessionRepository;

    public function __construct(
        PinRepository $mainRepository,
        UserConfigRepository $userConfigRepository,
        RedisRepository $redisRepository,
        UserRepository $userRepository,
        PinUnlockRepository $pinUnlockRepository,
        UserSessionRepository $userSessionRepository
    ) {
        $this->mainRepository = $mainRepository;
        $this->userConfigRepository = $userConfigRepository;
        $this->redisRepository = $redisRepository;
        $this->userRepository = $userRepository;
        $this->pinUnlockRepository = $pinUnlockRepository;
        $this->userSessionRepository = $userSessionRepository;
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

        $this->replacePin($user->id, EncryptionHelper::hashSecret($pin), isEnabled: true);
    }

    /**
     * Delete Pin and disable PIN for the user. Requires both the e-mailed OTP
     * (with its uuid) and the current PIN.
     *
     * The PIN is only evaluated once the OTP is valid, and the OTP session is
     * only consumed on success so a mistyped PIN can be retried with the same
     * OTP. PIN guesses are bounded per session (OtpAttempts::KIND_PIN) and do
     * not use up the OTP guess budget. They also count towards the account's PIN
     * budget (attemptPin()).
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

        try {
            $verifiedHash = $this->attemptPin($user->id, $pin, fn (UserKey $userKey): string => $userKey->hashed_pin);
        } catch (AuthException $e) {
            // The OTP was right: hand its slot back, so correcting a mistyped PIN never eats
            // the OTP budget. The PIN failure is charged to the PIN budget instead.
            OtpAttempts::release($this->redisRepository, $sessionKey, $isExist);

            $isBurned = OtpAttempts::recordFailure($this->redisRepository, $sessionKey, $isExist, $pinSlot, OtpAttempts::KIND_PIN);

            // A new OTP does not help a blocked account, so that answer goes first.
            if ($isBurned && ! ($e instanceof PinRejectedException && $e->isBlocked())) {
                throw new AuthException(OtpAttempts::PIN_BURNED_MESSAGE);
            }

            throw $e;
        }

        if (! OtpAttempts::consume($this->redisRepository, "{$otpKey->value}:$email", $isExist)) {
            throw new AuthException(OtpAttempts::CONSUMED_MESSAGE);
        }

        $this->replacePin($user->id, null, isEnabled: false, verifiedHash: $verifiedHash);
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

        $this->replacePin($user->id, EncryptionHelper::hashSecret($pin), isEnabled: true);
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

        $this->attemptPin($user->id, $pin);
    }

    /**
     * Let a device unlock with the PIN. The secret is the server's half of the key that seals the
     * unlockKey on that device; the server never sees the sealed unlockKey (docs/encryption.md §11.1).
     *
     * @return array{id: string, secret: string, expires_at: string}
     *
     * @throws AuthException|EncryptionException
     */
    public function registerPinUnlock(User $user, #[SensitiveParameter] string $pin, string $sessionId): array
    {
        return $this->attemptPin($user->id, $pin, beforeCheck: fn () => $this->assertSessionActive($user->id, $sessionId), onCorrect: function (UserKey $userKey, int $tokenVersion) use ($user, $sessionId): array {
            // A credential change since this request was let in dropped every device; a new one
            // would be sealed around the old unlockKey.
            if ($tokenVersion !== (int) $user->token_version) {
                throw new AuthException('Credentials changed, please log in again');
            }

            $this->pinUnlockRepository->deleteExpiredForUser($user->id);

            $secret = base64_encode(random_bytes(self::UNLOCK_SECRET_BYTES));
            $device = $this->pinUnlockRepository->create([
                'users' => $user->id,
                'session_id' => $sessionId,
                'secret' => EncryptionHelper::encryptSystem($secret),
                'expires_at' => now()->addDays(PinUnlock::LIFETIME_DAYS),
            ]);

            return [
                'id' => $device->id,
                'secret' => $secret,
                'expires_at' => $device->expires_at->toIso8601String(),
            ];
        });
    }

    /**
     * Hand the device its secret back for a correct PIN, with the wrapped keys a login returns.
     *
     * @return array{secret: string, user_key: UserKey}
     *
     * @throws AuthException|PinUnlockGoneException|SecurityException|EncryptionException
     */
    public function unlockWithPin(User $user, string $deviceId, #[SensitiveParameter] string $pin, string $sessionId): array
    {
        $device = null;

        return $this->attemptPin(
            $user->id,
            $pin,
            onCorrect: function (UserKey $userKey) use (&$device, $sessionId): array {
                // Signing that session out later ends this device's PIN unlock with it.
                $device->update(['session_id' => $sessionId]);

                return [
                    'secret' => EncryptionHelper::decryptSystem($device->secret),
                    'user_key' => $userKey,
                ];
            },
            // A device that is gone never costs the user a PIN guess.
            beforeCheck: function () use (&$device, $user, $deviceId, $sessionId): void {
                $this->assertSessionActive($user->id, $sessionId);

                $device = $this->pinUnlockRepository->findActive($deviceId, $user->id)
                    ?? throw new PinUnlockGoneException;
            },
        );
    }

    public function removePinUnlock(User $user, string $deviceId): void
    {
        $this->pinUnlockRepository->deleteForUser($deviceId, $user->id);
    }

    /**
     * The session may have been signed out since token.access let the request in. Sign-outs take
     * the users row lock, so under attemptPin() the answer holds until the enrolment is written.
     *
     * @throws SessionException
     */
    private function assertSessionActive(string $userId, string $sessionId): void
    {
        if (! $this->userSessionRepository->findActiveBySessionId($userId, $sessionId)) {
            throw new SessionException('Unauthenticated.');
        }
    }

    /**
     * The only place a PIN is compared. Guesses of one account run one at a time under its row
     * locks, so parallel requests cannot get more than MAX_PIN_FAILURES wrong PINs evaluated. The
     * last one drops every PIN unlock device, and no PIN is looked at again until a password login
     * or a new PIN (replacePin()) clears the counter.
     *
     * @template T
     *
     * @param  (callable(UserKey, int): T)|null  $onCorrect  runs under the same locks; gets the key row and users.token_version
     * @param  (callable(): void)|null  $beforeCheck  runs under the same locks before the PIN is looked at; throw to refuse without a charge
     * @return T|null
     *
     * @throws AuthException
     */
    private function attemptPin(string $userId, #[SensitiveParameter] string $pin, ?callable $onCorrect = null, ?callable $beforeCheck = null): mixed
    {
        [$rejected, $result] = DB::transaction(function () use ($userId, $pin, $onCorrect, $beforeCheck): array {
            // Lock order users -> user_keys, as in AuthServiceImplement::changeCredentials().
            $tokenVersion = (int) DB::table('users')->where('id', $userId)->lockForUpdate()->value('token_version');
            $userKey = UserKey::where('users', $userId)->lockForUpdate()->first();

            if ($userKey === null) {
                throw new AuthException('User Key not found');
            }

            if ($beforeCheck !== null) {
                $beforeCheck();
            }

            // The flag can be on without a hash on accounts reset by an older admin "Reset PIN".
            if ($userKey->hashed_pin === null) {
                throw new AuthException('Invalid PIN');
            }

            if ($userKey->pin_failed_attempts >= self::MAX_PIN_FAILURES) {
                return [new PinRejectedException(0), null];
            }

            if (! EncryptionHelper::validateSecret($pin, $userKey->hashed_pin)) {
                $userKey->pin_failed_attempts++;
                $userKey->save();

                $attemptsLeft = self::MAX_PIN_FAILURES - $userKey->pin_failed_attempts;
                if ($attemptsLeft <= 0) {
                    $this->pinUnlockRepository->deleteAllForUser($userId);
                }

                // Returned, not thrown: throwing here would roll the count back.
                return [new PinRejectedException($attemptsLeft), null];
            }

            $userKey->pin_failed_attempts = 0;
            $userKey->save();

            return [null, $onCorrect ? $onCorrect($userKey, $tokenVersion) : null];
        });

        if ($rejected !== null) {
            throw $rejected;
        }

        return $result;
    }

    /**
     * Set or clear the PIN. Every device enrolled with the old one stops unlocking, and the
     * account gets a fresh set of guesses.
     *
     * @param  string|null  $verifiedHash  the PIN hash that authorized this; a PIN set since then is kept
     *
     * @throws AuthException the PIN is no longer $verifiedHash
     */
    private function replacePin(string $userId, ?string $hashedPin, bool $isEnabled, ?string $verifiedHash = null): void
    {
        DB::transaction(function () use ($userId, $hashedPin, $isEnabled, $verifiedHash) {
            // Queries, not a loaded model: its stale counter would look unchanged and not be saved.
            $updated = UserKey::where('users', $userId)
                ->when($verifiedHash !== null, fn ($query) => $query->where('hashed_pin', $verifiedHash))
                ->update(['hashed_pin' => $hashedPin, 'pin_failed_attempts' => 0]);

            if ($verifiedHash !== null && $updated === 0) {
                throw new AuthException(self::PIN_CHANGED_MESSAGE);
            }

            UserConfig::where('users', $userId)->update(['is_pin_enabled' => $isEnabled]);
            $this->pinUnlockRepository->deleteAllForUser($userId);
        });
    }
}
