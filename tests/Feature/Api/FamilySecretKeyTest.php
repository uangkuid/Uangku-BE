<?php

namespace Tests\Feature\Api;

use App\Exceptions\FamilyException;
use App\Exceptions\SecurityException;
use App\Helpers\EncryptionHelper;
use App\Models\Family;
use App\Models\FamilyAuditLog;
use App\Models\FamilyKey;
use App\Models\FamilyMemberKey;
use App\Models\User;
use App\Services\Family\FamilyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * Family Secret Key (docs/encryption.md §9.2): the second wrap of the family private key that a
 * member opens with the secret, without an admin online.
 */
class FamilySecretKeyTest extends TestCase
{
    use BuildsFamilies, RefreshDatabase;
    use CryptoFixtures;

    private const SECRET = 'UANGKU-MFO6NL-KG6I2S-C126N-7XQ2P-K9ZRT';

    private const NEW_SECRET = 'UANGKU-4T7WQX-9HBM2C-ZK3PD-R8VNE-5JYGS';

    /** Stands in for the PKCS#8 DER of the family private key: the server never parses it. */
    private string $familyPrivateKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->familyPrivateKey = random_bytes(2374);
        $this->owner = $this->createUser();
        $this->member = $this->createUser();
    }

    public function test_a_member_opens_the_family_key_with_the_secret_and_stores_their_own_wrap(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);
        $this->joinThroughInvitation($this->member);

        $wrap = $this->asUser($this->member)
            ->getJson("/api/family/{$this->family->id}/secret-wrap")
            ->assertOk()
            ->assertJsonPath('data.key_version', 1)
            ->assertJsonPath('data.secret_generation', 1)
            ->assertJsonPath('data.public_key', self::rsaPublicKey())
            ->json('data');

        // What the member's client does: derive the KEK from the secret and open the wrap.
        $opened = EncryptionHelper::aesGcmDecrypt(
            $wrap['secret_wrapped_private_key'],
            EncryptionHelper::familySecretKek(self::SECRET, $this->family->id),
            EncryptionHelper::familySecretWrapAad($this->family->id, $wrap['key_version'], $wrap['secret_generation']),
        );
        $this->assertSame($this->familyPrivateKey, $opened);

        $this->asUser($this->member)->postJson("/api/family/{$this->family->id}/my-key", $this->selfWrap($this->member))->assertOk();

        $this->asUser($this->member)->getJson("/api/family/{$this->family->id}/my-key")
            ->assertOk()
            ->assertJsonPath('data.key_status', 'granted')
            ->assertJsonPath('data.has_secret_key', true);

        // A wrap is stored once; replacing it is what a rotation does.
        $this->asUser($this->member)->postJson("/api/family/{$this->family->id}/my-key", $this->selfWrap($this->member))
            ->assertStatus(409)
            ->assertJsonPath('data.reason', 'already_granted');

        $this->assertDatabaseHas('family_audit_logs', ['family' => $this->family->id, 'action' => FamilyAuditLog::SECRET_WRAP_READ, 'actor' => $this->member->id]);
        $this->assertDatabaseHas('family_audit_logs', ['family' => $this->family->id, 'action' => FamilyAuditLog::KEY_SELF_GRANTED, 'actor' => $this->member->id]);
    }

    public function test_the_wrap_does_not_open_with_another_secret_or_for_another_version(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);
        $wrap = FamilyKey::where('family', $this->family->id)->value('secret_wrapped_private_key');

        foreach ([
            [EncryptionHelper::familySecretKek('UANGKU-AAAAAA-AAAAAA-AAAAA-AAAAA-AAAAA', $this->family->id), EncryptionHelper::familySecretWrapAad($this->family->id, 1, 1)],
            [EncryptionHelper::familySecretKek(self::SECRET, $this->family->id), EncryptionHelper::familySecretWrapAad($this->family->id, 2, 1)],
            [EncryptionHelper::familySecretKek(self::SECRET, $this->family->id), EncryptionHelper::familySecretWrapAad($this->family->id, 1, 2)],
        ] as [$kek, $aad]) {
            try {
                EncryptionHelper::aesGcmDecrypt($wrap, $kek, $aad);
                $this->fail('The wrap opened under the wrong context.');
            } catch (SecurityException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_only_active_members_get_the_wrap(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);
        $this->joinThroughInvitation($this->member);
        $outsider = $this->createUser();

        $this->asUser($outsider)->getJson("/api/family/{$this->family->id}/secret-wrap")->assertForbidden();

        $this->depart($this->member, 'revoke');

        $this->asUser($this->member)->getJson("/api/family/{$this->family->id}/secret-wrap")->assertForbidden();
    }

    public function test_a_family_without_a_secret_has_no_wrap_and_no_self_grant(): void
    {
        $this->family = $this->createFamily($this->owner);
        $this->addToFamily($this->member, $this->family);

        $this->asUser($this->member)->getJson("/api/family/{$this->family->id}/secret-wrap")->assertNotFound();
        $this->asUser($this->member)->postJson("/api/family/{$this->family->id}/my-key", $this->selfWrap($this->member))
            ->assertStatus(409)
            ->assertJsonPath('data.reason', 'no_secret_key');

        $this->assertFalse(FamilyMemberKey::where('users', $this->member->id)->exists());
    }

    public function test_a_self_grant_must_be_sealed_to_the_callers_current_key_and_version(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);
        $this->joinThroughInvitation($this->member);

        $this->asUser($this->member)->postJson("/api/family/{$this->family->id}/my-key", ['recipient_public_key' => 'stale'] + $this->selfWrap($this->member))
            ->assertStatus(409)
            ->assertJsonPath('data.user_id', $this->member->id);

        $this->asUser($this->member)->postJson("/api/family/{$this->family->id}/my-key", ['key_version' => 2] + $this->selfWrap($this->member))
            ->assertStatus(409)
            ->assertJsonPath('data.key_version', 1);
    }

    public function test_a_rotation_must_rewrap_the_secret_for_the_new_key(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);
        $ownerKey = [['user_id' => $this->owner->id, 'wrapped_private_key' => self::envelope($this->owner->id), 'recipient_public_key' => $this->recipientKey($this->owner)]];

        $this->rotateFamilyKey($this->owner, $this->family, $ownerKey, self::rsaPublicKey('b'))
            ->assertStatus(409)
            ->assertJsonPath('data.reason', 'secret_wrap_required');

        $newPrivateKey = random_bytes(2374);
        $this->rotateFamilyKey($this->owner, $this->family, $ownerKey, self::rsaPublicKey('b'), 2, [
            'secret_wrapped_private_key' => $this->secretWrap($this->family->id, 2, 1, $newPrivateKey),
            'secret_kek' => self::envelope($this->owner->id),
            'secret_generation' => 1,
        ])->assertOk();

        $wrap = $this->asUser($this->owner)->getJson("/api/family/{$this->family->id}/secret-wrap")
            ->assertOk()
            ->assertJsonPath('data.key_version', 2)
            ->assertJsonPath('data.secret_generation', 1)
            ->json('data.secret_wrapped_private_key');

        $this->assertSame($newPrivateKey, EncryptionHelper::aesGcmDecrypt(
            $wrap,
            EncryptionHelper::familySecretKek(self::SECRET, $this->family->id),
            EncryptionHelper::familySecretWrapAad($this->family->id, 2, 1),
        ));
    }

    public function test_a_rotation_refuses_a_wrap_made_for_an_older_secret_generation(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);
        $ownerKey = [['user_id' => $this->owner->id, 'wrapped_private_key' => self::envelope($this->owner->id), 'recipient_public_key' => $this->recipientKey($this->owner)]];

        // The secret changes while a rotation is being prepared with the generation-1 wrap.
        $this->asUser($this->owner)->putJson("/api/family/{$this->family->id}/secret", [
            'secret_wrapped_private_key' => $this->secretWrap($this->family->id, 1, 2),
            'secret_kek' => self::envelope($this->owner->id),
            'key_version' => 1,
            'secret_generation' => 2,
        ])->assertOk();

        $this->rotateFamilyKey($this->owner, $this->family, $ownerKey, self::rsaPublicKey('b'), 2, [
            'secret_wrapped_private_key' => $this->secretWrap($this->family->id, 2, 1),
            'secret_kek' => self::envelope($this->owner->id),
            'secret_generation' => 1,
        ])
            ->assertStatus(409)
            ->assertJsonPath('data.reason', 'secret_generation_changed')
            ->assertJsonPath('data.secret_generation', 2);

        $this->assertSame(1, (int) FamilyKey::where('family', $this->family->id)->value('key_version'));
    }

    public function test_a_rotation_can_replace_the_secret_in_the_same_commit(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);
        $newPrivateKey = random_bytes(2374);
        $kek = self::envelope($this->owner->id);

        $this->rotateFamilyKey($this->owner, $this->family, $this->ownerKey(), self::rsaPublicKey('b'), 2, [
            'secret_wrapped_private_key' => $this->secretWrap($this->family->id, 2, 2, $newPrivateKey, self::NEW_SECRET),
            'secret_kek' => $kek,
            'secret_generation' => 2,
            'secret_change' => true,
        ])->assertOk();

        $wrap = $this->asUser($this->owner)->getJson("/api/family/{$this->family->id}/secret-wrap")
            ->assertOk()
            ->assertJsonPath('data.key_version', 2)
            ->assertJsonPath('data.secret_generation', 2)
            ->assertJsonPath('data.secret_kek', $kek)
            ->json('data.secret_wrapped_private_key');

        $this->assertSame($newPrivateKey, EncryptionHelper::aesGcmDecrypt(
            $wrap,
            EncryptionHelper::familySecretKek(self::NEW_SECRET, $this->family->id),
            EncryptionHelper::familySecretWrapAad($this->family->id, 2, 2),
        ));
        $this->assertDatabaseHas('family_audit_logs', ['family' => $this->family->id, 'action' => FamilyAuditLog::ROTATION_COMMITTED, 'actor' => $this->owner->id]);
        $this->assertDatabaseHas('family_audit_logs', ['family' => $this->family->id, 'action' => FamilyAuditLog::SECRET_CHANGED, 'actor' => $this->owner->id]);
    }

    /**
     * @param  array<string, mixed>  $commit
     */
    #[DataProvider('refusedSecretChanges')]
    public function test_a_refused_secret_change_leaves_key_secret_and_data_untouched(array $commit): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);

        // Another admin replaced the secret while this rotation was prepared: generation 2 is taken.
        $this->asUser($this->owner)->putJson("/api/family/{$this->family->id}/secret", [
            'secret_wrapped_private_key' => $this->secretWrap($this->family->id, 1, 2),
            'secret_kek' => self::envelope($this->owner->id),
            'key_version' => 1,
            'secret_generation' => 2,
        ])->assertOk();
        $columns = ['public_key', 'key_version', 'secret_wrapped_private_key', 'secret_kek', 'secret_generation'];
        $key = FamilyKey::where('family', $this->family->id)->first()->only($columns);
        $name = $this->family->fresh()->name;

        $this->rotateFamilyKey($this->owner, $this->family, $this->ownerKey(), self::rsaPublicKey('b'), 2, $commit + [
            'secret_wrapped_private_key' => $this->secretWrap($this->family->id, 2, $commit['secret_generation'], null, self::NEW_SECRET),
            'secret_kek' => self::envelope($this->owner->id),
        ])
            ->assertStatus(409)
            ->assertJsonPath('data.reason', 'secret_generation_changed')
            ->assertJsonPath('data.secret_generation', 2);

        $this->assertSame($key, FamilyKey::where('family', $this->family->id)->first()->only($columns));
        $this->assertSame($name, $this->family->fresh()->name);
        $this->assertSame(1, FamilyAuditLog::where('family', $this->family->id)->where('action', FamilyAuditLog::SECRET_CHANGED)->count());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function refusedSecretChanges(): array
    {
        return [
            'a generation another admin took' => [['secret_generation' => 2, 'secret_change' => true]],
            'a skipped generation' => [['secret_generation' => 4, 'secret_change' => true]],
            'the next generation without saying so' => [['secret_generation' => 3]],
        ];
    }

    public function test_a_secret_change_needs_the_new_wrap(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);

        $this->rotateFamilyKey($this->owner, $this->family, $this->ownerKey(), self::rsaPublicKey('b'), 2, ['secret_change' => true])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['secret_wrapped_private_key']]);
    }

    public function test_a_secret_change_names_the_rotation_it_was_made_for(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);
        $url = "/api/family/{$this->family->id}/rotation";
        $change = [
            'secret_wrapped_private_key' => $this->secretWrap($this->family->id, 2, 2, null, self::NEW_SECRET),
            'secret_kek' => self::envelope($this->owner->id),
            'secret_generation' => 2,
            'secret_change' => true,
        ];

        $this->rotateFamilyKey($this->owner, $this->family, $this->ownerKey(), self::rsaPublicKey('b'), 2, $change + ['rotation_id' => null])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['rotation_id']]);

        // The commit of an aborted attempt arrives once its successor has staged every record.
        $aborted = $this->asUser($this->owner)->postJson($url, ['key_version' => 2])->assertOk()->json('data.id');
        $this->asUser($this->owner)->deleteJson($url)->assertOk();

        $this->rotateFamilyKey($this->owner, $this->family, $this->ownerKey(), self::rsaPublicKey('b'), 2, $change + ['rotation_id' => $aborted])
            ->assertStatus(409)
            ->assertJsonPath('data.reason', 'rotation_replaced');

        $key = FamilyKey::where('family', $this->family->id)->first();
        $this->assertSame([1, 1], [(int) $key->key_version, (int) $key->secret_generation]);
    }

    public function test_a_rotation_can_set_the_first_secret(): void
    {
        $this->family = $this->createFamily($this->owner);

        $this->rotateFamilyKey($this->owner, $this->family, $this->ownerKey(), self::rsaPublicKey('b'), 2, [
            'secret_wrapped_private_key' => $this->secretWrap($this->family->id, 2, 1),
            'secret_kek' => self::envelope($this->owner->id),
            'secret_generation' => 1,
            'secret_change' => true,
        ])->assertOk();

        $this->assertSame(1, (int) FamilyKey::where('family', $this->family->id)->value('secret_generation'));
    }

    public function test_only_admins_get_the_sealed_kek_with_the_wrap(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);
        $this->joinThroughInvitation($this->member);
        $kek = FamilyKey::where('family', $this->family->id)->value('secret_kek');

        $this->asUser($this->owner)->getJson("/api/family/{$this->family->id}/secret-wrap")
            ->assertOk()
            ->assertJsonPath('data.secret_kek', $kek);

        $this->asUser($this->member)->getJson("/api/family/{$this->family->id}/secret-wrap")
            ->assertOk()
            ->assertJsonMissingPath('data.secret_kek');
    }

    /**
     * The route checks run before the family key lock; the service checks again under it, so a
     * departure or demotion that lands in between is seen. Called on the service directly, as if
     * the route check had already passed.
     */
    public function test_membership_and_admin_role_are_checked_again_under_the_lock(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);
        $this->joinThroughInvitation($this->member);
        $admin = $this->createUser();
        $this->joinThroughInvitation($admin);
        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/admin", ['user_id' => $admin->id])->assertOk();
        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/admin/{$admin->id}/revoke")->assertOk();
        $this->depart($this->member, 'revoke');

        $service = app(FamilyService::class);
        $refused = function (callable $call): void {
            try {
                $call();
                $this->fail('The service acted for a caller who lost access.');
            } catch (FamilyException $e) {
                $this->assertSame(403, $e->getCode());
            }
        };

        $refused(fn () => $service->getSecretWrap($this->family->id, $this->member->id));
        $refused(fn () => $service->selfGrantKey($this->family->id, $this->member->id, self::envelope($this->member->id), 1, $this->recipientKey($this->member)));
        $refused(fn () => $service->changeSecretKey($this->family->id, $admin->id, $this->secretWrap($this->family->id, 1, 2), self::envelope($admin->id), 1, 2));

        $this->assertDatabaseMissing('family_member_keys', ['family' => $this->family->id, 'users' => $this->member->id]);
        $this->assertSame(1, (int) FamilyKey::where('family', $this->family->id)->value('secret_generation'));
    }

    public function test_a_rotation_cannot_add_a_secret_wrap_to_a_family_without_one(): void
    {
        $this->family = $this->createFamily($this->owner);
        $ownerKey = [['user_id' => $this->owner->id, 'wrapped_private_key' => self::envelope($this->owner->id), 'recipient_public_key' => $this->recipientKey($this->owner)]];

        $this->rotateFamilyKey($this->owner, $this->family, $ownerKey, self::rsaPublicKey('b'), 2, [
            'secret_wrapped_private_key' => $this->secretWrap($this->family->id, 2, 1),
            'secret_kek' => self::envelope($this->owner->id),
            'secret_generation' => 1,
        ])
            ->assertStatus(409)
            ->assertJsonPath('data.reason', 'no_secret_key');
    }

    public function test_an_admin_changes_the_secret_one_generation_at_a_time(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);
        $this->joinThroughInvitation($this->member);
        $url = "/api/family/{$this->family->id}/secret";
        $body = fn (int $generation) => [
            'secret_wrapped_private_key' => $this->secretWrap($this->family->id, 1, $generation),
            'secret_kek' => self::envelope($this->owner->id),
            'key_version' => 1,
            'secret_generation' => $generation,
        ];

        $this->asUser($this->member)->putJson($url, ['secret_kek' => self::envelope($this->member->id)] + $body(2))->assertForbidden();

        $this->asUser($this->owner)->putJson($url, $body(3))
            ->assertStatus(409)
            ->assertJsonPath('data.secret_generation', 1);

        $this->asUser($this->owner)->putJson($url, $body(2))->assertOk()->assertJsonPath('data.secret_generation', 2);

        $this->asUser($this->member)->getJson("/api/family/{$this->family->id}/secret-wrap")
            ->assertOk()
            ->assertJsonPath('data.secret_generation', 2);
        $this->assertDatabaseHas('family_audit_logs', ['family' => $this->family->id, 'action' => FamilyAuditLog::SECRET_CHANGED, 'actor' => $this->owner->id]);
    }

    public function test_a_first_secret_can_be_set_on_an_existing_family(): void
    {
        $this->family = $this->createFamily($this->owner);

        $this->asUser($this->owner)->putJson("/api/family/{$this->family->id}/secret", [
            'secret_wrapped_private_key' => $this->secretWrap($this->family->id, 1, 1),
            'secret_kek' => self::envelope($this->owner->id),
            'key_version' => 1,
            'secret_generation' => 1,
        ])->assertOk();

        $this->asUser($this->owner)->getJson("/api/family/{$this->family->id}")
            ->assertOk()
            ->assertJsonPath('data.has_secret_key', true)
            ->assertJsonPath('data.secret_generation', 1);
    }

    public function test_with_a_secret_any_departing_member_flags_a_rotation(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);
        $this->joinThroughInvitation($this->member);

        // Pending, but holding the secret: they could have opened the key without a wrap.
        $this->depart($this->member, 'leave');

        $this->assertNotNull(FamilyKey::where('family', $this->family->id)->value('rotation_required_at'));
    }

    public function test_the_rotation_reminder_stays_until_the_secret_is_replaced_too(): void
    {
        $this->family = $this->createFamilyWithSecret($this->owner);
        $this->joinThroughInvitation($this->member);
        $this->depart($this->member, 'leave');
        $flagged = fn () => FamilyKey::where('family', $this->family->id)->value('rotation_required_at') !== null;

        // The departed member still holds the secret this rotation carries over.
        $this->rotateFamilyKey($this->owner, $this->family, $this->ownerKey(), self::rsaPublicKey('b'), 2, [
            'secret_wrapped_private_key' => $this->secretWrap($this->family->id, 2, 1),
            'secret_kek' => self::envelope($this->owner->id),
            'secret_generation' => 1,
        ])->assertOk();
        $this->assertTrue($flagged());

        $this->rotateFamilyKey($this->owner, $this->family, $this->ownerKey(), self::rsaPublicKey(), 3, [
            'secret_wrapped_private_key' => $this->secretWrap($this->family->id, 3, 2, null, self::NEW_SECRET),
            'secret_kek' => self::envelope($this->owner->id),
            'secret_generation' => 2,
            'secret_change' => true,
        ])->assertOk();
        $this->assertFalse($flagged());
    }

    public function test_the_secret_fields_are_checked_for_shape(): void
    {
        $base = [
            'id' => $id = self::clientId(),
            'name' => self::envelope($this->owner->id),
            'public_key' => self::rsaPublicKey(),
            'wrapped_private_key' => self::envelope($this->owner->id),
        ];

        $this->asUser($this->owner)->postJson('/api/family', $base + ['secret_kek' => self::envelope($this->owner->id)])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['secret_wrapped_private_key']]);

        $this->asUser($this->owner)->postJson('/api/family', $base + [
            'secret_wrapped_private_key' => base64_encode(random_bytes(3000)),
            'secret_kek' => self::envelope($this->owner->id),
        ])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['secret_wrapped_private_key']]);

        $this->asUser($this->owner)->postJson('/api/family', $base + [
            'secret_wrapped_private_key' => $this->secretWrap($id, 1, 1),
            'secret_kek' => 'not-an-envelope',
        ])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['secret_kek']]);
    }

    private function createFamilyWithSecret(User $owner): Family
    {
        $id = self::clientId();

        $this->asUser($owner)->postJson('/api/family', [
            'id' => $id,
            'name' => self::envelope($owner->id),
            'public_key' => self::rsaPublicKey(),
            'wrapped_private_key' => self::envelope($owner->id),
            'secret_wrapped_private_key' => $this->secretWrap($id, 1, 1),
            'secret_kek' => self::envelope($owner->id),
        ])
            ->assertCreated()
            ->assertJsonPath('data.has_secret_key', true)
            ->assertJsonPath('data.secret_generation', 1);

        return Family::findOrFail($id);
    }

    private function joinThroughInvitation(User $user): void
    {
        $invitationId = $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite")->assertOk()->json('data.id');

        $this->asUser($user)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'family_id' => $this->family->id])
            ->assertOk()
            ->assertJsonPath('data.has_secret_key', true);
    }

    /** What a client seals: the family private key under the secret's KEK, for its context. */
    private function secretWrap(string $familyId, int $keyVersion, int $generation, ?string $privateKey = null, string $secret = self::SECRET): string
    {
        return EncryptionHelper::aesGcmEncrypt(
            $privateKey ?? $this->familyPrivateKey,
            EncryptionHelper::familySecretKek($secret, $familyId),
            EncryptionHelper::familySecretWrapAad($familyId, $keyVersion, $generation),
        );
    }

    /** @return list<array{user_id: string, wrapped_private_key: string, recipient_public_key: string}> */
    private function ownerKey(): array
    {
        return [[
            'user_id' => $this->owner->id,
            'wrapped_private_key' => self::envelope($this->owner->id),
            'recipient_public_key' => $this->recipientKey($this->owner),
        ]];
    }

    /** @return array{wrapped_private_key: string, key_version: int, recipient_public_key: string} */
    private function selfWrap(User $user): array
    {
        return [
            'wrapped_private_key' => self::envelope($user->id),
            'key_version' => 1,
            'recipient_public_key' => $this->recipientKey($user),
        ];
    }
}
