<?php

namespace App\Services\Transfer;

use App\Exceptions\GeneralException;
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
}
