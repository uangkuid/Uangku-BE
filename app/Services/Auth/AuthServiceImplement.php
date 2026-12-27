<?php

namespace App\Services\Auth;

use App\Enums\OtpType;
use App\Enums\UserStatus;
use App\Exceptions\AuthException;
use App\Exceptions\EncryptionException;
use App\Exceptions\OtpNotIssuedException;
use App\Exceptions\SecurityException;
use App\Helpers\EncryptionHelper;
use App\Helpers\OtpAttempts;
use App\Helpers\TokenHelper;
use App\Models\User;
use App\Models\UserKey;
use App\Repositories\FamilyMemberKey\FamilyMemberKeyRepository;
use App\Repositories\PinUnlock\PinUnlockRepository;
use App\Repositories\Redis\RedisRepository;
use App\Repositories\S3\S3Repository;
use App\Repositories\User\UserRepository;
use App\Repositories\UserSession\UserSessionRepository;
use Exception;
use Illuminate\Support\Facades\DB;
use LaravelEasyRepository\Service;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Random\RandomException;

class AuthServiceImplement extends Service implements AuthService
{
    public const CREDENTIALS_CHANGED_MESSAGE = 'Credentials changed in the meantime, please log in again';

    /**
     * don't change $this->mainRepository variable name
     * because used in extends service class
     */
    protected UserRepository $mainRepository;

    protected RedisRepository $redisRepository;

    protected S3Repository $s3Repository;

    protected FamilyMemberKeyRepository $familyMemberKeyRepository;

    protected UserSessionRepository $userSessionRepository;

    protected PinUnlockRepository $pinUnlockRepository;

    public function __construct(
        UserRepository $mainRepository,
        RedisRepository $redisRepository,
        S3Repository $s3Repository,
        FamilyMemberKeyRepository $familyMemberKeyRepository,
        UserSessionRepository $userSessionRepository,
        PinUnlockRepository $pinUnlockRepository
    ) {
        $this->pinUnlockRepository = $pinUnlockRepository;
        $this->userSessionRepository = $userSessionRepository;
        $this->mainRepository = $mainRepository;
        $this->redisRepository = $redisRepository;
        $this->s3Repository = $s3Repository;
        $this->familyMemberKeyRepository = $familyMemberKeyRepository;
    }

    /**
     * @throws AuthException
     * @throws Exception
     */
    public function register(
        string $name,
        string $email,
        string $authKey,
        string $salt,
        string $publicKey,
        string $wrappedPrivateKey,
        string $signPublicKey,
        string $wrappedSignPrivateKey,
        string $otp,
        string $uuid,
        bool $isSeeder = false,
        int $iterations = EncryptionHelper::PBKDF2_ITERATIONS
    ): array {
        $blindIndex = EncryptionHelper::blindIndex($email);
        $encryptedEmail = EncryptionHelper::encryptEmail($email);
        $otpKey = OtpType::Register;

        if (! $isSeeder) {
            $otpData = $this->redisRepository->getRedis("{$otpKey->value}:{$email}");

            if ($otpData == null) {
                throw new AuthException('Pre-register expired please try again!');
            }

            $this->assertValidOtp("{$otpKey->value}:{$email}", $otpData, $otp, $uuid);

            if (! OtpAttempts::consume($this->redisRepository, "{$otpKey->value}:{$email}", $otpData)) {
                throw new AuthException(OtpAttempts::CONSUMED_MESSAGE);
            }
        }

        if ($this->mainRepository->isBlindIndexExist($blindIndex)) {
            throw new AuthException('Email already taken!');
        }

        $user = $this->mainRepository->create([
            'name' => $name,
            'email' => $encryptedEmail,
            'blind_index' => $blindIndex,
            'password' => EncryptionHelper::hashSecret($authKey),
            'email_verified_at' => now(),
        ]);

        $userKey = $this->mainRepository->saveUserKey(
            userId: $user->id,
            publicKey: $publicKey,
            privateKey: $wrappedPrivateKey,
            signPublicKey: $signPublicKey,
            wrappedSignPrivateKey: $wrappedSignPrivateKey,
            salt: $salt,
            iterations: $iterations,
        );

        $accessToken = JWTAuth::fromUser($user);
        $refreshToken = TokenHelper::generateRefreshToken($user);

        return [
            'user' => $user,
            'user_key' => $userKey,
            'token' => $accessToken,
            'refresh_token' => $refreshToken,
        ];
    }

    /**
     * @throws AuthException
     */
    public function getUserKey(string $userId): UserKey
    {
        $userKey = $this->mainRepository->getUserKey($userId);

        if ($userKey == null) {
            throw new AuthException('User key not found!');
        }

        return $userKey;
    }

