<?php

namespace App\Repositories\Transaction;

use App\Enums\TransferDirection;
use App\Exceptions\RevisionConflictException;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use LaravelEasyRepository\Repository;

interface TransactionRepository extends Repository
{
    /**
     * Create a new transaction.
     */
    public function createTransaction(
        string $userId,
        string $categoryId,
        string $transactionTypeId,
        string $amount,
        ?string $description = null,
        ?string $family = null,
        ?string $subCategoryId = null,
        ?string $transactionId = null,
        ?string $transactionDate = null,
        ?string $transferId = null,
        ?TransferDirection $transferDirection = null
    ): Transaction;

    /**
     * Update an existing transaction, moving it from revision - 1 to $revision in one
     * conditional UPDATE. The note is replaced too (null clears it): an old note envelope
     * carries the old revision and would no longer open. A null $transactionDate keeps the date.
     * A null $subCategoryId keeps the subcategory unless $clearSubCategory is set.
     *
     * @throws RevisionConflictException when $revision is not stored + 1
     */
    public function updateTransaction(
        string $id,
        string $userId,
        string $categoryId,
        string $amount,
        int $revision,
        ?string $description = null,
        ?string $subCategoryId = null,
        ?string $transactionDate = null,
        bool $clearSubCategory = false
    );

    /**
     * Get a transaction by its ID.
     */
    public function getDetailTransaction(string $id): ?Transaction;

    /**
     * Check if a transaction is one side of a transfer.
     */
    public function isTransfer(string $id): bool;

    /**
     * Lock both sides of a transfer until the caller's transaction ends, keyed by direction and with
     * their wallet transactions. Empty when it does not exist or was deleted.
     *
     * @return Collection<string, Transaction>
     */
    public function lockTransfer(string $transferId): Collection;

    /**
     * Delete a transaction.
     */
    public function deleteTransaction(
        string $id,
    ): void;

    /**
     * Get a paginated list of transactions for a user.
     */
    public function getTransactionPaging(
        string $userId,
        string $startDate,
        string $endDate,
        ?string $familyId = null,
        ?string $search = null,
        ?string $categoryId = null,
        ?string $transactionTypeId = null,
        ?string $walletId = null,
        int $perPage = 10
    ): LengthAwarePaginator;
}
