<?php

namespace App\Repositories\FamilyKeyRotation;

use App\Models\FamilyKeyRotation;
use Carbon\CarbonInterface;
use LaravelEasyRepository\Repository;

/**
 * Rotations in progress, their staged envelopes, and the family data they re-seal
 * (docs/encryption.md §9).
 *
 * A manifest item is one envelope of live family data:
 * `array{table: string, record_id: string, field: string, scope: string, revision: int, envelope: string}`.
 */
interface FamilyKeyRotationRepository extends Repository
{
    /**
     * The family's rotation that has not expired at $at (default now), if any. With $lock the row
     * is locked for update until the caller's transaction ends, and expiry is judged against the
     * clock read after the lock is granted ($at is ignored).
     */
    public function findActive(string $familyId, ?CarbonInterface $at = null, bool $lock = false): ?FamilyKeyRotation;

    /**
     * Like findActive() with a shared lock instead: waits for a writer holding the row (a deadline
     * extension) and judges expiry against the clock read after the lock is granted.
     */
    public function findActiveShared(string $familyId): ?FamilyKeyRotation;

    /** Forget a rotation of the family expired at $at (default now) and its staged envelopes (expired = aborted). */
    public function deleteExpired(string $familyId, ?CarbonInterface $at = null): void;

    /** Forget the family's rotation, active or expired, and its staged envelopes. */
    public function deleteForFamily(string $familyId): void;

    public function start(string $familyId, string $userId, int $keyVersion, CarbonInterface $expiresAt): FamilyKeyRotation;

    /**
     * Move the deadline of a rotation that has not expired yet to $ttlMinutes from now; false if it
     * already has (or is gone). Expiry is judged after the row is locked, never from an earlier clock.
     */
    public function extend(FamilyKeyRotation $rotation, int $ttlMinutes): bool;

    /** Drop the rotation and everything staged for it; false if it was already gone. */
    public function deleteRotation(FamilyKeyRotation $rotation): bool;

    /**
     * Every envelope of the family's live data, in a stable order: the family name, its wallets,
     * the live transactions of those wallets, and the latest snapshot of each wallet.
     *
     * @return list<array{table: string, record_id: string, field: string, scope: string, revision: int, envelope: string}>
     */
    public function manifest(string $familyId): array;

    /**
     * Stage re-sealed envelopes, replacing what was staged before for the same field.
     *
     * @param  list<array{table: string, record_id: string, field: string, revision: int, envelope: string}>  $records
     */
    public function stage(FamilyKeyRotation $rotation, array $records): void;

    /**
     * The staged envelopes, keyed by "table|record_id|field".
     *
     * @return array<string, array{revision: int, envelope: string}>
     */
    public function staged(FamilyKeyRotation $rotation): array;
}
