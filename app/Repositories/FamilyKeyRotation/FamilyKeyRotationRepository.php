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
    /** The family's rotation that has not expired yet, if any. */
    public function findActive(string $familyId): ?FamilyKeyRotation;

    /** Forget an expired rotation of the family and its staged envelopes (expired = aborted). */
    public function deleteExpired(string $familyId): void;

    public function start(string $familyId, string $userId, int $keyVersion, CarbonInterface $expiresAt): FamilyKeyRotation;

    public function extend(FamilyKeyRotation $rotation, CarbonInterface $expiresAt): void;

    /** Drop the rotation and everything staged for it. */
    public function deleteRotation(FamilyKeyRotation $rotation): void;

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
