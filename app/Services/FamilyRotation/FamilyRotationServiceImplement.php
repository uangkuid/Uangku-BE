<?php

namespace App\Services\FamilyRotation;

use App\Exceptions\FamilyException;
use App\Exceptions\FamilyRotationException;
use App\Exceptions\RevisionConflictException;
use App\Models\Family;
use App\Models\FamilyAuditLog;
use App\Models\FamilyKey;
use App\Models\FamilyKeyRotation;
use App\Models\FamilyMember;
use App\Models\Wallet;
use App\Models\WalletSnapshot;
use App\Repositories\FamilyKeyRotation\FamilyKeyRotationRepository;
use App\Repositories\FamilyMember\FamilyMemberRepository;
use App\Services\Family\FamilyService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LaravelEasyRepository\Service;

class FamilyRotationServiceImplement extends Service implements FamilyRotationService
{
    /** How long a rotation holds the write lock without any activity from its admin. */
    private const TTL_MINUTES = 15;

    /**
     * don't change $this->mainRepository variable name
     * because used in extends service class
     */
    protected FamilyKeyRotationRepository $mainRepository;

    protected FamilyService $familyService;

    protected FamilyMemberRepository $familyMemberRepository;

    public function __construct(FamilyKeyRotationRepository $mainRepository, FamilyService $familyService, FamilyMemberRepository $familyMemberRepository)
    {
        $this->mainRepository = $mainRepository;
        $this->familyService = $familyService;
        $this->familyMemberRepository = $familyMemberRepository;
    }

    public function start(string $familyId, string $userId, int $keyVersion): FamilyKeyRotation
    {
        return DB::transaction(function () use ($familyId, $userId, $keyVersion) {
            // The row a commit and every versioned family write lock: a write already holding it
            // finishes before the rotation exists, and every later one sees the rotation.
            $familyKey = $this->lockFamilyKey($familyId);

            // One deadline observation for both queries: a rotation expiring in between must not be
            // kept by the first and ignored by the second (the insert would then hit the unique key).
            $now = now();
            $this->mainRepository->deleteExpired($familyId, $now);

            $active = $this->mainRepository->findActive($familyId, $now);

            if ($active !== null) {
                throw new FamilyRotationException('A family key rotation is already in progress', 409, [
                    'expires_at' => $this->timestamp($active->expires_at),
                    'started_by' => $active->started_by,
                ]);
            }

            if ($keyVersion !== (int) $familyKey->key_version + 1) {
                throw new RevisionConflictException((int) $familyKey->key_version);
            }

            return $this->mainRepository->start($familyId, $userId, $keyVersion, $this->expiry());
        });
    }

