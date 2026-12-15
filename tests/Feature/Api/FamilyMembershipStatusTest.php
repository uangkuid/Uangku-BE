<?php

namespace Tests\Feature\Api;

use App\Enums\FamilyMemberStatus;
use App\Enums\RoleFamily;
use App\Enums\RoleWallet;
use App\Models\Category;
use App\Models\Family;
use App\Models\FamilyMember;
use App\Models\FamilyMemberKey;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Models\User;
use App\Models\UserKey;
use App\Models\Wallet;
use App\Models\WalletAccess;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * A family membership only grants anything while its status is Active. Revoked
 * and left members keep their `family_members` row, so every check has to look
 * at the status and not only at the role or the wallet access row.
 */
class FamilyMembershipStatusTest extends TestCase
{
    use BuildsFamilies, RefreshDatabase;
    use CryptoFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
    }

    #[DataProvider('departures')]
    public function test_former_admin_cannot_create_a_family_wallet(string $departure): void
    {
        $this->grantFamilyAdmin($this->member);
        $this->depart($this->member, $departure);

        $this->asUser($this->member)
            ->postJson('/api/wallet', [
                'id' => self::clientId(),
                'name' => self::envelope($this->member->id),
                'amount' => self::envelope($this->member->id),
                'family_id' => $this->family->id,
                // Changed with the contract (docs/encryption.md §9.1): a family wallet names the family key version.
                'key_version' => 1,
            ])
            // Changed with the handover (docs/handover-reply.md §5.1): a non-member is refused before the
            // write lock, so it learns nothing about the family key or a rotation.
            ->assertStatus(403);

        $this->assertDatabaseCount('wallets', 0);
    }

    #[DataProvider('departures')]
    public function test_departure_demotes_a_family_admin_to_member(string $departure): void
    {
        $this->grantFamilyAdmin($this->member);
        $this->depart($this->member, $departure);

        $this->assertDatabaseHas('family_members', [
            'user' => $this->member->id,
            'family' => $this->family->id,
            'role' => RoleFamily::Member->value,
        ]);
    }

    public function test_former_admin_is_not_listed_as_family_admin(): void
    {
        // Row as written by the previous code: role kept after revocation.
        $this->setMembership($this->member, FamilyMemberStatus::Revoked, RoleFamily::Admin);

        $response = $this->asUser($this->owner)
            ->getJson("/api/family/{$this->family->id}/admin")
            ->assertOk();

        $this->assertSame([$this->owner->id], array_column($response->json('data'), 'id'));
    }

    public function test_former_admin_cannot_use_family_admin_routes(): void
    {
        $this->setMembership($this->member, FamilyMemberStatus::Left, RoleFamily::Admin);

        $this->asUser($this->member)
            ->postJson("/api/family/{$this->family->id}/invite")
            ->assertStatus(403);
    }

    #[DataProvider('departures')]
    public function test_admin_role_cannot_be_granted_to_a_former_member(string $departure): void
    {
        $this->depart($this->member, $departure);

        $this->asUser($this->owner)
            ->postJson("/api/family/{$this->family->id}/admin", ['user_id' => $this->member->id])
            ->assertStatus(400)
            ->assertJsonPath('message', 'User is not a member of this family');

        $this->assertDatabaseHas('family_members', [
            'user' => $this->member->id,
            'role' => RoleFamily::Member->value,
        ]);
    }

    public function test_admin_role_cannot_be_granted_to_an_outsider(): void
    {
        $outsider = $this->createUser();

        $this->asUser($this->owner)
            ->postJson("/api/family/{$this->family->id}/admin", ['user_id' => $outsider->id])
            ->assertStatus(400)
            ->assertJsonPath('message', 'User is not a member of this family');
    }

    public function test_family_admin_cannot_revoke_the_owner(): void
    {
        $this->grantFamilyAdmin($this->member);

        $this->asUser($this->member)
            ->postJson("/api/family/{$this->family->id}/member/{$this->owner->id}/revoke")
            ->assertStatus(400)
            ->assertJsonPath('message', 'User is owner of this family');

        $this->assertDatabaseHas('family_members', [
            'user' => $this->owner->id,
            'status' => FamilyMemberStatus::Active->value,
            'role' => RoleFamily::Owner->value,
        ]);
    }

    #[DataProvider('departures')]
    public function test_departure_deactivates_family_wallet_access_only(string $departure): void
    {
        $familyWallet = $this->createWallet($this->owner, $this->family);
        $this->giveWalletAccess($this->member, $familyWallet);

        $personalWallet = $this->createWallet($this->member);
        $this->giveWalletAccess($this->member, $personalWallet, RoleWallet::Admin);

        $otherFamily = $this->createFamily($this->createUser());
        $otherWallet = $this->createWallet($this->owner, $otherFamily);
        $this->giveWalletAccess($this->member, $otherWallet);

        $this->depart($this->member, $departure);

        $this->assertWalletAccessActive($this->member, $familyWallet, false);
        $this->assertWalletAccessActive($this->member, $personalWallet, true);
        $this->assertWalletAccessActive($this->member, $otherWallet, true);
        $this->assertWalletAccessActive($this->owner, $familyWallet, true);
    }

    public static function formerStatuses(): array
    {
        return [
            'revoked' => [FamilyMemberStatus::Revoked],
            'left' => [FamilyMemberStatus::Left],
        ];
    }

    /**
     * Rows written before this fix still have an active wallet access, so the
     * membership has to be checked when the access is used, too.
     */
    #[DataProvider('formerStatuses')]
    public function test_stale_wallet_access_of_a_former_member_is_ignored(FamilyMemberStatus $status): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $this->giveWalletAccess($this->member, $wallet, RoleWallet::Admin);
        $this->setMembership($this->member, $status);

        $this->asUser($this->member)->getJson("/api/wallet/{$wallet->id}/member")->assertStatus(403);
        $this->asUser($this->member)->getJson("/api/wallet/{$wallet->id}/snapshot")->assertStatus(403);
        $this->asUser($this->member)->getJson("/api/wallet/{$wallet->id}/family")->assertStatus(403);

        $this->asUser($this->member)
            ->putJson("/api/wallet/{$wallet->id}", ['name' => 'renamed', 'family_id' => $this->family->id])
            ->assertStatus(403);

        $this->asUser($this->member)
            ->postJson("/api/wallet/{$wallet->id}/status", ['status' => 'inactive'])
            ->assertStatus(403);

        $this->asUser($this->member)
            ->postJson("/api/wallet/{$wallet->id}/member/{$this->owner->id}/revoke")
            ->assertStatus(403);

        $this->asUser($this->member)
            ->postJson('/api/transaction', [
                'wallet' => $wallet->id,
                'category' => $this->createCategory()->id,
                'transaction_type' => TransactionType::first()->id,
                'amount' => 'ciphertext-amount',
            ])
            ->assertStatus(403);

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseHas('wallets', ['id' => $wallet->id, 'name' => $wallet->name, 'status' => 'active']);
        $this->assertWalletAccessActive($this->owner, $wallet, true);
    }

    public function test_active_member_keeps_family_wallet_access(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $this->giveWalletAccess($this->member, $wallet);

        $this->asUser($this->member)->getJson("/api/wallet/{$wallet->id}/member")->assertOk();

        $response = $this->asUser($this->member)->getJson('/api/wallet?family_id='.$this->family->id)->assertOk();

        $this->assertSame([$wallet->id], array_column($response->json('data'), 'id'));
    }

    public function test_wallet_list_hides_family_wallets_from_a_former_member(): void
    {
        $familyWallet = $this->createWallet($this->owner, $this->family);
        $this->giveWalletAccess($this->member, $familyWallet);

        $personalWallet = $this->createWallet($this->member);
        $this->giveWalletAccess($this->member, $personalWallet, RoleWallet::Admin);

        $this->setMembership($this->member, FamilyMemberStatus::Revoked);

        $response = $this->asUser($this->member)->getJson('/api/wallet?family_id='.$this->family->id)->assertOk();

        $this->assertNotContains($familyWallet->id, array_column($response->json('data'), 'id'));
        // Changed with the handover (docs/handover-reply.md §3.6): ?family_id= lists that family's wallets
        // only (it used to list every wallet), so the personal wallet shows on the plain list instead.
        $this->assertSame(0, $response->json('meta.total_data'));
        $this->asUser($this->member)->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('meta.total_data', 1)
            ->assertJsonPath('data.0.id', $personalWallet->id);
    }

    public function test_wallet_list_hides_a_wallet_whose_access_was_revoked(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $this->giveWalletAccess($this->member, $wallet);

        $this->asUser($this->owner)
            ->postJson("/api/wallet/{$wallet->id}/member/{$this->member->id}/revoke")
            ->assertOk();

        $response = $this->asUser($this->member)->getJson('/api/wallet?family_id='.$this->family->id)->assertOk();

        $this->assertSame([], $response->json('data'));
    }

    public function test_wallet_member_list_hides_former_family_members(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $this->giveWalletAccess($this->member, $wallet);
        $this->setMembership($this->member, FamilyMemberStatus::Left);

        $response = $this->asUser($this->owner)->getJson("/api/wallet/{$wallet->id}/member")->assertOk();

        $this->assertSame(1, $response->json('meta.total_data'));
    }

    public function test_transaction_list_hides_family_transactions_from_a_former_member(): void
    {
        $familyWallet = $this->createWallet($this->owner, $this->family);
        $familyAccess = $this->giveWalletAccess($this->member, $familyWallet);
        $familyTransaction = $this->createTransaction($this->member, $familyWallet, $familyAccess);

        $personalWallet = $this->createWallet($this->member);
        $personalAccess = $this->giveWalletAccess($this->member, $personalWallet, RoleWallet::Admin);
        $personalTransaction = $this->createTransaction($this->member, $personalWallet, $personalAccess);

        $query = '/api/transaction?start_date='.now()->subDay()->toDateString().'&end_date='.now()->addDay()->toDateString();

        $before = $this->asUser($this->member)->getJson($query)->assertOk();
        $this->assertEqualsCanonicalizing(
            [$familyTransaction->id, $personalTransaction->id],
            array_column($before->json('data'), 'id')
        );

        $this->depart($this->member, 'revoke');

        $after = $this->asUser($this->member)->getJson($query)->assertOk();
        $this->assertSame([$personalTransaction->id], array_column($after->json('data'), 'id'));
    }

    #[DataProvider('departures')]
    public function test_former_member_cannot_be_added_to_a_family_wallet(string $departure): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $this->depart($this->member, $departure);

        $this->asUser($this->owner)
            ->postJson("/api/wallet/{$wallet->id}/member", ['user_id' => $this->member->id])
            ->assertStatus(400)
            ->assertJsonPath('message', 'User is not a member of this family');

        $this->assertDatabaseMissing('wallet_accesses', ['users' => $this->member->id]);
    }

    public function test_member_of_another_family_cannot_be_added_to_a_family_wallet(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $stranger = $this->createUser();
        $this->createFamily($stranger);

        $this->asUser($this->owner)
            ->postJson("/api/wallet/{$wallet->id}/member", ['user_id' => $stranger->id])
            ->assertStatus(400)
            ->assertJsonPath('message', 'User is not a member of this family');

        $this->assertDatabaseMissing('wallet_accesses', ['users' => $stranger->id]);
    }

    public function test_restored_wallet_access_takes_the_current_family_role(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $access = $this->giveWalletAccess($this->member, $wallet, RoleWallet::Admin);
        $access->update(['is_active' => false]);

        $this->asUser($this->owner)
            ->postJson("/api/wallet/{$wallet->id}/member", ['user_id' => $this->member->id])
            ->assertOk();

        $this->assertDatabaseHas('wallet_accesses', [
            'id' => $access->id,
            'is_active' => true,
            'role' => RoleWallet::Member->value,
        ]);
    }

    #[DataProvider('departures')]
    public function test_former_member_is_not_pending_a_family_key(string $departure): void
    {
        $pending = $this->createUser();
        $this->addToFamily($pending, $this->family);
        $this->depart($this->member, $departure);

        $response = $this->asUser($this->owner)
            ->getJson("/api/family/{$this->family->id}/pending-keys")
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->owner->id, $pending->id],
            array_column($response->json('data'), 'user_id')
        );
    }

    #[DataProvider('departures')]
    public function test_family_key_cannot_be_rotated_to_a_former_member(string $departure): void
    {
        FamilyMemberKey::create([
            'family' => $this->family->id,
            'users' => $this->owner->id,
            'wrapped_private_key' => 'old-owner-key',
        ]);
        $this->depart($this->member, $departure);

        // Changed with the contract (docs/encryption.md §9.1): rotate-key is gone, the member check runs at the
        // rotation commit.
        $this->rotateFamilyKey($this->owner, $this->family, [
            ['user_id' => $this->owner->id, 'wrapped_private_key' => self::envelope($this->owner->id), 'recipient_public_key' => $this->recipientKey($this->owner)],
            ['user_id' => $this->member->id, 'wrapped_private_key' => self::envelope($this->owner->id), 'recipient_public_key' => $this->recipientKey($this->member)],
        ], self::rsaPublicKey('b'))
            ->assertStatus(400)
            ->assertJsonPath('message', 'User is not a member of this family');

        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'public_key' => 'family-public-key']);
        $this->assertDatabaseHas('family_member_keys', ['wrapped_private_key' => 'old-owner-key']);
        $this->assertDatabaseMissing('family_member_keys', ['users' => $this->member->id]);
    }

    #[DataProvider('departures')]
    public function test_profile_no_longer_reports_the_family(string $departure): void
    {
        $this->asUser($this->member)->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('data.family.id', $this->family->id);

        $this->depart($this->member, $departure);

        $this->asUser($this->member)->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('data.family', null);
    }

    public function test_store_wallet_answers_created(): void
    {
        UserKey::factory()->create(['users' => $this->member->id]);

        $this->asUser($this->member)
            ->postJson('/api/wallet', [
                'id' => $id = self::clientId(),
                'name' => self::envelope($this->member->id),
                'amount' => self::envelope($this->member->id),
            ])
            ->assertStatus(201)
            ->assertJsonPath('status', 201)
            ->assertJsonPath('message', 'Wallet created successfully.')
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.revision', 1);
    }

    private function setMembership(User $user, FamilyMemberStatus $status, ?RoleFamily $role = null): void
    {
        FamilyMember::where('user', $user->id)
            ->where('family', $this->family->id)
            ->update(array_filter([
                'status' => $status->value,
                'role' => $role?->value,
            ]));
    }

    private function grantFamilyAdmin(User $user): void
    {
        $this->asUser($this->owner)
            ->postJson("/api/family/{$this->family->id}/admin", ['user_id' => $user->id])
            ->assertOk();
    }

    private function assertWalletAccessActive(User $user, Wallet $wallet, bool $isActive): void
    {
        $this->assertDatabaseHas('wallet_accesses', [
            'users' => $user->id,
            'wallets' => $wallet->id,
            'is_active' => $isActive,
        ]);
    }

    private function createCategory(): Category
    {
        $type = TransactionType::create(['name' => 'Expense']);

        return Category::create(['name' => 'Food', 'transaction_types' => $type->id]);
    }

    private function createTransaction(User $user, Wallet $wallet, WalletAccess $access): Transaction
    {
        $category = $this->createCategory();

        $transaction = Transaction::create([
            'users' => $user->id,
            'categories' => $category->id,
            'transaction_type' => $category->transaction_types,
            'amount' => 'ciphertext-amount',
        ]);

        WalletTransaction::create([
            'wallets' => $wallet->id,
            'access' => $access->id,
            'transaction_type' => $category->transaction_types,
            'transaction_id' => $transaction->id,
            'amount' => 'ciphertext-amount',
            'updated_by' => $user->id,
        ]);

        return $transaction;
    }
}
