<?php

namespace App\Services\Family;

use App\Enums\FamilyMemberStatus;
use App\Enums\RedisKey;
use App\Enums\RoleFamily;
use App\Exceptions\FamilyConflictException;
use App\Exceptions\FamilyException;
use App\Exceptions\RecipientKeyChangedException;
use App\Exceptions\RevisionConflictException;
use App\Helpers\InviteTotp;
use App\Helpers\OtpAttempts;
use App\Http\Resources\Models\FamilyMemberResource;
use App\Models\Family;
use App\Models\FamilyAuditLog;
use App\Models\FamilyKey;
use App\Models\FamilyMember;
use App\Models\UserKey;
use App\Repositories\Family\FamilyRepository;
use App\Repositories\FamilyKey\FamilyKeyRepository;
use App\Repositories\FamilyMember\FamilyMemberRepository;
use App\Repositories\FamilyMemberKey\FamilyMemberKeyRepository;
use App\Repositories\Redis\RedisRepository;
use App\Repositories\S3\S3Repository;
use App\Repositories\User\UserRepository;
use App\Repositories\WalletAccess\WalletAccessRepository;
use App\Services\FamilyRotation\FamilyRotationService;
use Carbon\CarbonInterface;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LaravelEasyRepository\Service;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Ramsey\Uuid\Uuid;
use Throwable;

class FamilyServiceImplement extends Service implements FamilyService
{
    /** Lifetime of a family invitation, in seconds. */
    public const INVITATION_TTL = 300;

    /**
     * don't change $this->mainRepository variable name
     * because used in extends service class
     */
    protected FamilyRepository $mainRepository;

    protected FamilyMemberRepository $familyMemberRepository;

    protected FamilyKeyRepository $familyKeyRepository;

    protected FamilyMemberKeyRepository $familyMemberKeyRepository;

    protected S3Repository $s3Repository;

    protected UserRepository $userRepository;

    protected RedisRepository $redisRepository;

    protected WalletAccessRepository $walletAccessRepository;

    public function __construct(
        FamilyRepository $mainRepository,
        FamilyMemberRepository $familyMemberRepository,
        FamilyKeyRepository $familyKeyRepository,
        FamilyMemberKeyRepository $familyMemberKeyRepository,
        S3Repository $s3Repository,
        UserRepository $userRepository,
        RedisRepository $redisRepository,
        WalletAccessRepository $walletAccessRepository
    ) {
        $this->walletAccessRepository = $walletAccessRepository;
        $this->mainRepository = $mainRepository;
        $this->familyMemberRepository = $familyMemberRepository;
        $this->familyKeyRepository = $familyKeyRepository;
        $this->familyMemberKeyRepository = $familyMemberKeyRepository;
        $this->s3Repository = $s3Repository;
        $this->userRepository = $userRepository;
        $this->redisRepository = $redisRepository;
    }

    /**
     * Create a new Family. The client has already generated the family
     * keypair and wrapped the private key to its own public key.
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
    ): array {
        $user = JWTAuth::setToken($token)->user();

        if ($user == null) {
            throw new FamilyException('User not found');
        }

        // The caller runs this in a transaction; holding the user row until it commits makes two
        // concurrent creates (or a create and a join) check "one active family" one after the other.
        $this->lockUser($user->id);

        $isExist = $this->familyMemberRepository->isAlreadyFamily($user->id);
        if ($isExist) {
            throw new FamilyException('You cannot create more than one family.');
        }

        $families = $this->mainRepository->create([
            'id' => $id,
            'name' => $name,
            'created_by' => $user->id,
        ]);

        $familyMember = $this->familyMemberRepository->create([
            'user' => $user->id,
            'family' => $families->id,
            'role' => RoleFamily::Owner,
        ]);

        $hasSecret = $secretWrappedPrivateKey !== null && $secretKek !== null;

        $familyKey = $this->familyKeyRepository->create([
            'family' => $families->id,
            'public_key' => $publicKey,
            'secret_wrapped_private_key' => $hasSecret ? $secretWrappedPrivateKey : null,
            'secret_kek' => $hasSecret ? $secretKek : null,
            'secret_generation' => $hasSecret ? 1 : 0,
        ]);

        $this->familyMemberKeyRepository->upsertMemberKey($families->id, $user->id, $wrappedPrivateKey);

        return [
            'id' => $families->id,
            'name' => $name,
            'revision' => 1,
            'role' => $familyMember->role,
            'public_key' => $familyKey->public_key,
            'key_version' => 1,
            'wrapped_private_key' => $wrappedPrivateKey,
            'has_secret_key' => $hasSecret,
            'secret_generation' => $hasSecret ? 1 : 0,
        ];
    }

    public function getMember(string $id, int $perPage = 10): AnonymousResourceCollection
    {
        $paginator = $this->familyMemberRepository->getFamilyMemberPaging($id, $perPage);

        return FamilyMemberResource::collection($paginator);
    }

    public function isHasAccess(string $id, string $token): bool
    {
        $user = JWTAuth::setToken($token)->user();

        if ($user == null) {
            return false;
        }

        return $this->familyMemberRepository->isHasAccess($user->id, $id);
    }

    public function isHasAdminAccess(string $id, string $token): bool
    {
        $user = JWTAuth::setToken($token)->user();

        if ($user == null) {
            return false;
        }

        return $this->familyMemberRepository->isHasAdmin($user->id, $id);
    }

    public function getAdmin(string $id, int $perPage = 10): AnonymousResourceCollection
    {
        $paginator = $this->familyMemberRepository->getFamilyAdminPaging($id, $perPage);

        return FamilyMemberResource::collection($paginator);
    }

    /**
     * Update a family's name. $name is client ciphertext (encrypted to the
     * family public key), stored as-is.
     *
     * @throws FamilyException
     */
    public function updateFamily(string $familyId, string $name, int $revision): void
    {
        $familyKey = $this->familyKeyRepository->getFamilyKey($familyId);

        if ($familyKey == null) {
            throw new FamilyException('Family Key not found');
        }

        // Conditional on the old revision, so two admins renaming at once cannot both win.
        $affected = Family::whereKey($familyId)
            ->where('revision', $revision - 1)
            ->update(['name' => $name, 'revision' => $revision]);

        if ($affected === 0) {
            throw new RevisionConflictException((int) Family::whereKey($familyId)->value('revision'));
        }
    }

