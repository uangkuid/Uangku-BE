<?php

namespace App\Services\Passkey;

use App\Enums\OtpType;
use App\Enums\UserStatus;
use App\Exceptions\AuthException;
use App\Exceptions\PasskeyException;
use App\Exceptions\SessionException;
use App\Helpers\DeviceLabel;
use App\Helpers\EmailImages;
use App\Helpers\EncryptionHelper;
use App\Helpers\OtpAttempts;
use App\Helpers\WebAuthn;
use App\Models\Passkey;
use App\Models\User;
use App\Models\UserKey;
use App\Repositories\Otp\OtpRepository;
use App\Repositories\Passkey\PasskeyRepository;
use App\Repositories\Redis\RedisRepository;
use App\Repositories\S3\S3Repository;
use App\Repositories\User\UserRepository;
use App\Repositories\UserSession\UserSessionRepository;
use App\Services\Otp\OtpService;
use App\Services\UserSession\UserSessionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LaravelEasyRepository\Service;
use ParagonIE\ConstantTime\Base64UrlSafe;
use SensitiveParameter;
use Webauthn\CredentialRecord;

class PasskeyServiceImplement extends Service implements PasskeyService
{
    /** What a challenge was issued for. Part of its key, so it never answers another request. */
    private const LOGIN = 'login';

    private const UNLOCK = 'unlock';

    private const REGISTER = 'register';

    private const CHALLENGE_BYTES = 32;

    /**
     * don't change $this->mainRepository variable name
     * because used in extends service class
     */
    protected PasskeyRepository $mainRepository;

    public function __construct(
        PasskeyRepository $mainRepository,
        private UserRepository $userRepository,
        private UserSessionRepository $userSessionRepository,
        private RedisRepository $redisRepository,
        private S3Repository $s3Repository,
        private OtpRepository $mailRepository,
        private OtpService $otpService,
        private UserSessionService $userSessionService,
    ) {
        $this->mainRepository = $mainRepository;
    }

    public function loginOptions(): array
    {
        $this->assertEnabled();
        [$challengeId, $challenge] = $this->issueChallenge(self::LOGIN);

        return [
            'challenge_id' => $challengeId,
            'options' => WebAuthn::toArray(WebAuthn::requestOptions($challenge)),
        ];
    }

