<?php

namespace App\Repositories\WalletDeletionRequest;

use App\Enums\WalletDeletionRequestStatus;
use App\Models\WalletDeletionRequest;
use LaravelEasyRepository\Implementations\Eloquent;

class WalletDeletionRequestRepositoryImplement extends Eloquent implements WalletDeletionRequestRepository
{
    /**
     * Model class to be used in this repository for the common methods inside Eloquent
     * Don't remove or change $this->model variable name
     *
     * @property Model|mixed $model;
     */
    protected WalletDeletionRequest $model;

    public function __construct(WalletDeletionRequest $model)
    {
        $this->model = $model;
    }

    public function createRequest(string $walletId, string $userId): WalletDeletionRequest
    {
        return $this->model->create([
            'wallet' => $walletId,
            'requested_by' => $userId,
            'status' => WalletDeletionRequestStatus::Requested,
        ]);
    }

    public function lockByWallet(string $walletId): ?WalletDeletionRequest
    {
        return $this->model->where('wallet', $walletId)->lockForUpdate()->first();
    }

    public function deleteByWallet(string $walletId): void
    {
        $this->model->where('wallet', $walletId)->delete();
    }
}
