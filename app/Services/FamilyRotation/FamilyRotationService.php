<?php

namespace App\Services\FamilyRotation;

use App\Exceptions\FamilyException;
use App\Exceptions\FamilyRotationException;
use App\Exceptions\RecipientKeyChangedException;
use App\Exceptions\RevisionConflictException;
use App\Models\FamilyKeyRotation;
use LaravelEasyRepository\BaseService;

/**
 * Family key rotation that re-seals the family's live data to the new key (docs/encryption.md §9):
 * start, fetch the manifest, stage re-sealed envelopes, commit (or abort). While a rotation is in
 * progress the family's data is locked for writing.
 */
interface FamilyRotationService extends BaseService
{
    /**
     * Open a rotation to $keyVersion (stored key_version + 1) and lock the family's data.
     *
     * @throws FamilyException
     * @throws FamilyRotationException 409 when one is already in progress
     * @throws RevisionConflictException when $keyVersion is not stored + 1
     */
    public function start(string $familyId, string $userId, int $keyVersion): FamilyKeyRotation;

    /**
     * One page of the envelopes to re-seal, for the admin who started the rotation.
     *
     * @return array{data: list<array{table: string, record_id: string, field: string, scope: string, revision: int, envelope: string}>, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     *
     * @throws FamilyRotationException
     */
    public function records(string $familyId, string $userId, int $page, int $perPage): array;

    /**
     * Stage re-sealed envelopes, each for its record's stored revision + 1.
     *
     * @param  string  $rotationId  The rotation this batch was made for; 409 when another one is in progress.
     * @param  list<array{table: string, record_id: string, field: string, revision: int, envelope: string}>  $records
     *
     * @throws FamilyRotationException
     */
    public function stage(string $familyId, string $userId, string $rotationId, array $records): int;

    /**
     * Apply every staged envelope and replace the family key, all at once.
     *
     * @param  string  $rotationId  The rotation this commit was made for; 409 when another one is in progress.
     * @param  array<int, array{user_id: string, wrapped_private_key: string, recipient_public_key: string}>  $memberKeys
     * @param  bool  $changesSecret  The secret wrap and KEK are a new Family Secret Key's, for the stored
     *                               secret_generation + 1. False carries the current secret over.
     *
     * @throws FamilyException
     * @throws FamilyRotationException
     * @throws RecipientKeyChangedException
     * @throws RevisionConflictException
     */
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
    ): void;

    /**
     * Drop the family's rotation and what was staged for it. 404 when none is in progress, also when a
     * commit got there first.
     *
     * @throws FamilyRotationException
     */
    public function abort(string $familyId, ?string $userId = null): void;

    /**
     * Drop the family's rotation, if any, for a membership change (revoke, leave) that must never wait
     * for one: otherwise an admin could keep starting rotations to stall it. Call it inside the
     * change's transaction; the family key row stays locked for update until it ends, so no rotation
     * can start or commit before the change lands.
     */
    public function supersede(string $familyId): void;

    /**
     * Refuse a write to the family's data while a rotation is in progress (423). With $keyVersion,
     * the write's envelopes were sealed to that family key version and it must be the stored one
     * (409 otherwise). Call it inside the write's transaction: the family key row stays locked (share
     * mode with $keyVersion, for update without) until it ends, so a rotation cannot start or commit
     * between this check and the write.
     *
     * @throws FamilyRotationException
     */
    public function assertWritable(string $familyId, ?int $keyVersion = null): void;
}
