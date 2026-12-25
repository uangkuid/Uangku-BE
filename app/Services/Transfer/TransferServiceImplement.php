<?php

namespace App\Services\Transfer;

use App\Enums\TransferDirection;
use App\Exceptions\GeneralException;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Repositories\Transaction\TransactionRepository;
use App\Repositories\Wallet\WalletRepository;
use App\Services\Wallet\WalletService;
use Illuminate\Support\Facades\DB;
use LaravelEasyRepository\Service;

class TransferServiceImplement extends Service implements TransferService
{
    public function __construct(
        protected TransactionRepository $mainRepository,
        private readonly WalletRepository $walletRepository,
        private readonly WalletService $walletService,
    ) {}

    public function createTransfer(
        string $userId,
        string $transferId,
        array $out,
        array $in,
        ?string $transactionDate = null,
    ): array {
        return DB::transaction(function () use ($userId, $transferId, $out, $in, $transactionDate) {
            // Both rows at once and in one order, so that A to B and B to A cannot deadlock.
            $families = $this->walletRepository->lockWallets([$out['wallet'], $in['wallet']])
                ->pluck('families')
                ->filter()
                ->unique();

            // The request names one `key_version`, and only one family was checked for it.
            if ($families->count() > 1) {
                throw new GeneralException('Both family wallets must belong to the same family');
            }

            $sent = $this->recordSide($userId, $transferId, TransferDirection::Out, $out, $transactionDate);
            $received = $this->recordSide($userId, $transferId, TransferDirection::In, $in, $transactionDate);

            return [
                'transfer_id' => $transferId,
                'transaction_date' => $sent['transaction']->transaction_date,
                'out' => $sent['side'],
                'in' => $received['side'],
            ];
        });
    }

    /**
     * @param  array{transaction_id: string, wallet: string, amount: string, description?: ?string, snapshot_id?: ?string, balance: string}  $side
     * @return array{transaction: Transaction, side: array<string, mixed>}
     *
     * @throws GeneralException
     */
    private function recordSide(
        string $userId,
        string $transferId,
        TransferDirection $direction,
        array $side,
        ?string $transactionDate,
    ): array {
        $transaction = $this->mainRepository->createTransaction(
            userId: $userId,
            categoryId: Category::TRANSFER_ID,
            transactionTypeId: TransactionType::TRANSFER_ID,
            amount: $side['amount'],
            description: $side['description'] ?? null,
            transactionId: $side['transaction_id'],
            transactionDate: $transactionDate,
            transferId: $transferId,
            transferDirection: $direction,
        );

        $walletTransaction = $this->walletService->createWalletTransaction(
            userId: $userId,
            walletId: $side['wallet'],
            amount: $side['amount'],
            transactionTypeId: TransactionType::TRANSFER_ID,
            transactionId: $transaction->id,
        );

        $snapshot = $this->walletService->createWalletSnapshot(
            wallet: $side['wallet'],
            walletTransaction: $walletTransaction->id,
            balance: $side['balance'],
            snapshotId: $side['snapshot_id'] ?? null,
        );

        return [
            'transaction' => $transaction,
            'side' => [
                'transaction_id' => $transaction->id,
                'wallet' => $side['wallet'],
                'revision' => 1,
                'snapshot' => ['id' => $snapshot->id, 'revision' => $snapshot->revision],
            ],
        ];
    }
}