    /**
     * @throws FamilyException
     */
    public function inviteMember(string $familyId, string $token, ?array $timeBased = null): array
    {
        $admin = JWTAuth::setToken($token)->user();

        if ($admin == null) {
            throw new FamilyException('Admin not recognized');
        }

        // The route runs this under the family key lock (family.writable) that revoke, leave and admin
        // revoke also take: an admin removed or demoted after the route check is seen here.
        if (! $this->familyMemberRepository->isHasAdmin($admin->id, $familyId)) {
            throw new FamilyException('You not have permission access on family!', 403);
        }

        // One lifetime for everything: what the client is told, the Redis TTL, and the check on join.
        $expired = now()->addSeconds(self::INVITATION_TTL);

        $familyInvitation = [
            // A time-based invitation brings its own id: the client sealed the preview for it.
            'id' => $timeBased['id'] ?? Uuid::uuid4()->toString(),
            'family' => $familyId,
            'inviter_id' => $admin->id,
            'expires_at' => $expired->getTimestamp(),
        ];

        // A time-based invitation (docs/encryption.md §9.3): joining needs a current code, and the
        // joiner is handed unseal_key, which opens the Family Secret Key sealed in the QR.
        if ($timeBased !== null) {
            $familyInvitation += [
                'totp_seed' => $timeBased['totp_seed'],
                'unseal_key' => $timeBased['unseal_key'],
                'sealed_preview' => $timeBased['sealed_preview'],
            ];
        }

        $idKey = RedisKey::FamilyInvitationId->value.":{$familyInvitation['id']}";
        $invitationKey = RedisKey::FamilyInvitation->value.":{$familyId}";
        $payload = json_encode($familyInvitation);

        // One script, so the id index and the invitation are published together or not at all. The
        // index is taken only if free: a client-chosen id must never point another family's
        // invitation (and the QR that carries its id) at this family. The invitation it replaces, and
        // how long that one had left, come back so a failed publication can put it back.
        $published = $this->redisRepository->evalRedis(
            <<<'LUA'
                -- Every step that can fail (reads, the generation bump) runs before the id and the
                -- payload are written: a failure stops the script with nothing taken.
                local previous = redis.call('GET', KEYS[2])
                local previousTtl = redis.call('PTTL', KEYS[2])
                if redis.call('EXISTS', KEYS[1]) == 1 then
                    return {0}
                end
                -- A new issuance supersedes every invitation taken before it: none is put back.
                redis.call('INCR', KEYS[3])
                redis.call('SET', KEYS[1], ARGV[1], 'EX', ARGV[3])
                local stored = redis.pcall('SET', KEYS[2], ARGV[2], 'EX', ARGV[3])
                if type(stored) == 'table' and stored.err then
                    redis.call('DEL', KEYS[1])
                    return redis.error_reply(stored.err)
                end
                return {1, previous or '', previousTtl}
                LUA,
            [$idKey, $invitationKey, $this->invitationGenerationKey($familyId)],
            [$familyId, $payload, self::INVITATION_TTL],
        );

        if ((int) ($published[0] ?? 0) !== 1) {
            throw new FamilyConflictException('This invitation id is already in use', ['reason' => 'invitation_id_taken']);
        }

        $previous = (string) ($published[1] ?? '');
        $previousExpiresAtMs = (int) floor(microtime(true) * 1000) + max(0, (int) ($published[2] ?? 0));

        // The caller is told it failed, so nothing of this attempt stays live: a retry with the same id
        // must not hit invitation_id_taken, and the invitation this one replaced is live again for what
        // it had left. Only while this one is still the current invitation: a newer one, or a
        // departure's cancellation, is never undone.
        $withdraw = function () use ($invitationKey, $payload, $idKey, $familyId, $previous, $previousExpiresAtMs): void {
            $this->redisRepository->evalRedis(
                <<<'LUA'
                    if redis.call('GET', KEYS[1]) == ARGV[1] then
                        local ttl = tonumber(ARGV[4]) - tonumber(ARGV[5])
                        if ARGV[3] ~= '' and ttl > 0 then
                            redis.call('SET', KEYS[1], ARGV[3], 'PX', ttl)
                        else
                            redis.call('DEL', KEYS[1])
                        end
                    end
                    if redis.call('GET', KEYS[2]) == ARGV[2] then
                        redis.call('DEL', KEYS[2])
                    end
                    return 1
                    LUA,
                [$invitationKey, $idKey],
                [$payload, $familyId, $previous, $previousExpiresAtMs, (int) floor(microtime(true) * 1000)],
            );
        };

        try {
            if ($timeBased !== null) {
                $this->indexJoinCodes($familyId, $familyInvitation['id'], base64_decode($timeBased['totp_seed'], true), $expired->getTimestamp());
            }

            FamilyAuditLog::record($familyId, FamilyAuditLog::INVITED, $admin->id, null, ['time_based' => $timeBased !== null]);
        } catch (Throwable $e) {
            $withdraw();

            throw $e;
        }

        // The same if the surrounding transaction (family.writable) rolls back afterwards: the audit
        // row is gone, so the invitation must not stay redeemable either.
        $this->onRollBack($withdraw);

        return [
            'id' => $familyInvitation['id'],
            'family' => $familyInvitation['family'],
            'inviter_id' => $familyInvitation['inviter_id'],
            'time_based' => $timeBased !== null,
            'expired_at_datetime' => $expired->copy()->setTimezone('Asia/Jakarta')->toIso8601String(),
            'expired_at_timestamp' => $expired->getTimestamp(),
        ];
    }

    /**
     * Lets a code typed on its own find its invitation: every code the invitation will show, from
     * now to its expiry (plus the skew either side), maps to it. A code another live invitation
     * already holds is left to that one (SET NX); this invitation still accepts it with its id.
     */
    private function indexJoinCodes(string $familyId, string $invitationId, string $seed, int $expiresAt): void
    {
        $keys = [];
        $last = InviteTotp::step($expiresAt) + InviteTotp::SKEW;

        for ($step = InviteTotp::step(now()->getTimestamp()) - InviteTotp::SKEW; $step <= $last; $step++) {
            $keys[] = RedisKey::FamilyInviteCode->value.':'.InviteTotp::code($seed, $step);
        }

        $this->redisRepository->evalRedis(
            "for i = 1, #KEYS do redis.call('SET', KEYS[i], ARGV[1], 'EX', ARGV[2], 'NX') end return #KEYS",
            array_values(array_unique($keys)),
            ["{$familyId}|{$invitationId}", self::INVITATION_TTL],
        );
    }

    public function getInvitationPreview(string $invitationId): ?array
    {
        $invitation = $this->findInvitation(['invitation_id' => $invitationId]);

        if ($invitation === null || ! isset($invitation['payload']['sealed_preview'])) {
            return null;
        }

        $payload = $invitation['payload'];
        $expiresAt = Carbon::createFromTimestamp((int) $payload['expires_at']);

        return [
            'id' => $payload['id'],
            'family' => $payload['family'],
            'sealed_preview' => $payload['sealed_preview'],
            'member_count' => $this->familyMemberRepository->countActive($payload['family']),
            'expires_at' => $this->isoTime($expiresAt),
        ];
    }

