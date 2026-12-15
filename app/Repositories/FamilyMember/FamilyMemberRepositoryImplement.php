<?php

namespace App\Repositories\FamilyMember;

use App\Enums\FamilyMemberStatus;
use App\Enums\RoleFamily;
use App\Exceptions\GeneralException;
use App\Models\FamilyMember;
use App\Models\FamilyMemberKey;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use LaravelEasyRepository\Implementations\Eloquent;

class FamilyMemberRepositoryImplement extends Eloquent implements FamilyMemberRepository
{
    /**
     * Model class to be used in this repository for the common methods inside Eloquent
     * Don't remove or change $this->model variable name
     *
     * @property Model|mixed $model;
     */
    protected FamilyMember $model;

    protected Wallet $wallet;

    public function __construct(
        FamilyMember $model,
        Wallet $wallet
    ) {
        $this->model = $model;
        $this->wallet = $wallet;
    }

    // Write something awesome :)

    /**
     * Check if the user currently belongs to a family. Ended memberships do not
     * count: the user may join another family or create one.
     */
    public function isAlreadyFamily(string $userId): bool
    {
        return $this->model
            ->select('id')
            ->where('user', $userId)
            ->where('status', FamilyMemberStatus::Active)
            ->exists();
    }

    /**
     * Get a family member using Family id
     */
    public function getFamilyMemberPaging(string $familyId, int $perPage = 10): LengthAwarePaginator
    {
        return $this->model
            ->select('id', 'user', 'family', 'role', 'status', 'display_name', 'display_name_revision', 'created_at', 'updated_at')
            ->addSelect(['has_key' => $this->memberKeyExists()])
            ->where('family', $familyId)
            ->with('users:id,email,avatar')
            ->where('status', FamilyMemberStatus::Active)
            ->orderBy('created_at')
            ->paginate($perPage);
    }

    /**
     * Check if the user has access to the family
     */
    public function isHasAccess(string $userId, string $familyId): bool
    {
        return $this->model
            ->select('id')
            ->where('user', $userId)
            ->where('family', $familyId)
            ->where('status', FamilyMemberStatus::Active)
            ->exists();
    }

    /**
     * Check if the user has admin access to the family
     */
    public function isHasAdmin(string $userId, string $familyId): bool
    {
        return $this->model
            ->select('id')
            ->where('user', $userId)
            ->where('family', $familyId)
            ->where('status', FamilyMemberStatus::Active)
            ->whereIn('role', [RoleFamily::Admin->value, RoleFamily::Owner->value])
            ->exists();
    }

    /**
     * Check if the user has joined the family before
     */
    public function isHasJoinedBefore(string $userId, string $familyId): bool
    {
        return $this->model
            ->select('id')
            ->where('user', $userId)
            ->where('family', $familyId)
            ->whereIn('status', [FamilyMemberStatus::Left, FamilyMemberStatus::Revoked])
            ->exists();
    }

    /**
     * Get a family admin using family id
     */
    public function getFamilyAdminPaging(string $familyId, int $perPage = 10): LengthAwarePaginator
    {
        return $this->model
            ->select('id', 'user', 'family', 'role', 'status', 'display_name', 'display_name_revision', 'created_at', 'updated_at')
            ->addSelect(['has_key' => $this->memberKeyExists()])
            ->where('family', $familyId)
            ->where('status', FamilyMemberStatus::Active)
            ->whereIn('role', [RoleFamily::Admin->value, RoleFamily::Owner->value])
            ->with('users:id,email,avatar')
            ->orderBy('created_at')
            ->paginate($perPage);
    }

    /**
     * Grant admin access to a user
     */
    public function grantAdmin(string $userId, string $familyId): bool
    {
        return $this->model
            ->where('user', $userId)
            ->where('family', $familyId)
            ->update(['role' => RoleFamily::Admin->value]);
    }

    /**
     * Reactivate an ended membership. It never comes back as admin.
     */
    public function grantAccess(string $userId, string $familyId): bool
    {
        return $this->setStatus($userId, $familyId, FamilyMemberStatus::Active);
    }

    /**
     * Revoke member access from a user
     */
    public function revokeMember(string $userId, string $familyId): bool
    {
        return $this->endMembership($userId, $familyId, FamilyMemberStatus::Revoked);
    }

    /**
     * Check if the user is the owner of the family. Ignores the status on
     * purpose: it protects the owner's row from being changed by an admin.
     */
    public function isFamilyOwner(string $userId, string $familyId): bool
    {
        return $this->model
            ->select('id')
            ->where('user', $userId)
            ->where('family', $familyId)
            ->where('role', RoleFamily::Owner->value)
            ->exists();
    }

    /**
     * Revoke admin access from a user
     */
    public function revokeAdmin(string $userId, string $familyId): bool
    {
        // Only an actual demotion of an active admin counts: a repeated or stale revoke changes
        // nothing and must not be reported as one (it would drop a rotation in progress for nothing).
        return $this->model
            ->where('user', $userId)
            ->where('family', $familyId)
            ->where('role', RoleFamily::Admin->value)
            ->where('status', FamilyMemberStatus::Active)
            ->update(['role' => RoleFamily::Member->value]) > 0;
    }

