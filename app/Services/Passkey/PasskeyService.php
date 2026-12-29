<?php

namespace App\Services\Passkey;

use App\Exceptions\AuthException;
use App\Exceptions\PasskeyException;
use App\Exceptions\SessionException;
use App\Models\Passkey;
use App\Models\User;
use Illuminate\Support\Collection;
use LaravelEasyRepository\BaseService;
use SensitiveParameter;

/**
 * Passkeys that sign in and open the data (docs/encryption.md §11.2). `$sessionId` is always the
 * session `token.access` let in.
 */
interface PasskeyService extends BaseService
{
    /**
     * @return array{challenge_id: string, options: array<string, mixed>}
     *
     * @throws PasskeyException
     */
    public function loginOptions(): array;

    /**
     * Sign in with a passkey. A client that got no PRF result cannot open the data: it passes
     * `$canUnlock` false and only learns the e-mail to continue with, without a session.
     *
     * @param  array<string, mixed>  $credential
     * @return array<string, mixed> `email` alone, or the data of a password login plus vault()
     *
     * @throws PasskeyException|AuthException
     */
    public function login(
        string $challengeId,
        array $credential,
        bool $canUnlock,
        ?string $userAgent = null,
        #[SensitiveParameter] ?string $continueRefreshToken = null,
    ): array;

    /**
     * @return array{challenge_id: string, options: array<string, mixed>}
     *
     * @throws PasskeyException
     */
    public function unlockOptions(User $user, string $sessionId): array;

    /**
     * The wrapped keys, for a session whose keys are no longer in memory.
     *
     * @param  array<string, mixed>  $credential
     * @return array<string, mixed>
     *
     * @throws PasskeyException|SessionException|AuthException
     */
    public function unlock(User $user, string $sessionId, string $challengeId, array $credential): array;

    /** @return Collection<int, Passkey> */
    public function list(User $user): Collection;

    public function count(string $userId): int;

    /**
     * Check the password, then e-mail the code that adding a passkey needs.
     *
     * @return array{email: string, uuid: string}
     *
     * @throws PasskeyException
     */
    public function sendAddCode(User $user, string $sessionId, #[SensitiveParameter] string $authKey): array;

    /**
     * Start adding a passkey, with the code or with the `grant` of an earlier call. The grant lets
     * the user try again for a few minutes without a new code, and works for one passkey.
     *
     * @return array{challenge_id: string, options: array<string, mixed>, grant: string}
     *
     * @throws PasskeyException
     */
    public function creationOptions(User $user, string $sessionId, ?string $otp, ?string $uuid, ?string $grant): array;

    /**
     * @param  array<string, mixed>  $credential
     *
     * @throws PasskeyException|SessionException
     */
    public function register(
        User $user,
        string $sessionId,
        string $challengeId,
        array $credential,
        string $name,
        string $wrappedPrivateKey,
        string $wrappedSignPrivateKey,
        ?string $userAgent = null,
    ): Passkey;

    /**
     * @throws PasskeyException
     */
    public function rename(User $user, string $id, string $name): Passkey;

    /**
     * E-mail the code that removing this passkey needs.
     *
     * @return array{email: string, uuid: string}
     *
     * @throws PasskeyException
     */
    public function sendRemoveCode(User $user, string $sessionId, string $id): array;

    /**
     * Succeeds, whatever the code, when the passkey is already gone.
     *
     * @throws PasskeyException|SessionException
     */
    public function remove(User $user, string $sessionId, string $id, ?string $otp, ?string $uuid): void;
}