    /**
     * The stored invitation a join request points to: by invitation_id and family_id (the first
     * invitations), by invitation_id alone (the QR), or by a code alone (typed). Null when it
     * leads nowhere. Only the invitation's id is checked here, not its code.
     *
     * @param  array{invitation_id?: mixed, family_id?: mixed, code?: mixed}  $input
     * @return array{key: string, raw: string, payload: array<string, mixed>}|null
     */
    private function findInvitation(array $input): ?array
    {
        $invitationId = is_string($input['invitation_id'] ?? null) && $input['invitation_id'] !== '' ? $input['invitation_id'] : null;
        $familyId = is_string($input['family_id'] ?? null) && $input['family_id'] !== '' ? $input['family_id'] : null;

        if ($invitationId === null && ($code = InviteTotp::normalize($input['code'] ?? null)) !== null) {
            $target = $this->redisRepository->getRedis(RedisKey::FamilyInviteCode->value.":{$code}");
            [$familyId, $invitationId] = array_pad(explode('|', (string) $target, 2), 2, null);
        }

        if ($invitationId === null) {
            return null;
        }

        $familyId ??= $this->redisRepository->getRedis(RedisKey::FamilyInvitationId->value.":{$invitationId}");

        if (! is_string($familyId) || $familyId === '') {
            return null;
        }

        $key = RedisKey::FamilyInvitation->value.":{$familyId}";
        $raw = $this->redisRepository->getRedis($key);
        $payload = json_decode((string) $raw, true);

        if (! is_array($payload) || ! hash_equals((string) ($payload['id'] ?? ''), $invitationId)) {
            return null;
        }

        return ['key' => $key, 'raw' => (string) $raw, 'payload' => $payload];
    }

    /**
     * Join a family. Membership is granted immediately; the family private
     * key is not — an admin must wrap it for this member first (see
     * getPendingMembers/grantMemberKey). The client should poll getMyMemberKey.
     *
     * A former member of this family gets the old row back, without the admin
     * role, wallet accesses or family key held before.
     *
     * @throws FamilyException
     */
    public function responseInvitation(array $input, string $token): array
    {
        $user = JWTAuth::setToken($token)->user();

        if ($user == null) {
            throw new FamilyException('User not found');
        }

        $invitation = $this->findInvitation($input);

        if ($invitation === null) {
            // Kept from the first invitations: a family with a live invitation and a wrong id.
            $familyId = $input['family_id'] ?? null;
            $hasLiveInvitation = is_string($familyId) && $familyId !== ''
                && $this->redisRepository->getRedis(RedisKey::FamilyInvitation->value.":{$familyId}") !== null;

            throw new FamilyException($hasLiveInvitation ? 'Family invitation not valid' : 'Family invitation not found');
        }

        $familyId = (string) $invitation['payload']['family'];

        // Every check of the code in this request uses this one moment, so a step boundary passing
        // between two checks can never make them disagree.
        $now = now()->getTimestamp();

        return DB::transaction(function () use ($user, $invitation, $familyId, $input, $now) {
            $this->assertJoinable($invitation, $familyId, $input['code'] ?? null, $now);

            // Held until the membership is written: see createFamily.
            $this->lockUser($user->id);

            if ($this->familyMemberRepository->isHasAccess($user->id, $familyId)) {
                throw new FamilyException('You already join this family');
            }

            if ($this->familyMemberRepository->isAlreadyFamily($user->id)) {
                throw new FamilyException('You only can join one family');
            }

            return $this->joinWithInvitation($user->id, $invitation, $familyId, $input['code'] ?? null, $now);
        });
    }

    /**
     * @param  array{key: string, raw: string, payload: array<string, mixed>}  $invitation
     *
     * @throws FamilyException
     */
    private function joinWithInvitation(string $userId, array $invitation, string $familyId, mixed $code, int $now): array
    {
        ['key' => $invitationKey, 'raw' => $storedInvitation, 'payload' => $familyInvitation] = $invitation;

        // Redis expires the key at the same moment; this only covers its clock drifting from ours.
        if (isset($familyInvitation['expires_at']) && $now >= (int) $familyInvitation['expires_at']) {
            throw new FamilyException('Family invitation not found');
        }

        $timeBased = isset($familyInvitation['totp_seed']);

        if ($this->familyMemberRepository->isHasJoinedBefore($userId, $familyId)) {
            // Memberships ended by older code may still hold these.
            $this->removeFamilyAccess($userId, $familyId);
            $this->familyMemberRepository->grantAccess($userId, $familyId);
        } else {
            $this->familyMemberRepository->create([
                'user' => $userId,
                'family' => $familyId,
                'role' => RoleFamily::Member,
            ]);
        }

        $familyKey = $this->familyKeyRepository->getFamilyKey($familyId);
        $memberKey = $this->familyMemberKeyRepository->getMemberKey($familyId, $userId);
        $role = $this->familyMemberRepository->getRole($userId, $familyId);

        FamilyAuditLog::record($familyId, FamilyAuditLog::JOINED, $userId, $userId, [
            'invited_by' => $familyInvitation['inviter_id'] ?? null,
        ]);

        // Read under the family key lock (assertJoinable), which departures also take: a restore below
        // is refused if a departure cancelled the family's invitation after this point.
        $generation = $this->invitationGeneration($familyId);

        // Claimed last, once every write above has succeeded in this (still open) transaction: a
        // failure before here rolls the membership back and leaves the invitation for a retry. An
        // invitation admits one person: the claim is an atomic compare-and-delete of the invitation
        // validated above, so of two concurrent joins only one wins (the other throws and rolls
        // back), and a newer invitation stored in the meantime is left for its own recipient.
        $claimed = $timeBased
            ? $this->claimWithCode($invitationKey, $storedInvitation, (string) $familyInvitation['totp_seed'], $code, $now)
            : $this->redisRepository->claimRedis($invitationKey, $storedInvitation);

        // Wrong guesses made before this claim: a restored invitation keeps counting from there.
        $failures = is_int($claimed) ? $claimed : 0;

        if ($claimed === false) {
            throw new FamilyException('Family invitation not found');
        }

        $idKey = RedisKey::FamilyInvitationId->value.":{$familyInvitation['id']}";

        // Registered first, right after the claim, so nothing that follows can fail before it is in
        // place. Nothing in the database is kept if the transaction rolls back after this point (here
        // or in the route's): the invitation is then given back for a retry, unless a newer one took
        // its place or a departure cancelled it since. Only once the database says the join did not
        // happen: a commit whose outcome is unknown (a lost connection) also runs rollback callbacks.
        $this->onRollBack(function () use ($invitationKey, $storedInvitation, $idKey, $familyId, $familyInvitation, $generation, $userId, $failures) {
            if ($this->membershipIsActive($userId, $familyId) === false) {
                $this->restoreInvitation($invitationKey, $storedInvitation, $idKey, $familyId, (int) ($familyInvitation['expires_at'] ?? 0), $generation, $failures);
            }
        });

        // The id stays reserved for this family until the join commits, so no other family can take
        // it while a rollback could still bring the invitation back. Released after the commit: a
        // failure there cannot touch the database outcome.
        // Never fails the committed join (its response carries the unseal key): a release that fails
        // is reported, and the reservation then simply expires with its TTL.
        $this->onCommit(function () use ($idKey, $familyId) {
            try {
                $this->redisRepository->claimRedis($idKey, $familyId);
            } catch (Throwable $e) {
                report($e);
            }
        });

        return [
            'id' => $familyInvitation['id'],
            'family' => $familyInvitation['family'],
            'role' => $role,
            'public_key' => $familyKey?->public_key,
            'key_version' => $familyKey?->key_version,
            'key_status' => $memberKey ? 'granted' : 'pending',
            'has_secret_key' => (bool) $familyKey?->hasSecretKey(),
        ] + ($timeBased ? ['unseal_key' => $familyInvitation['unseal_key']] : []);
    }

