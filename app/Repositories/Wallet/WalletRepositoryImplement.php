<?php

namespace App\Repositories\Wallet;

use App\Enums\WalletType;
use App\Exceptions\GeneralException;
use App\Exceptions\RevisionConflictException;
use App\Models\Transaction;
use App\Models\Wallet;
use App\Models\WalletAccess;
use App\Models\WalletDeletionRequest;
use App\Models\WalletSnapshot;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Collection;
use LaravelEasyRepository\Implementations\Eloquent;

class WalletRepositoryImplement extends Eloquent implements WalletRepository
{
    /**
     * Model class to be used in this repository for the common methods inside Eloquent
     * Don't remove or change $this->model variable name
     *
     * @property Model|mixed $model;
     */
    protected Wallet $model;

    public function __construct(Wallet $model)
    {
        $this->model = $model;
    }

    /**
     * Get all individual wallets with their access.
     */
    public function getIndividualWallet(string $id): array
    {
        return $this->model
            ->whereHas('access', function ($query) use ($id) {
                $query->where('users', $id)->where('is_active', true);
            })
            ->with(['access' => function ($query) use ($id) {
                $query->where('users', $id);
            }])
            ->get()
            ->map(function ($wallet) {
                $access = $wallet->access->first();

                return [
                    'id' => $wallet->id,
                    'name' => $wallet->name,
                    'amount' => $wallet->amount,
                    'revision' => $wallet->revision,
                    'role' => $access->role,
                    'is_active' => $access->is_active,
                ];
            })
            ->toArray();
    }

    /**
     * Check if a wallet name already exists.
     */
    public function isNameExist(string $name, ?string $familyId = null): bool
    {
        if ($familyId != null) {
            return $this->model
                ->select('id')
                ->where('name', $name)
                ->when($familyId, function ($query) use ($familyId) {
                    return $query->where('families', $familyId);
                })
                ->limit(1)
                ->exists();
        } else {
            return $this->model
                ->select('id')
                ->where('name', $name)
                ->whereNull('families')
                ->limit(1)
                ->exists();
        }
    }

    /**
     * Create a new wallet.
     */
    public function createWallet(string $id, string $name, string $amount, string $userId, ?string $familyId = null): Wallet
    {
        if ($familyId != null) {
            return $this->model->create([
                'id' => $id,
                'name' => $name,
                'amount' => $amount,
                'created_by' => $userId,
                'families' => $familyId,
                'type' => WalletType::Family,
            ]);
        } else {
            return $this->model->create([
                'id' => $id,
                'name' => $name,
                'amount' => $amount,
                'created_by' => $userId,
                'type' => WalletType::Personal,
            ]);
        }
    }

    /**
     * @throws GeneralException
     */
    public function updateWallet(string $name, string $amount, string $walletId, int $revision, ?string $familyId = null): void
    {
        // Bangun query dasar
        $query = $this->model->where('id', $walletId);

        // Tambah syarat keluarga bila ada
        if ($familyId !== null) {
            $query->where('families', $familyId);
            $query->where('type', WalletType::Family);
        } else {
            $query->where('type', WalletType::Personal);
        }

        $wallet = (clone $query)->select('id', 'revision')->first();

        if ($wallet === null) {
            throw new GeneralException('Failed to update wallet or wallet not found.');
        }

        // Hanya 1 query UPDATE, bersyarat pada revisi lama: penulis kedua kalah.
        // name dan amount sama-sama terikat ke wallets.revision, jadi keduanya ditulis ulang.
        $affected = $query->where('revision', $revision - 1)
            ->update(['name' => $name, 'amount' => $amount, 'revision' => $revision]);

        if ($affected === 0) {
            throw new RevisionConflictException((int) $this->model->whereKey($walletId)->value('revision'));
        }
    }

    /**
     * Update the status of a wallet.
     *
     * @param  bool  $status
     */
    public function updateWalletStatus(string $walletId, string $status): void
    {
        $this->model->where('id', $walletId)
            ->update(['status' => $status]);
    }

    /**
     * Lock wallets for update until the caller's transaction ends, always in the same order.
     */
    public function lockWallets(array $walletIds): Collection
    {
        return $this->model->whereKey($walletIds)->orderBy('id')->lockForUpdate()->get();
    }

    public function hasTransactions(string $walletId): bool
    {
        return WalletTransaction::where('wallets', $walletId)->lockForUpdate()->value('id') !== null;
    }

    public function purgeWallet(string $walletId): void
    {
        $transactionIds = WalletTransaction::withTrashed()->where('wallets', $walletId)->pluck('transaction_id');

        // Children first: snapshots point at the wallet transactions, those at the rest.
        WalletSnapshot::where('wallet', $walletId)->delete();
        WalletTransaction::withTrashed()->where('wallets', $walletId)->forceDelete();
        Transaction::withTrashed()->whereKey($transactionIds)->forceDelete();
        WalletAccess::where('wallets', $walletId)->delete();
        WalletDeletionRequest::where('wallet', $walletId)->delete();
        $this->model->whereKey($walletId)->delete();
    }
}
