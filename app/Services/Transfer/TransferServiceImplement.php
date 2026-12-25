<?php

namespace App\Services\Transfer;

use App\Enums\TransferDirection;
use App\Exceptions\GeneralException;
use App\Exceptions\TransferConflictException;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Repositories\Transaction\TransactionRepository;
use App\Repositories\Wallet\WalletRepository;
use App\Services\Wallet\WalletService;
use Illuminate\Database\Eloquent\Collection;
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

    public function updateTransfer(
        string $userId,
        string $transferId,
        array $out,
        array $in,
        ?string $transactionDate = null,
    ): array {
        return DB::transaction(function () use ($userId, $transferId, $out, $in, $transactionDate) {
            $stored = $this->lockSides($transferId, $out, $in, (int) $out['revision'] - 1, (int) $in['revision'] - 1);

            $sides = [];

            foreach (['out' => $out, 'in' => $in] as $direction => $side) {
                $transaction = $stored[$direction];

                $this->mainRepository->updateTransaction(
                    id: $transaction->id,
                    userId: $userId,
                    categoryId: Category::TRANSFER_ID,
                    amount: $side['amount'],
                    revision: (int) $side['revision'],
                    description: $side['description'] ?? null,
                    transactionDate: $transactionDate,
                );

                $this->walletService->updateWalletTransaction(
                    id: $transaction->walletTransaction->id,
                    amount: $side['amount'],
                    userId: $userId,
                );

                $sides[$direction] = $this->sideWithSnapshot(
                    $transaction->id,
                    $transaction->walletTransaction->id,
                    (int) $side['revision'],
                    $side,
                );
            }

            return [
                'transfer_id' => $transferId,
                'transaction_date' => $transactionDate ?? $stored['out']->transaction_date,
                ...$sides,
            ];
        });
    }

    public function deleteTransfer(string $userId, string $transferId, array $out, array $in): void
    {
        DB::transaction(function () use ($userId, $transferId, $out, $in) {
            $stored = $this->lockSides($transferId, $out, $in, (int) $out['revision'], (int) $in['revision']);

            foreach (['out' => $out, 'in' => $in] as $direction => $side) {
                $transaction = $stored[$direction];

                $this->mainRepository->deleteTransaction($transaction->id);
                $this->walletService->deleteWalletTransaction(id: $transaction->walletTransaction->id, userId: $userId);
                $this->walletService->createWalletSnapshot(
                    wallet: $side['wallet'],
                    walletTransaction: $transaction->walletTransaction->id,
                    balance: $side['balance'],
                    snapshotId: $side['snapshot_id'],
                );
            }
        });
    }

    /**
     * Lock the wallets and then both sides, and check that they are what the caller built on. One
     * message for a transfer that does not exist and one of other wallets: they cannot be told apart.
     *
     * @param  array{wallet: string}  $out
     * @param  array{wallet: string}  $in
     * @return Collection<string, Transaction>
     *
     * @throws GeneralException
     * @throws TransferConflictException
     */
    private function lockSides(string $transferId, array $out, array $in, int $outRevision, int $inRevision): Collection
    {
        $this->walletRepository->lockWallets([$out['wallet'], $in['wallet']]);
        $stored = $this->mainRepository->lockTransfer($transferId);

        if ($stored->get('out')?->walletTransaction?->wallets !== $out['wallet']
            || $stored->get('in')?->walletTransaction?->wallets !== $in['wallet']) {
            throw new GeneralException('Transfer not found');
        }

        $revisions = ['out' => (int) $stored['out']->revision, 'in' => (int) $stored['in']->revision];

        if ($revisions !== ['out' => $outRevision, 'in' => $inRevision]) {
            throw new TransferConflictException($revisions);
        }

        return $stored;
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

        return [
            'transaction' => $transaction,
            'side' => $this->sideWithSnapshot($transaction->id, $walletTransaction->id, 1, $side),
        ];
    }

    /**
     * Add the wallet's next balance snapshot and describe the written side for the response.
     *
     * @param  array{wallet: string, balance: string, snapshot_id?: ?string}  $side
     * @return array{transaction_id: string, wallet: string, revision: int, snapshot: array{id: string, revision: int}}
     *
     * @throws GeneralException
     */
    private function sideWithSnapshot(string $transactionId, string $walletTransactionId, int $revision, array $side): array
    {
        $snapshot = $this->walletService->createWalletSnapshot(
            wallet: $side['wallet'],
            walletTransaction: $walletTransactionId,
            balance: $side['balance'],
            snapshotId: $side['snapshot_id'] ?? null,
        );

        return [
            'transaction_id' => $transactionId,
            'wallet' => $side['wallet'],
            'revision' => $revision,
            'snapshot' => ['id' => $snapshot->id, 'revision' => $snapshot->revision],
        ];
    }
}