    public function login(
        string $challengeId,
        array $credential,
        bool $canUnlock,
        ?string $userAgent = null,
        #[SensitiveParameter] ?string $continueRefreshToken = null,
    ): array {
        $this->assertEnabled();
        $challenge = $this->claimChallenge(self::LOGIN, $challengeId);

        // Read together with the passkey, under its lock: a reset that commits later has bumped
        // token_version, and startSession() then refuses this user.
        [$passkey, $user, $userKey] = DB::transaction(function () use ($challenge, $credential): array {
            $passkey = $this->verifyPasskey($credential, $challenge['challenge']);
            $user = $this->userRepository->find($passkey->users) ?? throw PasskeyException::unknown();

            return [$passkey, $user, $this->userRepository->getUserKey($user->id)];
        });

        if ($user->status instanceof UserStatus && $user->status->isBlocked()) {
            throw new AuthException('Akun Anda telah dinonaktifkan. Silakan hubungi dukungan.');
        }

        if ($userKey === null) {
            throw new AuthException('User key not found!');
        }

        if (! $canUnlock) {
            return ['email' => EncryptionHelper::decryptEmail($user->email)];
        }

        // Before the session: once it has started, a failure here would lose its tokens.
        $avatar = $user->avatar != null && $user->avatar != ''
            ? $this->s3Repository->getData("avatar/{$user->id}", $user->avatar)
            : null;
        $tokens = $this->userSessionService->startSession($user, $userAgent, $continueRefreshToken);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'avatar' => $avatar,
            'token' => $tokens['token'],
            'refresh_token' => $tokens['refresh_token'],
            ...$this->vault($passkey, $userKey),
        ];
    }

    public function unlockOptions(User $user, string $sessionId): array
    {
        $this->assertEnabled();
        $passkeys = $this->records($user);

        // An empty list would let the browser offer passkeys of other accounts.
        if ($passkeys === []) {
            throw PasskeyException::unknown();
        }

        [$challengeId, $challenge] = $this->issueChallenge(self::UNLOCK, ['binding' => $this->binding($user, $sessionId)]);

        return [
            'challenge_id' => $challengeId,
            'options' => WebAuthn::toArray(WebAuthn::requestOptions($challenge, $passkeys)),
        ];
    }

    public function unlock(User $user, string $sessionId, string $challengeId, array $credential): array
    {
        $this->assertEnabled();
        $challenge = $this->claimChallenge(self::UNLOCK, $challengeId, $this->binding($user, $sessionId));

        return DB::transaction(function () use ($user, $sessionId, $challenge, $credential): array {
            $this->lockAccount($user, $sessionId);
            $passkey = $this->verifyPasskey($credential, $challenge['challenge'], $user);

            return $this->vault(
                $passkey,
                $this->userRepository->getUserKey($user->id) ?? throw new AuthException('User key not found!')
            );
        });
    }

    public function list(User $user): Collection
    {
        return $this->mainRepository->listForUser($user->id);
    }

    public function count(string $userId): int
    {
        return $this->mainRepository->countForUser($userId);
    }

    public function sendAddCode(User $user, string $sessionId, #[SensitiveParameter] string $authKey): array
    {
        $this->assertEnabled();

        if (! EncryptionHelper::validateSecret($authKey, $user->password)) {
            throw PasskeyException::wrongCredentials();
        }

        $this->assertBelowLimit($user);

        return $this->otpService->sendPasskeyCode($user, OtpType::PasskeyAdd, $this->binding($user, $sessionId));
    }

    public function creationOptions(User $user, string $sessionId, ?string $otp, ?string $uuid, ?string $grant): array
    {
        $this->assertEnabled();
        $this->assertBelowLimit($user);

        $binding = $this->binding($user, $sessionId);

        if ($grant !== null) {
            $stored = $this->readGrant($grant, $binding);

            if ($stored === null || $stored['retry_until'] < now()->getTimestamp()) {
                throw PasskeyException::codeExpired();
            }
        } else {
            // The code was only sent for a correct password, so it stands for both.
            [$codeKey, $code] = $this->checkCode($user, OtpType::PasskeyAdd, $binding, (string) $otp, (string) $uuid);

            if (! OtpAttempts::consume($this->redisRepository, $codeKey, $code)) {
                throw PasskeyException::codeExpired();
            }

            $grant = $this->issueGrant($binding);
        }

        [$challengeId, $challenge] = $this->issueChallenge(self::REGISTER, ['binding' => $binding, 'grant' => $grant]);

        return [
            'challenge_id' => $challengeId,
            'options' => WebAuthn::toArray(WebAuthn::creationOptions(
                $user,
                EncryptionHelper::decryptEmail($user->email),
                $challenge,
                $this->records($user),
            )),
            'grant' => $grant,
        ];
    }

    public function register(
        User $user,
        string $sessionId,
        string $challengeId,
        array $credential,
        string $name,
        string $wrappedPrivateKey,
        string $wrappedSignPrivateKey,
        ?string $userAgent = null,
    ): Passkey {
        $this->assertEnabled();

        $binding = $this->binding($user, $sessionId);
        $challenge = $this->claimChallenge(self::REGISTER, $challengeId, $binding);
        $email = EncryptionHelper::decryptEmail($user->email);
        $record = WebAuthn::verifyCreation(
            WebAuthn::parse($credential),
            WebAuthn::creationOptions($user, $email, $challenge['challenge']),
        );

        try {
            $passkey = DB::transaction(function () use ($user, $sessionId, $binding, $challenge, $record, $name, $wrappedPrivateKey, $wrappedSignPrivateKey): Passkey {
                // A reset since this request was let in replaced the keys these wraps hold, and two
                // requests at once must not both take the last place.
                $this->lockAccount($user, $sessionId);
                $this->assertBelowLimit($user);

                if ($this->mainRepository->isCredentialRegistered($record->publicKeyCredentialId)) {
                    throw PasskeyException::alreadyRegistered();
                }

                $passkey = $this->mainRepository->create([
                    'users' => $user->id,
                    'name' => $name,
                    'credential_id' => Base64UrlSafe::encodeUnpadded($record->publicKeyCredentialId),
                    'credential_id_hash' => hash('sha256', $record->publicKeyCredentialId),
                    'credential' => WebAuthn::encodeRecord($record),
                    'wrapped_private_key' => $wrappedPrivateKey,
                    'wrapped_sign_private_key' => $wrappedSignPrivateKey,
                ]);

                // Last, so that a failed insert leaves the grant for another try.
                if (! $this->claimGrant($challenge['grant'], $binding)) {
                    throw PasskeyException::codeExpired();
                }

                return $passkey;
            });
        } catch (UniqueConstraintViolationException) {
            throw PasskeyException::alreadyRegistered();
        }

        $this->notifyAdded($email, $passkey, $userAgent);

        return $passkey;
    }

    public function rename(User $user, string $id, string $name): Passkey
    {
        $passkey = $this->mainRepository->findForUser($id, $user->id) ?? throw PasskeyException::unknown();
        $passkey->update(['name' => $name]);

        return $passkey;
    }

    public function sendRemoveCode(User $user, string $sessionId, string $id): array
    {
        if ($this->mainRepository->findForUser($id, $user->id) === null) {
            throw PasskeyException::unknown();
        }

        return $this->otpService->sendPasskeyCode($user, OtpType::PasskeyRemove, $this->binding($user, $sessionId, $id));
    }

    public function remove(User $user, string $sessionId, string $id, ?string $otp, ?string $uuid): void
    {
        if ($this->mainRepository->findForUser($id, $user->id) === null) {
            return;
        }

        [$codeKey, $code] = $this->checkCode(
            $user,
            OtpType::PasskeyRemove,
            $this->binding($user, $sessionId, $id),
            (string) $otp,
            (string) $uuid,
        );

        DB::transaction(function () use ($user, $sessionId, $id, $codeKey, $code): void {
            $this->lockAccount($user, $sessionId);
            $this->mainRepository->deleteForUser($id, $user->id);

            // Last, so that a failed delete leaves the code for another try.
            if (! OtpAttempts::consume($this->redisRepository, $codeKey, $code)) {
                throw PasskeyException::codeExpired();
            }
        });
    }

    /**
     * Check an assertion and store its counter. Call it in a transaction: the counter is compared
     * and written under the row lock, so the same one is never accepted twice.
     *
     * @param  array<string, mixed>  $credential
     *
     * @throws PasskeyException
     */
    private function verifyPasskey(array $credential, string $challenge, ?User $owner = null): Passkey
    {
        $parsed = WebAuthn::parse($credential);
        $passkey = $this->mainRepository->lockByCredentialId($parsed->rawId, $owner?->id)
            ?? throw PasskeyException::unknown();

        $record = WebAuthn::verifyAssertion(
            $parsed,
            WebAuthn::requestOptions($challenge),
            WebAuthn::decodeRecord($passkey->credential),
            $owner?->id,
        );

        $passkey->update(['credential' => WebAuthn::encodeRecord($record), 'last_used_at' => now()]);

        return $passkey;
    }

    /**
     * What a login returns to open the data, plus the same private keys sealed for this passkey.
     * The password wraps go along: changing the password re-wraps from them.
     *
     * @return array<string, mixed>
     */
    private function vault(Passkey $passkey, UserKey $userKey): array
    {
        return [
            'public_key' => $userKey->public_key,
            'wrapped_private_key' => $userKey->private_key,
            'sign_public_key' => $userKey->sign_public_key,
            'wrapped_sign_private_key' => $userKey->wrapped_sign_private_key,
            'salt' => $userKey->salt,
            'iterations' => $userKey->iterations,
            'passkey_wrapped_private_key' => $passkey->wrapped_private_key,
            'passkey_wrapped_sign_private_key' => $passkey->wrapped_sign_private_key,
        ];
    }

    /**
     * Lock the users row and check that neither the credentials nor the session changed since
     * token.access let the request in. Resets and sign-outs take the same lock first.
     *
     * @throws SessionException
     */
    private function lockAccount(User $user, string $sessionId): void
    {
        $tokenVersion = DB::table('users')->where('id', $user->id)->lockForUpdate()->value('token_version');

        if (
            (int) $tokenVersion !== (int) $user->token_version
            || ! $this->userSessionRepository->findActiveBySessionId($user->id, $sessionId)
        ) {
            throw new SessionException('Unauthenticated.');
        }
    }

    /**
     * What a code, grant or challenge was issued to. One that comes back from another session,
     * after a credential change or for another passkey is refused.
     */
    private function binding(User $user, string $sessionId, ?string $passkeyId = null): string
    {
        return implode('|', [$user->id, $sessionId, (int) $user->token_version, strtolower((string) $passkeyId)]);
    }

    /**
     * @param  array<string, string>  $data
     * @return array{0: string, 1: string} its id and the raw challenge
     */
    private function issueChallenge(string $purpose, array $data = []): array
    {
        $id = Str::uuid()->toString();
        $challenge = random_bytes(self::CHALLENGE_BYTES);

        $this->redisRepository->storeRedis(
            $this->challengeKey($purpose, $id),
            json_encode([...$data, 'challenge' => base64_encode($challenge)]),
            config('passkey.challenge_ttl'),
        );

        return [$id, $challenge];
    }

    /**
     * Take a challenge out of the store: it answers one request, whatever comes of it.
     *
     * @return array{challenge: string, binding?: string, grant?: string}
     *
     * @throws PasskeyException
     */
    private function claimChallenge(string $purpose, string $id, ?string $binding = null): array
    {
        $key = $this->challengeKey($purpose, $id);
        $stored = $this->redisRepository->getRedis($key);

        if ($stored === null || ! $this->redisRepository->claimRedis($key, $stored)) {
            throw PasskeyException::invalid();
        }

        $data = json_decode($stored, true);

        if ($binding !== null && ! hash_equals($data['binding'], $binding)) {
            throw PasskeyException::invalid();
        }

        return [...$data, 'challenge' => base64_decode($data['challenge'])];
    }

    private function challengeKey(string $purpose, string $id): string
    {
        return "passkey-challenge:{$purpose}:".strtolower($id);
    }

    /**
     * Kept twice as long as it starts new tries, so that a prompt opened in its last moment can
     * still be answered.
     */
    private function issueGrant(string $binding): string
    {
        $grant = Str::uuid()->toString();
        $ttl = config('passkey.challenge_ttl');

        $this->redisRepository->storeRedis(
            $this->grantKey($grant),
            json_encode(['binding' => $binding, 'retry_until' => now()->addSeconds($ttl)->getTimestamp()]),
            $ttl * 2,
        );

        return $grant;
    }

    /**
     * @return array{binding: string, retry_until: int}|null
     */
    private function readGrant(string $grant, string $binding): ?array
    {
        $stored = $this->redisRepository->getRedis($this->grantKey($grant));
        $data = $stored === null ? null : json_decode($stored, true);

        return $data !== null && hash_equals($data['binding'], $binding) ? $data : null;
    }

    private function claimGrant(string $grant, string $binding): bool
    {
        $data = $this->readGrant($grant, $binding);

        return $data !== null && $this->redisRepository->claimRedis($this->grantKey($grant), json_encode($data));
    }

    private function grantKey(string $grant): string
    {
        return 'passkey-grant:'.strtolower($grant);
    }

    /**
     * Compare an e-mailed code, see OtpAttempts for how guesses are counted. A correct one is not
     * used up yet: the caller consumes it with the returned key and value.
     *
     * @return array{0: string, 1: string}
     *
     * @throws PasskeyException
     */
    private function checkCode(User $user, OtpType $type, string $binding, string $otp, string $uuid): array
    {
        $key = "{$type->value}:".EncryptionHelper::decryptEmail($user->email);
        $session = $this->redisRepository->getRedis($key);
        $data = $session === null ? null : json_decode($session, true);

        if ($data === null || ! hash_equals($data['binding'], $binding)) {
            throw PasskeyException::codeExpired();
        }

        $slot = OtpAttempts::reserve($this->redisRepository, $key, $session);

        if ($slot === OtpAttempts::STALE) {
            throw PasskeyException::codeExpired();
        }

        if ($slot === OtpAttempts::BURNED) {
            throw PasskeyException::codeBurned();
        }

        if (hash_equals($data['otp'], $otp) && hash_equals($data['uuid'], $uuid)) {
            return [$key, $session];
        }

        throw OtpAttempts::recordFailure($this->redisRepository, $key, $session, $slot)
            ? PasskeyException::codeBurned()
            : PasskeyException::wrongCode();
    }

    /**
     * Tell the owner, who may not be the one who added it. A passkey outlives a password change.
     */
    private function notifyAdded(string $email, Passkey $passkey, ?string $userAgent): void
    {
        $mail = $this->mailRepository;
        $content = [
            'name' => $passkey->name,
            'device' => DeviceLabel::from($userAgent)['name'] ?? 'Unknown device',
            'addedAt' => $passkey->created_at->timezone('Asia/Jakarta')->format('j M Y, H:i').' WIB',
        ];

        // After the response, like the codes: a mail that fails does not undo the passkey.
        defer(fn () => $mail->sendEmail(
            email: $email,
            subject: 'Orata: A passkey was added to your account',
            content: view('emails.passkey-added', $content)->render(),
            inlineImages: EmailImages::inline(),
        ));
    }

    /**
     * @return list<CredentialRecord>
     */
    private function records(User $user): array
    {
        return $this->mainRepository->listForUser($user->id)
            ->map(fn (Passkey $passkey) => WebAuthn::decodeRecord($passkey->credential))
            ->all();
    }

    /**
     * @throws PasskeyException
     */
    private function assertEnabled(): void
    {
        if (! WebAuthn::isEnabled()) {
            throw PasskeyException::unavailable();
        }
    }

    /**
     * @throws PasskeyException
     */
    private function assertBelowLimit(User $user): void
    {
        if ($this->mainRepository->countForUser($user->id) >= config('passkey.max_per_user')) {
            throw PasskeyException::limitReached();
        }
    }
}
