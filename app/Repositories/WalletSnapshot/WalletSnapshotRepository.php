<?php

namespace App\Repositories\WalletSnapshot;

use App\Models\WalletSnapshot;
use LaravelEasyRepository\Repository;

interface WalletSnapshotRepository extends Repository
{
    /**
     * Check if a snapshot exists for a given wallet ID.
     */
    public function isHasSnapshot(string $walletId): bool;

    /**
     * Get the last snapshot for a given wallet ID: the one with the highest revision.
     */
    public function getLastSnapshot(string $walletId): ?WalletSnapshot;

    /**
     * Create a new wallet snapshot.
     *
     * @param  string  $balance  Envelope v3, context (wallet_snapshots, wallet, balance, wallet, $revision).
     * @param  int  $revision  The wallet's snapshot sequence number: last revision + 1.
     */
    public function createWalletSnapshot(
        string $wallet,
        string $walletTransaction,
        string $balance,
        int $revision,
    ): WalletSnapshot;
}
