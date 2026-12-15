<?php

namespace App\Services\Family;

use App\Exceptions\FamilyException;
use App\Exceptions\RecipientKeyChangedException;
use App\Exceptions\RevisionConflictException;
use App\Models\FamilyMember;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use LaravelEasyRepository\BaseService;

/**
 * Zero-Knowledge family sharing: the family keypair is generated client-side
 * by the owner. Each member gets their own copy of the family private key,
 * wrapped (client-side) to their own public key — there is no shared
 * "family secret key" transmitted to or verified by the server.
 * See docs/encryption.md.
 */
interface FamilyService extends BaseService
{
    /**
     * @param  string  $id  Client-generated family id (part of every family envelope context).
     * @param  string  $name  Envelope v3 to the new family public key, context (families, id, name, id, 1).
     * @param  string  $publicKey  Base64 public key (plaintext by definition).
     * @param  string  $wrappedPrivateKey  Envelope v3 of the family private key to the owner's own public
     *                                     key, context (family_member_keys, owner id, wrapped_private_key, id, 1).
     * @param  string|null  $secretWrappedPrivateKey  Family Secret Key wrap of the private key (docs/encryption.md §9.2),
     *                                                with $secretKek; both or neither.
     *
     * @throws FamilyException
     */
    public function createFamily(
        string $token,
        string $id,
        string $name,
        string $publicKey,
        string $wrappedPrivateKey,
        ?string $secretWrappedPrivateKey = null,
        ?string $secretKek = null,
    ): array;

    public function getMember(string $id, int $perPage = 10): AnonymousResourceCollection;

    public function getAdmin(string $id, int $perPage = 10): AnonymousResourceCollection;

    public function isHasAccess(string $id, string $token): bool;

    public function isHasAdminAccess(string $id, string $token): bool;

    /**
     * Set the caller's sealed name in the family; $revision must be the stored one + 1.
     *
     * @throws RevisionConflictException
     */
    public function updateDisplayName(string $familyId, string $userId, string $displayName, int $revision): void;

    /**
     * Replace the name envelope; $revision must be the stored revision + 1.
     *
     * @throws FamilyException
     * @throws RevisionConflictException
     */
    public function updateFamily(string $familyId, string $name, int $revision): void;

    /**
     * @throws FamilyException
     */
    /**
     * @param  array{id: string, totp_seed: string, unseal_key: string, sealed_preview: string}|null  $timeBased  Makes it a
     *                                                                                                            time-based invitation (docs/encryption.md §9.3).
     *
     * @throws FamilyException
     */
    public function inviteMember(string $familyId, string $token, ?array $timeBased = null): array;

    /**
     * The sealed preview of a live time-based invitation, or null.
     *
     * @return array{id: string, family: string, sealed_preview: string, member_count: int, expires_at: string|null}|null
     */
    public function getInvitationPreview(string $invitationId): ?array;

    /**
     * Join a family. The membership is created immediately, but the family
     * private key is not available until an admin wraps it for this member
     * (see getPendingMembers/grantMemberKey), or the member opens it with the
     * Family Secret Key and stores their own wrap.
     *
     * @param  array{invitation_id?: mixed, family_id?: mixed, code?: mixed}  $input
     *
     * @throws FamilyException
     */
    public function responseInvitation(array $input, string $token): array;

    /**
     * The family a valid, unexpired invitation in $input leads to, or null. Reads only: it lets the
     * write lock answer for the family without telling a caller with no invitation anything.
     *
     * @param  array{invitation_id?: mixed, family_id?: mixed, code?: mixed}  $input
     */
    public function invitationFamily(array $input): ?string;

    /**
     * Family members awaiting a wrapped copy of the family private key, with
     * their public key so the admin's client can wrap it for them.
     */
    public function getPendingMembers(string $familyId): Collection;

    /**
     * Upload a wrapped family private key for a specific member (admin action,
     * performed by the admin's client after fetching getPendingMembers).
     * $recipientPublicKey is the member public key the wrap was sealed to; a grant
     * for a key the member has since replaced is refused.
     *
     * @throws FamilyException
     */
    public function grantMemberKey(string $familyId, string $userId, string $wrappedPrivateKey, int $keyVersion, string $recipientPublicKey, string $token): void;

    /**
     * Fetch the current user's own wrapped family private key.
     *
     * @throws FamilyException
     */
    public function getMyMemberKey(string $familyId, string $token): array;

    /**
     * The Family Secret Key wrap of the current family private key, or null when the family has no
     * Family Secret Key. Audited.
     *
     * @return array{public_key: string, key_version: int, secret_generation: int, secret_wrapped_private_key: string}|null
     */
    public function getSecretWrap(string $familyId, string $userId): ?array;

    /**
     * A pending member stores a wrap of the family key (opened with the Family Secret Key) to their
     * own public key.
     *
     * @throws FamilyException
     * @throws RecipientKeyChangedException
     * @throws RevisionConflictException
     */
    public function selfGrantKey(string $familyId, string $userId, string $wrappedPrivateKey, int $keyVersion, string $recipientPublicKey): void;

    /**
     * Set or replace the Family Secret Key.
     *
     * @throws FamilyException
     * @throws RevisionConflictException
     */
    public function changeSecretKey(string $familyId, string $userId, string $secretWrappedPrivateKey, string $secretKek, int $keyVersion, int $secretGeneration): void;

    /**
     * Replace the family keypair (new public key + freshly wrapped private key for each remaining
     * member). Called by the rotation commit only, once the family's data is re-sealed to the new
     * key (FamilyRotationService, docs/encryption.md §9).
     *
     * @param  int  $keyVersion  The stored key_version + 1, which every wrapped key was sealed for.
     * @param  array<int, array{user_id: string, wrapped_private_key: string, recipient_public_key: string}>  $memberKeys
     * @param  bool  $changesSecret  The secret wrap and KEK are a new Family Secret Key's, for the stored
     *                               secret_generation + 1. False carries the current secret over.
     *
     * @throws FamilyException
     * @throws RecipientKeyChangedException
     * @throws RevisionConflictException
     */
    public function replaceFamilyKey(
        string $familyId,
        string $publicKey,
        int $keyVersion,
        array $memberKeys,
        ?string $secretWrappedPrivateKey = null,
        ?string $secretKek = null,
        ?int $secretGeneration = null,
        bool $changesSecret = false,
    ): void;

    public function grantAdmin(string $familyId, string $userId, string $token): void;

    /**
     * @throws FamilyException
     */
    public function revokeMember(string $familyId, string $userId, string $token): void;

    /**
     * @throws FamilyException
     */
    public function revokeAdmin(string $familyId, string $userId, string $token): void;

    /**
     * @throws FamilyException
     */
    public function leave(string $familyId, string $token);

    public function getFamilyUserInfo(string $userId): ?FamilyMember;

    /**
     * @throws FamilyException
     */
    public function getFamilySummary(string $familyId): array;
}