    /**
     * Leave from family
     */
    public function leaveFamily(string $userId, string $familyId): bool
    {
        return $this->endMembership($userId, $familyId, FamilyMemberStatus::Left);
    }

    /**
     * The role of an active member, or null when the user is not one.
     */
    public function getRole(string $userId, string $familyId): ?string
    {
        $role = $this->model
            ->where('user', $userId)
            ->where('family', $familyId)
            ->where('status', FamilyMemberStatus::Active)
            ->value('role');

        return $role instanceof RoleFamily ? $role->value : $role;
    }

    /**
     * Whether the user is an active admin (or the owner) with no other active admin left, while
     * other active members remain: leaving would leave them with nobody to invite, grant keys or
     * rotate. A member alone in the family may still leave.
     */
    public function isLastAdminWithMembers(string $userId, string $familyId): bool
    {
        $admins = [RoleFamily::Admin->value, RoleFamily::Owner->value];
        $others = fn () => $this->model
            ->where('family', $familyId)
            ->where('user', '!=', $userId)
            ->where('status', FamilyMemberStatus::Active);

        return $this->isHasAdmin($userId, $familyId)
            && ! $others()->whereIn('role', $admins)->exists()
            && $others()->exists();
    }

    /**
     * Get the active family membership of a user
     */
    public function getDetailFromUser(string $userId): ?FamilyMember
    {
        return $this->model
            ->select('id', 'user', 'family', 'role', 'created_at', 'updated_at')
            ->where('user', $userId)
            ->where('status', FamilyMemberStatus::Active)
            ->first();
    }

    /**
     * Get a family member summary using family id
     */
    public function getFamilyMemberSummary(string $familyId): Collection
    {
        return $this->model
            ->select('id', 'user', 'family', 'role', 'status', 'display_name', 'display_name_revision', 'created_at', 'updated_at')
            ->addSelect(['has_key' => $this->memberKeyExists()])
            ->where('family', $familyId)
            ->where('status', FamilyMemberStatus::Active)
            ->with('users:id,email,avatar')
            ->limit(5)
            ->orderBy('created_at', 'asc')
            ->get();
    }

    public function countActive(string $familyId): int
    {
        return $this->model
            ->where('family', $familyId)
            ->where('status', FamilyMemberStatus::Active)
            ->count();
    }

    /**
     * Subquery: 1 when the member holds a wrap of the family key (granted), null when pending.
     */
    private function memberKeyExists(): Builder
    {
        return FamilyMemberKey::query()
            ->selectRaw('1')
            ->whereColumn('family_member_keys.family', 'family_members.family')
            ->whereColumn('family_member_keys.users', 'family_members.user')
            ->limit(1);
    }

    /**
     * Get a family member using wallet id
     *
     * @throws GeneralException
     */
    public function getMemberNotJoinWallet(string $walletId, int $perPage = 10): LengthAwarePaginator
    {
        // Validasi wallet existence + ambil family_id
        $wallet = $this->wallet->select('families')->find($walletId);

        if (! $wallet || ! $wallet->families) {
            throw new GeneralException('Wallet not found on this family');
        }

        return $this->model
            ->select([
                'family_members.id',
                'family_members.user',
                'family_members.family',
                'family_members.role',
                'family_members.status',
                'family_members.display_name',
                'family_members.display_name_revision',
                'family_members.created_at',
                'family_members.updated_at',
            ])
            ->addSelect(['has_key' => $this->memberKeyExists()])
            ->leftJoin('wallet_accesses', function ($join) use ($walletId) {
                $join->on('wallet_accesses.users', '=', 'family_members.user')
                    ->where('wallet_accesses.wallets', '=', $walletId)
                    ->where('wallet_accesses.is_active', '=', true);
            })
            ->where('family_members.family', $wallet->families)
            ->where('family_members.status', FamilyMemberStatus::Active)
            ->whereNull('wallet_accesses.users')
            ->with('users:id,name,email,avatar')
            ->paginate($perPage);
    }

    /**
     * Change a membership status. An admin role does not survive the change,
     * whether the membership ends or comes back; the owner role is kept as the
     * record of who owns the family.
     */
    private function setStatus(string $userId, string $familyId, FamilyMemberStatus $status): bool
    {
        $this->model
            ->where('user', $userId)
            ->where('family', $familyId)
            ->where('role', RoleFamily::Admin->value)
            ->update(['role' => RoleFamily::Member->value]);

        return $this->model
            ->where('user', $userId)
            ->where('family', $familyId)
            ->update(['status' => $status]);
    }

    /**
     * End an active membership (revoke, leave). False when there is none to end: a repeated or
     * stale request changes nothing, and callers refuse it (which also keeps a rotation in progress).
     */
    private function endMembership(string $userId, string $familyId, FamilyMemberStatus $status): bool
    {
        $active = fn () => $this->model
            ->where('user', $userId)
            ->where('family', $familyId)
            ->where('status', FamilyMemberStatus::Active);

        $active()->where('role', RoleFamily::Admin->value)->update(['role' => RoleFamily::Member->value]);

        return $active()->update(['status' => $status]) > 0;
    }
}
