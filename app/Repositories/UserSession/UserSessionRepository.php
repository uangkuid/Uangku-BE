<?php

namespace App\Repositories\UserSession;

use App\Models\UserSeasons;
use Carbon\CarbonInterface;
use LaravelEasyRepository\Repository;

interface UserSessionRepository extends Repository
{
    /**
     * Check if the refresh token exists in the database.
     */
    public function isRefreshTokenExist(string $refreshToken): bool;

    /**
     * Atomically consume one session. Returns false when it no longer exists,
     * e.g. because a concurrent request already rotated it.
     */
    public function deleteByUserIdAndRefreshToken(
        string $userId,
        string $refreshToken
    ): bool;

    /**
     * The session that replaced this refresh token at or after `$since` and was never used itself:
     * using it deletes its row, and with it the link to the token it replaced.
     */
    public function findUnusedSuccessor(
        string $userId,
        string $refreshToken,
        CarbonInterface $since
    ): ?UserSeasons;

    /**
     * Delete all sessions for a user.
     */
    public function deleteAllSession(string $userId): bool;
}
