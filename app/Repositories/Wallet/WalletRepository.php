<?php

namespace App\Repositories\Wallet;

use App\Exceptions\GeneralException;
use App\Exceptions\RevisionConflictException;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Collection;
use LaravelEasyRepository\Repository;

interface WalletRepository extends Repository
{
    /**
     * Get all individual wallets with their access.
     */
    public function getIndividualWallet(string $id): array;

    /**
     * Check if a wallet name already exists.
     */
    public function isNameExist(string $name, ?string $familyId = null): bool;

    /**
     * Create a new wallet.
     */
    public function createWallet(
        string $id,
        string $name,
        string $amount,
        string $userId,
        ?string $familyId = null,
    ): Wallet;

    /**
     * Replace the name envelope, moving the row from revision - 1 to $revision in one
     * conditional UPDATE so two writers can never both win.
     *
     * @throws GeneralException when the wallet is not there (or not of that family)
     * @throws RevisionConflictException when $revision is not stored + 1
     */
    public function updateWallet(
        string $name,
        string $amount,
        string $walletId,
        int $revision,
        ?string $familyId = null,
    ): void;

    /**
     * Update the status of a wallet.
     *
     * @param  bool  $status
     */
    public function updateWalletStatus(
        string $walletId,
        string $status
    ): void;

    /**
     * Lock wallets for update until the caller's transaction ends, always in the same order.
     *
     * @param  list<string>  $walletIds
     * @return Collection<int, Wallet>
     */
    public function lockWallets(array $walletIds): Collection;

    /**
     * Whether any transaction that was not deleted is recorded in the wallet. A locking read.
     */
    public function hasTransactions(string $walletId): bool;

    /**
     * Permanently delete a wallet with its snapshots, deleted transactions, accesses and deletion
     * request. Only for a wallet without transactions, inside the caller's transaction.
     */
    public function purgeWallet(string $walletId): void;
}
