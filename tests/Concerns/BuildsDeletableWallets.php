<?php

namespace Tests\Concerns;

use App\Enums\RoleWallet;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletSnapshot;
use App\Models\WalletTransaction;

/**
 * Sleeping wallets and their history, for the wallet deletion tests. Use with BuildsFamilies.
 */
trait BuildsDeletableWallets
{
    private function createSleepingWallet(User $admin, bool $isFamily = false): Wallet
    {
        $wallet = $this->createWallet($admin, $isFamily ? $this->family : null);

        if (! $isFamily) {
            $this->giveWalletAccess($admin, $wallet, RoleWallet::Admin);
        }

        $wallet->update(['status' => 'inactive']);

        return $wallet;
    }

    /** A transaction with its snapshot, as `POST /transaction` leaves it behind. */
    private function recordTransaction(User $user, Wallet $wallet): Transaction
    {
        $type = TransactionType::firstOrCreate(['name' => 'Expense']);
        $category = Category::firstOrCreate(['name' => 'Food', 'transaction_types' => $type->id]);

        $transaction = Transaction::create([
            'users' => $user->id,
            'categories' => $category->id,
            'transaction_type' => $type->id,
            'amount' => 'ciphertext-amount',
        ]);

        $walletTransaction = WalletTransaction::create([
            'wallets' => $wallet->id,
            'access' => $wallet->accesses()->where('users', $user->id)->value('id'),
            'transaction_type' => $type->id,
            'transaction_id' => $transaction->id,
            'amount' => 'ciphertext-amount',
            'updated_by' => $user->id,
        ]);

        WalletSnapshot::create([
            'wallet' => $wallet->id,
            'wallet_transaction' => $walletTransaction->id,
            'balance' => 'ciphertext-balance',
        ]);

        return $transaction;
    }

    private function deleteRecorded(Transaction $transaction): void
    {
        WalletTransaction::where('transaction_id', $transaction->id)->delete();
        $transaction->delete();
    }
}
