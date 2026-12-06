<?php

namespace App\Services\User;

use App\Exceptions\EncryptionException;
use App\Exceptions\UserException;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use LaravelEasyRepository\BaseService;

interface UserService extends BaseService
{
    /**
     * Get user by token
     */
    public function getUserByToken(string $token): ?User;

    /**
     * Get user profile
     *
     * @throws UserException
     */
    public function getProfile(string $token): array;

    /**
     * Update user profile
     *
     * @throws UserException
     * @throws EncryptionException
     */
    public function updateProfile(
        string $token,
        string $name
    ): void;

    /**
     * Update user avatar
     */
    public function updateAvatar(
        string $token,
        UploadedFile $avatar
    ): string;

    /**
     * Another user's public keys, for verifying envelopes they signed (kid) and wrapping
     * family keys to them. Only for the caller itself or someone sharing a family or a
     * wallet with the caller; anyone else gets the same answer as an unknown id. These
     * keys are only as trustworthy as the fingerprint the client pins for them.
     *
     * @return array{id: string, public_key: string, sign_public_key: ?string}
     *
     * @throws UserException
     */
    public function getPublicKeys(string $callerId, string $userId): array;
}