    /**
     * Checks the join code of a time-based invitation, then the rotation gate, before anything else
     * about the caller or the family is answered: a wrong code always takes one of the invitation's
     * attempt slots (claimWithCode), whatever the caller's membership, so the status of a request
     * never tells a guess apart without spending the attempt budget.
     *
     * @param  array{key: string, raw: string, payload: array<string, mixed>}  $invitation
     *
     * @throws FamilyException
     */
    private function assertJoinable(array $invitation, string $familyId, mixed $code, int $now): void
    {
        ['key' => $invitationKey, 'raw' => $storedInvitation, 'payload' => $familyInvitation] = $invitation;

        if (isset($familyInvitation['totp_seed'])) {
            $normalized = InviteTotp::normalize($code);

            if ($normalized === null) {
                throw new FamilyException('A join code is required for this invitation');
            }

            // An attempt is taken before the code is compared, whoever asks and however many ask at
            // once: no answer that depends on the code (a 423 below, a membership refusal) is given
            // past the invitation's budget. A right code hands its slot back; the claim takes one again.
            $slot = OtpAttempts::reserve($this->redisRepository, $invitationKey, $storedInvitation);

            if ($slot === OtpAttempts::BURNED) {
                throw new FamilyException('Too many invalid join codes, ask for a new invitation');
            }

            if ($slot === OtpAttempts::STALE) {
                throw new FamilyException('Family invitation not found');
            }

            if (! InviteTotp::verify((string) base64_decode((string) $familyInvitation['totp_seed'], true), $normalized, $now)) {
                $this->refuseWrongCode($invitationKey, $storedInvitation, $slot);
            }

            OtpAttempts::release($this->redisRepository, $invitationKey, $storedInvitation);
        }

        // The rotation gate, under the family key lock, on every join that can succeed: the route's
        // own check may have been skipped for a code that only became valid after it ran.
        app(FamilyRotationService::class)->assertWritable($familyId);
    }

    /**
     * Claims a time-based invitation for a current code. Every guess first takes one of the
     * invitation's OtpAttempts slots, so at most OtpAttempts::MAX_FAILURES codes are ever checked
     * against it; a wrong code in the last slot burns the invitation.
     *
     * @throws FamilyException
     */
    /**
     * Claim a time-based invitation with a code checked at $now. Returns the number of wrong guesses
     * counted before this right one (0..MAX_FAILURES-1), or false when the invitation changed meanwhile.
     */
    private function claimWithCode(string $invitationKey, string $storedInvitation, string $seed, mixed $code, int $now): int|false
    {
        $code = InviteTotp::normalize($code);

        if ($code === null) {
            throw new FamilyException('A join code is required for this invitation');
        }

        $slot = OtpAttempts::reserve($this->redisRepository, $invitationKey, $storedInvitation);

        if ($slot === OtpAttempts::BURNED) {
            throw new FamilyException('Too many invalid join codes, ask for a new invitation');
        }

        if ($slot === OtpAttempts::STALE) {
            return false;
        }

        if (! InviteTotp::verify((string) base64_decode($seed, true), $code, $now)) {
            $this->refuseWrongCode($invitationKey, $storedInvitation, $slot);
        }

        // Read in the same script that consumes the invitation: the attempt counter also holds slots
        // of guesses still in flight (some of them right), so only completed wrong guesses are kept.
        $consumed = $this->redisRepository->evalRedis(
            <<<'LUA'
                if redis.call('GET', KEYS[1]) ~= ARGV[1] then return -1 end
                local failures = tonumber(redis.call('GET', KEYS[4]) or '0')
                redis.call('DEL', KEYS[1], KEYS[2], KEYS[3], KEYS[4])
                return failures
                LUA,
            [
                $invitationKey,
                OtpAttempts::key($invitationKey, $storedInvitation, OtpAttempts::KIND_OTP),
                OtpAttempts::key($invitationKey, $storedInvitation, OtpAttempts::KIND_PIN),
                $this->wrongCodesKey($invitationKey, $storedInvitation),
            ],
            [$storedInvitation],
        );

        return (int) $consumed >= 0 ? (int) $consumed : false;
    }

    /**
     * A reserved guess turned out wrong. In one script: it keeps its attempt slot (OtpAttempts),
     * burns the invitation if it held the last slot, else is counted as a completed wrong guess,
     * which a rolled-back join's restore puts back. If a join consumed the invitation in between,
     * nothing is counted and the guess is told the invitation is gone.
     *
     * @throws FamilyException always
     */
    private function refuseWrongCode(string $invitationKey, string $storedInvitation, int $slot): never
    {
        $result = (int) $this->redisRepository->evalRedis(
            <<<'LUA'
                if redis.call('GET', KEYS[1]) ~= ARGV[1] then return -1 end
                if tonumber(ARGV[2]) >= tonumber(ARGV[3]) then
                    redis.call('DEL', KEYS[1], KEYS[2], KEYS[3])
                    return 1
                end
                redis.call('INCR', KEYS[3])
                redis.call('EXPIRE', KEYS[3], ARGV[4])
                return 0
                LUA,
            [$invitationKey, OtpAttempts::key($invitationKey, $storedInvitation), $this->wrongCodesKey($invitationKey, $storedInvitation)],
            [$storedInvitation, $slot, OtpAttempts::MAX_FAILURES, OtpAttempts::TTL],
        );

        throw new FamilyException(match ($result) {
            1 => 'Too many invalid join codes, ask for a new invitation',
            -1 => 'Family invitation not found',
            default => 'Join code not valid',
        });
    }

    private function wrongCodesKey(string $invitationKey, string $storedInvitation): string
    {
        return OtpAttempts::key($invitationKey, $storedInvitation, 'wrong');
    }

    public function invitationFamily(array $input): ?string
    {
        $payload = $this->findInvitation($input)['payload'] ?? null;

        // A time-based invitation never names its family here: telling a request anything that
        // depends on its code (a 423, a deadline) would compare the code without spending one of the
        // invitation's attempts. The join itself reserves an attempt first, then checks the code, then
        // the rotation (assertJoinable).
        if (isset($payload['totp_seed'])) {
            return null;
        }

        $family = $payload['family'] ?? null;

        return is_string($family) ? $family : null;
    }

    public function getPendingMembers(string $familyId): Collection
    {
        return $this->familyMemberKeyRepository->getPendingMembers($familyId);
    }

