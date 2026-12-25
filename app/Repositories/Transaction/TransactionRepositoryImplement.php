<?php

namespace App\Repositories\Transaction;

use App\Enums\TransferDirection;
use App\Exceptions\RevisionConflictException;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use LaravelEasyRepository\Implementations\Eloquent;

class TransactionRepositoryImplement extends Eloquent implements TransactionRepository
{
    /**
     * Model class to be used in this repository for the common methods inside Eloquent
     * Don't remove or change $this->model variable name
     *
     * @property Model|mixed $model;
     */
    protected Transaction $model;

    public function __construct(Transaction $model)
    {
        $this->model = $model;
    }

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
    ): Transaction {
        $data = [
            'users' => $userId,
            'categories' => $categoryId,
            'transaction_type' => $transactionTypeId,
            'amount' => $amount,
            'note' => $description,
        ];

        if ($subCategoryId) {
            $data['sub_categories'] = $subCategoryId;
        }

        if ($transactionId) {
            $data['id'] = $transactionId;
        }

        if ($transactionDate) {
            $data['transaction_date'] = $transactionDate;
        }

        if ($transferId) {
            $data['transfer_id'] = $transferId;
            $data['transfer_direction'] = $transferDirection?->value;
        }

        return $this->model->create($data);
    }

    /**
     * Update an existing transaction.
     *
     * @param  string  $walletId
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
    ) {
        $data = [
            'users' => $userId,
            'categories' => $categoryId,
            'amount' => $amount,
            'note' => $description,
            'revision' => $revision,
        ];

        if ($subCategoryId || $clearSubCategory) {
            $data['sub_categories'] = $subCategoryId;
        }

        if ($transactionDate) {
            $data['transaction_date'] = $transactionDate;
        }

        $affected = $this->model->where('id', $id)->where('revision', $revision - 1)->update($data);

        if ($affected === 0) {
            throw new RevisionConflictException((int) $this->model->whereKey($id)->value('revision'));
        }
    }

    /**
     * Get a transaction by its ID.
     */
    public function getDetailTransaction(string $id): ?Transaction
    {
        return $this->model
            ->select([
                'id',
                'users',
                'categories',
                'transaction_type',
                'amount',
                'note',
                'transaction_date',
                'revision',
                'sub_categories',
                'created_at',
                'updated_at',
            ])
            ->where('id', $id)
            ->first();
    }

    /**
     * Check if a transaction is one side of a transfer.
     */
    public function isTransfer(string $id): bool
    {
        return $this->model->whereKey($id)->whereNotNull('transfer_id')->exists();
    }

    /**
     * Lock both sides of a transfer until the caller's transaction ends.
     */
    public function lockTransfer(string $transferId): Collection
    {
        return $this->model
            ->with('walletTransaction')
            ->where('transfer_id', $transferId)
            ->lockForUpdate()
            ->get()
            ->keyBy('transfer_direction');
    }

    /**
     * Delete a transaction.
     */
    public function deleteTransaction(string $id): void
    {
        $this->model->where('id', $id)
            ->delete();
    }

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
    ): LengthAwarePaginator {
        return $this->model
            ->select([
                'id',
                'users',
                'categories',
                'transaction_type',
                'amount',
                'note',
                'transaction_date',
                'revision',
                'sub_categories',
                'created_at',
                'updated_at',
            ])
            ->where('users', $userId)
            ->when($familyId, function ($query) use ($familyId) {
                return $query->where('families', $familyId);
            })
            ->when($search, function ($query) use ($search) {
                return $query->where('note', 'like', '%'.$search.'%');
            })
            ->when($categoryId, function ($query) use ($categoryId) {
                return $query->where('categories', $categoryId);
            })
            ->when($transactionTypeId, function ($query) use ($transactionTypeId) {
                return $query->where('transaction_type', $transactionTypeId);
            })
            ->when($walletId, function ($query) use ($walletId) {
                return $query->where('wallets', $walletId);
            })
            ->whereBetween('created_at', [
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay(),
            ])
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);
    }
}
