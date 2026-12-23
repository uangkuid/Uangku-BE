<?php

namespace App\Repositories\WalletTransaction;

use App\Models\WalletAccess;
use App\Models\WalletTransaction;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use LaravelEasyRepository\Implementations\Eloquent;

class WalletTransactionRepositoryImplement extends Eloquent implements WalletTransactionRepository
{
    /**
     * Model class to be used in this repository for the common methods inside Eloquent
     * Don't remove or change $this->model variable name
     *
     * @property Model|mixed $model;
     */
    protected WalletTransaction $model;

    public function __construct(WalletTransaction $model)
    {
        $this->model = $model;
    }

    /**
     * Create a new wallet transaction.
     */
    public function createTransaction(
        string $accessId,
        string $walletId,
        string $amount,
        string $transactionType,
        string $transactionId,
        string $userId
    ): WalletTransaction {

        return $this->model->create([
            'access' => $accessId,
            'wallets' => $walletId,
            'amount' => $amount,
            'transaction_type' => $transactionType,
            'transaction_id' => $transactionId,
            'updated_by' => $userId,
        ]);
    }

    /**
     * Update an existing wallet transaction.
     */
    public function updateTransaction(
        string $id,
        string $amount,
        string $userId
    ): void {
        $this->model->where('id', $id)
            ->update([
                'amount' => $amount,
                'updated_by' => $userId,
            ]);
    }

    /**
     * Get detail wallet transactions
     */
    public function getDetailWalletTransaction(string $id): ?WalletTransaction
    {
        return $this->model
            ->select('id', 'access', 'wallets', 'amount', 'transaction_type', 'created_at', 'updated_at')
            ->where('id', $id)
            ->first();
    }

    /**
     * Delete a wallet transaction by its ID.
     */
    public function deleteTransaction(string $id, string $userId): void
    {
        $this->model->where('id', $id)->update([
            'deleted_at' => now(),
            'deleted_by' => $userId,
        ]);
    }

    /**
     * Get the wallet transaction of a transaction, only if it is recorded in
     * the given wallet.
     */
    public function getDetailWalletTransactionByTransactionId(string $transactionId, string $walletId): ?WalletTransaction
    {
        return $this->model
            ->select('id', 'access', 'wallets', 'amount', 'transaction_type', 'created_at', 'updated_at')
            ->where('transaction_id', $transactionId)
            ->where('wallets', $walletId)
            ->first();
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
        $startDate = Carbon::parse($startDate)->toDateString();
        $endDate = Carbon::parse($endDate)->toDateString();
        $query = $this->model
            ->select([
                //                'wallet_transactions.*',
                'transactions.id',
                'transactions.users',
                'transactions.categories',
                'wallet_transactions.transaction_type as transaction_type_id',
                'transaction_types.name as transaction_type_name',
                'transactions.amount',
                'transactions.note',
                'transactions.transaction_date',
                'transactions.revision',
                'transactions.sub_categories',
                'transactions.created_at',
                'transactions.updated_at',
                'wallet_transactions.wallets as wallet_id',
                'categories.name as category_name',
                'categories.icon as category_icon',
                'sub_categories.name as sub_category_name',
                'wallets.name as wallet_name',
            ])
            ->join('wallet_accesses as wa', 'wa.id', '=', 'wallet_transactions.access')
            ->join('wallets', 'wallets.id', '=', 'wallet_transactions.wallets')
            ->join('transactions', 'transactions.id', '=', 'wallet_transactions.transaction_id')
            ->leftJoin('categories', 'categories.id', '=', 'transactions.categories')
            ->leftJoin('sub_categories', 'sub_categories.id', '=', 'transactions.sub_categories')
            ->leftJoin('transaction_types', 'transaction_types.id', '=', 'wallet_transactions.transaction_type')
            ->where('wa.users', $userId)
            ->whereIn('wa.id', WalletAccess::usable()->where('users', $userId)->select('wallet_accesses.id'))
            ->whereBetween('transactions.transaction_date', [$startDate, $endDate])
            ->whereNull('transactions.deleted_at');

        if ($familyId) {
            $query->where('wallets.families', $familyId);
        }

        if ($walletId) {
            $query->where('wallets.id', $walletId);
        }

        if ($categoryId) {
            $query->where('transactions.categories', $categoryId);
        }

        if ($transactionTypeId) {
            $query->where('transactions.transaction_type', $transactionTypeId);
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('transactions.note', 'like', "%{$search}%")
                    ->orWhere('categories.name', 'like', "%{$search}%")
                    ->orWhere('sub_categories.name', 'like', "%{$search}%")
                    ->orWhere('wallets.name', 'like', "%{$search}%");
            });
        }

        return $query->orderBy('transactions.transaction_date', 'desc')
            ->orderBy('transactions.created_at', 'desc')
            ->orderBy('transactions.id', 'desc')
            ->paginate($perPage);
    }
}