    /**
     * @throws FamilyException
     */
    public function grantMemberKey(string $familyId, string $userId, string $wrappedPrivateKey, int $keyVersion, string $recipientPublicKey, string $token): void
    {
        $admin = JWTAuth::setToken($token)->user();

        if ($admin == null) {
            throw new FamilyException('Admin not recognized');
        }

        $isMember = $this->familyMemberRepository->isHasAccess($userId, $familyId);

        if (! $isMember) {
            throw new FamilyException('User is not a member of this family');
        }

        // The wrap was sealed for $keyVersion. The family key row stays locked while the wrap is
        // written, so a rotation (which updates that row, then replaces every member key) runs
        // wholly before or wholly after: a wrap for an older key can never outlive a rotation.
        // The same goes for the recipient: the wrap was sealed to $recipientPublicKey, and the
        // member's key row stays locked until the wrap is written. A credential reset (which
        // replaces that row, then drops the member's wraps, in one transaction holding the same
        // lock) therefore runs wholly before, and the stale wrap is refused, or wholly after, and
        // drops it: a wrap for a key the member no longer holds never marks them as granted.
        DB::transaction(function () use ($familyId, $userId, $wrappedPrivateKey, $keyVersion, $recipientPublicKey, $admin) {
            $current = FamilyKey::where('family', $familyId)->lockForUpdate()->value('key_version');

            if ($current === null) {
                throw new FamilyException('Family Key not found');
            }

            if ((int) $current !== $keyVersion) {
                throw new RevisionConflictException((int) $current);
            }

            $this->assertRecipientKey($userId, $recipientPublicKey);

            // A grant is for a pending member only. Replacing a wrap someone already holds is what
            // a rotation does, for everyone at once; here it would let one admin swap in a key of
            // their choosing for another member (or the owner).
            if ($this->familyMemberKeyRepository->getMemberKey($familyId, $userId) !== null) {
                throw new FamilyConflictException('This member already holds the family key', ['user_id' => $userId]);
            }

            $this->familyMemberKeyRepository->upsertMemberKey($familyId, $userId, $wrappedPrivateKey);

            // In the same transaction: a grant without its audit row is never stored.
            FamilyAuditLog::record($familyId, FamilyAuditLog::KEY_GRANTED, $admin->id, $userId, ['key_version' => $keyVersion]);
        });
    }

    /**
     * @throws FamilyException
     */
    public function getMyMemberKey(string $familyId, string $token): array
    {
        $user = JWTAuth::setToken($token)->user();

        if ($user == null) {
            throw new FamilyException('User not found');
        }

        // One snapshot: a shared lock on the family key row means a rotation (which holds it
        // exclusively) cannot commit between the two reads, so the wrap always matches the
        // returned public key and key_version.
        [$familyKey, $memberKey] = DB::transaction(function () use ($familyId, $user) {
            $familyKey = FamilyKey::where('family', $familyId)->sharedLock()->first();

            return [$familyKey, $familyKey ? $this->familyMemberKeyRepository->getMemberKey($familyId, $user->id) : null];
        });

        if ($familyKey == null) {
            throw new FamilyException('Family Key not found');
        }

        return [
            'public_key' => $familyKey->public_key,
            'key_version' => $familyKey->key_version,
            'wrapped_private_key' => $memberKey?->wrapped_private_key,
            'key_status' => $memberKey ? 'granted' : 'pending',
            'rotation_required_at' => $this->isoTime($familyKey->rotation_required_at),
            'has_secret_key' => $familyKey->hasSecretKey(),
            'secret_generation' => (int) $familyKey->secret_generation,
        ];
    }

    public function getSecretWrap(string $familyId, string $userId): ?array
    {
        return DB::transaction(function () use ($familyId, $userId) {
            // Same snapshot rule as getMyMemberKey: the wrap, its key_version and generation and the
            // public key it must match are read together, never across a rotation or a secret change.
            $familyKey = FamilyKey::where('family', $familyId)->sharedLock()->first();

            // Membership is checked again under that lock. Revoke and leave hold the same row for
            // update, so one that committed after the route check is seen here: a member removed
            // in the meantime never gets the wrap of a key rotated after them.
            if (! $this->familyMemberRepository->isHasAccess($userId, $familyId)) {
                throw new FamilyException('You not have permission access on family!', 403);
            }

            if ($familyKey === null || ! $familyKey->hasSecretKey()) {
                return null;
            }

            FamilyAuditLog::record($familyId, FamilyAuditLog::SECRET_WRAP_READ, $userId, null, [
                'key_version' => (int) $familyKey->key_version,
                'secret_generation' => (int) $familyKey->secret_generation,
            ]);

            return [
                'public_key' => $familyKey->public_key,
                'key_version' => (int) $familyKey->key_version,
                'secret_generation' => (int) $familyKey->secret_generation,
                'secret_wrapped_private_key' => $familyKey->secret_wrapped_private_key,
            ] + ($this->familyMemberRepository->isHasAdmin($userId, $familyId)
                // For admins: the KEK sealed to the family key, so a rotation can re-wrap the secret
                // for the new key without anyone typing the Family Secret Key (§9.2).
                ? ['secret_kek' => $familyKey->secret_kek]
                : []);
        });
    }

    /**
     * A pending member who opened the family key with the Family Secret Key stores a wrap of it to
     * their own public key, so their next device needs neither the secret nor an admin.
     *
     * @throws FamilyException
     */
    public function selfGrantKey(string $familyId, string $userId, string $wrappedPrivateKey, int $keyVersion, string $recipientPublicKey): void
    {
        DB::transaction(function () use ($familyId, $userId, $wrappedPrivateKey, $keyVersion, $recipientPublicKey) {
            // The same locks, in the same order, as grantMemberKey: see there.
            $familyKey = FamilyKey::where('family', $familyId)->lockForUpdate()->first();

            if ($familyKey === null) {
                throw new FamilyException('Family Key not found');
            }

            if (! $familyKey->hasSecretKey()) {
                throw new FamilyConflictException('This family has no Family Secret Key: an admin grants the key', ['reason' => 'no_secret_key']);
            }

            // Under the lock revoke and leave also take: a membership ended after the route check is
            // seen here, and no wrap is stored for someone who is no longer a member.
            if (! $this->familyMemberRepository->isHasAccess($userId, $familyId)) {
                throw new FamilyException('You not have permission access on family!', 403);
            }

            if ((int) $familyKey->key_version !== $keyVersion) {
                throw new RevisionConflictException((int) $familyKey->key_version);
            }

            $this->assertRecipientKey($userId, $recipientPublicKey);

            if ($this->familyMemberKeyRepository->getMemberKey($familyId, $userId) !== null) {
                throw new FamilyConflictException('You already hold the family key', ['user_id' => $userId, 'reason' => 'already_granted']);
            }

            $this->familyMemberKeyRepository->upsertMemberKey($familyId, $userId, $wrappedPrivateKey);

            FamilyAuditLog::record($familyId, FamilyAuditLog::KEY_SELF_GRANTED, $userId, $userId, ['key_version' => $keyVersion]);
        });
    }

