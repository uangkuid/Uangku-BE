<?php

namespace App\Repositories\UserSession;

use App\Models\UserSeasons;
use Carbon\CarbonInterface;
use LaravelEasyRepository\Implementations\Eloquent;
use SensitiveParameter;

class UserSessionRepositoryImplement extends Eloquent implements UserSessionRepository
{
    /**
     * Model class to be used in this repository for the common methods inside Eloquent
     * Don't remove or change $this->model variable name
     *
     * @property Model|mixed $model;
     */
    protected UserSeasons $model;

    public function __construct(UserSeasons $model)
    {
        $this->model = $model;
    }

    /**
     * Callers pass the plaintext `refresh_token`, and the `previous_refresh_token` it
     * replaces if any; only their SHA-256 hashes are stored, so a DB leak does not hand
     * out usable tokens.
     */
    public function create($data)
    {
        foreach (['refresh_token', 'previous_refresh_token'] as $token) {
            if (isset($data[$token])) {
                $data["{$token}_hash"] = $this->hash($data[$token]);
                unset($data[$token]);
            }
        }

        return $this->model->create($data);
    }

    /**
     * Check if the refresh token exists in the database.
     *
     * @param  string  $refreshToken
     */
    public function isRefreshTokenExist(#[SensitiveParameter] $refreshToken): bool
    {
        return $this->model->where('refresh_token_hash', $this->hash($refreshToken))->exists();
    }

    /**
     * Atomically consume one session.
     */
    public function deleteByUserIdAndRefreshToken(string $userId, #[SensitiveParameter] string $refreshToken): bool
    {
        return $this->model
            ->where('users', $userId)
            ->where('refresh_token_hash', $this->hash($refreshToken))
            ->delete() > 0;
    }

    public function findUnusedSuccessor(
        string $userId,
        #[SensitiveParameter] string $refreshToken,
        CarbonInterface $since
    ): ?UserSeasons {
        return $this->model
            ->where('users', $userId)
            ->where('previous_refresh_token_hash', $this->hash($refreshToken))
            ->where('rotated_at', '>=', $since)
            ->first();
    }

    public function deleteSession(UserSeasons $session): bool
    {
        // Not $session->delete(), which returns true even when the row is already gone.
        return $this->model->whereKey($session->getKey())->delete() > 0;
    }

    /**
     * Delete all sessions for a user.
     */
    public function deleteAllSession(string $userId): bool
    {
        return $this->model
            ->where('users', $userId)
            ->delete();
    }

    private function hash(#[SensitiveParameter] string $refreshToken): string
    {
        return hash('sha256', $refreshToken);
    }
}
