<?php

namespace App\Services\FamilyRotation;

use App\Exceptions\FamilyException;
use App\Exceptions\FamilyRotationException;
use App\Exceptions\RevisionConflictException;
use App\Models\Family;
use App\Models\FamilyKey;
use App\Models\FamilyKeyRotation;
use App\Models\Wallet;
use App\Models\WalletSnapshot;
use App\Repositories\FamilyKeyRotation\FamilyKeyRotationRepository;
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

    public function __construct(FamilyKeyRotationRepository $mainRepository, FamilyService $familyService)
    {
        $this->mainRepository = $mainRepository;
        $this->familyService = $familyService;
    }

    public function start(string $familyId, string $userId, int $keyVersion): FamilyKeyRotation
    {
        return DB::transaction(function () use ($familyId, $userId, $keyVersion) {
            // The row a commit and every versioned family write lock: a write already holding it
            // finishes before the rotation exists, and every later one sees the rotation.
            $familyKey = $this->lockFamilyKey($familyId);

            $this->mainRepository->deleteExpired($familyId);

            $active = $this->mainRepository->findActive($familyId);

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
        $this->mainRepository->extend($rotation, $this->expiry());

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

    public function stage(string $familyId, string $userId, array $records): int
    {
        $rotation = $this->rotationStartedBy($familyId, $userId);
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
        $this->mainRepository->extend($rotation, $this->expiry());

        return count($records);
    }

    public function commit(string $familyId, string $userId, string $publicKey, int $keyVersion, array $memberKeys): void
    {
        DB::transaction(function () use ($familyId, $userId, $publicKey, $keyVersion, $memberKeys) {
            $familyKey = $this->lockFamilyKey($familyId);
            $rotation = $this->rotationStartedBy($familyId, $userId);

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

            $this->familyService->replaceFamilyKey($familyId, $publicKey, $keyVersion, $memberKeys);

            $this->mainRepository->deleteRotation($rotation);
        });
    }

    public function abort(string $familyId): void
    {
        $rotation = $this->mainRepository->findActive($familyId);

        if ($rotation !== null) {
            $this->mainRepository->deleteRotation($rotation);
        }

        $this->mainRepository->deleteExpired($familyId);
    }

    public function assertWritable(string $familyId, ?int $keyVersion = null): void
    {
        $storedVersion = null;

        if ($keyVersion !== null) {
            $storedVersion = FamilyKey::where('family', $familyId)->sharedLock()->value('key_version');
        }

        $rotation = $this->mainRepository->findActive($familyId);

        if ($rotation !== null) {
            throw new FamilyRotationException('The family key is being rotated, try again later', 423, [
                'expires_at' => $this->timestamp($rotation->expires_at),
            ]);
        }

        if ($storedVersion !== null && (int) $storedVersion !== $keyVersion) {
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
            $records["{$item['table']}|{$item['record_id']}"]['revision'] = $item['revision'] + 1;
            $records["{$item['table']}|{$item['record_id']}"]['fields'][$item['field']] =
                $staged[$this->key($item['table'], $item['record_id'], $item['field'])]['envelope'];
        }

        foreach ($records as $record) {
            $applied = match ($record['table']) {
                'families' => Family::whereKey($record['record_id'])
                    ->where('revision', $record['revision'] - 1)
                    ->update($record['fields'] + ['revision' => $record['revision']]) === 1,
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
     * @throws FamilyRotationException
     */
    private function rotationStartedBy(string $familyId, string $userId): FamilyKeyRotation
    {
        $rotation = $this->mainRepository->findActive($familyId);

        if ($rotation === null) {
            throw new FamilyRotationException('No family key rotation in progress', 404);
        }

        if ($rotation->started_by !== $userId) {
            throw new FamilyRotationException('Only the admin who started the rotation can continue it', 403);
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

    private function expiry(): CarbonInterface
    {
        return now()->addMinutes(self::TTL_MINUTES);
    }

    private function timestamp(CarbonInterface $time): string
    {
        return Carbon::instance($time)->setTimezone('Asia/Jakarta')->toIso8601String();
    }
}
