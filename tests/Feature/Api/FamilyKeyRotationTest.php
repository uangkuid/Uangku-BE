<?php

namespace Tests\Feature\Api;

use App\Enums\FamilyMemberStatus;
use App\Enums\RoleFamily;
use App\Exceptions\FamilyRotationException;
use App\Models\Category;
use App\Models\FamilyKey;
use App\Models\FamilyKeyRotation;
use App\Models\FamilyMember;
use App\Models\FamilyMemberKey;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Models\Wallet;
use App\Models\WalletAccess;
use App\Models\WalletSnapshot;
use App\Models\WalletTransaction;
use App\Services\FamilyRotation\FamilyRotationService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * Family key rotation re-seals the family's live data to the new key (docs/encryption.md §9.1):
 * staged until one commit applies it together with the new key, with the family's data locked for
 * writing in between.
 */
class FamilyKeyRotationTest extends TestCase
{
    use BuildsFamilies;
    use CryptoFixtures;
    use RefreshDatabase;

    private Category $category;

    private Wallet $wallet;

    private WalletAccess $access;

    /** @var array{transaction: Transaction, walletTransaction: WalletTransaction} */
    private array $live;

    /** @var array{transaction: Transaction, walletTransaction: WalletTransaction} */
    private array $deleted;

    private WalletSnapshot $oldSnapshot;

    private WalletSnapshot $latestSnapshot;

    /** @var array<string, string> The envelopes staged so far, by "table|record_id|field". */
    private array $sealed = [];

    /** The rotation started last. */
    private ?string $rotationId = null;

    /** The owner's wrap of the rotated key. */
    private ?string $ownerWrap = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();

        $type = TransactionType::create(['name' => 'Expense']);
        $this->category = Category::create(['name' => 'Food', 'transaction_types' => $type->id]);

        FamilyMemberKey::create(['family' => $this->family->id, 'users' => $this->owner->id, 'wrapped_private_key' => 'old-owner-wrap']);
        // Wallet writes look up the writer's key pair.
        $this->recipientKey($this->owner);

        $this->wallet = $this->createWallet($this->owner, $this->family);
        $this->access = WalletAccess::where('wallets', $this->wallet->id)->firstOrFail();

        $this->live = $this->recordTransaction('live-amount', 'live-note');
        $withoutNote = $this->recordTransaction('plain-amount', null);
        $this->deleted = $this->recordTransaction('deleted-amount', 'deleted-note');
        $this->deleted['transaction']->delete();
        $this->deleted['walletTransaction']->delete();

