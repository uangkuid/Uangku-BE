<?php

namespace Tests\Feature\Api;

use App\Helpers\EncryptionHelper;
use App\Helpers\InviteTotp;
use App\Models\FamilyAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * Time-based family invitations (docs/encryption.md §9.3): a QR and a typed code that change every
 * 30 seconds, a sealed preview, and the unseal key handed only to the member who joins.
 */
class FamilyInviteTotpTest extends TestCase
{
    use BuildsFamilies, RefreshDatabase;
    use CryptoFixtures;

    private string $inviteSecret;

    private string $unsealKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
        $this->inviteSecret = random_bytes(32);
        $this->unsealKey = random_bytes(32);
    }

    /**
     * RFC 6238 Appendix B (SHA-256, 8 digits): the code keeps the RFC's HMAC and dynamic offset and
     * takes 40 bits instead of 31, so its top 32 bits give back the RFC's 8-digit value.
     */
    public function test_codes_follow_the_rfc_6238_hmac_and_truncation(): void
    {
        $seed = '12345678901234567890123456789012';

        foreach ([59 => 46119246, 1111111109 => 68084774, 1111111111 => 67062674, 1234567890 => 91819424, 2000000000 => 90698825, 20000000000 => 77737706] as $time => $expected) {
            $code = InviteTotp::code($seed, InviteTotp::step($time));

            $value = 0;
            foreach (str_split($code) as $char) {
                $value = ($value << 5) | strpos(InviteTotp::ALPHABET, $char);
            }

            $this->assertSame($expected, (($value >> 8) & 0x7FFFFFFF) % 100000000, "T = {$time}");
        }
    }

    public function test_typed_codes_are_normalized(): void
    {
        $this->assertSame('1100ABCD', InviteTotp::normalize(' il-o0 abcd '));
        $this->assertNull(InviteTotp::normalize('ABCDEFG'));
        $this->assertNull(InviteTotp::normalize('ABCDEFGU'));
        $this->assertNull(InviteTotp::normalize(12345678));
    }

    public function test_a_member_joins_with_the_current_code_and_gets_the_unseal_key(): void
    {
        $invitationId = $this->invite();
        $joiner = $this->createUser();

        $this->asUser($joiner)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertOk()
            ->assertJsonPath('data.family', $this->family->id)
            ->assertJsonPath('data.key_status', 'pending')
            ->assertJsonPath('data.unseal_key', base64_encode($this->unsealKey));

        // One person per invitation: the next one finds nothing.
        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Family invitation not found');
    }

    public function test_a_typed_code_alone_finds_its_invitation(): void
    {
        $this->invite();
        $code = $this->currentCode();

        $this->asUser($this->createUser())->postJson('/api/family/join', ['code' => strtolower(substr($code, 0, 4).'-'.substr($code, 4))])
            ->assertOk()
            ->assertJsonPath('data.family', $this->family->id)
            ->assertJsonPath('data.unseal_key', base64_encode($this->unsealKey));
    }

    public function test_a_code_from_an_earlier_window_is_refused(): void
    {
        $invitationId = $this->invite();
        $stale = InviteTotp::code($this->totpSeed(), InviteTotp::step(now()->getTimestamp()) - 3);

        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $stale])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Join code not valid');
    }

    public function test_a_time_based_invitation_needs_a_code(): void
    {
        $invitationId = $this->invite();

        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'family_id' => $this->family->id])
            ->assertStatus(400)
            ->assertJsonPath('message', 'A join code is required for this invitation');
    }

    public function test_without_a_current_code_the_join_learns_nothing_about_a_rotation(): void
    {
        $invitationId = $this->invite();
        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/rotation", ['key_version' => 2])->assertOk();
        $joiner = $this->createUser();

        // No 423 and no rotation deadline: the request is answered as a join with a wrong code.
        $this->asUser($joiner)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => 'AAAAAAAA'])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Join code not valid');

        $this->asUser($joiner)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertStatus(423);
    }

    public function test_a_failed_publication_leaves_the_invitation_id_free(): void
    {
        $invitationId = (string) Str::uuid();

        // The audit insert fails after the invitation was published in Redis.
        $this->failAuditInserts(function () use ($invitationId) {
            $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", $this->inviteBody($invitationId))
                ->assertStatus(500);
        });

        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", $this->inviteBody($invitationId))
            ->assertOk()
            ->assertJsonPath('data.id', $invitationId);
    }

    public function test_a_join_that_fails_to_record_keeps_the_invitation(): void
    {
        $invitationId = $this->invite();
        $joiner = $this->createUser();

        $this->failAuditInserts(function () use ($joiner, $invitationId) {
            $this->asUser($joiner)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
                ->assertStatus(500);
        });

        $this->assertDatabaseMissing('family_members', ['family' => $this->family->id, 'user' => $joiner->id]);

        $this->asUser($joiner)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertOk();
    }

    public function test_five_wrong_codes_burn_the_invitation(): void
    {
        $invitationId = $this->invite();
        $guesser = $this->createUser();
        $wrong = $this->currentCode() === 'AAAAAAAA' ? 'BBBBBBBB' : 'AAAAAAAA';

        for ($i = 1; $i < 5; $i++) {
            $this->asUser($guesser)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $wrong])
                ->assertStatus(400)
                ->assertJsonPath('message', 'Join code not valid');
        }

        $this->asUser($guesser)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $wrong])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Too many invalid join codes, ask for a new invitation');

        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Family invitation not found');
    }

    public function test_the_preview_is_sealed_and_lives_as_long_as_the_invitation(): void
    {
        $invitationId = $this->invite();
        $viewer = $this->createUser();

        $preview = $this->asUser($viewer)->getJson("/api/family/invite/{$invitationId}/preview")
            ->assertOk()
            ->assertJsonPath('data.family', $this->family->id)
            ->assertJsonPath('data.member_count', 2)
            ->json('data');

        $this->assertSame('{"family":"Keluarga","inviter":"Ayah"}', EncryptionHelper::aesGcmDecrypt(
            $preview['sealed_preview'],
            InviteTotp::previewKey($this->inviteSecret),
            InviteTotp::aad('preview', $invitationId),
        ));

        $this->asUser($viewer)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])->assertOk();

        $this->asUser($this->createUser())->getJson("/api/family/invite/{$invitationId}/preview")->assertNotFound();
    }

    public function test_the_first_kind_of_invitation_has_no_preview_and_no_unseal_key(): void
    {
        $invitationId = $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite")
            ->assertOk()
            ->assertJsonPath('data.time_based', false)
            ->json('data.id');

        $this->asUser($this->member)->getJson("/api/family/invite/{$invitationId}/preview")->assertNotFound();

        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId])
            ->assertOk()
            ->assertJsonMissingPath('data.unseal_key');
    }

    public function test_an_invitation_id_cannot_be_taken_from_another_family(): void
    {
        $invitationId = $this->invite();
        $otherOwner = $this->createUser();
        $other = $this->createFamily($otherOwner);

        $this->asUser($otherOwner)->postJson("/api/family/{$other->id}/invite", $this->inviteBody($invitationId))
            ->assertStatus(409)
            ->assertJsonPath('data.reason', 'invitation_id_taken');

        // The QR still leads to the family that made it.
        $this->asUser($this->createUser())->getJson("/api/family/invite/{$invitationId}/preview")
            ->assertOk()
            ->assertJsonPath('data.family', $this->family->id);
    }

    public function test_a_time_based_invitation_needs_all_its_parts(): void
    {
        $body = $this->inviteBody((string) Str::uuid());

        foreach (['id', 'unseal_key', 'sealed_preview'] as $missing) {
            $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", array_diff_key($body, [$missing => 0]))
                ->assertStatus(400)
                ->assertJsonStructure(['data' => [$missing]]);
        }

        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", ['totp_seed' => base64_encode('short')] + $body)
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['totp_seed']]);
    }

    private function invite(?User $admin = null): string
    {
        $invitationId = (string) Str::uuid();

        $this->asUser($admin ?? $this->owner)->postJson("/api/family/{$this->family->id}/invite", $this->inviteBody($invitationId))
            ->assertOk()
            ->assertJsonPath('data.id', $invitationId)
            ->assertJsonPath('data.time_based', true);

        return $invitationId;
    }

    /** @return array{id: string, totp_seed: string, unseal_key: string, sealed_preview: string} */
    private function inviteBody(string $invitationId): array
    {
        return [
            'id' => $invitationId,
            'totp_seed' => base64_encode($this->totpSeed()),
            'unseal_key' => base64_encode($this->unsealKey),
            'sealed_preview' => EncryptionHelper::aesGcmEncrypt(
                '{"family":"Keluarga","inviter":"Ayah"}',
                InviteTotp::previewKey($this->inviteSecret),
                InviteTotp::aad('preview', $invitationId),
            ),
        ];
    }

    /** Runs $request while every family audit insert throws, as a failing database would. */
    private function failAuditInserts(callable $request): void
    {
        FamilyAuditLog::creating(fn () => throw new RuntimeException('audit insert failed'));

        try {
            $request();
        } finally {
            FamilyAuditLog::flushEventListeners();
        }
    }

    private function totpSeed(): string
    {
        return InviteTotp::seed($this->inviteSecret);
    }

    private function currentCode(): string
    {
        return InviteTotp::code($this->totpSeed(), InviteTotp::step(now()->getTimestamp()));
    }
}
