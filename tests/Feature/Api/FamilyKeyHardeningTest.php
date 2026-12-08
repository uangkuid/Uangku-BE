<?php

namespace Tests\Feature\Api;

use App\Enums\RedisKey;
use App\Helpers\EncryptionHelper;
use App\Models\FamilyMemberKey;
use App\Models\User;
use App\Models\UserKey;
use App\Repositories\FamilyMemberKey\FamilyMemberKeyRepository;
use App\Repositories\Redis\RedisRepository;
use App\Repositories\Redis\RedisRepositoryImplement;
use App\Services\Auth\AuthService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Mockery;
use RuntimeException;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * Family key handling the server can enforce on its own: an invitation admits
 * one person, a rotation cannot silently lock a keyed member out or half-apply,
 * the family public key has to be a real RSA-4096 key, and a password reset
 * drops the family keys wrapped to the user's old public key.
 */
class FamilyKeyHardeningTest extends TestCase
{
    use BuildsFamilies;
    use CryptoFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
    }

    private function invite(User $admin): string
    {
        return $this->asUser($admin)
            ->postJson("/api/family/{$this->family->id}/invite")
            ->assertOk()
            ->json('data.id');
    }

    private function join(User $user, string $invitationId): TestResponse
    {
        return $this->asUser($user)->postJson('/api/family/join', [
            'invitation_id' => $invitationId,
            'family_id' => $this->family->id,
        ]);
    }

    private function grantKey(User $user, string $wrapped): void
    {
        FamilyMemberKey::create(['family' => $this->family->id, 'users' => $user->id, 'wrapped_private_key' => $wrapped]);
    }

    private function rotate(array $memberKeys, ?string $publicKey = null, int $keyVersion = 2): TestResponse
    {
        // Changed with the contract: each wrap names the member key it was sealed to.
        $memberKeys = array_map(fn (array $key) => $key + [
            'recipient_public_key' => $this->recipientKey(User::findOrFail($key['user_id'])),
        ], $memberKeys);

        // Changed with the contract (docs/encryption.md §9.1): rotate-key is gone, a rotation re-seals the family's
        // data before its commit. The checks these tests cover now run at the commit.
        return $this->rotateFamilyKey($this->owner, $this->family, $memberKeys, $publicKey ?? self::rsaPublicKey('b'), $keyVersion);
    }

    /** A family key wrapped by the owner (the admin rotating), as an envelope v3. */
    private function wrapped(string $label): string
    {
        return self::envelope($this->owner->id, $label);
    }

    public function test_an_invitation_admits_only_one_person(): void
    {
        $invitationId = $this->invite($this->owner);
        $first = $this->createUser();
        $second = $this->createUser();

        $this->join($first, $invitationId)->assertOk();

        $this->join($second, $invitationId)
            ->assertStatus(400)
            ->assertJsonPath('message', 'Family invitation not found');
        $this->assertDatabaseMissing('family_members', ['user' => $second->id]);
    }

    /** A join validated against invitation A must not consume invitation B issued in the meantime. */
    public function test_a_join_never_consumes_a_newer_invitation(): void
    {
        $invitationId = $this->invite($this->owner);
        $replacement = json_encode(['id' => 'newer-invitation']);
        $this->app->instance(RedisRepository::class, new class($replacement) extends RedisRepositoryImplement
        {
            public function __construct(private string $replacement) {}

            public function claimRedis(string $key, string $expected): bool
            {
                // The admin re-invited between this join's read and its claim.
                $this->storeRedis($key, $this->replacement, 300);

                return parent::claimRedis($key, $expected);
            }
        });

        $joiner = $this->createUser();
        $this->join($joiner, $invitationId)
            ->assertStatus(400)
            ->assertJsonPath('message', 'Family invitation not found');

        $this->assertDatabaseMissing('family_members', ['user' => $joiner->id]);
        $this->assertSame($replacement, app(RedisRepository::class)->getRedis(RedisKey::FamilyInvitation->value.":{$this->family->id}"));
    }

    public function test_a_wrong_invitation_id_does_not_use_up_the_invitation(): void
    {
        $invitationId = $this->invite($this->owner);
        $joiner = $this->createUser();

        $this->join($joiner, 'not-the-invitation')
            ->assertStatus(400)
            ->assertJsonPath('message', 'Family invitation not valid');

        $this->join($joiner, $invitationId)->assertOk();
    }

    public function test_rotation_must_cover_every_member_holding_the_key(): void
    {
        $this->grantKey($this->owner, 'old-owner-key');
        $this->grantKey($this->member, 'old-member-key');

        $this->rotate([['user_id' => $this->owner->id, 'wrapped_private_key' => $this->wrapped('new-owner-key')]])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Every member holding the family key must get the rotated key');

        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'public_key' => 'family-public-key', 'key_version' => 1]);
        $this->assertDatabaseHas('family_member_keys', ['users' => $this->member->id, 'wrapped_private_key' => 'old-member-key']);
    }

    /**
     * Two rotations of different families sharing members must not lock those members in
     * opposite orders (a deadlock), so the recipients are locked in user id order whatever
     * order the request lists them in.
     */
    public function test_rotation_locks_recipients_in_user_id_order(): void
    {
        $this->grantKey($this->owner, 'old-owner-key');
        $this->grantKey($this->member, 'old-member-key');
        $ids = [$this->owner->id, $this->member->id];
        rsort($ids);

        $locked = [];
        // The recipient's users row lock (assertRecipientKey). Matched by shape, not by
        // FOR UPDATE: SQLite (CI) has no row locks, so its grammar leaves that clause out.
        DB::listen(function (QueryExecuted $query) use (&$locked) {
            if (preg_match('/^select [`"]id[`"] from [`"]users[`"] where [`"]id[`"] = \? limit 1( for update)?$/i', $query->sql)) {
                $locked[] = $query->bindings[0];
            }
        });

        $this->rotate(array_map(fn (string $id) => [
            'user_id' => $id,
            'wrapped_private_key' => $this->wrapped("new-key-{$id}"),
        ], $ids))->assertOk();

        sort($ids);
        $this->assertSame($ids, $locked);
    }

    public function test_rotation_may_leave_out_a_member_still_pending(): void
    {
        $this->grantKey($this->owner, 'old-owner-key');
        $newOwnerKey = $this->wrapped('new-owner-key');

        $this->rotate([['user_id' => $this->owner->id, 'wrapped_private_key' => $newOwnerKey]])
            ->assertOk()
            ->assertJsonPath('data.key_version', 2);

        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'public_key' => self::rsaPublicKey('b'), 'key_version' => 2]);
        $this->assertDatabaseHas('family_member_keys', ['users' => $this->owner->id, 'wrapped_private_key' => $newOwnerKey]);
        $this->assertDatabaseMissing('family_member_keys', ['users' => $this->member->id]);
    }

    /**
     * Every wrapped key was sealed for one key_version (it is in the envelope context), so a
     * rotation naming another one, or racing a rotation that already won, must not apply.
     */
    public function test_rotation_must_name_the_next_key_version(): void
    {
        $this->grantKey($this->owner, 'old-owner-key');
        $keys = [['user_id' => $this->owner->id, 'wrapped_private_key' => $this->wrapped('new-owner-key')]];

        $this->rotate($keys, keyVersion: 3)->assertStatus(409)->assertJsonPath('data.key_version', 1);
        $this->rotate($keys, keyVersion: 1)->assertStatus(400)->assertJsonStructure(['data' => ['key_version']]);
        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'public_key' => 'family-public-key', 'key_version' => 1]);
        $this->assertDatabaseHas('family_member_keys', ['users' => $this->owner->id, 'wrapped_private_key' => 'old-owner-key']);

        $this->rotate($keys)->assertOk();
        $this->rotate($keys, self::rsaPublicKey('a'))->assertStatus(409)->assertJsonPath('data.key_version', 2);
        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'public_key' => self::rsaPublicKey('b'), 'key_version' => 2]);
    }

    /** A wrapped key the admin did not sign as themself is not accepted (envelope v3 shape check). */
    public function test_rotated_keys_must_be_envelopes_signed_by_the_admin(): void
    {
        $this->grantKey($this->owner, 'old-owner-key');

        foreach (['plain ciphertext' => 'new-owner-key', 'signed by someone else' => self::envelope($this->member->id)] as $wrapped) {
            $this->rotate([['user_id' => $this->owner->id, 'wrapped_private_key' => $wrapped]])
                ->assertStatus(400)
                ->assertJsonStructure(['data' => ['member_keys.0.wrapped_private_key']]);
        }

        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'key_version' => 1]);
    }

    public function test_a_failing_rotation_changes_nothing(): void
    {
        $this->grantKey($this->owner, 'old-owner-key');
        $this->grantKey($this->member, 'old-member-key');

        $repository = Mockery::mock(app(FamilyMemberKeyRepository::class))->makePartial();
        $repository->shouldReceive('upsertMemberKey')->andThrow(new RuntimeException('write failed'));
        $this->app->instance(FamilyMemberKeyRepository::class, $repository);

        $this->rotate([
            ['user_id' => $this->owner->id, 'wrapped_private_key' => $this->wrapped('new-owner-key')],
            ['user_id' => $this->member->id, 'wrapped_private_key' => $this->wrapped('new-member-key')],
        ])->assertStatus(500);

        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'public_key' => 'family-public-key', 'key_version' => 1]);
        $this->assertDatabaseHas('family_member_keys', ['users' => $this->owner->id, 'wrapped_private_key' => 'old-owner-key']);
        $this->assertDatabaseHas('family_member_keys', ['users' => $this->member->id, 'wrapped_private_key' => 'old-member-key']);
    }

    /**
     * A rotation prepared before a member reset their credentials still carries a wrap sealed
     * to their old key. It must be refused as a whole, leaving the old key and wraps in place.
     */
    public function test_rotation_with_a_wrap_for_a_replaced_member_key_changes_nothing(): void
    {
        $this->grantKey($this->owner, 'old-owner-key');
        $this->grantKey($this->member, 'old-member-key');
        $oldMemberKey = $this->recipientKey($this->member);
        UserKey::where('users', $this->member->id)->update(['public_key' => self::rsaPublicKey('b')]);

        $this->rotate([
            ['user_id' => $this->owner->id, 'wrapped_private_key' => $this->wrapped('new-owner-key')],
            ['user_id' => $this->member->id, 'wrapped_private_key' => $this->wrapped('new-member-key'), 'recipient_public_key' => $oldMemberKey],
        ])->assertStatus(409)->assertJsonPath('data.user_id', $this->member->id);

        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'public_key' => 'family-public-key', 'key_version' => 1]);
        $this->assertDatabaseHas('family_member_keys', ['users' => $this->owner->id, 'wrapped_private_key' => 'old-owner-key']);
        $this->assertDatabaseHas('family_member_keys', ['users' => $this->member->id, 'wrapped_private_key' => 'old-member-key']);
    }

    public function test_rotation_rejects_a_duplicate_member(): void
    {
        $this->rotate([
            ['user_id' => $this->owner->id, 'wrapped_private_key' => $this->wrapped('one')],
            ['user_id' => $this->owner->id, 'wrapped_private_key' => $this->wrapped('two')],
        ])->assertStatus(400);
    }

    public function test_the_family_public_key_must_be_an_rsa_4096_key(): void
    {
        $this->grantKey($this->owner, 'old-owner-key');
        $keys = [['user_id' => $this->owner->id, 'wrapped_private_key' => $this->wrapped('new-owner-key')]];

        $this->rotate($keys, 'not-a-key')->assertStatus(400)->assertJsonStructure(['data' => ['public_key']]);
        $this->rotate($keys, self::rsa2048PublicKey())->assertStatus(400)->assertJsonStructure(['data' => ['public_key']]);

        $outsider = $this->createUser();
        $this->asUser($outsider)->postJson('/api/family', [
            'id' => self::clientId(),
            'name' => self::envelope($outsider->id),
            'public_key' => base64_encode('public-key'),
            'wrapped_private_key' => self::envelope($outsider->id),
        ])->assertStatus(400)->assertJsonStructure(['data' => ['public_key']]);
    }

    public function test_a_password_reset_puts_the_user_back_on_the_pending_list(): void
    {
        $this->grantKey($this->owner, 'owner-key');
        $this->grantKey($this->member, 'member-key-for-the-old-public-key');

        app(FamilyMemberKeyRepository::class)->deleteAllForUser($this->member->id);
        $this->assertSame(0, FamilyMemberKey::where('users', $this->member->id)->count());

        $pending = $this->asUser($this->owner)
            ->getJson("/api/family/{$this->family->id}/pending-keys")
            ->assertOk()
            ->json('data');

        $this->assertSame([$this->member->id], array_column($pending, 'user_id'));
        $this->assertDatabaseHas('family_member_keys', ['users' => $this->owner->id, 'wrapped_private_key' => 'owner-key']);
    }

    public function test_reset_credentials_drops_the_users_family_keys(): void
    {
        $this->grantKey($this->member, 'member-key-for-the-old-public-key');
        $this->grantKey($this->owner, 'owner-key');

        $email = 'reset-'.uniqid().'@example.com';
        $this->member->forceFill([
            'email' => EncryptionHelper::encryptEmail($email),
            'blind_index' => EncryptionHelper::blindIndex($email),
        ])->save();
        UserKey::factory()->create(['users' => $this->member->id]);

        $redis = app(RedisRepository::class);
        $redis->storeRedis("forgot-password:{$email}", json_encode(['email' => $email, 'otp' => '123456', 'uuid' => 'u']), 300);

        app(AuthService::class)->resetCredentials(
            email: $email,
            newSalt: self::rawSalt(),
            newAuthKey: 'new-auth-key',
            newPublicKey: self::rsaPublicKey('b'),
            newWrappedPrivateKey: 'wrapped',
            newSignPublicKey: self::ecPublicKey(),
            newWrappedSignPrivateKey: 'wrapped-sign',
            otp: '123456',
            uuid: 'u',
        );

        $this->assertDatabaseMissing('family_member_keys', ['users' => $this->member->id]);
        $this->assertDatabaseHas('family_member_keys', ['users' => $this->owner->id, 'wrapped_private_key' => 'owner-key']);
    }
}
