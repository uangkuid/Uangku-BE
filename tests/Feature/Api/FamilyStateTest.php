<?php

namespace Tests\Feature\Api;

use App\Enums\RoleWallet;
use App\Models\FamilyAuditLog;
use App\Models\FamilyMemberKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * What the family endpoints tell a client about the family's state (docs/handover-reply.md §3):
 * whether a rotation is owed, who holds the key, which key opens a wallet, and the audit trail.
 */
class FamilyStateTest extends TestCase
{
    use BuildsFamilies, RefreshDatabase;
    use CryptoFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
    }

    public function test_a_departing_key_holder_flags_the_family_for_rotation_until_the_next_commit(): void
    {
        $third = $this->createUser();
        $this->addToFamily($third, $this->family);
        $this->holdKey($this->owner);
        $this->holdKey($this->member);
        $this->holdKey($third);

        $this->summary()->assertJsonPath('data.rotation_required_at', null);

        $this->depart($this->member, 'revoke');

        $flagged = $this->summary()->json('data.rotation_required_at');
        $this->assertNotNull($flagged);
        $this->asUser($third)->getJson("/api/family/{$this->family->id}/my-key")
            ->assertOk()
            ->assertJsonPath('data.rotation_required_at', $flagged);

        $this->rotateFamilyKey($this->owner, $this->family, [
            $this->memberKey($this->owner),
            $this->memberKey($third),
        ], self::rsaPublicKey('b'))->assertOk();

        $this->summary()->assertJsonPath('data.rotation_required_at', null);
    }

    public function test_a_departing_pending_member_does_not_flag_a_rotation(): void
    {
        $this->depart($this->member, 'leave');

        $this->summary()->assertJsonPath('data.rotation_required_at', null);
    }

    public function test_member_lists_say_who_holds_the_key(): void
    {
        $this->holdKey($this->owner);

        $members = collect($this->asUser($this->owner)->getJson("/api/family/{$this->family->id}/member")->assertOk()->json('data'))
            ->keyBy('id');

        $this->assertSame('granted', $members[$this->owner->id]['key_status']);
        $this->assertSame('pending', $members[$this->member->id]['key_status']);
        $this->assertSame('Active', $members[$this->member->id]['status']);

        $this->asUser($this->owner)->getJson("/api/family/{$this->family->id}/admin")
            ->assertOk()
            ->assertJsonPath('data.0.key_status', 'granted');
    }

    public function test_the_family_summary_names_its_key_and_size(): void
    {
        $this->summary()
            ->assertJsonPath('data.key_version', 1)
            ->assertJsonPath('data.public_key', 'family-public-key')
            ->assertJsonPath('data.member_count', 2)
            ->assertJsonPath('data.member.0.key_status', 'pending');
    }

    public function test_the_wallet_list_filters_by_family_and_says_which_key_opens_each_wallet(): void
    {
        $familyWallet = $this->createWallet($this->owner, $this->family);
        $personal = $this->createWallet($this->owner);
        $this->giveWalletAccess($this->owner, $personal, RoleWallet::Admin);

        $otherFamily = $this->createFamily($otherOwner = $this->createUser());
        $this->createWallet($otherOwner, $otherFamily);

        $this->asUser($this->owner)->getJson("/api/wallet?family_id={$this->family->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $familyWallet->id)
            ->assertJsonPath('data.0.family_id', $this->family->id)
            ->assertJsonPath('data.0.key_version', 1)
            ->assertJsonPath('data.0.role', RoleWallet::Admin->value);

        $this->asUser($this->owner)->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $personal->id)
            ->assertJsonPath('data.0.family_id', null)
            ->assertJsonPath('data.0.key_version', null);

        // A family the caller is not in lists nothing.
        $this->asUser($this->owner)->getJson("/api/wallet?family_id={$otherFamily->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_membership_and_key_events_are_audited(): void
    {
        $outsider = $this->createUser();
        $invitationId = $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite")->assertOk()->json('data.id');
        $this->asUser($outsider)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'family_id' => $this->family->id])->assertOk();

        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/member-key", [
            'user_id' => $outsider->id,
            'wrapped_private_key' => self::envelope($this->owner->id),
            'key_version' => 1,
            'recipient_public_key' => $this->recipientKey($outsider),
        ])->assertOk();

        $this->depart($this->member, 'revoke');

        $actions = FamilyAuditLog::where('family', $this->family->id)->orderBy('created_at')->pluck('action')->all();

        $this->assertEqualsCanonicalizing([
            FamilyAuditLog::INVITED,
            FamilyAuditLog::JOINED,
            FamilyAuditLog::KEY_GRANTED,
            FamilyAuditLog::REVOKED,
        ], $actions);
        $this->assertDatabaseHas('family_audit_logs', [
            'family' => $this->family->id,
            'action' => FamilyAuditLog::REVOKED,
            'actor' => $this->owner->id,
            'target' => $this->member->id,
        ]);
    }

    public function test_joining_is_rate_limited_per_user(): void
    {
        $outsider = $this->createUser();

        for ($i = 0; $i < 10; $i++) {
            $this->asUser($outsider)->postJson('/api/family/join', ['invitation_id' => 'guess', 'family_id' => $this->family->id])
                ->assertStatus(400);
        }

        $this->asUser($outsider)->postJson('/api/family/join', ['invitation_id' => 'guess', 'family_id' => $this->family->id])
            ->assertStatus(429);
    }

    private function summary()
    {
        return $this->asUser($this->owner)->getJson("/api/family/{$this->family->id}")->assertOk();
    }

    private function holdKey($user): void
    {
        FamilyMemberKey::create(['family' => $this->family->id, 'users' => $user->id, 'wrapped_private_key' => "wrap-{$user->id}"]);
    }

    /** @return array{user_id: string, wrapped_private_key: string, recipient_public_key: string} */
    private function memberKey($user): array
    {
        return [
            'user_id' => $user->id,
            'wrapped_private_key' => self::envelope($this->owner->id),
            'recipient_public_key' => $this->recipientKey($user),
        ];
    }
}
