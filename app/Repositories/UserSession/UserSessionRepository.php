<?php

namespace App\Repositories\UserSession;

use App\Models\UserSeasons;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use LaravelEasyRepository\Repository;

/**
 * A session is "active" while it is neither revoked nor expired. Methods that consume a session
 * never touch a revoked one: it has to stay until it expires.
 */
interface UserSessionRepository extends Repository
{
    /**
     * Check if the refresh token exists in the database.
     */
    public function isRefreshTokenExist(string $refreshToken): bool;

    /** The session holding this refresh token now, unless it was revoked. */
    public function findByRefreshToken(string $userId, string $refreshToken): ?UserSeasons;

    /** The active session holding this refresh token now. */
    public function findActiveByRefreshToken(string $userId, string $refreshToken): ?UserSeasons;

    /** The active session the user's tokens name in `sid`. */
    public function findActiveBySessionId(string $userId, string $sessionId): ?UserSeasons;

    /**
     * The user's active sessions, the most recently used first.
     *
     * @return Collection<int, UserSeasons>
     */
    public function listActive(string $userId): Collection;

    public function markUsed(UserSeasons $session): void;

    /**
     * Whether a refresh token belongs to a revoked session: by its `sid`, or, for a token from
     * before sessions had one, by the current or previous token of that session.
     */
    public function isRevoked(string $userId, ?string $sessionId, string $refreshToken): bool;

    /**
     * Sign sessions out but keep them, see isRevoked().
     *
     * @param  string|null  $only  just this session
     * @param  string|null  $except  every session but this one
     * @return int how many were signed out
     */
    public function revokeSessions(string $userId, ?string $only = null, ?string $except = null): int;

    /**
     * Sign out the session holding this refresh token but keep it, see isRevoked(). Returns
     * false when it no longer exists or is already signed out.
     */
    public function revokeByRefreshToken(string $userId, #[SensitiveParameter] string $refreshToken): bool;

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
     * Atomically consume a session read before. Returns false when it no longer exists,
     * e.g. because the user signed out of it in the meantime.
     */
    public function deleteSession(UserSeasons $session): bool;

    /** Drop the sessions, revoked ones included, whose refresh token has expired. */
    public function deleteExpired(string $userId): void;

    /**
     * Delete all sessions for a user. Revoked ones stay until they expire.
     */
    public function deleteAllSession(string $userId): bool;
}