    public function records(string $familyId, string $userId, int $page, int $perPage): array
    {
        $rotation = $this->rotationStartedBy($familyId, $userId);
        $this->extend($rotation);

        $manifest = $this->mainRepository->manifest($familyId);
        $total = count($manifest);

        return [
            'data' => array_slice($manifest, ($page - 1) * $perPage, $perPage),
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
            ],
        ];
    }

    public function stage(string $familyId, string $userId, string $rotationId, array $records): int
    {
        // The rotation row stays locked until the batch is staged: an abort or a commit that got it
        // first leaves nothing to stage into (404), one that comes later waits and then discards it.
        return DB::transaction(fn () => $this->stageLocked($familyId, $userId, $rotationId, $records));
    }

    /**
     * @param  list<array{table: string, record_id: string, field: string, revision: int, envelope: string}>  $records
     *
     * @throws FamilyRotationException
     */
    private function stageLocked(string $familyId, string $userId, string $rotationId, array $records): int
    {
        $rotation = $this->rotationStartedBy($familyId, $userId, lock: true, rotationId: $rotationId);
        $manifest = $this->keyed($this->mainRepository->manifest($familyId));

        // The whole batch is checked before anything is staged.
        foreach ($records as $record) {
            $item = $manifest[$this->key($record['table'], $record['record_id'], $record['field'])] ?? null;

            if ($item === null) {
                throw new FamilyRotationException('Record is not live data of this family', 400, [
                    'table' => $record['table'],
                    'record_id' => $record['record_id'],
                    'field' => $record['field'],
                ]);
            }

            if ((int) $record['revision'] !== $item['revision'] + 1) {
                throw new FamilyRotationException('Record was sealed for another revision', 409, [
                    'table' => $item['table'],
                    'record_id' => $item['record_id'],
                    'field' => $item['field'],
                    'revision' => $item['revision'],
                ]);
            }
        }

        $this->mainRepository->stage($rotation, array_map(fn (array $record) => [
            'table' => $record['table'],
            'record_id' => $record['record_id'],
            'field' => $record['field'],
            'revision' => (int) $record['revision'],
            'envelope' => $record['envelope'],
        ], $records));
        $this->extend($rotation);

        return count($records);
    }

    public function commit(
        string $familyId,
        string $userId,
        string $rotationId,
        string $publicKey,
        int $keyVersion,
        array $memberKeys,
        ?string $secretWrappedPrivateKey = null,
        ?string $secretKek = null,
        ?int $secretGeneration = null,
        bool $changesSecret = false,
    ): void {
        DB::transaction(function () use ($familyId, $userId, $publicKey, $keyVersion, $memberKeys, $secretWrappedPrivateKey, $secretKek, $secretGeneration, $changesSecret, $rotationId) {
            $familyKey = $this->lockFamilyKey($familyId);
            $rotation = $this->rotationStartedBy($familyId, $userId, lock: true, rotationId: $rotationId);

            if ($keyVersion !== $rotation->key_version) {
                throw new RevisionConflictException((int) $familyKey->key_version);
            }

            $manifest = $this->mainRepository->manifest($familyId);
            $staged = $this->mainRepository->staged($rotation);

            $missing = 0;

            foreach ($manifest as $item) {
                $envelope = $staged[$this->key($item['table'], $item['record_id'], $item['field'])] ?? null;

                if ($envelope === null || $envelope['revision'] !== $item['revision'] + 1) {
                    $missing++;
                }
            }

            if ($missing > 0) {
                throw new FamilyRotationException('Every live record of the family must be re-sealed before the commit', 409, [
                    'missing' => $missing,
                ]);
            }

            $this->apply($manifest, $staged);

            $this->familyService->replaceFamilyKey($familyId, $publicKey, $keyVersion, $memberKeys, $secretWrappedPrivateKey, $secretKek, $secretGeneration, $changesSecret);

            if (! $this->mainRepository->deleteRotation($rotation)) {
                throw new FamilyRotationException('No family key rotation in progress', 404);
            }

            FamilyAuditLog::record($familyId, FamilyAuditLog::ROTATION_COMMITTED, $userId, null, ['key_version' => $keyVersion]);

            if ($changesSecret) {
                FamilyAuditLog::record($familyId, FamilyAuditLog::SECRET_CHANGED, $userId, null, [
                    'key_version' => $keyVersion,
                    'secret_generation' => $secretGeneration,
                ]);
            }
        });
    }

    public function abort(string $familyId, ?string $userId = null): void
    {
        // Under the family key lock a commit holds: an abort either lands before the commit (which
        // then finds no rotation) or after it, and then reports that nothing was in progress.
        $aborted = DB::transaction(function () use ($familyId, $userId) {
            $this->lockFamilyKey($familyId);

            // Demotions take this lock too: an admin demoted after the route check must not drop a
            // rotation another admin started since.
            if ($userId !== null && ! $this->familyMemberRepository->isHasAdmin($userId, $familyId)) {
                throw new FamilyRotationException('You not have permission access on family!', 403);
            }

            $rotation = $this->mainRepository->findActive($familyId, lock: true);
            $this->mainRepository->deleteExpired($familyId);

            $aborted = $rotation !== null && $this->mainRepository->deleteRotation($rotation);

            // In the transaction: an abort without its audit row is rolled back with it.
            if ($aborted) {
                FamilyAuditLog::record($familyId, FamilyAuditLog::ROTATION_ABORTED, $userId);
            }

            return $aborted;
        });

        // Thrown after the transaction, so the cleanup of an expired rotation is kept.
        if (! $aborted) {
            throw new FamilyRotationException('No family key rotation in progress', 404);
        }
    }

    public function supersede(string $familyId): void
    {
        // Same row start and commit lock; a family without a key has no rotation to drop either.
        FamilyKey::where('family', $familyId)->lockForUpdate()->value('id');
        $this->mainRepository->deleteForFamily($familyId);
    }

    public function assertWritable(string $familyId, ?int $keyVersion = null): void
    {
        // Rotation start and commit lock this row for update, so a write admitted here finishes
        // before a rotation can begin or land. Versioned writes share it. Other writes take it for
        // update: some (member-key) lock it for update themselves later in the same transaction,
        // and upgrading a shared lock there could deadlock two of them.
        $query = FamilyKey::where('family', $familyId);
        $storedVersion = $keyVersion !== null
            ? $query->sharedLock()->value('key_version')
            : $query->lockForUpdate()->value('key_version');

        // Shared lock on the rotation row: an uncommitted deadline extension (which holds it for
        // update) is waited for, so this gate and the extension agree on when the freeze ends.
        $rotation = $this->mainRepository->findActiveShared($familyId);

        if ($rotation !== null) {
            throw new FamilyRotationException('The family key is being rotated, try again later', 423, [
                'expires_at' => $this->timestamp($rotation->expires_at),
            ]);
        }

        if ($keyVersion !== null && $storedVersion !== null && (int) $storedVersion !== $keyVersion) {
            throw new FamilyRotationException('The family key has been rotated: open the current key and seal again', 409, [
                'key_version' => (int) $storedVersion,
            ]);
        }
    }

    /**
     * Write every staged envelope over its record, one record at a time, each conditional on the
     * revision the manifest saw (the family key row lock keeps writers out, so this only fails
     * if something bypassed it).
     *
     * @param  list<array{table: string, record_id: string, field: string, scope: string, revision: int, envelope: string}>  $manifest
     * @param  array<string, array{revision: int, envelope: string}>  $staged
     *
     * @throws FamilyRotationException
     */
    private function apply(array $manifest, array $staged): void
    {
        $records = [];

        foreach ($manifest as $item) {
            $records["{$item['table']}|{$item['record_id']}"]['table'] = $item['table'];
            $records["{$item['table']}|{$item['record_id']}"]['record_id'] = $item['record_id'];
            $records["{$item['table']}|{$item['record_id']}"]['scope'] = $item['scope'];
            $records["{$item['table']}|{$item['record_id']}"]['revision'] = $item['revision'] + 1;
            $records["{$item['table']}|{$item['record_id']}"]['fields'][$item['field']] =
                $staged[$this->key($item['table'], $item['record_id'], $item['field'])]['envelope'];
        }

        foreach ($records as $record) {
            $applied = match ($record['table']) {
                'families' => Family::whereKey($record['record_id'])
                    ->where('revision', $record['revision'] - 1)
                    ->update($record['fields'] + ['revision' => $record['revision']]) === 1,
                // A member's name: record_id is the member's user id, scope the family.
                'family_members' => FamilyMember::where('user', $record['record_id'])
                    ->where('family', $record['scope'])
                    ->where('display_name_revision', $record['revision'] - 1)
                    ->update(['display_name' => $record['fields']['display_name'], 'display_name_revision' => $record['revision']]) === 1,
                'wallets' => Wallet::whereKey($record['record_id'])
                    ->where('revision', $record['revision'] - 1)
                    ->update($record['fields'] + ['revision' => $record['revision']]) === 1,
                'transactions' => $this->applyTransaction($record['record_id'], $record['revision'], $record['fields']),
                'wallet_snapshots' => $this->appendSnapshot($record['record_id'], $record['revision'], $record['fields']['balance']),
            };

            if (! $applied) {
                throw new FamilyRotationException('Family data changed during the commit, fetch the records again', 409, [
                    'missing' => 1,
                ]);
            }
        }
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function applyTransaction(string $transactionId, int $revision, array $fields): bool
    {
        $now = now();

        $affected = DB::table('transactions')
            ->where('id', $transactionId)
            ->where('revision', $revision - 1)
            ->whereNull('deleted_at')
            ->update($fields + ['revision' => $revision, 'updated_at' => $now]);

        if ($affected !== 1) {
            return false;
        }

        // The wallet's copy of the amount is the very same envelope (docs/encryption.md §4.3).
        DB::table('wallet_transactions')
            ->where('transaction_id', $transactionId)
            ->whereNull('deleted_at')
            ->update(['amount' => $fields['amount'], 'updated_at' => $now]);

        return true;
    }

    /** Snapshots are append-only: the re-sealed balance becomes the wallet's next snapshot. */
    private function appendSnapshot(string $walletId, int $revision, string $balance): bool
    {
        $latest = WalletSnapshot::where('wallet', $walletId)->where('revision', $revision - 1)->first();

        if ($latest === null || WalletSnapshot::where('wallet', $walletId)->where('revision', '>=', $revision)->exists()) {
            return false;
        }

        WalletSnapshot::create([
            'wallet' => $walletId,
            'wallet_transaction' => $latest->wallet_transaction,
            'balance' => $balance,
            'revision' => $revision,
        ]);

        return true;
    }

    /**
     * @throws FamilyException
     */
    private function lockFamilyKey(string $familyId): FamilyKey
    {
        $familyKey = FamilyKey::where('family', $familyId)->lockForUpdate()->first();

        if ($familyKey === null) {
            throw new FamilyException('Family Key not found');
        }

        return $familyKey;
    }

    /**
     * @param  ?string  $rotationId  The rotation a write was made for; null only for reading the manifest.
     *
     * @throws FamilyRotationException
     */
    private function rotationStartedBy(string $familyId, string $userId, bool $lock = false, ?string $rotationId = null): FamilyKeyRotation
    {
        $rotation = $this->mainRepository->findActive($familyId, lock: $lock);

        if ($rotation === null) {
            throw new FamilyRotationException('No family key rotation in progress', 404);
        }

        if ($rotation->started_by !== $userId) {
            throw new FamilyRotationException('Only the admin who started the rotation can continue it', 403);
        }

        // A delayed batch or commit of an aborted or expired attempt must not land on its successor: both
        // can be valid for the same version while holding other names or another Family Secret Key.
        if ($rotationId !== null && strtolower($rotationId) !== strtolower($rotation->id)) {
            throw new FamilyRotationException('Another family key rotation has been started since', 409, [
                'reason' => 'rotation_replaced',
            ]);
        }

        return $rotation;
    }

    /**
     * @param  list<array{table: string, record_id: string, field: string, scope: string, revision: int, envelope: string}>  $manifest
     * @return array<string, array{table: string, record_id: string, field: string, scope: string, revision: int, envelope: string}>
     */
    private function keyed(array $manifest): array
    {
        $keyed = [];

        foreach ($manifest as $item) {
            $keyed[$this->key($item['table'], $item['record_id'], $item['field'])] = $item;
        }

        return $keyed;
    }

    private function key(string $table, string $recordId, string $field): string
    {
        return "{$table}|{$recordId}|{$field}";
    }

    /**
     * @throws FamilyRotationException when the rotation expired (or was removed) since it was read
     */
    private function extend(FamilyKeyRotation $rotation): void
    {
        if (! $this->mainRepository->extend($rotation, self::TTL_MINUTES)) {
            throw new FamilyRotationException('No family key rotation in progress', 404);
        }
    }

    private function expiry(): CarbonInterface
    {
        return now()->addMinutes(self::TTL_MINUTES);
    }

    private function timestamp(CarbonInterface $time): string
    {
        return Carbon::instance($time)->setTimezone('Asia/Jakarta')->toIso8601String();
    }
}
