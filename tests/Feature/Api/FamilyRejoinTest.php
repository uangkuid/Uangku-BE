<?php

namespace Tests\Feature\Api;

use App\Enums\FamilyMemberStatus;
use App\Enums\RoleFamily;
use App\Enums\RoleWallet;
use App\Models\Family;
use App\Models\FamilyMember;
use App\Models\FamilyMemberKey;
use App\Models\User;
use App\Models\WalletAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * A revoked or left member may join any family again, or create one, as long as
 * only one membership is Active. Coming back needs a new invitation and brings
 * back neither the old role nor the old wallet access.
 */
class FamilyRejoinTest extends TestCase
{
    use BuildsFamilies, RefreshDatabase;
    use CryptoFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
    }

    #[DataProvider('departures')]
    public function test_former_member_can_rejoin_the_same_family(string $departure): void
    {
        $this->depart($this->member, $departure);

        $this->join($this->member, $this->family, $this->invite($this->family, $this->owner))
            ->assertOk()
            ->assertJsonPath('data.key_status', 'pending');

        // The old row is reactivated, not duplicated.
        $this->assertSame(1, FamilyMember::where('user', $this->member->id)->count());
        $this->assertMembership($this->member, $this->family, FamilyMemberStatus::Active, RoleFamily::Member);

        $this->asUser($this->member)->getJson("/api/family/{$this->family->id}")->assertOk();
    }

    /**
     * Rows written by the previous code kept the admin role, the wallet access
     * and possibly a family key. Rejoining must not bring any of it back.
     */
    public function test_rejoining_restores_no_old_role_wallet_access_or_key(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $access = $this->giveWalletAccess($this->member, $wallet, RoleWallet::Admin);
        FamilyMemberKey::create([
            'family' => $this->family->id,
            'users' => $this->member->id,
            'wrapped_private_key' => 'stale-key',
        ]);
        FamilyMember::where('user', $this->member->id)->update([
            'status' => FamilyMemberStatus::Revoked->value,
            'role' => RoleFamily::Admin->value,
        ]);

        $this->join($this->member, $this->family, $this->invite($this->family, $this->owner))
            ->assertOk()
            ->assertJsonPath('data.key_status', 'pending')
            ->assertJsonPath('data.wrapped_private_key', null);

        $this->assertMembership($this->member, $this->family, FamilyMemberStatus::Active, RoleFamily::Member);
        $this->assertDatabaseHas('wallet_accesses', ['id' => $access->id, 'is_active' => false]);
        $this->assertDatabaseMissing('family_member_keys', ['users' => $this->member->id]);
        $this->asUser($this->member)->getJson("/api/wallet/{$wallet->id}/member")->assertStatus(403);
    }

    public function test_wallet_access_returns_once_an_admin_adds_the_rejoined_member(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $this->giveWalletAccess($this->member, $wallet);
        $this->depart($this->member, 'leave');
        $this->join($this->member, $this->family, $this->invite($this->family, $this->owner))->assertOk();

        $this->asUser($this->owner)
            ->postJson("/api/wallet/{$wallet->id}/member", ['user_id' => $this->member->id])
            ->assertOk();

        $this->asUser($this->member)->getJson("/api/wallet/{$wallet->id}/member")->assertOk();
        $this->assertSame(1, WalletAccess::where('users', $this->member->id)->count());
    }

    #[DataProvider('departures')]
    public function test_former_member_can_join_another_family(string $departure): void
    {
        $otherOwner = $this->createUser();
        $otherFamily = $this->createFamily($otherOwner);
        $this->depart($this->member, $departure);
        $oldStatus = FamilyMember::where('user', $this->member->id)->value('status');

        $this->join($this->member, $otherFamily, $this->invite($otherFamily, $otherOwner))->assertOk();

        $this->assertMembership($this->member, $otherFamily, FamilyMemberStatus::Active, RoleFamily::Member);
        $this->assertDatabaseHas('family_members', [
            'user' => $this->member->id,
            'family' => $this->family->id,
            'status' => $oldStatus,
        ]);
        $this->asUser($this->member)->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('data.family.id', $otherFamily->id);
    }

    #[DataProvider('departures')]
    public function test_former_member_can_create_a_family(string $departure): void
    {
        $this->depart($this->member, $departure);

        $response = $this->createFamilyThroughApi($this->member)
            ->assertJsonPath('status', 201)
            ->assertJsonPath('data.role', RoleFamily::Owner->value);

        $this->assertDatabaseHas('family_members', [
            'user' => $this->member->id,
            'family' => $response->json('data.id'),
            'status' => FamilyMemberStatus::Active->value,
        ]);
        $this->assertSame(2, FamilyMember::where('user', $this->member->id)->count());
    }

    public function test_active_member_cannot_join_a_second_family(): void
    {
        $otherOwner = $this->createUser();
        $otherFamily = $this->createFamily($otherOwner);

        $this->join($this->member, $otherFamily, $this->invite($otherFamily, $otherOwner))
            ->assertStatus(400)
            ->assertJsonPath('message', 'You only can join one family');
    }

    public function test_active_member_cannot_create_a_family(): void
    {
        $this->createFamilyThroughApi($this->member)
            ->assertStatus(400)
            ->assertJsonPath('message', 'Users cannot create more than one family.');
    }

    public function test_member_cannot_return_while_active_in_another_family(): void
    {
        $otherOwner = $this->createUser();
        $otherFamily = $this->createFamily($otherOwner);
        $this->depart($this->member, 'leave');
        $this->join($this->member, $otherFamily, $this->invite($otherFamily, $otherOwner))->assertOk();

        $this->join($this->member, $this->family, $this->invite($this->family, $this->owner))
            ->assertStatus(400)
            ->assertJsonPath('message', 'You only can join one family');

        $this->assertMembership($this->member, $this->family, FamilyMemberStatus::Left, RoleFamily::Member);
    }

    #[DataProvider('departures')]
    public function test_invitation_issued_before_the_departure_stops_working(string $departure): void
    {
        $oldInvitation = $this->invite($this->family, $this->owner);
        $this->depart($this->member, $departure);

        $this->join($this->member, $this->family, $oldInvitation)
            ->assertStatus(400)
            ->assertJsonPath('message', 'Family invitation not found');

        $this->join($this->member, $this->family, $this->invite($this->family, $this->owner))->assertOk();
    }

    #[DataProvider('departures')]
    public function test_rejoining_needs_an_invitation(string $departure): void
    {
        $this->depart($this->member, $departure);

        $this->join($this->member, $this->family, 'made-up-invitation')->assertStatus(400);

        $this->assertDatabaseMissing('family_members', [
            'user' => $this->member->id,
            'status' => FamilyMemberStatus::Active->value,
        ]);
    }

    public function test_owner_who_left_rejoins_as_owner(): void
    {
        $this->asUser($this->owner)
            ->postJson("/api/family/{$this->family->id}/admin", ['user_id' => $this->member->id])
            ->assertOk();
        $this->depart($this->owner, 'leave');

        $this->join($this->owner, $this->family, $this->invite($this->family, $this->member))->assertOk();

        $this->assertMembership($this->owner, $this->family, FamilyMemberStatus::Active, RoleFamily::Owner);
    }

    private function createFamilyThroughApi(User $user): TestResponse
    {
        return $this->asUser($user)->postJson('/api/family', [
            'id' => self::clientId(),
            'name' => self::envelope($user->id),
            'public_key' => self::rsaPublicKey(),
            'wrapped_private_key' => self::envelope($user->id),
        ]);
    }

    private function invite(Family $family, User $admin): string
    {
        return $this->asUser($admin)
            ->postJson("/api/family/{$family->id}/invite")
            ->assertOk()
            ->json('data.id');
    }

    private function join(User $user, Family $family, string $invitationId): TestResponse
    {
        return $this->asUser($user)->postJson('/api/family/join', [
            'invitation_id' => $invitationId,
            'family_id' => $family->id,
        ]);
    }

    private function assertMembership(User $user, Family $family, FamilyMemberStatus $status, RoleFamily $role): void
    {
        $this->assertDatabaseHas('family_members', [
            'user' => $user->id,
            'family' => $family->id,
            'status' => $status->value,
            'role' => $role->value,
        ]);
    }
}
