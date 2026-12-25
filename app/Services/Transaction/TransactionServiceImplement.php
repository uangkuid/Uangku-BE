<?php

namespace App\Services\Transaction;

use App\Exceptions\FamilyException;
use App\Exceptions\GeneralException;
use App\Http\Resources\Models\TransactionResource;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Repositories\FamilyKey\FamilyKeyRepository;
use App\Repositories\FamilyMember\FamilyMemberRepository;
use App\Repositories\SubCategory\SubCategoryRepository;
use App\Repositories\Transaction\TransactionRepository;
use App\Repositories\User\UserRepository;
use App\Repositories\Wallet\WalletRepository;
use App\Repositories\WalletAccess\WalletAccessRepository;
use App\Repositories\WalletSnapshot\WalletSnapshotRepository;
use App\Repositories\WalletTransaction\WalletTransactionRepository;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use LaravelEasyRepository\Service;

class TransactionServiceImplement extends Service implements TransactionService
{
    /**
     * don't change $this->mainRepository variable name
     * because used in extends service class
     */
    protected TransactionRepository $mainRepository;

    protected FamilyMemberRepository $familyMemberRepository;

    protected WalletAccessRepository $walletAccessRepository;

    protected SubCategoryRepository $subCategoryRepository;

    protected UserRepository $userRepository;

    protected FamilyKeyRepository $familyKeyRepository;

    protected WalletSnapshotRepository $walletSnapshotRepository;

    protected WalletTransactionRepository $walletTransactionRepository;

    protected WalletRepository $walletRepository;

    public function __construct(
        TransactionRepository $mainRepository,
        FamilyMemberRepository $familyMemberRepository,
        WalletAccessRepository $walletAccessRepository,
        SubCategoryRepository $subCategoryRepository,
        UserRepository $userRepository,
        FamilyKeyRepository $familyKeyRepository,
        WalletSnapshotRepository $walletSnapshotRepository,
        WalletTransactionRepository $walletTransactionRepository,
        WalletRepository $walletRepository,
    ) {
        $this->mainRepository = $mainRepository;
        $this->familyMemberRepository = $familyMemberRepository;
        $this->walletAccessRepository = $walletAccessRepository;
        $this->subCategoryRepository = $subCategoryRepository;
        $this->userRepository = $userRepository;
        $this->familyKeyRepository = $familyKeyRepository;
        $this->walletSnapshotRepository = $walletSnapshotRepository;
        $this->walletTransactionRepository = $walletTransactionRepository;
        $this->walletRepository = $walletRepository;
    }

    /**
     * Create a new transaction.
     *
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
    ): Transaction {
        if (strcasecmp($transactionTypeId, TransactionType::TRANSFER_ID) === 0) {
            throw new GeneralException('A transfer needs two wallets, use /transaction/transfer');
        }

        $this->refuseTransferCategory($categoryId);

        if ($family != null) {
            $isExist = $this->familyMemberRepository->isHasAccess(
                userId: $userId,
                familyId: $family
            );

            if (! $isExist) {
                throw new FamilyException("You don't have access to this family");
            }

            // UUIDs match case-insensitively, like in the database.
            $walletFamily = (string) $this->walletRepository->find($walletId)?->families;

            if (strcasecmp($walletFamily, $family) !== 0) {
                throw new GeneralException('Family does not match this wallet');
            }
        }

        /**
         * Validate Sub Category Access
         */
        if ($subCategoryId != null) {
            $this->validateSubCategoryAccess(
                subCategoryId: $subCategoryId,
                userId: $userId,
            );
        }

        $isHasSnapshot = $this->walletSnapshotRepository->isHasSnapshot($walletId);

        if ($snapshotId == null && $isHasSnapshot) {
            throw new GeneralException('Wallet Snapshot is required for this wallet');
        }

        $this->validateSnapshot(
            walletId: $walletId,
            snapshotId: $snapshotId,
        );

