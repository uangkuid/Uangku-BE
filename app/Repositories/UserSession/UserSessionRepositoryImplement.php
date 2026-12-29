<?php

namespace App\Repositories\UserSession;

use App\Models\UserSeasons;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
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

    public function findByRefreshToken(string $userId, #[SensitiveParameter] string $refreshToken): ?UserSeasons
    {
        return $this->model
            ->where('users', $userId)
            ->where('refresh_token_hash', $this->hash($refreshToken))
            ->whereNull('revoked_at')
            ->first();
    }

    public function findActiveByRefreshToken(string $userId, #[SensitiveParameter] string $refreshToken): ?UserSeasons
    {
        return $this->active($userId)->where('refresh_token_hash', $this->hash($refreshToken))->first();
    }

    public function findActiveBySessionId(string $userId, string $sessionId): ?UserSeasons
    {
        return $this->active($userId)->where('session_id', $sessionId)->first();
    }

    public function listActive(string $userId): Collection
    {
        return $this->active($userId)->orderByDesc('last_used_at')->orderByDesc('signed_in_at')->get();
    }

    public function markUsed(UserSeasons $session): void
    {
        $this->model->whereKey($session->getKey())->update(['last_used_at' => now()]);
    }

    public function isRevoked(string $userId, ?string $sessionId, #[SensitiveParameter] string $refreshToken): bool
    {
        $hash = $this->hash($refreshToken);

        return $this->model
            ->where('users', $userId)
            ->whereNotNull('revoked_at')
            ->where(fn (Builder $query) => $query
                ->where('refresh_token_hash', $hash)
                ->orWhere('previous_refresh_token_hash', $hash)
                ->when($sessionId !== null, fn (Builder $query) => $query->orWhere('session_id', $sessionId)))
            ->exists();
    }

    public function revokeSessions(string $userId, ?string $only = null, ?string $except = null): int
    {
        return $this->model
            ->where('users', $userId)
            ->whereNull('revoked_at')
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $this->decodableSince()))
            ->when($only !== null, fn (Builder $query) => $query->where('session_id', $only))
            ->when($except !== null, fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->whereNull('session_id')->orWhere('session_id', '!=', $except)))
            ->update(['revoked_at' => now()]);
    }

    /**
     * Atomically consume one session.
     */
    public function revokeByRefreshToken(string $userId, #[SensitiveParameter] string $refreshToken): bool
    {
        return $this->model
            ->where('users', $userId)
            ->where('refresh_token_hash', $this->hash($refreshToken))
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]) > 0;
    }

    public function deleteByUserIdAndRefreshToken(string $userId, #[SensitiveParameter] string $refreshToken): bool
    {
        return $this->model
            ->where('users', $userId)
            ->where('refresh_token_hash', $this->hash($refreshToken))
            ->whereNull('revoked_at')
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
            ->whereNull('revoked_at')
            ->first();
    }

    public function deleteSession(UserSeasons $session): bool
    {
        // Not $session->delete(), which returns true even when the row is already gone.
        return $this->model->whereKey($session->getKey())->whereNull('revoked_at')->delete() > 0;
    }

    public function deleteExpired(string $userId): void
    {
        $this->model->where('users', $userId)->where('expires_at', '<=', $this->decodableSince())->delete();
    }

    /**
     * Delete all sessions for a user.
     */
    public function deleteAllSession(string $userId): bool
    {
        return $this->model
            ->where('users', $userId)
            ->whereNull('revoked_at')
            ->delete();
    }

    /**
     * @return Builder<UserSeasons>
     */
    private function active(string $userId): Builder
    {
        return $this->model
            ->where('users', $userId)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now());
    }

    /**
     * A refresh token that expired after this moment is still accepted (`jwt.leeway`), so its
     * row must stay, and a sign-out must still reach it.
     */
    private function decodableSince(): CarbonInterface
    {
        return now()->subSeconds((int) config('jwt.leeway'));
    }

    private function hash(#[SensitiveParameter] string $refreshToken): string
    {
        return hash('sha256', $refreshToken);
    }
}
