<?php

namespace App\Repositories\User;

use App\Helpers\EncryptionHelper;
use App\Models\User;
use App\Models\UserKey;
use LaravelEasyRepository\Repository;

interface UserRepository extends Repository
{
    /**
     * Save the user's public key and client-wrapped private key.
     *
     * @param  string  $publicKey  Plaintext (public by definition).
     * @param  string  $privateKey  Ciphertext: wrapped client-side with the 2SKD unlockKey.
     * @param  string  $signPublicKey  base64(SPKI DER) ECDSA P-256 key that verifies the user's envelopes.
     * @param  string  $wrappedSignPrivateKey  Ciphertext: the signing key wrapped client-side (docs/encryption.md §4.3).
     * @param  string  $salt  Base64 PBKDF2 salt used by the client to derive kdfPass.
     * @param  int  $iterations  PBKDF2 iterations the client used to derive kdfPass with this
     *                           salt. Stored per-user so raising the default later doesn't
     *                           change what /auth/salt returns for existing accounts.
     */
    public function saveUserKey(
        string $userId,
        string $publicKey,
        string $privateKey,
        string $signPublicKey,
        string $wrappedSignPrivateKey,
        string $salt,
        int $iterations = EncryptionHelper::PBKDF2_ITERATIONS
    ): UserKey;

    public function getUserKey(
        string $userId
    ): ?UserKey;

    /**
     * Check if a user with the given email blind index already exists.
     */
    public function isBlindIndexExist(string $blindIndex): bool;

    /**
     * Look up a user by their email blind index (HMAC lookup, not plaintext email).
     */
    public function getUserByBlindIndex(string $blindIndex): ?User;

    /**
     * Whether the two users have ever been in the same family or had access to the same
     * wallet: then one may have to verify envelopes the other signed (past ones included).
     */
    public function sharesWorkspace(string $userId, string $otherUserId): bool;
}