        return $this->mainRepository->createTransaction(
            userId: $userId,
            categoryId: $categoryId,
            transactionTypeId: $transactionTypeId,
            amount: $amount,
            description: $description,
            family: $family,
            subCategoryId: $subCategoryId,
            transactionId: $transactionId,
            transactionDate: $transactionDate
        );
    }

    /**
     * Update an existing transaction.
     *
     * @throws GeneralException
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
    ): void {
        $this->refuseTransfer($id);
        $this->refuseTransferCategory($categoryId);

        /**
         * Validate Sub Category Access
         */
        if ($subCategoryId != null) {
            $this->validateSubCategoryAccess(
                subCategoryId: $subCategoryId,
                userId: $userId,
            );
        }

        $this->validateSnapshot(
            walletId: $walletId,
            snapshotId: $snapshotId,
        );

        $this->mainRepository->updateTransaction(
            id: $id,
            userId: $userId,
            categoryId: $categoryId,
            amount: $amount,
            revision: $revision,
            description: $description,
            subCategoryId: $subCategoryId,
            transactionDate: $transactionDate,
            clearSubCategory: $clearSubCategory
        );
    }

    /**
     * Validate Sub Category Access
     *
     * @throws GeneralException
     */
    private function validateSubCategoryAccess(
        string $subCategoryId,
        string $userId,
    ): void {
        $subCategory = $this->subCategoryRepository->find($subCategoryId);

        if ($subCategory == null) {
            throw new GeneralException('Sub category not found');
        }

        $isSubCategoryFamily = $subCategory->families != null;

        if ($isSubCategoryFamily) {
            $isFamilyAccess = $this->familyMemberRepository->isHasAccess(
                userId: $userId,
                familyId: $subCategory->families,
            );

            if (! $isFamilyAccess) {
                throw new GeneralException('You do not have access to this family');
            }
        }

        $isSubCategoryPersonal = $subCategory->families == null;

        if ($isSubCategoryPersonal) {
            if ($subCategory->users != $userId) {
                throw new GeneralException('You do not have access to this sub category');
            }
        }
    }

    /**
     * Validate Last Snapshot
     *
     * @throws GeneralException
     */
    private function validateSnapshot(
        string $walletId,
        ?string $snapshotId,
    ): void {

        if ($snapshotId == null) {
            return; // No snapshot validation needed
        }

        $lastSnapshot = $this->walletSnapshotRepository->getLastSnapshot($walletId);
        if ($lastSnapshot == null) {
            throw new GeneralException('Wallet Snapshot not found');
        }

        if ($lastSnapshot->id != $snapshotId) {
            throw new GeneralException('Wallet Snapshot is not valid, please get latest snapshot');
        }
    }

    /**
     * Changing one side alone would leave the other wallet with an amount that no longer matches.
     *
     * @throws GeneralException
     */
    private function refuseTransfer(string $id): void
    {
        if ($this->mainRepository->isTransfer($id)) {
            throw new GeneralException('A transfer cannot be changed or deleted one wallet at a time');
        }
    }

    /**
     * The Transfer category is only for the two sides of a transfer.
     *
     * @throws GeneralException
     */
    private function refuseTransferCategory(string $categoryId): void
    {
        if (strcasecmp($categoryId, Category::TRANSFER_ID) === 0) {
            throw new GeneralException('The Transfer category is only for transfers, use /transaction/transfer');
        }
    }

    /**
     * Get a transaction by its ID.
     */
    public function getDetailTransaction(string $id): ?Transaction
    {
        return $this->mainRepository->getDetailTransaction($id);
    }

    /**
     * Delete a transaction.
     *
     * @throws GeneralException
     */
    public function deleteTransaction(string $id, string $walletId, string $snapshotId): void
    {
        $this->refuseTransfer($id);

        $this->validateSnapshot(
            walletId: $walletId,
            snapshotId: $snapshotId,
        );

        $this->mainRepository->deleteTransaction($id);
    }

    /**
     * Get a paginated list of transactions for a user.
     */
    public function getTransactionPaging(string $userId, string $startDate, string $endDate, ?string $familyId = null, ?string $search = null, ?string $categoryId = null, ?string $transactionTypeId = null, ?string $walletId = null, int $perPage = 10): AnonymousResourceCollection
    {
        $paginator = $this->walletTransactionRepository->getTransactionPaging(
            userId: $userId,
            startDate: $startDate,
            endDate: $endDate,
            familyId: $familyId,
            search: $search,
            categoryId: $categoryId,
            transactionTypeId: $transactionTypeId,
            walletId: $walletId,
            perPage: $perPage
        );

        return TransactionResource::collection($paginator);
    }
}