    /**
     * Set or replace the Family Secret Key: the wrap of the current family private key under the
     * new secret, and the new KEK sealed to the family key. The old secret opens nothing from here
     * on. $secretGeneration must be the stored one + 1 (409 otherwise).
     *
     * @throws FamilyException
     */
    public function changeSecretKey(string $familyId, string $userId, string $secretWrappedPrivateKey, string $secretKek, int $keyVersion, int $secretGeneration): void
    {
        DB::transaction(function () use ($familyId, $userId, $secretWrappedPrivateKey, $secretKek, $keyVersion, $secretGeneration) {
            $familyKey = FamilyKey::where('family', $familyId)->lockForUpdate()->first();

            if ($familyKey === null) {
                throw new FamilyException('Family Key not found');
            }

            // Revoking an admin (and revoke, leave) take this row for update too, so an admin
            // demoted after the route check is seen here and cannot replace the secret.
            if (! $this->familyMemberRepository->isHasAdmin($userId, $familyId)) {
                throw new FamilyException('You not have permission access on family!', 403);
            }

            if ((int) $familyKey->key_version !== $keyVersion) {
                throw new RevisionConflictException((int) $familyKey->key_version);
            }

            if ((int) $familyKey->secret_generation + 1 !== $secretGeneration) {
                throw new FamilyConflictException('The Family Secret Key changed since it was read', [
                    'secret_generation' => (int) $familyKey->secret_generation,
                ]);
            }

            $familyKey->update([
                'secret_wrapped_private_key' => $secretWrappedPrivateKey,
                'secret_kek' => $secretKek,
                'secret_generation' => $secretGeneration,
            ]);

            FamilyAuditLog::record($familyId, FamilyAuditLog::SECRET_CHANGED, $userId, null, [
                'key_version' => $keyVersion,
                'secret_generation' => $secretGeneration,
            ]);
        });
    }

    /**
     * Replace the family keypair: the public key and the wrapped private key
     * of each currently-active member. Only the rotation commit calls this,
     * after the family's data was re-sealed to the new key (FamilyRotationService,
     * docs/encryption.md §9). Any member NOT included
     * in $memberKeys (e.g. one just revoked) loses access to newly-encrypted
     * family data going forward — their previously-cached copy of the old
     * key still exists on their device, which is an inherent limitation of
     * E2EE revocation shared by every product in this space.
     *
     * Rejected as a whole if $memberKeys names someone who is not an active
     * member, or leaves out an active member who holds the current key: a
     * client bug or a stale member list must not silently lock members out.
     * Revoke a member first to drop them. Members still pending may be
     * included or left out.
     *
     * Applied in one transaction: a failure halfway never leaves the family
     * with the new public key but missing wrapped keys.
     *
     * $keyVersion must be the stored key_version + 1: every wrapped key was sealed for it, and
     * a second rotation racing this one gets a conflict instead of mixing two keypairs.
     *
     * @throws FamilyException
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
    ): void {
        $familyKey = $this->familyKeyRepository->getFamilyKey($familyId);

        if ($familyKey == null) {
            throw new FamilyException('Family Key not found');
        }

        foreach ($memberKeys as $memberKey) {
            if (! $this->familyMemberRepository->isHasAccess($memberKey['user_id'], $familyId)) {
                throw new FamilyException('User is not a member of this family');
            }
        }

        DB::transaction(function () use ($familyKey, $familyId, $publicKey, $keyVersion, $memberKeys, $secretWrappedPrivateKey, $secretKek, $secretGeneration, $changesSecret) {
            // Same row lock as grantMemberKey, taken before the coverage check and held until
            // the wraps are replaced: a grant that committed first makes its member required
            // here, and one that comes later waits and then gets a 409.
            $locked = FamilyKey::whereKey($familyKey->getKey())->lockForUpdate()->first();

            // The Family Secret Key outlives the rotation unless the admin replaces it here, so its
            // wrap must be redone for the new key: without it, the secret would open nothing.
            $sendsSecret = $secretWrappedPrivateKey !== null && $secretKek !== null;

            if ($locked->hasSecretKey() && ! $sendsSecret) {
                throw new FamilyConflictException('The family has a Family Secret Key: send its wrap of the new key', [
                    'reason' => 'secret_wrap_required',
                    'secret_generation' => (int) $locked->secret_generation,
                ]);
            }

            if (! $locked->hasSecretKey() && ! $changesSecret && ($secretWrappedPrivateKey !== null || $secretKek !== null)) {
                throw new FamilyConflictException('This family has no Family Secret Key to re-wrap', ['reason' => 'no_secret_key']);
            }

            // The wrap is bound to the generation it was sealed for (its AAD). One prepared before the
            // secret changed would sit under metadata it does not open with: refuse it, so the client
            // re-wraps with the current secret. A new secret takes the next generation, and only when the
            // client says so: if another admin changed the secret meanwhile, the number alone could pass
            // for the current generation and silently replace theirs.
            $expectedGeneration = (int) $locked->secret_generation + ($changesSecret ? 1 : 0);

            if ($sendsSecret && $secretGeneration !== $expectedGeneration) {
                throw new FamilyConflictException('The Family Secret Key changed since the wrap was made', [
                    'reason' => 'secret_generation_changed',
                    'secret_generation' => (int) $locked->secret_generation,
                ]);
            }

            $missing = array_diff(
                $this->familyMemberKeyRepository->getKeyedActiveUserIds($familyId),
                array_column($memberKeys, 'user_id')
            );

            if ($missing !== []) {
                throw new FamilyException('Every member holding the family key must get the rotated key');
            }

            // Every wrap must be sealed to the member's current key, checked under the same
            // user_keys row lock a credential reset takes (see grantMemberKey): one stale wrap
            // rejects the whole rotation, so no member is left "granted" a key they cannot open.
            // Recipients are locked in user id order, whatever order the request lists them in:
            // rotations of two families sharing members then never wait on each other in a cycle.
            $byUserId = $memberKeys;
            usort($byUserId, fn (array $a, array $b) => strcmp($a['user_id'], $b['user_id']));
            foreach ($byUserId as $memberKey) {
                $this->assertRecipientKey($memberKey['user_id'], $memberKey['recipient_public_key']);
            }

            // Every member who could hold the old key and is gone now lacks the new one.
            $affected = FamilyKey::whereKey($familyKey->getKey())
                ->where('key_version', $keyVersion - 1)
                ->update(['public_key' => $publicKey, 'key_version' => $keyVersion]
                    // A carried-over secret still opens the new key for whoever left with it: the reminder
                    // stays until a rotation replaces the secret too.
                    + ($sendsSecret && ! $changesSecret ? [] : ['rotation_required_at' => null])
                    + ($sendsSecret ? ['secret_wrapped_private_key' => $secretWrappedPrivateKey, 'secret_kek' => $secretKek, 'secret_generation' => $secretGeneration] : []));

            if ($affected === 0) {
                throw new RevisionConflictException((int) FamilyKey::whereKey($familyKey->getKey())->value('key_version'));
            }

            $this->familyMemberKeyRepository->deleteAllForFamily($familyId);

            foreach ($memberKeys as $memberKey) {
                $this->familyMemberKeyRepository->upsertMemberKey(
                    $familyId,
                    $memberKey['user_id'],
                    $memberKey['wrapped_private_key']
                );
            }
        });
    }

    /**
     * Lock the member's key row (until the caller's transaction ends) and check that a wrap
     * was sealed to their current public key.
     *
     * @throws RecipientKeyChangedException
     */
    /**
     * Lock the user's row until the caller's transaction ends. Everything that makes a user an
     * active member of a family (create, join) takes it before checking "one active family".
     */
    private function lockUser(string $userId): void
    {
        DB::table('users')->where('id', $userId)->lockForUpdate()->value('id');
    }

