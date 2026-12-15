<?php

namespace Tests\Feature\Api;

use App\Enums\FamilyMemberStatus;
use App\Enums\RoleFamily;
use App\Models\FamilyMember;
use App\Models\FamilyMemberKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * Membership rules from the FE handover (docs/handover-reply.md §3, §5): who may leave, what a
 * key grant may replace, what a join answers, and what a caller outside the family can learn.
 */
class FamilyMembershipRulesTest extends TestCase
{
    use BuildsFamilies, RefreshDatabase;
    use CryptoFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
    }

    public function test_the_last_admin_cannot_leave_while_members_remain(): void
    {
        $this->asUser($this->owner)
            ->postJson("/api/family/{$this->family->id}/leave")
            ->assertStatus(409)
            ->assertJsonPath('data.reason', 'last_admin');

        $this->assertDatabaseHas('family_members', [
            'user' => $this->owner->id,
            'family' => $this->family->id,
            'status' => FamilyMemberStatus::Active->value,
        ]);
    }

    public function test_an_admin_may_leave_once_another_admin_remains(): void
    {
        $this->asUser($this->owner)
            ->postJson("/api/family/{$this->family->id}/admin", ['user_id' => $this->member->id])
            ->assertOk();

        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/leave")->assertOk();

        // Now the member is the last admin, and the family has nobody else left: they may go too.
        $this->asUser($this->member)->postJson("/api/family/{$this->family->id}/leave")->assertOk();
    }

    public function test_an_admin_alone_in_the_family_may_leave(): void
    {
        $this->asUser($this->member)->postJson("/api/family/{$this->family->id}/leave")->assertOk();

        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/leave")->assertOk();
    }

    public function test_a_plain_member_may_always_leave(): void
    {
        $this->asUser($this->member)->postJson("/api/family/{$this->family->id}/leave")->assertOk();
    }

    public function test_a_key_grant_never_replaces_a_wrap_a_member_holds(): void
    {
        FamilyMemberKey::create(['family' => $this->family->id, 'users' => $this->member->id, 'wrapped_private_key' => 'held-wrap']);

        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/member-key", [
            'user_id' => $this->member->id,
            'wrapped_private_key' => self::envelope($this->owner->id),
            'key_version' => 1,
            'recipient_public_key' => $this->recipientKey($this->member),
        ])
            ->assertStatus(409)
            ->assertJsonPath('data.user_id', $this->member->id)
            ->assertJsonPath('data.reason', 'already_granted');

        $this->assertDatabaseHas('family_member_keys', ['users' => $this->member->id, 'wrapped_private_key' => 'held-wrap']);
    }

    public function test_a_join_answers_the_role_and_key_version_to_open(): void
    {
        $outsider = $this->createUser();
        $invitationId = $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite")->assertOk()->json('data.id');

        $response = $this->asUser($outsider)->postJson('/api/family/join', [
            'invitation_id' => $invitationId,
            'family_id' => $this->family->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.family', $this->family->id)
            ->assertJsonPath('data.role', RoleFamily::Member->value)
            ->assertJsonPath('data.key_version', 1)
            ->assertJsonPath('data.key_status', 'pending');

        $this->assertArrayNotHasKey('wrapped_private_key', $response->json('data'));
    }

    public function test_a_non_member_learns_nothing_about_a_family_through_wallet_creation(): void
    {
        $outsider = $this->createUser();
        $body = ['id' => self::clientId(), 'name' => self::envelope($outsider->id), 'amount' => self::envelope($outsider->id), 'family_id' => $this->family->id];

        // Neither the missing key_version nor the stored one is reported.
        $this->asUser($outsider)->postJson('/api/wallet', $body)->assertForbidden();
        $this->asUser($outsider)->postJson('/api/wallet', $body + ['key_version' => 7])->assertForbidden();

        // Nor a rotation in progress.
        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/rotation", ['key_version' => 2])->assertOk();
        $this->asUser($outsider)->postJson('/api/wallet', $body + ['key_version' => 1])->assertForbidden();
    }

    public function test_join_without_a_valid_invitation_learns_nothing_of_a_rotation(): void
    {
        $outsider = $this->createUser();
        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite")->assertOk();
        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/rotation", ['key_version' => 2])->assertOk();

        $this->asUser($outsider)->postJson('/api/family/join', [
            'invitation_id' => 'guessed-invitation',
            'family_id' => $this->family->id,
        ])
            ->assertStatus(400)
            ->assertJsonMissingPath('data.expires_at');

        $this->assertFalse(FamilyMember::where('user', $outsider->id)->exists());
    }
}
