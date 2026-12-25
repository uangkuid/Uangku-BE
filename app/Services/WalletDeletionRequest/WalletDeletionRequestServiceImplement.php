<?php

namespace App\Services\WalletDeletionRequest;

use App\Enums\WalletStatus;
use App\Exceptions\GeneralException;
use App\Exceptions\WalletDeletionRequestedException;
use App\Models\AuditLog;
use App\Models\Wallet;
use App\Models\WalletDeletionRequest;
use App\Repositories\Wallet\WalletRepository;
use App\Repositories\WalletAccess\WalletAccessRepository;
use App\Repositories\WalletDeletionRequest\WalletDeletionRequestRepository;
use App\Services\FamilyRotation\FamilyRotationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LaravelEasyRepository\Service;

class WalletDeletionRequestServiceImplement extends Service implements WalletDeletionRequestService
{
    public function __construct(
        protected WalletDeletionRequestRepository $mainRepository,
        private readonly WalletRepository $walletRepository,
        private readonly WalletAccessRepository $walletAccessRepository,
        private readonly FamilyRotationService $familyRotationService,
    ) {}

    public function requestDeletion(string $walletId, string $userId): WalletDeletionRequest
    {
        return DB::transaction(function () use ($walletId, $userId) {
            $this->lockEligibleWallet($walletId);

            try {
                return $this->mainRepository->createRequest($walletId, $userId);
            } catch (UniqueConstraintViolationException) {
                throw new WalletDeletionRequestedException('Deletion of this wallet was already requested');
            }
        });
    }

    public function approve(WalletDeletionRequest $request): void
    {
        // A wallet never changes family, so this is read unlocked and before the transaction: inside
        // it, a plain read would fix a snapshot older than the locks below.
        $familyId = Wallet::whereKey($request->wallet)->value('families');

        DB::transaction(function () use ($request, $familyId) {
            // Same lock order as the API writes: family key, wallet, request.
            if ($familyId !== null) {
                $this->familyRotationService->assertWritable($familyId);
            }

            $wallet = $this->lockEligibleWallet($request->wallet);
            $this->lockRequest($request);

            if (! $this->walletAccessRepository->lockAdminAccess($request->requested_by, $request->wallet)) {
                throw new GeneralException('The requester is no longer an admin of this wallet');
            }

            $this->record('wallet.delete_approved', 'Approve wallet deletion', $wallet, $request);
            $this->walletRepository->purgeWallet($wallet->id);
        });
    }

    public function reject(WalletDeletionRequest $request): void
    {
        DB::transaction(function () use ($request) {
            $wallet = $this->walletRepository->lockWallets([$request->wallet])->first();
            $this->lockRequest($request);
            $this->mainRepository->deleteByWallet($request->wallet);
            $this->record('wallet.delete_rejected', 'Reject wallet deletion', $wallet, $request);
        });
    }

    /**
     * @throws GeneralException
     */
    private function lockEligibleWallet(string $walletId): Wallet
    {
        $wallet = $this->walletRepository->lockWallets([$walletId])->first();

        if ($wallet === null) {
            throw new GeneralException('Wallet not found');
        }

        if ($wallet->status !== WalletStatus::Inactive->value) {
            throw new GeneralException('Only a sleeping wallet can be deleted');
        }

        if ($this->walletRepository->hasTransactions($walletId)) {
            throw new GeneralException('A wallet with transactions cannot be deleted');
        }

        return $wallet;
    }

    /**
     * The caller's copy may be stale: the request could have been decided or cancelled since.
     *
     * @throws GeneralException
     */
    private function lockRequest(WalletDeletionRequest $request): void
    {
        if ($this->mainRepository->lockByWallet($request->wallet)?->id !== $request->id) {
            throw new GeneralException('The deletion request no longer exists');
        }
    }

    /** The wallet may be gone afterwards, so this is the only trace of it. */
    private function record(string $action, string $description, Wallet $wallet, WalletDeletionRequest $request): void
    {
        AuditLog::record($action, $wallet, [
            'type' => $wallet->type,
            'family_id' => $wallet->families,
            'requested_by' => $request->requested_by,
        ], $description);
    }
}
