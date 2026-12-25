<?php

namespace App\Repositories\WalletTransaction;

use App\Enums\FamilyMemberStatus;
use App\Models\FamilyKey;
use App\Models\FamilyMember;
use App\Models\WalletAccess;
use App\Models\WalletTransaction;
use Illuminate\Database\Query\JoinClause;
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
     * Get a paginated list of the transactions a user recorded or, with $familyId, of everyone's in
     * that family's wallets the user has access to.
     *
     * - Access: the caller's own wallet access decides, not that of whoever recorded the transaction.
     * - Subcategory privacy: another member may have used a subcategory the caller has no access to.
     *   It is joined under the rule for using one, so neither the item nor the search gives it away.
     * - Transfers: the other side is named only when the caller can use its wallet, so a family never
     *   learns the id of a member's personal wallet.
     * - Key version: read in the same statement as the envelopes, so a rotation never pairs old
     *   ciphertext with the new version.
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
                'transactions.transfer_id',
                'transactions.transfer_direction',
                'other_side.id as counterpart_transaction_id',
                'other_entry.wallets as counterpart_wallet_id',
                'sub_categories.id as sub_category_id',
                'transactions.created_at',
                'transactions.updated_at',
                'wallet_transactions.wallets as wallet_id',
                'categories.name as category_name',
                'categories.icon as category_icon',
                'sub_categories.name as sub_category_name',
                'wallets.name as wallet_name',
                'wallets.families as wallet_family_id',
                'wa.users as recorded_by',
            ])
            ->selectSub(
                FamilyKey::select('key_version')->whereColumn('family', 'wallets.families')->limit(1),
                'wallet_key_version'
            )
            ->join('wallet_accesses as wa', 'wa.id', '=', 'wallet_transactions.access')
            ->join('wallets', 'wallets.id', '=', 'wallet_transactions.wallets')
            ->join('transactions', 'transactions.id', '=', 'wallet_transactions.transaction_id')
            ->leftJoin('categories', 'categories.id', '=', 'transactions.categories')
            ->leftJoin('sub_categories', function (JoinClause $join) use ($userId) {
                $join->on('sub_categories.id', '=', 'transactions.sub_categories')
                    ->where(function (JoinClause $visible) use ($userId) {
                        $visible->where(function (JoinClause $personal) use ($userId) {
                            $personal->whereNull('sub_categories.families')
                                ->where('sub_categories.users', $userId);
                        })->orWhereIn(
                            'sub_categories.families',
                            FamilyMember::select('family')
                                ->where('user', $userId)
                                ->where('status', FamilyMemberStatus::Active)
                        );
                    });
            })
            ->leftJoin('transactions as other_side', function (JoinClause $join) {
                $join->on('other_side.transfer_id', '=', 'transactions.transfer_id')
                    ->on('other_side.id', '!=', 'transactions.id')
                    ->whereNull('other_side.deleted_at');
            })
            ->leftJoin('wallet_transactions as other_entry', function (JoinClause $join) use ($userId) {
                $join->on('other_entry.transaction_id', '=', 'other_side.id')
                    ->whereNull('other_entry.deleted_at')
                    ->whereIn(
                        'other_entry.wallets',
                        WalletAccess::usable()->where('users', $userId)->select('wallet_accesses.wallets')
                    );
            })
            ->leftJoin('transaction_types', 'transaction_types.id', '=', 'wallet_transactions.transaction_type')
            ->whereIn('wallet_transactions.wallets', WalletAccess::usable()->where('users', $userId)->select('wallet_accesses.wallets'))
            ->whereBetween('transactions.transaction_date', [$startDate, $endDate])
            ->whereNull('transactions.deleted_at');

        if ($familyId) {
            $query->where('wallets.families', $familyId);
        } else {
            $query->where('wa.users', $userId);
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