    /**
     * @throws AuthException
     * @throws Exception
     */
    public function preRegister(string $email): void
    {
        $blindIndex = EncryptionHelper::blindIndex($email);
        $otpKey = OtpType::Register;

        if ($this->mainRepository->isBlindIndexExist($blindIndex)) {
            throw new AuthException('Email already taken!');
        }

        $isExist = $this->redisRepository->getRedis("{$otpKey->value}:{$email}");

        if ($isExist != null) {
            throw new AuthException('Email already taken!');
        }

        $this->redisRepository->storeRedis("{$otpKey->value}:{$email}", json_encode([
            'email' => $email,
            'created_at' => now(),
        ]), (5 * 60)); // Store for 5 minutes
    }

    /**
     * Return the salt a client needs to derive kdfPass. Unknown emails get a
     * deterministic decoy salt (HMAC of the email) so this endpoint can't be
     * used to enumerate registered accounts.
     */
    public function getSalt(string $email): array
    {
        $blindIndex = EncryptionHelper::blindIndex($email);
        $user = $this->mainRepository->getUserByBlindIndex($blindIndex);
        $salt = null;
        $iterations = EncryptionHelper::PBKDF2_ITERATIONS;

        if ($user !== null) {
            $userKey = $this->mainRepository->getUserKey($user->id);
            $salt = $userKey?->salt;
            $iterations = $userKey?->iterations ?? $iterations;
        }

        if (empty($salt)) {
            // Deterministic per-email decoy so repeated lookups of the same
            // unknown email are indistinguishable from a real account. The
            // trailing `true` is load-bearing: without it, hash_hmac() returns
            // hex ASCII text, so a decoy always base64-decodes to bytes in
            // [0-9a-f] while a real salt (random_bytes) almost never does —
            // a near-perfect enumeration oracle. See faq-backend.md Finding A.
            $salt = base64_encode(substr(hash_hmac('sha256', "decoy-salt:{$blindIndex}", (string) config('uangku.blind_index_key'), true), 0, 16));
            // Decoy always reports the global default — a per-email decoy
            // iteration count would itself become a second enumeration oracle.
            $iterations = EncryptionHelper::PBKDF2_ITERATIONS;
        }

        return [
            'salt' => $salt,
            'iterations' => $iterations,
        ];
    }

    /**
     * @throws AuthException
     * @throws Exception
     */
    public function login(string $email, string $authKey): array
    {
        $blindIndex = EncryptionHelper::blindIndex($email);
        $user = $this->mainRepository->getUserByBlindIndex($blindIndex);

        // Run bcrypt for unknown emails too, so response time does not reveal
        // whether the account exists.
        $isValid = EncryptionHelper::validateSecret($authKey, $user?->password ?? self::dummyHash());

        if ($user == null || ! $isValid) {
            throw new AuthException('Wrong email or credentials!');
        }

        if ($user->status instanceof UserStatus && $user->status->isBlocked()) {
            throw new AuthException('Akun Anda telah dinonaktifkan. Silakan hubungi dukungan.');
        }

        $userKey = $this->mainRepository->getUserKey($user->id);

        if ($userKey == null) {
            throw new AuthException('User key not found!');
        }

        if ($userKey->pin_failed_attempts > 0) {
            $this->liftPinBlock($user);
        }

        $token = JWTAuth::fromUser($user);
        $refreshToken = TokenHelper::generateRefreshToken($user);

        if ($user->avatar != null && $user->avatar != '') {
            $avatar = $this->s3Repository->getData("avatar/{$user->id}", $user->avatar);
        } else {
            $avatar = null;
        }

        return [
            'user' => $user,
            'user_key' => $userKey,
            'token' => $token,
            'refresh_token' => $refreshToken,
            'avatar' => $avatar,
        ];
    }

    /**
     * The password lifts the block that too many wrong PINs put on the account, but only while it
     * is still the current one: the session of a login that raced a credential change is refused
     * (UserSessionServiceImplement::create()), so that login must not lift it either.
     */
    private function liftPinBlock(User $user): void
    {
        DB::transaction(function () use ($user) {
            // Lock order users -> user_keys, as in changeCredentials().
            $tokenVersion = DB::table('users')->where('id', $user->id)->lockForUpdate()->value('token_version');

            if ((int) $tokenVersion === (int) $user->token_version) {
                UserKey::where('users', $user->id)->update(['pin_failed_attempts' => 0]);
            }
        });
    }

    /**
     * @throws AuthException
     */
    public function logout(string $token, string $refreshToken): bool
    {
        return JWTAuth::setToken($token)->invalidate() && JWTAuth::setToken($refreshToken)->invalidate();
    }

