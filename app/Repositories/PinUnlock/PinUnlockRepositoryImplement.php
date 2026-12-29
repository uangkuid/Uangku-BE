<?php

namespace App\Repositories\PinUnlock;

use App\Models\PinUnlock;
use LaravelEasyRepository\Implementations\Eloquent;

class PinUnlockRepositoryImplement extends Eloquent implements PinUnlockRepository
{
    /**
     * Model class to be used in this repository for the common methods inside Eloquent
     * Don't remove or change $this->model variable name
     *
     * @property Model|mixed $model;
     */
    protected PinUnlock $model;

    public function __construct(PinUnlock $model)
    {
        $this->model = $model;
    }

    public function findActive(string $id, string $userId): ?PinUnlock
    {
        return $this->model
            ->whereKey($id)
            ->where('users', $userId)
            ->where('expires_at', '>', now())
            ->first();
    }

    public function deleteForUser(string $id, string $userId): void
    {
        $this->model->whereKey($id)->where('users', $userId)->delete();
    }

    public function deleteExpiredForUser(string $userId): void
    {
        $this->model->where('users', $userId)->where('expires_at', '<=', now())->delete();
    }

    public function deleteForSession(string $userId, string $sessionId): void
    {
        $this->model->where('users', $userId)->where('session_id', $sessionId)->delete();
    }

    public function deleteForOtherSessions(string $userId, string $sessionId): void
    {
        $this->model
            ->where('users', $userId)
            ->where(fn ($query) => $query->whereNull('session_id')->orWhere('session_id', '!=', $sessionId))
            ->delete();
    }

    public function deleteAllForUser(string $userId): void
    {
        $this->model->where('users', $userId)->delete();
    }
}
