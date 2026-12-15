<?php

namespace App\Repositories\FamilyKeyRotation;

use App\Enums\FamilyMemberStatus;
use App\Models\FamilyKeyRotation;
use App\Models\FamilyKeyRotationRecord;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use LaravelEasyRepository\Implementations\Eloquent;

class FamilyKeyRotationRepositoryImplement extends Eloquent implements FamilyKeyRotationRepository
{
    /**
     * Model class to be used in this repository for the common methods inside Eloquent
     * Don't remove or change $this->model variable name
     *
     * @property Model|mixed $model;
     */
    protected FamilyKeyRotation $model;

    public function __construct(FamilyKeyRotation $model)
    {
        $this->model = $model;
    }

    public function findActive(string $familyId, ?CarbonInterface $at = null, bool $lock = false): ?FamilyKeyRotation
    {
        if (! $lock) {
            return $this->model
                ->where('family', $familyId)
                ->where('expires_at', '>', $at ?? now())
                ->first();
        }

        // Lock first, then read the clock: a caller that waited for the row (e.g. behind a staging
        // batch) past the deadline must see the rotation as expired, not as it was before the wait.
        $rotation = $this->model->where('family', $familyId)->lockForUpdate()->first();

        return $rotation !== null && $rotation->expires_at->greaterThan(now()) ? $rotation : null;
    }

    public function findActiveShared(string $familyId): ?FamilyKeyRotation
    {
        $rotation = $this->model->where('family', $familyId)->sharedLock()->first();

        return $rotation !== null && $rotation->expires_at->greaterThan(now()) ? $rotation : null;
    }

    public function deleteExpired(string $familyId, ?CarbonInterface $at = null): void
    {
        $this->model
            ->where('family', $familyId)
            ->where('expires_at', '<=', $at ?? now())
            ->delete();
    }

    public function deleteForFamily(string $familyId): void
    {
        $this->model->where('family', $familyId)->delete();
    }

    public function start(string $familyId, string $userId, int $keyVersion, CarbonInterface $expiresAt): FamilyKeyRotation
    {
        return $this->model->create([
            'family' => $familyId,
            'started_by' => $userId,
            'key_version' => $keyVersion,
            'expires_at' => $expiresAt,
        ]);
    }

    public function extend(FamilyKeyRotation $rotation, int $ttlMinutes): bool
    {
        // The clock is read only once the row is locked: a request that waited for the lock (e.g.
        // behind a staging batch) past the deadline must not revive the rotation it read before.
        return DB::transaction(function () use ($rotation, $ttlMinutes) {
            $expiresAt = $this->model
                ->whereKey($rotation->id)
                ->lockForUpdate()
                ->value('expires_at');

            $now = now();

            if ($expiresAt === null || $now->greaterThanOrEqualTo($expiresAt)) {
                return false;
            }

            $this->model->whereKey($rotation->id)->update(['expires_at' => $now->copy()->addMinutes($ttlMinutes)]);

            return true;
        });
    }

    public function deleteRotation(FamilyKeyRotation $rotation): bool
    {
        return $this->model->whereKey($rotation->id)->delete() === 1;
    }

    public function manifest(string $familyId): array
    {
        $items = [];

        $family = DB::table('families')->where('id', $familyId)->first(['id', 'name', 'revision']);

        if ($family !== null) {
            $items[] = $this->item('families', $family->id, 'name', $family->id, $family->revision, $family->name);
        }

        // Members' names (docs/encryption.md §9.4), keyed by the member's user id.
        $names = DB::table('family_members')
            ->where('family', $familyId)
            ->where('status', FamilyMemberStatus::Active->value)
            ->whereNotNull('display_name')
            ->orderBy('user')
            ->get(['user', 'display_name', 'display_name_revision']);

        foreach ($names as $name) {
            $items[] = $this->item('family_members', $name->user, 'display_name', $familyId, $name->display_name_revision, $name->display_name);
        }

        $wallets = DB::table('wallets')
            ->where('families', $familyId)
            ->orderBy('id')
            ->get(['id', 'name', 'amount', 'revision']);

        foreach ($wallets as $wallet) {
            $items[] = $this->item('wallets', $wallet->id, 'name', $wallet->id, $wallet->revision, $wallet->name);
            $items[] = $this->item('wallets', $wallet->id, 'amount', $wallet->id, $wallet->revision, $wallet->amount);
        }

        $walletIds = $wallets->pluck('id')->all();

        if ($walletIds === []) {
            return $items;
        }

        $transactions = DB::table('transactions')
            ->join('wallet_transactions', 'wallet_transactions.transaction_id', '=', 'transactions.id')
            ->whereIn('wallet_transactions.wallets', $walletIds)
            ->whereNull('wallet_transactions.deleted_at')
            ->whereNull('transactions.deleted_at')
            ->orderBy('transactions.id')
            ->get([
                'transactions.id',
                'wallet_transactions.wallets as wallet',
                'transactions.amount',
                'transactions.note',
                'transactions.revision',
            ]);

        foreach ($transactions as $transaction) {
            $items[] = $this->item('transactions', $transaction->id, 'amount', $transaction->wallet, $transaction->revision, $transaction->amount);

            if ($transaction->note !== null) {
                $items[] = $this->item('transactions', $transaction->id, 'note', $transaction->wallet, $transaction->revision, $transaction->note);
            }
        }

        // The latest snapshot of each wallet; its balance envelope is keyed by the wallet id.
        $snapshots = DB::table('wallet_snapshots as latest')
            ->whereIn('latest.wallet', $walletIds)
            ->whereRaw('latest.revision = (select max(s.revision) from wallet_snapshots s where s.wallet = latest.wallet)')
            ->orderBy('latest.wallet')
            ->get(['latest.wallet', 'latest.balance', 'latest.revision']);

        foreach ($snapshots as $snapshot) {
            $items[] = $this->item('wallet_snapshots', $snapshot->wallet, 'balance', $snapshot->wallet, $snapshot->revision, $snapshot->balance);
        }

        return $items;
    }

    public function stage(FamilyKeyRotation $rotation, array $records): void
    {
        $now = now();

        FamilyKeyRotationRecord::upsert(
            array_map(fn (array $record) => [
                'id' => (string) str()->uuid(),
                'rotation' => $rotation->id,
                'record_table' => $record['table'],
                'record_id' => $record['record_id'],
                'field' => $record['field'],
                'revision' => $record['revision'],
                'envelope' => $record['envelope'],
                'created_at' => $now,
                'updated_at' => $now,
            ], $records),
            ['rotation', 'record_table', 'record_id', 'field'],
            ['revision', 'envelope', 'updated_at']
        );
    }

    public function staged(FamilyKeyRotation $rotation): array
    {
        $staged = [];

        foreach (FamilyKeyRotationRecord::where('rotation', $rotation->id)->cursor() as $record) {
            $staged["{$record->record_table}|{$record->record_id}|{$record->field}"] = [
                'revision' => $record->revision,
                'envelope' => $record->envelope,
            ];
        }

        return $staged;
    }

    /**
     * @return array{table: string, record_id: string, field: string, scope: string, revision: int, envelope: string}
     */
    private function item(string $table, string $recordId, string $field, string $scope, int|string $revision, string $envelope): array
    {
        return [
            'table' => $table,
            'record_id' => $recordId,
            'field' => $field,
            'scope' => $scope,
            'revision' => (int) $revision,
            'envelope' => $envelope,
        ];
    }
}