    /**
     * @throws AuthException
     * @throws Exception|SecurityException
     */
    public function preChangeCredentials($token): void
    {
        $user = JWTAuth::setToken($token)->toUser();

        if ($user == null) {
            throw new AuthException('Invalid token');
        }

        $otpKey = OtpType::ChangePassword;
        $email = EncryptionHelper::decryptEmail($user->email);

        $this->redisRepository->storeRedis("{$otpKey->value}:{$email}", json_encode([
            'email' => $email,
            'created_at' => now(),
        ]), (5 * 60));
    }

    /**
     * @throws AuthException|SecurityException
     */
    public function changeCredentials(
        string $token,
        string $oldAuthKey,
        string $newSalt,
        string $newAuthKey,
        string $newWrappedPrivateKey,
        string $newWrappedSignPrivateKey,
        string $otp,
        string $uuid,
        int $newIterations = EncryptionHelper::PBKDF2_ITERATIONS
    ): User {
        $otpKey = OtpType::ChangePassword;
        $user = JWTAuth::setToken($token)->toUser();
        $email = EncryptionHelper::decryptEmail($user->email);

        $isExist = $this->redisRepository->getRedis("{$otpKey->value}:{$email}");

        if ($isExist == null) {
            throw new AuthException('Change credentials session expired please try again!');
        }

        if (! EncryptionHelper::validateSecret($oldAuthKey, $user->password)) {
            throw new AuthException('Wrong current password or secret key!');
        }

        $this->assertValidOtp("{$otpKey->value}:{$email}", $isExist, $otp, $uuid);

        if (! OtpAttempts::consume($this->redisRepository, "{$otpKey->value}:{$email}", $isExist)) {
            throw new AuthException(OtpAttempts::CONSUMED_MESSAGE);
        }

        // The credentials were checked against the version this request started from. A reset
        // that committed since then installed new keys (and bumped token_version): writing the
        // re-wrap of the old keys over them would leave a signing key that does not match the
        // public one. So the writes run under the user and key row locks that resetCredentials()
        // holds, and only while the version is still the one checked.
        $checkedVersion = (int) ($user->token_version ?? 1);

        DB::transaction(function () use ($user, $checkedVersion, $newSalt, $newAuthKey, $newIterations, $newWrappedPrivateKey, $newWrappedSignPrivateKey) {
            // Lock order users -> user_keys, as in resetCredentials(), so the two never deadlock.
            $currentVersion = DB::table('users')->where('id', $user->id)->lockForUpdate()->value('token_version');

            if ((int) $currentVersion !== $checkedVersion) {
                throw new AuthException(self::CREDENTIALS_CHANGED_MESSAGE);
            }

            $userKey = UserKey::where('users', $user->id)->lockForUpdate()->first();

            if ($userKey == null) {
                throw new AuthException('User key not found!');
            }

            $user->password = EncryptionHelper::hashSecret($newAuthKey);
            $user->save();

            $userKey->salt = $newSalt;
            $userKey->iterations = $newIterations;
            $userKey->private_key = $newWrappedPrivateKey;
            $userKey->wrapped_sign_private_key = $newWrappedSignPrivateKey;
            $userKey->save();

            // They hold the old unlockKey, which no longer opens the private keys.
            $this->pinUnlockRepository->deleteAllForUser($user->id);

            // Every access token issued so far, on every device, stops working now, and every
            // session ends. Both under the users row lock: a login that stores its session
            // (UserSessionService::create() takes the same lock) lands either before, and is
            // dropped here, or after, with the new version, and is never dropped.
            $user->revokeAccessTokens();
            $this->userSessionRepository->deleteAllSession($user->id);
        });

        JWTAuth::setToken($token)->invalidate();

        return $user;
    }

    /**
     * @throws AuthException
     * @throws EncryptionException|RandomException
     */
    public function forgotPassword(string $email): void
    {
        $blindIndex = EncryptionHelper::blindIndex($email);
        $otpKey = OtpType::ForgotPassword;

        // Unknown emails get the same session and the same answer, flagged so
        // /otp/send/forgot-password goes through the motions without mailing.
        // Saying "Email not found!" here would undo the /auth/salt decoy.
        $this->redisRepository->storeRedis("{$otpKey->value}:{$email}", json_encode([
            'email' => $email,
            'created_at' => now(),
            'ghost' => ! $this->mainRepository->isBlindIndexExist($blindIndex),
        ]), (5 * 60));
    }