        $this->oldSnapshot = $this->snapshot($this->live['walletTransaction'], 'old-balance', 1);
        $this->latestSnapshot = $this->snapshot($withoutNote['walletTransaction'], 'latest-balance', 2);
    }

    public function test_a_rotation_re_seals_every_live_record_and_replaces_the_key_at_once(): void
    {
        $this->start()->assertOk()->assertJsonPath('data.key_version', 2);

        $manifest = $this->manifest();
        $this->assertEqualsCanonicalizing([
            'families|name|1',
            'wallets|name|1',
            'wallets|amount|1',
            'transactions|amount|1',
            'transactions|note|1',
            'transactions|amount|1',
            'wallet_snapshots|balance|2',
        ], array_map(fn (array $item) => "{$item['table']}|{$item['field']}|{$item['revision']}", $manifest));
        $this->assertNotContains($this->deleted['transaction']->id, array_column($manifest, 'record_id'));

        $this->stage($manifest)->assertOk()->assertJsonPath('data.staged', 7);
        $this->assertDatabaseHas('families', ['id' => $this->family->id, 'name' => 'ciphertext-family', 'revision' => 1]);

        $this->commit()->assertOk()->assertJsonPath('data.key_version', 2);

        $live = $this->live['transaction']->id;
        $this->assertDatabaseHas('families', ['id' => $this->family->id, 'name' => $this->sealed("families|{$this->family->id}|name"), 'revision' => 2]);
        $this->assertDatabaseHas('wallets', [
            'id' => $this->wallet->id,
            'name' => $this->sealed("wallets|{$this->wallet->id}|name"),
            'amount' => $this->sealed("wallets|{$this->wallet->id}|amount"),
            'revision' => 2,
        ]);
        $this->assertDatabaseHas('transactions', [
            'id' => $live,
            'amount' => $this->sealed("transactions|{$live}|amount"),
            'note' => $this->sealed("transactions|{$live}|note"),
            'revision' => 2,
        ]);
        $this->assertDatabaseHas('wallet_transactions', ['id' => $this->live['walletTransaction']->id, 'amount' => $this->sealed("transactions|{$live}|amount")]);
        $this->assertDatabaseHas('transactions', ['id' => $this->deleted['transaction']->id, 'amount' => 'deleted-amount', 'revision' => 1]);

        // Snapshots stay append-only: the re-sealed balance is the wallet's next snapshot.
        $this->assertDatabaseHas('wallet_snapshots', ['id' => $this->oldSnapshot->id, 'balance' => 'old-balance', 'revision' => 1]);
        $this->assertDatabaseHas('wallet_snapshots', ['id' => $this->latestSnapshot->id, 'balance' => 'latest-balance', 'revision' => 2]);
        $this->assertDatabaseHas('wallet_snapshots', [
            'wallet' => $this->wallet->id,
            'wallet_transaction' => $this->latestSnapshot->wallet_transaction,
            'balance' => $this->sealed("wallet_snapshots|{$this->wallet->id}|balance"),
            'revision' => 3,
        ]);

        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'public_key' => self::rsaPublicKey('b'), 'key_version' => 2]);
        $this->assertDatabaseHas('family_member_keys', ['family' => $this->family->id, 'users' => $this->owner->id, 'wrapped_private_key' => $this->ownerWrap()]);
        $this->assertDatabaseCount('family_key_rotations', 0);
        $this->assertDatabaseCount('family_key_rotation_records', 0);

        $this->asUser($this->owner)->putJson("/api/family/{$this->family->id}", [
            'name' => self::envelope($this->owner->id),
            'revision' => 3,
            'key_version' => 2,
        ])->assertOk();
    }

    public function test_every_family_write_is_locked_while_a_rotation_is_in_progress(): void
    {
        $other = $this->createUser();
        $invitationId = $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite")->assertOk()->json('data.id');
        $this->start()->assertOk();

        $snapshot = $this->latestSnapshot->id;
        $transaction = $this->live['transaction']->id;
        $familyWrite = ['key_version' => 1];
        $writes = [
            ['owner', 'putJson', "/api/family/{$this->family->id}", ['name' => self::envelope($this->owner->id), 'revision' => 2] + $familyWrite],
            ['owner', 'postJson', '/api/wallet', ['id' => self::clientId(), 'name' => self::envelope($this->owner->id), 'amount' => self::envelope($this->owner->id), 'family_id' => $this->family->id] + $familyWrite],
            ['owner', 'putJson', "/api/wallet/{$this->wallet->id}", ['name' => self::envelope($this->owner->id), 'amount' => self::envelope($this->owner->id), 'revision' => 2] + $familyWrite],
            ['owner', 'postJson', "/api/wallet/{$this->wallet->id}/status", ['status' => 'inactive']],
            ['owner', 'postJson', '/api/transaction', $this->transactionPayload(['transaction_id' => self::clientId(), 'snapshot_id' => $snapshot])],
            ['owner', 'putJson', "/api/transaction/{$transaction}", $this->transactionPayload(['snapshot_id' => $snapshot, 'revision' => 2])],
            ['owner', 'deleteJson', "/api/transaction/{$transaction}", ['wallet' => $this->wallet->id, 'snapshot_id' => $snapshot, 'balance' => self::envelope($this->owner->id)] + $familyWrite],
            ['owner', 'postJson', "/api/family/{$this->family->id}/invite", []],
            ['owner', 'postJson', "/api/family/{$this->family->id}/member-key", ['user_id' => $this->member->id, 'wrapped_private_key' => self::envelope($this->owner->id), 'key_version' => 1, 'recipient_public_key' => $this->recipientKey($this->member)]],
            // Revoke and leave are not here: they supersede the rotation instead of waiting for it
            // (test_a_revoke_or_leave_supersedes_the_rotation_in_progress).
            // Changed with the handover (docs/handover-reply.md §5.1): only a holder of a valid invitation
            // is told about the rotation (test_join_without_a_valid_invitation_learns_nothing_of_a_rotation).
            ['other', 'postJson', '/api/family/join', ['invitation_id' => $invitationId, 'family_id' => $this->family->id]],
        ];

        $users = ['owner' => $this->owner, 'member' => $this->member, 'other' => $other];

        foreach ($writes as [$user, $method, $url, $body]) {
            $this->asUser($users[$user])->{$method}($url, $body)
                ->assertStatus(423)
                ->assertJsonStructure(['data' => ['expires_at']]);
        }

        $this->assertDatabaseHas('families', ['id' => $this->family->id, 'name' => 'ciphertext-family', 'revision' => 1]);
        $this->assertDatabaseHas('wallets', ['id' => $this->wallet->id, 'revision' => 1, 'status' => 'active']);
        $this->assertDatabaseHas('family_members', ['user' => $this->member->id, 'family' => $this->family->id]);

        // Reads and personal data stay available.
        $this->asUser($this->member)->getJson("/api/family/{$this->family->id}/my-key")->assertOk();
        $this->asUser($this->owner)->postJson('/api/wallet', [
            'id' => self::clientId(),
            'name' => self::envelope($this->owner->id),
            'amount' => self::envelope($this->owner->id),
        ])->assertCreated();
    }

    public function test_a_family_write_must_name_the_current_key_version(): void
    {
        $url = "/api/wallet/{$this->wallet->id}";
        $body = ['name' => self::envelope($this->owner->id), 'amount' => self::envelope($this->owner->id), 'revision' => 2, 'family_id' => $this->family->id];

        $this->asUser($this->owner)->putJson($url, $body)
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['key_version']]);

        FamilyKey::where('family', $this->family->id)->update(['key_version' => 2]);

        $this->asUser($this->owner)->putJson($url, $body + ['key_version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('data.key_version', 2);
        $this->assertDatabaseHas('wallets', ['id' => $this->wallet->id, 'revision' => 1]);

        $this->asUser($this->owner)->putJson($url, $body + ['key_version' => 2])->assertOk();
        $this->assertDatabaseHas('wallets', ['id' => $this->wallet->id, 'revision' => 2]);
    }

    public function test_a_commit_without_every_record_is_refused_and_the_rotation_stays_open(): void
    {
        $this->start()->assertOk();
        $manifest = $this->manifest();
        $this->stage(array_slice($manifest, 0, 5))->assertOk();

        $this->commit()->assertStatus(409)->assertJsonPath('data.missing', 2);
        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'key_version' => 1]);
        $this->assertDatabaseHas('families', ['id' => $this->family->id, 'revision' => 1]);

        $this->stage(array_slice($manifest, 5))->assertOk();
        $this->commit()->assertOk();
        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'key_version' => 2]);
    }

    public function test_a_record_that_changed_after_staging_is_missing_at_the_commit(): void
    {
        $this->start()->assertOk();
        $this->stage($this->manifest())->assertOk();

        Wallet::whereKey($this->wallet->id)->update(['revision' => 2]);

        $this->commit()->assertStatus(409)->assertJsonPath('data.missing', 2);
        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'key_version' => 1]);
        $this->assertDatabaseHas('transactions', ['id' => $this->live['transaction']->id, 'amount' => 'live-amount', 'revision' => 1]);
    }

    public function test_staging_refuses_what_is_not_live_data_of_this_family_or_not_the_next_revision(): void
    {
        $this->start()->assertOk();
        $personal = $this->createWallet($this->owner);
        $otherFamily = $this->createFamily($this->createUser());

        $refused = [
            ['wallets', $personal->id, 'name', 2],
            ['families', $otherFamily->id, 'name', 2],
            ['transactions', $this->deleted['transaction']->id, 'amount', 2],
        ];

        foreach ($refused as [$table, $recordId, $field, $revision]) {
            $this->stageOne($table, $recordId, $field, $revision)
                ->assertStatus(400)
                ->assertJsonPath('data.record_id', $recordId);
        }

        $this->stageOne('wallets', $this->wallet->id, 'status', 2)
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['records.0.field']]);

        $this->stageOne('wallets', $this->wallet->id, 'name', 3)
            ->assertStatus(409)
            ->assertJsonPath('data.revision', 1);

        $this->stageOne('wallet_snapshots', $this->wallet->id, 'balance', 2)
            ->assertStatus(409)
            ->assertJsonPath('data.revision', 2);

        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/rotation/records", ['rotation_id' => $this->rotationId, 'records' => [[
            'table' => 'families',
            'record_id' => $this->family->id,
            'field' => 'name',
            'revision' => 2,
            'envelope' => self::envelope($this->member->id),
        ]]])->assertStatus(400)->assertJsonStructure(['data' => ['records.0.envelope']]);

        $this->assertDatabaseCount('family_key_rotation_records', 0);
    }

    public function test_a_late_request_of_an_aborted_rotation_does_not_land_on_its_successor(): void
    {
        $url = "/api/family/{$this->family->id}/rotation";
        $aborted = $this->start()->assertOk()->json('data.id');
        $this->asUser($this->owner)->deleteJson($url)->assertOk();
        $current = $this->start()->assertOk()->json('data.id');

        $batch = fn (string $rotationId) => ['rotation_id' => $rotationId, 'records' => [[
            'table' => 'families',
            'record_id' => $this->family->id,
            'field' => 'name',
            'revision' => 2,
            'envelope' => self::envelope($this->owner->id),
        ]]];

        $this->asUser($this->owner)->postJson("{$url}/records", $batch($aborted))
            ->assertStatus(409)
            ->assertJsonPath('data.reason', 'rotation_replaced');
        $this->assertDatabaseCount('family_key_rotation_records', 0);

        // A carry-over commit that names its rotation is fenced the same way.
        $this->asUser($this->owner)->postJson("{$url}/commit", [
            'rotation_id' => $aborted,
            'public_key' => self::rsaPublicKey('b'),
            'key_version' => 2,
            'member_keys' => [['user_id' => $this->owner->id, 'wrapped_private_key' => self::envelope($this->owner->id), 'recipient_public_key' => $this->recipientKey($this->owner)]],
        ])->assertStatus(409)->assertJsonPath('data.reason', 'rotation_replaced');

        // UUIDs compare without regard to letter case.
        $this->asUser($this->owner)->postJson("{$url}/records", $batch(strtoupper($current)))->assertOk();
    }

    public function test_a_batch_or_commit_that_does_not_name_its_rotation_is_refused(): void
    {
        $this->start()->assertOk();
        $manifest = $this->manifest();
        $this->stage($manifest)->assertOk();
        $current = $this->rotationId;

        // Every record is staged, so nothing but the missing id stands between this commit and the family key.
        foreach ([null, '', 'not-a-uuid'] as $rotationId) {
            $this->rotationId = $rotationId;

            $this->stage($manifest)->assertStatus(400)->assertJsonStructure(['data' => ['rotation_id']]);
            $this->commit()->assertStatus(400)->assertJsonStructure(['data' => ['rotation_id']]);
        }

        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'key_version' => 1]);
        $this->assertDatabaseHas('family_key_rotations', ['id' => $current]);
    }

    public function test_only_the_admin_who_started_the_rotation_can_continue_it(): void
    {
        FamilyMember::where('user', $this->member->id)->update(['role' => RoleFamily::Admin->value]);
        $this->start()->assertOk();
        $url = "/api/family/{$this->family->id}/rotation";

        $this->asUser($this->member)->getJson("{$url}/records")->assertStatus(403);
        $this->asUser($this->member)->postJson("{$url}/records", ['rotation_id' => $this->rotationId, 'records' => [[
            'table' => 'families', 'record_id' => $this->family->id, 'field' => 'name', 'revision' => 2, 'envelope' => self::envelope($this->member->id),
        ]]])->assertStatus(403);
        $this->asUser($this->member)->postJson("{$url}/commit", [
            'rotation_id' => $this->rotationId,
            'public_key' => self::rsaPublicKey('b'),
            'key_version' => 2,
            'member_keys' => [['user_id' => $this->owner->id, 'wrapped_private_key' => self::envelope($this->member->id), 'recipient_public_key' => $this->recipientKey($this->owner)]],
        ])->assertStatus(403);

        $this->asUser($this->member)->postJson($url, ['key_version' => 2])
            ->assertStatus(409)
            ->assertJsonPath('data.started_by', $this->owner->id);

        // Any admin can abort a stuck rotation.
        $this->asUser($this->member)->deleteJson($url)->assertOk();
        $this->assertDatabaseCount('family_key_rotations', 0);
    }

    public function test_plain_members_cannot_rotate(): void
    {
        $this->asUser($this->member)->postJson("/api/family/{$this->family->id}/rotation", ['key_version' => 2])->assertStatus(403);
        $this->assertDatabaseCount('family_key_rotations', 0);
    }

    public function test_a_rotation_must_name_the_next_key_version(): void
    {
        $this->start(3)->assertStatus(409)->assertJsonPath('data.key_version', 1);
        $this->start(1)->assertStatus(400)->assertJsonStructure(['data' => ['key_version']]);
        $this->assertDatabaseCount('family_key_rotations', 0);
    }

    public function test_an_abort_releases_the_lock_and_changes_nothing(): void
    {
        $this->start()->assertOk();
        $this->stage($this->manifest())->assertOk();

        $this->asUser($this->owner)->deleteJson("/api/family/{$this->family->id}/rotation")->assertOk();

        $this->assertDatabaseCount('family_key_rotations', 0);
        $this->assertDatabaseCount('family_key_rotation_records', 0);
        $this->assertDatabaseHas('families', ['id' => $this->family->id, 'name' => 'ciphertext-family', 'revision' => 1]);
        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'key_version' => 1]);
        $this->assertDatabaseCount('wallet_snapshots', 2);

        $this->asUser($this->owner)->putJson("/api/family/{$this->family->id}", [
            'name' => self::envelope($this->owner->id), 'revision' => 2, 'key_version' => 1,
        ])->assertOk();
    }

    public function test_an_expired_rotation_counts_as_aborted(): void
    {
        $this->start()->assertOk();
        $this->stage($this->manifest())->assertOk();

        $this->travel(16)->minutes();

        $this->asUser($this->owner)->putJson("/api/family/{$this->family->id}", [
            'name' => self::envelope($this->owner->id), 'revision' => 2, 'key_version' => 1,
        ])->assertOk();
        $this->commit()->assertStatus(404);
        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'key_version' => 1]);

        $this->start()->assertOk();
        $this->assertDatabaseCount('family_key_rotations', 1);
        $this->assertDatabaseCount('family_key_rotation_records', 0);
    }

    public function test_an_expired_rotation_cannot_be_revived_by_more_activity(): void
    {
        $this->start()->assertOk();
        $item = $this->manifest()[0];

        $this->travel(16)->minutes();

        $this->asUser($this->owner)->getJson("/api/family/{$this->family->id}/rotation/records")->assertStatus(404);
        $this->stageOne($item['table'], $item['record_id'], $item['field'], $item['revision'] + 1)->assertStatus(404);
        $this->assertDatabaseCount('family_key_rotation_records', 0);

        $this->asUser($this->owner)->postJson("/api/wallet/{$this->wallet->id}/status", ['status' => 'inactive'])->assertOk();
    }

    public function test_a_renewal_that_gets_the_lock_after_the_deadline_does_not_revive_the_rotation(): void
    {
        $this->start()->assertOk();
        $expiresAt = FamilyKeyRotation::where('family', $this->family->id)->value('expires_at');

        // Stand-in for a second connection holding the row (a staging batch) until past the deadline:
        // the clock moves on the moment the renewal's locked read of the deadline returns. Matched on
        // that read rather than on `for update`, which SQLite (CI) leaves out of the SQL.
        $waited = false;
        DB::listen(function (QueryExecuted $query) use (&$waited) {
            if (! $waited && preg_match('/^select [`"]?expires_at[`"]? from [`"]?family_key_rotations[`"]?/i', $query->sql) === 1) {
                $waited = true;
                $this->travel(16)->minutes();
            }
        });

        $this->asUser($this->owner)->getJson("/api/family/{$this->family->id}/rotation/records")->assertStatus(404);

        $this->assertTrue($waited);
        $this->assertTrue($expiresAt->equalTo(FamilyKeyRotation::where('family', $this->family->id)->value('expires_at')));
        $this->asUser($this->owner)->postJson("/api/wallet/{$this->wallet->id}/status", ['status' => 'inactive'])->assertOk();
    }

    public function test_a_commit_that_gets_the_lock_after_the_deadline_changes_nothing(): void
    {
        $this->start()->assertOk();
        $this->stage($this->manifest())->assertOk();

        // Stand-in for a staging batch holding the rotation row past the deadline: the clock moves on
        // the moment the commit's locked read of the rotation returns.
        $waited = false;
        DB::listen(function (QueryExecuted $query) use (&$waited) {
            if (! $waited && preg_match('/^select \* from [`"]?family_key_rotations[`"]? where [`"]?family[`"]? = \? limit 1/i', $query->sql) === 1) {
                $waited = true;
                $this->travel(16)->minutes();
            }
        });

        $this->commit()->assertStatus(404);

        $this->assertTrue($waited);
        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'key_version' => 1]);
        $this->assertDatabaseHas('families', ['id' => $this->family->id, 'name' => 'ciphertext-family', 'revision' => 1]);
        $this->assertDatabaseCount('wallet_snapshots', 2);
    }

    public function test_a_revoke_or_leave_supersedes_the_rotation_in_progress(): void
    {
        $changes = [
            fn () => $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/admin/{$this->member->id}/revoke"),
            fn () => $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/member/{$this->member->id}/revoke"),
        ];

        FamilyMember::where('user', $this->member->id)->update(['role' => RoleFamily::Admin->value]);

        foreach ($changes as $change) {
            $this->start()->assertOk();
            $this->stage($this->manifest())->assertOk();

            $change()->assertOk();

            $this->assertDatabaseCount('family_key_rotations', 0);
            $this->assertDatabaseCount('family_key_rotation_records', 0);
            $this->commit()->assertStatus(404);
        }

        $this->assertDatabaseHas('family_members', ['user' => $this->member->id, 'family' => $this->family->id, 'status' => FamilyMemberStatus::Revoked->value]);
        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'key_version' => 1]);
    }

    public function test_a_repeated_admin_revoke_changes_nothing_and_keeps_the_rotation(): void
    {
        FamilyMember::where('user', $this->member->id)->update(['role' => RoleFamily::Admin->value]);
        $url = "/api/family/{$this->family->id}/admin/{$this->member->id}/revoke";

        $this->asUser($this->owner)->postJson($url)->assertOk();

        $this->start()->assertOk();
        $this->stage($this->manifest())->assertOk();

        $this->asUser($this->owner)->postJson($url)->assertStatus(400);

        $this->assertDatabaseCount('family_key_rotations', 1);
        $this->commit()->assertOk();
    }

    public function test_an_admin_demoted_while_their_revoke_waits_cannot_revoke_or_drop_the_rotation(): void
    {
        $target = $this->createUser();
        FamilyMember::create(['user' => $target->id, 'family' => $this->family->id, 'role' => RoleFamily::Admin->value, 'status' => FamilyMemberStatus::Active->value]);
        FamilyMember::where('user', $this->member->id)->update(['role' => RoleFamily::Admin->value]);

        $this->start()->assertOk();

        // Stand-in for an earlier revoke demoting the caller while this request waited for the
        // family key lock: the role changes the moment that lock is granted.
        $demoted = false;
        DB::listen(function (QueryExecuted $query) use (&$demoted) {
            if (! $demoted && preg_match('/^select [`"]?id[`"]? from [`"]?family_keys[`"]?/i', $query->sql) === 1) {
                $demoted = true;
                FamilyMember::where('user', $this->member->id)->update(['role' => RoleFamily::Member->value]);
            }
        });

        $this->asUser($this->member)->postJson("/api/family/{$this->family->id}/admin/{$target->id}/revoke")->assertForbidden();

        $this->assertTrue($demoted);
        $this->assertDatabaseHas('family_members', ['user' => $target->id, 'role' => RoleFamily::Admin->value]);
        $this->assertDatabaseCount('family_key_rotations', 1);
    }

    public function test_an_admin_demoted_while_their_abort_waits_cannot_drop_the_rotation(): void
    {
        FamilyMember::where('user', $this->member->id)->update(['role' => RoleFamily::Admin->value]);
        $this->start()->assertOk();

        // The role changes the moment the abort gets the family key lock, its first read of that row.
        $demoted = false;
        DB::listen(function (QueryExecuted $query) use (&$demoted) {
            if (! $demoted && preg_match('/^select \* from [`"]?family_keys[`"]?/i', $query->sql) === 1) {
                $demoted = true;
                FamilyMember::where('user', $this->member->id)->update(['role' => RoleFamily::Member->value]);
            }
        });

        try {
            app(FamilyRotationService::class)->abort($this->family->id, $this->member->id);
            $this->fail('A caller who is no longer an admin aborted the rotation.');
        } catch (FamilyRotationException $e) {
            $this->assertSame(403, $e->status);
        }

        $this->assertTrue($demoted);
        $this->assertDatabaseCount('family_key_rotations', 1);
    }

    public function test_the_write_gate_judges_the_deadline_after_waiting_for_the_rotation_row(): void
    {
        $this->start()->assertOk();

        // Stand-in for a write that waited behind a deadline extension until past the deadline: the
        // clock moves on the moment the gate's locked read of the rotation returns.
        $waited = false;
        DB::listen(function (QueryExecuted $query) use (&$waited) {
            if (! $waited && preg_match('/^select \* from [`"]?family_key_rotations[`"]? where [`"]?family[`"]? = \? limit 1/i', $query->sql) === 1) {
                $waited = true;
                $this->travel(16)->minutes();
            }
        });

        $this->asUser($this->owner)->postJson("/api/wallet/{$this->wallet->id}/status", ['status' => 'inactive'])->assertOk();

        $this->assertTrue($waited);
    }

    public function test_a_leave_whose_membership_already_ended_keeps_the_rotation(): void
    {
        $this->start()->assertOk();

        // Stand-in for a concurrent revoke ending the membership while this leave waited for the
        // family key lock: the status changes the moment that lock is granted.
        $ended = false;
        DB::listen(function (QueryExecuted $query) use (&$ended) {
            if (! $ended && preg_match('/^select [`"]?id[`"]? from [`"]?family_keys[`"]?/i', $query->sql) === 1) {
                $ended = true;
                FamilyMember::where('user', $this->member->id)->update(['status' => FamilyMemberStatus::Revoked->value]);
            }
        });

        $this->asUser($this->member)->postJson("/api/family/{$this->family->id}/leave")->assertStatus(400);

        $this->assertTrue($ended);
        $this->assertDatabaseCount('family_key_rotations', 1);
    }

    public function test_a_member_can_leave_while_a_rotation_is_in_progress(): void
    {
        $this->start()->assertOk();

        $this->asUser($this->member)->postJson("/api/family/{$this->family->id}/leave")->assertOk();

        $this->assertDatabaseCount('family_key_rotations', 0);
        $this->assertDatabaseHas('family_members', ['user' => $this->member->id, 'family' => $this->family->id, 'status' => FamilyMemberStatus::Left->value]);
    }

    public function test_a_refused_revoke_keeps_the_rotation(): void
    {
        $this->start()->assertOk();
        $this->stage($this->manifest())->assertOk();

        $this->asUser($this->owner)
            ->postJson("/api/family/{$this->family->id}/member/{$this->createUser()->id}/revoke")
            ->assertStatus(400);

        $this->assertDatabaseCount('family_key_rotations', 1);
        $this->commit()->assertOk();
    }

    public function test_an_abort_without_a_rotation_in_progress_is_not_found(): void
    {
        $url = "/api/family/{$this->family->id}/rotation";

        $this->asUser($this->owner)->deleteJson($url)->assertStatus(404);

        $this->start()->assertOk();
        $this->travel(16)->minutes();

        $this->asUser($this->owner)->deleteJson($url)->assertStatus(404);
        $this->assertDatabaseCount('family_key_rotations', 0);
    }

    public function test_an_abort_after_the_commit_reports_nothing_to_abort(): void
    {
        $this->start()->assertOk();
        $this->stage($this->manifest())->assertOk();
        $this->commit()->assertOk();

        $this->asUser($this->owner)->deleteJson("/api/family/{$this->family->id}/rotation")->assertStatus(404);
        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'key_version' => 2]);
    }

    public function test_activity_extends_the_rotation(): void
    {
        $this->start()->assertOk();

        $this->travel(10)->minutes();
        $this->manifest();
        $this->travel(10)->minutes();

        $this->asUser($this->owner)->postJson("/api/wallet/{$this->wallet->id}/status", ['status' => 'inactive'])->assertStatus(423);
    }

    public function test_rotate_key_is_gone(): void
    {
        $response = $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/rotate-key", [
            'public_key' => self::rsaPublicKey('b'),
            'key_version' => 2,
            'member_keys' => [['user_id' => $this->owner->id, 'wrapped_private_key' => $this->ownerWrap(), 'recipient_public_key' => $this->recipientKey($this->owner)]],
        ]);

        $this->assertContains($response->status(), [404, 405]);

        $this->assertDatabaseHas('family_keys', ['family' => $this->family->id, 'key_version' => 1]);
    }

    private function start(int $keyVersion = 2): TestResponse
    {
        $response = $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/rotation", ['key_version' => $keyVersion]);

        if ($response->isOk()) {
            $this->rotationId = $response->json('data.id');
        }

        return $response;
    }

    /**
     * @return list<array{table: string, record_id: string, field: string, scope: string, revision: int, envelope: string}>
     */
    private function manifest(): array
    {
        return $this->asUser($this->owner)
            ->getJson("/api/family/{$this->family->id}/rotation/records")
            ->assertOk()
            ->json('data.data');
    }

    /**
     * @param  list<array{table: string, record_id: string, field: string, revision: int}>  $items
     */
    private function stage(array $items): TestResponse
    {
        return $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/rotation/records", [
            'rotation_id' => $this->rotationId,
            'records' => array_map(fn (array $item) => [
                'table' => $item['table'],
                'record_id' => $item['record_id'],
                'field' => $item['field'],
                'revision' => $item['revision'] + 1,
                'envelope' => $this->sealed["{$item['table']}|{$item['record_id']}|{$item['field']}"] = self::envelope($this->owner->id),
            ], array_values($items)),
        ]);
    }

    private function stageOne(string $table, string $recordId, string $field, int $revision): TestResponse
    {
        return $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/rotation/records", ['rotation_id' => $this->rotationId, 'records' => [[
            'table' => $table,
            'record_id' => $recordId,
            'field' => $field,
            'revision' => $revision,
            'envelope' => self::envelope($this->owner->id),
        ]]]);
    }

    private function commit(): TestResponse
    {
        return $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/rotation/commit", [
            'rotation_id' => $this->rotationId,
            'public_key' => self::rsaPublicKey('b'),
            'key_version' => 2,
            'member_keys' => [['user_id' => $this->owner->id, 'wrapped_private_key' => $this->ownerWrap(), 'recipient_public_key' => $this->recipientKey($this->owner)]],
        ]);
    }

    /** The envelope staged for one field. */
    private function sealed(string $key): string
    {
        return $this->sealed[$key];
    }

    private function ownerWrap(): string
    {
        return $this->ownerWrap ??= self::envelope($this->owner->id);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function transactionPayload(array $extra): array
    {
        return [
            'key_version' => 1,
            'wallet' => $this->wallet->id,
            'category' => $this->category->id,
            'transaction_type' => $this->category->transaction_types,
            'amount' => self::envelope($this->owner->id),
            'balance' => self::envelope($this->owner->id),
            ...$extra,
        ];
    }

    /**
     * @return array{transaction: Transaction, walletTransaction: WalletTransaction}
     */
    private function recordTransaction(string $amount, ?string $note): array
    {
        $transaction = Transaction::create([
            'users' => $this->owner->id,
            'categories' => $this->category->id,
            'transaction_type' => $this->category->transaction_types,
            'amount' => $amount,
            'note' => $note,
        ]);

        $walletTransaction = WalletTransaction::create([
            'wallets' => $this->wallet->id,
            'access' => $this->access->id,
            'transaction_type' => $this->category->transaction_types,
            'transaction_id' => $transaction->id,
            'amount' => $amount,
            'updated_by' => $this->owner->id,
        ]);

        return compact('transaction', 'walletTransaction');
    }

    private function snapshot(WalletTransaction $walletTransaction, string $balance, int $revision): WalletSnapshot
    {
        return WalletSnapshot::create([
            'wallet' => $this->wallet->id,
            'wallet_transaction' => $walletTransaction->id,
            'balance' => $balance,
            'revision' => $revision,
        ]);
    }
}
