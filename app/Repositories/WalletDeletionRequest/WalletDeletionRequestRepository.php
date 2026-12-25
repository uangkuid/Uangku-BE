<?php

namespace App\Repositories\WalletDeletionRequest;

use App\Models\WalletDeletionRequest;
use Illuminate\Database\UniqueConstraintViolationException;
use LaravelEasyRepository\Repository;

interface WalletDeletionRequestRepository extends Repository
{
    /**
     * @throws UniqueConstraintViolationException when the wallet already has one
     */
    public function createRequest(string $walletId, string $userId): WalletDeletionRequest;

    /**
     * The wallet's request, read under lock so that it is the committed one even inside an older
     * transaction snapshot.
     */
    public function lockByWallet(string $walletId): ?WalletDeletionRequest;

    public function deleteByWallet(string $walletId): void;
}
