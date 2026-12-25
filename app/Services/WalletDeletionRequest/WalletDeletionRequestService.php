<?php

namespace App\Services\WalletDeletionRequest;

use App\Exceptions\FamilyRotationException;
use App\Exceptions\GeneralException;
use App\Exceptions\WalletDeletionRequestedException;
use App\Models\WalletDeletionRequest;
use LaravelEasyRepository\BaseService;

interface WalletDeletionRequestService extends BaseService
{
    /**
     * Ask staff to delete a sleeping wallet with no transactions. The caller has already been
     * checked to be its admin.
     *
     * @throws GeneralException when the wallet is not eligible
     * @throws WalletDeletionRequestedException when it was already requested
     */
    public function requestDeletion(string $walletId, string $userId): WalletDeletionRequest;

    /**
     * Delete the wallet for good, with everything that belongs to it. Cannot be undone.
     *
     * @throws GeneralException when the request is gone or the wallet is no longer eligible
     * @throws FamilyRotationException while the family's key is being rotated
     */
    public function approve(WalletDeletionRequest $request): void;

    /**
     * Drop the request. The wallet stays asleep.
     *
     * @throws GeneralException when the request is gone
     */
    public function reject(WalletDeletionRequest $request): void;
}
