<?php

namespace App\Services\Transfer;

use App\Exceptions\GeneralException;
use App\Exceptions\TransferConflictException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use LaravelEasyRepository\BaseService;

interface TransferService extends BaseService
{
    /**
     * Record a transfer: one transaction and one balance snapshot in each wallet, all or nothing.
     * The caller must already have been checked to have access to both wallets.
     *
     * @param  array{transaction_id: string, wallet: string, amount: string, description?: ?string, snapshot_id?: ?string, balance: string}  $out
     * @param  array{transaction_id: string, wallet: string, amount: string, description?: ?string, snapshot_id?: ?string, balance: string}  $in
     * @return array{transfer_id: string, transaction_date: string, out: array<string, mixed>, in: array<string, mixed>}
     *
     * @throws AuthorizationException when access to a wallet was revoked meanwhile
     * @throws GeneralException when a snapshot is outdated, or the wallets belong to two families
     * @throws UniqueConstraintViolationException when the same transfer was recorded meanwhile
     */
    public function createTransfer(
        string $userId,
        string $transferId,
        array $out,
        array $in,
        ?string $transactionDate = null,
    ): array;

    /**
     * Change both sides of a transfer. Each `revision` must be that side's stored revision + 1. The
     * wallets cannot change: they must be the ones it was recorded in. A null note clears it, and a
     * null $transactionDate keeps the stored date.
     *
     * @param  array{wallet: string, amount: string, description?: ?string, revision: int|string, snapshot_id: string, balance: string}  $out
     * @param  array{wallet: string, amount: string, description?: ?string, revision: int|string, snapshot_id: string, balance: string}  $in
     * @return array{transfer_id: string, transaction_date: string, out: array<string, mixed>, in: array<string, mixed>}
     *
     * @throws AuthorizationException when access to a wallet was revoked meanwhile
     * @throws GeneralException when it is not recorded in these wallets, or a snapshot is outdated
     * @throws TransferConflictException when a side has another revision
     */
    public function updateTransfer(
        string $userId,
        string $transferId,
        array $out,
        array $in,
        ?string $transactionDate = null,
    ): array;

    /**
     * Delete both sides of a transfer. Each `revision` is that side's stored one: the balances were
     * worked out from the amounts it holds.
     *
     * @param  array{wallet: string, revision: int|string, snapshot_id: string, balance: string}  $out
     * @param  array{wallet: string, revision: int|string, snapshot_id: string, balance: string}  $in
     *
     * @throws AuthorizationException when access to a wallet was revoked meanwhile
     * @throws GeneralException when it is not recorded in these wallets, or a snapshot is outdated
     * @throws TransferConflictException when a side has another revision
     */
    public function deleteTransfer(string $userId, string $transferId, array $out, array $in): void;
}
