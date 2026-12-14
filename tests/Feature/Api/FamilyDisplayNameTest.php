<?php

namespace Tests\Feature\Api;

use App\Models\FamilyMember;
use App\Models\FamilyMemberKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * A member's name inside the family (docs/encryption.md §9.4): sealed to the family key by the
 * member, versioned, gone with the membership and re-sealed by key rotations.
 */
class FamilyDisplayNameTest extends TestCase
{
    use BuildsFamilies, RefreshDatabase;
    use CryptoFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
    }

    public function test_a_member_sets_their_name_one_revision_at_a_time(): void
    {
        $first = self::envelope($this->member->id, 'Ibu');

        $this->setName($this->member, $first, 1)->assertOk()->assertJsonPath('data.revision', 1);
        $this->setName($this->member, self::envelope($this->member->id, 'Bunda'), 1)
            ->assertStatus(409)
            ->assertJsonPath('data.revision', 1);
        $this->setName($this->member, self::envelope($this->member->id, 'Bunda'), 2)->assertOk();

        $members = collect($this->asUser($this->owner)->getJson("/api/family/{$this->family->id}/member")->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(2, $members[$this->member->id]['display_name_revision']);
        $this->assertNotSame($first, $members[$this->member->id]['display_name']);
        $this->assertNull($members[$this->owner->id]['display_name']);
        $this->assertSame(0, $members[$this->owner->id]['display_name_revision']);
    }

    public function test_the_name_must_be_written_by_the_member_for_the_current_key(): void
    {
        $this->setName($this->member, self::envelope($this->owner->id), 1)
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['display_name']]);

        $this->setName($this->member, self::envelope($this->member->id), 1, keyVersion: 2)
            ->assertStatus(409)
            ->assertJsonPath('data.key_version', 1);

        $this->setName($this->createUser(), self::envelope($this->member->id), 1)->assertForbidden();
    }

    public function test_the_name_goes_with_the_membership_and_its_revision_stays(): void
    {
        $this->setName($this->member, self::envelope($this->member->id), 1)->assertOk();

        $this->depart($this->member, 'leave');

        $this->assertDatabaseHas('family_members', ['user' => $this->member->id, 'display_name' => null, 'display_name_revision' => 1]);

        $this->rejoin($this->member);

        $this->setName($this->member, self::envelope($this->member->id), 1)
            ->assertStatus(409)
            ->assertJsonPath('data.revision', 1);
        $this->setName($this->member, self::envelope($this->member->id), 2)->assertOk();
    }

    public function test_a_rotation_reseals_every_name(): void
    {
        $this->setName($this->member, self::envelope($this->member->id), 1)->assertOk();
        FamilyMemberKey::create(['family' => $this->family->id, 'users' => $this->owner->id, 'wrapped_private_key' => 'wrap']);

        $this->rotateFamilyKey($this->owner, $this->family, [[
            'user_id' => $this->owner->id,
            'wrapped_private_key' => self::envelope($this->owner->id),
            'recipient_public_key' => $this->recipientKey($this->owner),
        ]], self::rsaPublicKey('b'))->assertOk();

        $row = FamilyMember::where('user', $this->member->id)->where('family', $this->family->id)->first();

        $this->assertSame(2, (int) $row->display_name_revision);
        // Re-sealed by the admin who rotated, like every other record of the family.
        $this->assertSame($this->owner->id, json_decode($row->display_name, true)['kid']);
    }

    private function setName(User $user, string $displayName, int $revision, int $keyVersion = 1)
    {
        return $this->asUser($user)->putJson("/api/family/{$this->family->id}/profile", [
            'display_name' => $displayName,
            'revision' => $revision,
            'key_version' => $keyVersion,
        ]);
    }

    private function rejoin(User $user): void
    {
        $invitationId = $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite")->assertOk()->json('data.id');

        $this->asUser($user)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'family_id' => $this->family->id])->assertOk();
    }
}