    private function assertRecipientKey(string $userId, string $recipientPublicKey): void
    {
        // Lock order family_keys -> users -> user_keys -> family_member_keys, the order credential
        // changes and resets use (users -> user_keys). Locking the recipient's users row first
        // means the family_member_keys insert's foreign-key check on users can never close a
        // wait cycle with a concurrent change or reset of that recipient.
        DB::table('users')->where('id', $userId)->lockForUpdate()->value('id');

        $memberPublicKey = UserKey::where('users', $userId)->lockForUpdate()->value('public_key');

        if ($memberPublicKey === null || ! hash_equals($memberPublicKey, $recipientPublicKey)) {
            throw new RecipientKeyChangedException($userId);
        }
    }

    public function grantAdmin(string $familyId, string $userId, string $token): void
    {
        $user = JWTAuth::setToken($token)->user();

        if ($user == null) {
            throw new FamilyException('User not found');
        }

        // One transaction: a promotion without its audit row is rolled back.
        DB::transaction(function () use ($familyId, $userId, $user) {
            // Revoking an admin (and revoke, leave, join) take this row for update too: an actor demoted,
            // or a target that left or rejoined, after the route check is seen here.
            FamilyKey::where('family', $familyId)->lockForUpdate()->value('id');

            if (! $this->familyMemberRepository->isHasAdmin($user->id, $familyId)) {
                throw new FamilyException('You not have permission admin access on family!', 403);
            }

            if (! $this->familyMemberRepository->isHasAccess($userId, $familyId)) {
                throw new FamilyException('User is not a member of this family');
            }

            if ($this->familyMemberRepository->isHasAdmin($userId, $familyId)) {
                throw new FamilyException('User already has admin access');
            }

            $this->familyMemberRepository->grantAdmin($userId, $familyId);
            FamilyAuditLog::record($familyId, FamilyAuditLog::ADMIN_GRANTED, $user->id, $userId);
        });
    }

    /**
     * Revoke a member's access to the family and its wallets. Their wrapped
     * family key row is deleted so they can no longer fetch it — but full
     * protection against a revoked member reading NEW family data requires the
     * admin to also rotate the key afterwards (FamilyRotationService). The owner cannot be revoked.
     *
     * @throws FamilyException
     */
    public function revokeMember(string $familyId, string $userId, string $token): void
    {
        $user = JWTAuth::setToken($token)->user();

        if ($user == null) {
            throw new FamilyException('User not found');
        }

        if ($userId == $user->id) {
            throw new FamilyException('You cannot revoke your own access');
        }

        $isAlreadyAccess = $this->familyMemberRepository->isHasAccess($userId, $familyId);

        if (! $isAlreadyAccess) {
            throw new FamilyException('User has been revoked or left from this family');
        }

        if ($this->familyMemberRepository->isFamilyOwner($userId, $familyId)) {
            throw new FamilyException('User is owner of this family');
        }

        DB::transaction(function () use ($user, $userId, $familyId) {
            if (! $this->familyMemberRepository->revokeMember($userId, $familyId)) {
                throw new FamilyException('User has been revoked or left from this family');
            }

            $this->endFamilyAccess($userId, $familyId);
            FamilyAuditLog::record($familyId, FamilyAuditLog::REVOKED, $user->id, $userId);

            // Last, once nothing above can fail: a departure that rolls back keeps the invitation.
            // A join cannot use it in between, because it waits on the family key row this request
            // holds (EnsureFamilyWritable, supersedes).
            $this->cancelInvitation($familyId, $userId);
        });
    }

    /**
     * @throws FamilyException
     */
    public function revokeAdmin(string $familyId, string $userId, string $token): void
    {
        $user = JWTAuth::setToken($token)->user();

        if ($user == null) {
            throw new FamilyException('User not found');
        }

        if ($userId == $user->id) {
            throw new FamilyException('You cannot revoke your own access');
        }

        $isOwner = $this->familyMemberRepository->isFamilyOwner($userId, $familyId);

        if ($isOwner) {
            throw new FamilyException('User is owner of this family');
        }

        DB::transaction(function () use ($familyId, $userId, $user) {
            if (! $this->familyMemberRepository->revokeAdmin($userId, $familyId)) {
                throw new FamilyException('User is not an admin of this family');
            }

            FamilyAuditLog::record($familyId, FamilyAuditLog::ADMIN_REVOKED, $user->id, $userId);
        });
    }

    /**
     * @throws FamilyException
     */
    public function leave(string $familyId, string $token)
    {
        $user = JWTAuth::setToken($token)->user();

        if ($user == null) {
            throw new FamilyException('User not found');
        }

        // Runs under the family key lock every supersede takes (EnsureFamilyWritable), so two admins
        // leaving at once are counted one after the other and cannot both get out.
        if ($this->familyMemberRepository->isLastAdminWithMembers($user->id, $familyId)) {
            throw new FamilyConflictException(
                'You are the last admin of this family: make another member an admin before leaving',
                ['reason' => 'last_admin']
            );
        }

        DB::transaction(function () use ($user, $familyId) {
            if (! $this->familyMemberRepository->leaveFamily($user->id, $familyId)) {
                throw new FamilyException('You are not an active member of this family');
            }

            $this->endFamilyAccess($user->id, $familyId);
            FamilyAuditLog::record($familyId, FamilyAuditLog::LEFT, $user->id, $user->id);

            // Last, as in revokeMember.
            $this->cancelInvitation($familyId, $user->id);
        });
    }

    /**
     * Cancel the family's open invitation, so that someone who is no longer a
     * member can only come back with one issued afterwards.
     */
    private function cancelInvitation(string $familyId, string $departingUserId): void
    {
        $key = RedisKey::FamilyInvitation->value.":{$familyId}";

        // Taken and the cancellation generation bumped in one step, even with no invitation live: an
        // invitation some rolled-back join is about to put back must stay cancelled too.
        $result = $this->redisRepository->evalRedis(
            <<<'LUA'
                local raw = redis.call('GET', KEYS[1])
                if raw then
                    redis.call('DEL', KEYS[1])
                end
                local generation = redis.call('INCR', KEYS[2])
                return {raw or '', generation}
                LUA,
            [$key, $this->invitationGenerationKey($familyId)],
            [],
        );

        $raw = (string) ($result[0] ?? '');

        if ($raw === '') {
            return;
        }

        $payload = json_decode($raw, true);
        $idKey = RedisKey::FamilyInvitationId->value.':'.($payload['id'] ?? '');
        $generation = (string) ($result[1] ?? '');

        // The departure is only final when the surrounding transaction commits (the route's,
        // family.writable): if it rolls back, the invitation comes back as it was, unless another
        // departure cancelled it since. Only once the database says the departure did not happen: a
        // commit whose outcome is unknown (a lost connection) also runs rollback callbacks.
        $this->onRollBack(function () use ($key, $raw, $idKey, $familyId, $payload, $generation, $departingUserId) {
            if ($this->membershipIsActive($departingUserId, $familyId) === true) {
                $this->restoreInvitation($key, $raw, $idKey, $familyId, (int) ($payload['expires_at'] ?? 0), $generation);
            }
        });
    }