    /**
     * @throws AuthException
     */
    public function resetCredentials(
        string $email,
        string $newSalt,
        string $newAuthKey,
        string $newPublicKey,
        string $newWrappedPrivateKey,
        string $newSignPublicKey,
        string $newWrappedSignPrivateKey,
        string $otp,
        string $uuid,
        int $newIterations = EncryptionHelper::PBKDF2_ITERATIONS
    ): User {
        $otpKey = OtpType::ForgotPassword;
        $isExist = $this->redisRepository->getRedis("{$otpKey->value}:{$email}");

        if ($isExist == null) {
            throw new AuthException('Reset password session expired please try again!');
        }

        $this->assertValidOtp("{$otpKey->value}:{$email}", $isExist, $otp, $uuid);

        if (! OtpAttempts::consume($this->redisRepository, "{$otpKey->value}:{$email}", $isExist)) {
            throw new AuthException(OtpAttempts::CONSUMED_MESSAGE);
        }

        $blindIndex = EncryptionHelper::blindIndex($email);
        $user = $this->mainRepository->getUserByBlindIndex($blindIndex);

        if ($user == null) {
            throw new AuthException('User not found!');
        }

        // The client cannot unwrap the old private key without the forgotten
        // password, so recovery necessarily replaces the key material with a
        // brand new keypair. Data encrypted under the old key is unreadable
        // afterwards — this is the same limitation every E2EE product has.
        //
        // One transaction, holding the user's key row: grantMemberKey() locks the same row
        // while it checks the recipient key, so a family key wrapped to the old public key
        // can never be stored after the wraps below are dropped.
        DB::transaction(function () use (
            $user, $newAuthKey, $newPublicKey, $newWrappedPrivateKey, $newSignPublicKey,
            $newWrappedSignPrivateKey, $newSalt, $newIterations,
        ) {
            $user->password = EncryptionHelper::hashSecret($newAuthKey);
            $user->save();

            $userKey = UserKey::where('users', $user->id)->lockForUpdate()->first();

            $this->replaceUserKey(
                $user, $userKey, $newPublicKey, $newWrappedPrivateKey, $newSignPublicKey,
                $newWrappedSignPrivateKey, $newSalt, $newIterations,
            );

            // Family keys wrapped to the old public key can no longer be opened.
            // Dropping them puts the user back on the family's pending list, so an
            // admin has to wrap the family key again for the NEW public key, and
            // the admin's client sees the key change (fingerprint) before it does.
            $this->familyMemberKeyRepository->deleteAllForUser($user->id);
            $this->pinUnlockRepository->deleteAllForUser($user->id);

            // Access tokens of every device stop working now, not at expiry, and every session
            // ends, under the users row lock (see changeCredentials()).
            $user->revokeAccessTokens();
            $this->userSessionRepository->deleteAllSession($user->id);
        });

        return $user;
    }

    private function replaceUserKey(
        User $user,
        ?UserKey $userKey,
        string $newPublicKey,
        string $newWrappedPrivateKey,
        string $newSignPublicKey,
        string $newWrappedSignPrivateKey,
        string $newSalt,
        int $newIterations,
    ): void {
        if ($userKey == null) {
            $this->mainRepository->saveUserKey(
                userId: $user->id,
                publicKey: $newPublicKey,
                privateKey: $newWrappedPrivateKey,
                signPublicKey: $newSignPublicKey,
                wrappedSignPrivateKey: $newWrappedSignPrivateKey,
                salt: $newSalt,
                iterations: $newIterations,
            );
        } else {
            $userKey->public_key = $newPublicKey;
            $userKey->private_key = $newWrappedPrivateKey;
            $userKey->sign_public_key = $newSignPublicKey;
            $userKey->wrapped_sign_private_key = $newWrappedSignPrivateKey;
            $userKey->salt = $newSalt;
            $userKey->iterations = $newIterations;
            $userKey->save();
        }
    }

    private static ?string $dummyHash = null;

    /**
     * A verifier no auth key matches, made with the configured bcrypt cost so
     * checking against it takes as long as checking a real account. Cached per
     * worker (Octane keeps it across requests).
     *
     * @throws EncryptionException
     */
    private static function dummyHash(): string
    {
        return self::$dummyHash ??= EncryptionHelper::hashSecret(random_bytes(32));
    }

    /**
     * Check a submitted OTP against its Redis session. Wrong guesses are counted
     * against that session and burn it at OtpAttempts::MAX_FAILURES (see OtpAttempts).
     *
     * @throws AuthException
     */
    private function assertValidOtp(string $sessionKey, string $session, string $otp, string $uuid): void
    {
        $otpData = json_decode($session, true);

        // preRegister(), preChangeCredentials() and forgotPassword() create a session
        // that holds no OTP until the matching /otp/send/* endpoint is called.
        if (! isset($otpData['otp'], $otpData['uuid'])) {
            throw new OtpNotIssuedException('Invalid OTP!');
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

        throw new AuthException($otpMatches ? 'Illegal OTP access!' : 'Invalid OTP!');
    }
}
