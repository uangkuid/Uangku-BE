<?php

namespace App\Repositories\Passkey;

use App\Models\Passkey;
use Illuminate\Support\Collection;
use LaravelEasyRepository\Implementations\Eloquent;

class PasskeyRepositoryImplement extends Eloquent implements PasskeyRepository
{
    /**
     * Model class to be used in this repository for the common methods inside Eloquent
     * Don't remove or change $this->model variable name
     *
     * @property Model|mixed $model;
     */
    protected Passkey $model;

    public function __construct(Passkey $model)
    {
        $this->model = $model;
    }

    public function listForUser(string $userId): Collection
    {
        return $this->model->where('users', $userId)->orderBy('created_at')->orderBy('id')->get();
    }

    public function countForUser(string $userId): int
    {
        return $this->model->where('users', $userId)->count();
    }

    public function findForUser(string $id, string $userId): ?Passkey
    {
        return $this->model->whereKey($id)->where('users', $userId)->first();
    }

    public function lockByCredentialId(string $credentialId, ?string $userId = null): ?Passkey
    {
        return $this->model
            ->where('credential_id_hash', hash('sha256', $credentialId))
            ->when($userId !== null, fn ($query) => $query->where('users', $userId))
            ->lockForUpdate()
            ->first();
    }

    public function isCredentialRegistered(string $credentialId): bool
    {
        return $this->model->where('credential_id_hash', hash('sha256', $credentialId))->exists();
    }

    public function deleteForUser(string $id, string $userId): void
    {
        $this->model->whereKey($id)->where('users', $userId)->delete();
    }

    public function deleteAllForUser(string $userId): void
    {
        $this->model->where('users', $userId)->delete();
    }
}