    /** Whether the membership is active, read fresh; null when the database cannot say. */
    private function membershipIsActive(string $userId, string $familyId): ?bool
    {
        try {
            // A failed top-level commit runs rollback callbacks before the driver rolls back, and some
            // drivers (SQLite on SQLITE_BUSY) keep the transaction open: a read now would see the
            // uncommitted change. The outcome is unknown then, so nothing is restored.
            if (DB::transactionLevel() === 0 && DB::connection()->getPdo()->inTransaction()) {
                return null;
            }

            return $this->familyMemberRepository->isHasAccess($userId, $familyId);
        } catch (Throwable) {
            return null;
        }
    }

    private function invitationGenerationKey(string $familyId): string
    {
        return RedisKey::FamilyInvitationGeneration->value.":{$familyId}";
    }

    private function invitationGeneration(string $familyId): string
    {
        return (string) $this->redisRepository->getRedis($this->invitationGenerationKey($familyId));
    }

    /**
     * Put back an invitation taken in a transaction that rolled back, for what is left of its
     * lifetime, in one script that checks everything first:
     * - no departure cancelled the family's invitation since it was taken (the generation is the
     *   one read when it was taken), so a cancellation is never undone;
     * - its id is still reserved for this family, so an id lookup and a family lookup always agree;
     * - SET NX: an invitation issued in the meantime is never overwritten.
     */
    private function restoreInvitation(string $key, string $raw, string $idKey, string $familyId, int $expiresAt, string $generation, int $failures = 0): void
    {
        $ttl = $expiresAt - now()->getTimestamp();

        if ($ttl <= 0) {
            return;
        }

        $this->redisRepository->evalRedis(
            <<<'LUA'
                if (redis.call('GET', KEYS[3]) or '') ~= ARGV[4] then
                    return 0
                end
                if redis.call('GET', KEYS[2]) ~= ARGV[2] then
                    return 0
                end
                if redis.call('SET', KEYS[1], ARGV[1], 'EX', ARGV[3], 'NX') and tonumber(ARGV[5]) > 0 then
                    -- The wrong guesses completed before the claim still count.
                    redis.call('SET', KEYS[4], ARGV[5], 'EX', ARGV[6])
                    redis.call('SET', KEYS[5], ARGV[5], 'EX', ARGV[6])
                end
                return 1
                LUA,
            [$key, $idKey, $this->invitationGenerationKey($familyId), OtpAttempts::key($key, $raw), $this->wrongCodesKey($key, $raw)],
            [$raw, $familyId, $ttl, $generation, $failures, OtpAttempts::TTL],
        );
    }

    /**
     * Run $undo if the current database transaction rolls back, including a rollback of an
     * enclosing transaction after this one committed (Laravel hands the callbacks up).
     */
    private function onRollBack(callable $undo): void
    {
        if (DB::transactionLevel() > 0) {
            DB::afterRollBack($undo);
        }
    }

    /** Run $then once the current database transaction commits (at once outside one). */
    private function onCommit(callable $then): void
    {
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($then);
        } else {
            $then();
        }
    }

    /**
     * Drop what a former member held in the family: the wrapped family key and
     * the access to the family wallets.
     */
    private function removeFamilyAccess(string $userId, string $familyId): void
    {
        $this->familyMemberKeyRepository->deleteMemberKey($familyId, $userId);
        $this->walletAccessRepository->revokeFamilyAccess($userId, $familyId);

        // The name goes with the membership; its revision stays, so it is never reused.
        FamilyMember::where('user', $userId)->where('family', $familyId)->update(['display_name' => null]);
    }

    public function updateDisplayName(string $familyId, string $userId, string $displayName, int $revision): void
    {
        $affected = FamilyMember::where('user', $userId)
            ->where('family', $familyId)
            ->where('status', FamilyMemberStatus::Active)
            ->where('display_name_revision', $revision - 1)
            ->update(['display_name' => $displayName, 'display_name_revision' => $revision]);

        if ($affected === 0) {
            throw new RevisionConflictException((int) FamilyMember::where('user', $userId)
                ->where('family', $familyId)
                ->value('display_name_revision'));
        }
    }

    /**
     * End a departing member's access (revoke, leave). If they could have opened the family key, a
     * copy may stay on their devices: the family is flagged as needing a rotation until the next
     * commit (FamilyKeyRepository::markRotationRequired).
     */
    private function endFamilyAccess(string $userId, string $familyId): void
    {
        if ($this->couldOpenFamilyKey($userId, $familyId)) {
            $this->familyKeyRepository->markRotationRequired($familyId);
        }

        $this->removeFamilyAccess($userId, $familyId);
    }

    /**
     * Whether the member held a wrap of the family key, or could have opened it themselves: with a
     * Family Secret Key every member could, wrap or not.
     */
    private function couldOpenFamilyKey(string $userId, string $familyId): bool
    {
        return $this->familyMemberKeyRepository->getMemberKey($familyId, $userId) !== null
            || (bool) $this->familyKeyRepository->getFamilyKey($familyId)?->hasSecretKey();
    }

    public function getFamilyUserInfo(string $userId): ?FamilyMember
    {
        return $this->familyMemberRepository->getDetailFromUser($userId);
    }

    /**
     * @throws FamilyException
     */
    public function getFamilySummary(string $familyId): array
    {
        // One snapshot under the shared family key lock (as getMyMemberKey): the name envelope, the
        // member names and the key they are sealed to always come from the same rotation. Avatars
        // are resolved afterwards, outside the lock.
        [$family, $member, $familyKey, $memberCount] = DB::transaction(function () use ($familyId) {
            $familyKey = FamilyKey::where('family', $familyId)->sharedLock()->first();

            return [
                $this->mainRepository->getFamilyDetail($familyId),
                $this->familyMemberRepository->getFamilyMemberSummary($familyId),
                $familyKey,
                $this->familyMemberRepository->countActive($familyId),
            ];
        });

        if ($family == null) {
            throw new FamilyException('Family not found');
        }

        return [
            'id' => $family->id,
            'name' => $family->name,
            'revision' => $family->revision,
            'created_by' => $family->created_by,
            'public_key' => $familyKey?->public_key,
            'key_version' => $familyKey?->key_version,
            'rotation_required_at' => $this->isoTime($familyKey?->rotation_required_at),
            'has_secret_key' => (bool) $familyKey?->hasSecretKey(),
            'secret_generation' => (int) $familyKey?->secret_generation,
            'member_count' => $memberCount,
            'member' => $member->map(fn (FamilyMember $member) => (new FamilyMemberResource($member))->resolve()),
        ];
    }

    private function isoTime(?CarbonInterface $time): ?string
    {
        return $time === null ? null : Carbon::instance($time)->setTimezone('Asia/Jakarta')->toIso8601String();
    }
}
