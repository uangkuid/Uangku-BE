<?php

namespace App\Repositories\WalletAccess;

use App\Enums\RoleWallet;
use App\Models\WalletAccess;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use LaravelEasyRepository\Implementations\Eloquent;

class WalletAccessRepositoryImplement extends Eloquent implements WalletAccessRepository
{
    /**
     * Model class to be used in this repository for the common methods inside Eloquent
     * Don't remove or change $this->model variable name
     *
     * @property Model|mixed $model;
     */
    protected WalletAccess $model;

    public function __construct(WalletAccess $model)
    {
        $this->model = $model;
    }

    // Write something awesome :)

    /**
     * Get wallet access for a user.
     */
    public function getWalletPaging(string $userId, int $perPage = 10, ?string $familyId = null): LengthAwarePaginator
    {
        // A family's wallets, or the personal ones. usable() already requires an active membership
        // for a family wallet, so a family the user is not in lists nothing.
        // One read transaction: InnoDB's consistent snapshot (REPEATABLE READ) makes the wallet rows
        // and the eager-loaded key_version come from the same commit, so a rotation landing between
        // the queries can never pair old ciphertext with the new key_version.
        return DB::transaction(fn () => $this->model
            ->select('id', 'users', 'wallets', 'role', 'is_active', 'created_at', 'updated_at')
            ->usable()
            ->where('users', $userId)
            ->whereHas('wallet', function ($query) use ($familyId) {
                $familyId !== null ? $query->where('families', $familyId) : $query->whereNull('families');
            })
            ->with([
                'wallet' => fn ($wallet) => $wallet
                    ->select('id', 'name', 'amount', 'revision', 'type', 'status', 'families', 'created_at', 'updated_at')
                    ->withExists(['walletTransactions as has_transactions', 'deletionRequest as delete_requested']),
                'wallet.familyKey:id,family,key_version',
            ])
            ->orderBy('created_at')
            ->paginate($perPage));
    }

    /**
     * Check if a user has admin access to a wallet.
     */
    public function isHasAdminAccess(string $userId, string $walletId): bool
    {
        return $this->model
            ->select('id')
            ->usable()
            ->where('users', $userId)
            ->where('wallets', $walletId)
            ->where('role', RoleWallet::Admin)
            ->limit(1)
            ->exists();
    }

    /**
     * Check if a user has admin access to a wallet, and keep it from being revoked meanwhile. For
     * update, since the caller may go on to delete the row.
     */
    public function lockAdminAccess(string $userId, string $walletId): bool
    {
        return $this->model
            ->select('id')
            ->usable()
            ->where('users', $userId)
            ->where('wallets', $walletId)
            ->where('role', RoleWallet::Admin)
            ->lockForUpdate()
            ->first() !== null;
    }

    /**
     * Check if a user has access to a wallet.
     */
    public function isHasAccess(string $userId, string $walletId): bool
    {
        return $this->model
            ->select('id')
            ->usable()
            ->where('users', $userId)
            ->where('wallets', $walletId)
            ->limit(1)
            ->exists();
    }

    /**
     * Check if a user has access to all these wallets, and keep it from being revoked meanwhile.
     */
    public function lockAccess(string $userId, array $walletIds): bool
    {
        return $this->model
            ->select('id', 'wallets')
            ->usable()
            ->where('users', $userId)
            ->whereIn('wallets', $walletIds)
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->unique('wallets')
            ->count() === count($walletIds);
    }

    /**
     * Get a list of users who have access to a specific wallet.
     */
    public function getAccessPaging(string $walletId, int $perPage = 10): LengthAwarePaginator
    {
        return $this->model
            ->select('id', 'users', 'wallets', 'role', 'is_active', 'created_at', 'updated_at')
            ->usable()
            ->where('wallets', $walletId)
            ->with('user:id,email,avatar')
            ->paginate($perPage);
    }

    /**
     * Revoke access for a user to a specific wallet.
     */
    public function revokeAccess(string $walletId, string $userId): void
    {
        $this->model
            ->where('wallets', $walletId)
            ->where('users', $userId)
            ->update([
                'is_active' => false,
            ]);
    }

    /**
     * Check if a user has access a wallet before.
     */
    public function isHasAccessBefore(string $userId, string $walletId): bool
    {
        return $this->model
            ->select('id')
            ->where('users', $userId)
            ->where('wallets', $walletId)
            ->where('is_active', false)
            ->limit(1)
            ->exists();
    }

    /**
     * Restore access for a user to a specific wallet, with the role it has now.
     */
    public function grantAccess(string $walletId, string $userId, RoleWallet $role): void
    {
        $this->model
            ->where('wallets', $walletId)
            ->where('users', $userId)
            ->update(['is_active' => true, 'role' => $role]);
    }

    /**
     * Revoke a user's access to every wallet of a family.
     */
    public function revokeFamilyAccess(string $userId, string $familyId): void
    {
        $this->model
            ->where('users', $userId)
            ->whereHas('wallet', function ($query) use ($familyId) {
                $query->where('families', $familyId);
            })
            ->update(['is_active' => false]);
    }

    /**
     * Get access model a user on a specific wallet.
     */
    public function getDetailAccess(string $walletId, string $userId): ?WalletAccess
    {
        return $this->model
            ->select('id', 'users', 'wallets', 'role', 'is_active', 'created_at', 'updated_at')
            ->where('wallets', $walletId)
            ->where('users', $userId)
            ->limit(1)
            ->first();
    }
}
