<?php

namespace App\Services\Transaction;

use App\Exceptions\EncryptionException;
use App\Exceptions\FamilyException;
use App\Exceptions\GeneralException;
use App\Exceptions\RevisionConflictException;
use App\Models\Transaction;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use LaravelEasyRepository\BaseService;

interface TransactionService extends BaseService
{
    /**
     * Create a new transaction.
     *
     * @throws EncryptionException
     * @throws FamilyException
     * @throws GeneralException
     */
    public function createTransaction(
        string $userId,
        string $categoryId,
        string $walletId,
        string $transactionTypeId,
        string $amount,
        ?string $snapshotId = null,
        ?string $description = null,
        ?string $family = null,
        ?string $subCategoryId = null,
        ?string $transactionId = null,
        ?string $transactionDate = null
    ): Transaction;

    /**
     * Update an existing transaction. $revision must be the stored revision + 1.
     * A null $transactionDate keeps the stored date.
     * A null $subCategoryId keeps the stored subcategory unless $clearSubCategory is set.
     *
     * @return void
     *
     * @throws GeneralException
     * @throws RevisionConflictException
     */
    public function updateTransaction(
        string $id,
        string $userId,
        string $categoryId,
        string $walletId,
        string $amount,
        string $snapshotId,
        int $revision,
        ?string $description = null,
        ?string $subCategoryId = null,
        ?string $transactionDate = null,
        bool $clearSubCategory = false,
    );

    /**
     * Get a transaction by its ID.
     */
    public function getDetailTransaction(
        string $id
    ): ?Transaction;

    /**
     * Delete a transaction.
     */
    public function deleteTransaction(
        string $id,
        string $walletId,
        string $snapshotId,
    ): void;

    /**
     * Get a paginated list of the transactions a user recorded or, with $familyId, of everyone's in
     * that family's wallets the user has access to.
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
    ): AnonymousResourceCollection;
}
