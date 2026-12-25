<?php

namespace Tests\Feature\Api;

use App\Enums\RoleWallet;
use App\Models\Category;
use App\Models\FamilyKey;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Models\User;
use App\Models\UserKey;
use App\Models\Wallet;
use App\Models\WalletSnapshot;
use App\Repositories\WalletSnapshot\WalletSnapshotRepository;
use App\Repositories\WalletSnapshot\WalletSnapshotRepositoryImplement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * What the server enforces for envelope v3 (docs/encryption.md §4.3) without holding keys:
 * client-chosen record ids, envelopes in the right shape and signed by the requesting user
 * (kid), revisions that only move up by one, and public keys only for people one shares a
 * family or wallet with. Whether a signature is valid is for the reading clients to check.
 */
class EnvelopeV3ApiTest extends TestCase
{
    use BuildsFamilies;
    use CryptoFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
        UserKey::factory()->create(['users' => $this->owner->id]);
        UserKey::factory()->create(['users' => $this->member->id, 'sign_public_key' => self::ecPublicKey()]);
    }

    // --- wallets -----------------------------------------------------------------------------

    public function test_a_wallet_is_created_under_the_id_the_client_chose(): void
    {
        $id = self::clientId();
        $name = self::envelope($this->owner->id, 'Cash');

        $this->asUser($this->owner)
            ->postJson('/api/wallet', ['id' => $id, 'name' => $name, 'amount' => self::envelope($this->owner->id)])
            ->assertCreated()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.revision', 1);

        $this->assertDatabaseHas('wallets', ['id' => $id, 'name' => $name, 'revision' => 1]);
    }

    public function test_a_wallet_id_must_be_a_new_lowercase_uuid(): void
    {
        $taken = $this->createWallet($this->owner)->id;

        foreach (['taken' => $taken, 'upper case' => strtoupper(self::clientId()), 'not a uuid' => 'wallet-1', 'missing' => null] as $id) {
            $this->asUser($this->owner)
                ->postJson('/api/wallet', ['id' => $id, 'name' => self::envelope($this->owner->id), 'amount' => self::envelope($this->owner->id)])
                ->assertStatus(400)
                ->assertJsonStructure(['data' => ['id']]);
        }

        $this->assertDatabaseCount('wallets', 1);
    }

    public function test_wallet_fields_must_be_envelopes_written_by_the_caller(): void
    {
        $cases = [
            'plain ciphertext' => 'ciphertext-name',
            'written by someone else' => self::envelope($this->member->id),
            'an old v2 envelope' => json_encode(['v' => 2, 'ek' => null, 'ct' => base64_encode("\x02".random_bytes(40))]),
        ];

        foreach ($cases as $name) {
            $this->asUser($this->owner)
                ->postJson('/api/wallet', ['id' => self::clientId(), 'name' => $name, 'amount' => self::envelope($this->owner->id)])
                ->assertStatus(400)
                ->assertJsonStructure(['data' => ['name']]);
        }

        $this->assertDatabaseCount('wallets', 0);
    }

    public function test_a_wallet_rename_must_name_the_next_revision(): void
    {
        $wallet = $this->ownWallet();

        $this->rename($wallet, 3)->assertStatus(409)->assertJsonPath('data.revision', 1);
        $this->rename($wallet, 1)->assertStatus(400)->assertJsonStructure(['data' => ['revision']]);
        $this->assertDatabaseHas('wallets', ['id' => $wallet->id, 'name' => 'ciphertext-wallet', 'revision' => 1]);

        $name = self::envelope($this->owner->id, 'renamed');
        $this->rename($wallet, 2, $name)->assertOk()->assertJsonPath('data.revision', 2);
        $this->assertDatabaseHas('wallets', ['id' => $wallet->id, 'name' => $name, 'revision' => 2]);

        // A second writer that sealed for revision 2 as well loses, and learns the stored one.
        $this->rename($wallet, 2)->assertStatus(409)->assertJsonPath('data.revision', 2);
        $this->assertDatabaseHas('wallets', ['id' => $wallet->id, 'name' => $name]);
    }

    /** name and amount are both bound to wallets.revision, so a rename re-seals the amount too. */
    public function test_a_wallet_rename_also_stores_the_amount_sealed_for_the_new_revision(): void
    {
        $wallet = $this->ownWallet();

        $this->asUser($this->owner)
            ->putJson("/api/wallet/{$wallet->id}", ['name' => self::envelope($this->owner->id), 'revision' => 2])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['amount']]);
        $this->rename($wallet, 2, amount: self::envelope($this->member->id))
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['amount']]);
        $this->assertDatabaseHas('wallets', ['id' => $wallet->id, 'revision' => 1]);

        $this->rename($wallet, 2, $name = self::envelope($this->owner->id, 'renamed'), $amount = self::envelope($this->owner->id, '100'))
            ->assertOk();
        $this->assertDatabaseHas('wallets', ['id' => $wallet->id, 'name' => $name, 'amount' => $amount, 'revision' => 2]);
    }

    public function test_the_wallet_list_reports_the_revision(): void
    {
        $wallet = $this->ownWallet();
        $this->rename($wallet, 2)->assertOk();

        $this->asUser($this->owner)->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('data.0.id', $wallet->id)
            ->assertJsonPath('data.0.revision', 2);
    }

    // --- transactions and snapshots ----------------------------------------------------------

    public function test_snapshots_are_numbered_per_wallet_and_take_the_clients_balance(): void
    {
        $wallet = $this->ownWallet();

        $first = $this->record($wallet)->assertCreated()
            ->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.snapshot.revision', 1);

        $balance = self::envelope($this->owner->id, '75000');
        $this->record($wallet, ['snapshot_id' => $first->json('data.snapshot.id'), 'balance' => $balance])
            ->assertCreated()
            ->assertJsonPath('data.snapshot.revision', 2);

        $this->assertSame([1, 2], WalletSnapshot::where('wallet', $wallet->id)->orderBy('revision')->pluck('revision')->all());
        $this->assertDatabaseHas('wallet_snapshots', ['wallet' => $wallet->id, 'revision' => 2, 'balance' => $balance]);

        $this->asUser($this->owner)->getJson("/api/wallet/{$wallet->id}/snapshot")
            ->assertOk()
            ->assertJsonPath('data.revision', 2)
            ->assertJsonPath('data.balance', $balance);
    }

    /** Two writers read the same last snapshot: the one that loses the unique (wallet, revision) gets 400. */
    public function test_a_lost_snapshot_race_is_an_outdated_snapshot_and_rolls_back(): void
    {
        // Bound before the first request, so every service resolved later reads through it.
        $snapshots = new class(new WalletSnapshot) extends WalletSnapshotRepositoryImplement
        {
            public ?WalletSnapshot $stale = null;

            public function getLastSnapshot(string $walletId): ?WalletSnapshot
            {
                return $this->stale ?? parent::getLastSnapshot($walletId);
            }
        };
        $this->app->instance(WalletSnapshotRepository::class, $snapshots);

        $wallet = $this->ownWallet();
        $first = $this->record($wallet)->assertCreated();
        $stale = WalletSnapshot::find($first->json('data.snapshot.id'));

        // The other writer committed revision 2 after this request read revision 1 as the last one.
        WalletSnapshot::create(['wallet' => $wallet->id, 'wallet_transaction' => $stale->wallet_transaction, 'balance' => 'other', 'revision' => 2]);
        $snapshots->stale = $stale;

        $this->record($wallet, ['snapshot_id' => $stale->id, 'transaction_id' => $lost = self::clientId()])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Snapshot not found or does not match the last snapshot');

        $this->assertDatabaseMissing('transactions', ['id' => $lost]);
        $this->assertSame(1, Transaction::count());
    }

    /**
     * The balance used to fall back to the transaction amount. That envelope carries the
     * transaction's context, so it would never open as a snapshot: the balance is required.
     */
    public function test_a_transaction_needs_its_id_and_the_new_balance(): void
    {
        $wallet = $this->ownWallet();

        $this->record($wallet, ['balance' => null])->assertStatus(400)->assertJsonStructure(['data' => ['balance']]);
        $this->record($wallet, ['transaction_id' => null])->assertStatus(400)->assertJsonStructure(['data' => ['transaction_id']]);
        $this->record($wallet, ['amount' => 'ciphertext'])->assertStatus(400)->assertJsonStructure(['data' => ['amount']]);
        $this->record($wallet, ['description' => self::envelope($this->member->id)])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['description']]);

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('wallet_snapshots', 0);
    }

    public function test_a_transaction_id_cannot_be_reused(): void
    {
        $wallet = $this->ownWallet();
        $first = $this->record($wallet)->assertCreated();

        $this->record($wallet, ['transaction_id' => $first->json('data.id'), 'snapshot_id' => $first->json('data.snapshot.id')])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['transaction_id']]);

        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_a_transaction_update_must_name_the_next_revision(): void
    {
        $wallet = $this->ownWallet();
        $created = $this->record($wallet)->assertCreated();
        $id = $created->json('data.id');
        $amount = Transaction::find($id)->amount;

        $this->edit($wallet, $id, $created->json('data.snapshot.id'), 3)
            ->assertStatus(409)
            ->assertJsonPath('data.revision', 1);

        // Nothing of the rejected update stays behind, no snapshot either.
        $this->assertDatabaseHas('transactions', ['id' => $id, 'amount' => $amount, 'revision' => 1]);
        $this->assertDatabaseCount('wallet_snapshots', 1);

        $this->edit($wallet, $id, $created->json('data.snapshot.id'), 2)->assertOk();
        $this->assertDatabaseHas('transactions', ['id' => $id, 'revision' => 2]);
        $this->assertDatabaseCount('wallet_snapshots', 2);
    }

    /** The old note was sealed for the old revision, so leaving it out clears it. */
    public function test_a_transaction_update_without_a_note_clears_it(): void
    {
        $wallet = $this->ownWallet();
        $created = $this->record($wallet, ['description' => self::envelope($this->owner->id, 'lunch')])->assertCreated();

        $this->edit($wallet, $created->json('data.id'), $created->json('data.snapshot.id'), 2, ['description' => null])->assertOk();

        $this->assertDatabaseHas('transactions', ['id' => $created->json('data.id'), 'note' => null]);
    }

    public function test_a_transaction_update_clears_the_subcategory_only_for_an_explicit_null(): void
    {
        $wallet = $this->ownWallet();
        $subCategory = SubCategory::create(['name' => 'Coffee', 'categories' => $this->category()->id, 'users' => $this->owner->id]);
        $created = $this->record($wallet, ['sub_category_id' => $subCategory->id])->assertCreated();
        $id = $created->json('data.id');
        $payload = fn (string $snapshotId, int $revision): array => [
            'wallet' => $wallet->id,
            'category' => $this->category()->id,
            'snapshot_id' => $snapshotId,
            'revision' => $revision,
            'amount' => self::envelope($this->owner->id, '30000'),
            'balance' => self::envelope($this->owner->id, '30000'),
        ];

        $this->putJson("/api/transaction/{$id}", $payload($created->json('data.snapshot.id'), 2))->assertOk();
        $this->assertDatabaseHas('transactions', ['id' => $id, 'sub_categories' => $subCategory->id]);

        $latest = WalletSnapshot::where('wallet', $wallet->id)->where('revision', 2)->value('id');
        $this->putJson("/api/transaction/{$id}", [...$payload($latest, 3), 'sub_category_id' => null])->assertOk();
        $this->assertDatabaseHas('transactions', ['id' => $id, 'sub_categories' => null, 'revision' => 3]);
    }

    // --- families ----------------------------------------------------------------------------

    public function test_a_family_is_created_under_the_id_the_client_chose(): void
    {
        $founder = $this->createUser();
        $id = self::clientId();

        $this->asUser($founder)->postJson('/api/family', [
            'id' => $id,
            'name' => self::envelope($founder->id),
            'public_key' => self::rsaPublicKey(),
            'wrapped_private_key' => $wrapped = self::envelope($founder->id),
        ])
            // Changed with the handover (docs/handover-reply.md §2.7): the HTTP status matches the body.
            ->assertCreated()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.key_version', 1);

        $this->assertDatabaseHas('families', ['id' => $id, 'revision' => 1]);
        $this->assertDatabaseHas('family_keys', ['family' => $id, 'key_version' => 1]);
        $this->assertDatabaseHas('family_member_keys', ['family' => $id, 'users' => $founder->id, 'wrapped_private_key' => $wrapped]);
    }

    public function test_family_fields_must_be_envelopes_written_by_the_caller(): void
    {
        $founder = $this->createUser();

        foreach (['name', 'wrapped_private_key'] as $field) {
            $this->asUser($founder)->postJson('/api/family', [
                'id' => self::clientId(),
                'name' => self::envelope($founder->id),
                'public_key' => self::rsaPublicKey(),
                'wrapped_private_key' => self::envelope($founder->id),
                $field => self::envelope($this->owner->id),
            ])->assertStatus(400)->assertJsonStructure(['data' => [$field]]);
        }

        $this->assertDatabaseMissing('family_members', ['user' => $founder->id]);
    }

    public function test_a_family_rename_must_name_the_next_revision(): void
    {
        $url = "/api/family/{$this->family->id}";

        // Changed with the contract (docs/encryption.md §9.1): writes to family data name the family key version they
        // were sealed to.
        $this->asUser($this->owner)->putJson($url, ['name' => self::envelope($this->owner->id), 'revision' => 5, 'key_version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('data.revision', 1);

        $this->asUser($this->owner)->putJson($url, ['name' => self::envelope($this->member->id), 'revision' => 2, 'key_version' => 1])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['name']]);

        $this->asUser($this->owner)->putJson($url, ['name' => $name = self::envelope($this->owner->id), 'revision' => 2, 'key_version' => 1])
            ->assertOk()
            ->assertJsonPath('data.revision', 2);

        $this->assertDatabaseHas('families', ['id' => $this->family->id, 'name' => $name, 'revision' => 2]);
        $this->asUser($this->owner)->getJson($url)->assertOk()->assertJsonPath('data.revision', 2);
    }

    public function test_a_granted_family_key_is_an_envelope_signed_by_the_admin(): void
    {
        $url = "/api/family/{$this->family->id}/member-key";

        $this->asUser($this->owner)
            ->postJson($url, ['user_id' => $this->member->id, 'wrapped_private_key' => 'ciphertext', 'key_version' => 1, 'recipient_public_key' => $this->memberPublicKey()])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['wrapped_private_key']]);

        // Changed with the contract: a grant names the key version and the member key it was sealed for.
        $this->asUser($this->owner)
            ->postJson($url, ['user_id' => $this->member->id, 'wrapped_private_key' => $wrapped = self::envelope($this->owner->id), 'key_version' => 1, 'recipient_public_key' => $this->memberPublicKey()])
            ->assertOk();

        $this->asUser($this->member)->getJson("/api/family/{$this->family->id}/my-key")
            ->assertOk()
            ->assertJsonPath('data.key_status', 'granted')
            ->assertJsonPath('data.key_version', 1)
            ->assertJsonPath('data.wrapped_private_key', $wrapped);
    }

    /** A wrap sealed for a key that has since been rotated must not be stored under the new version. */
    public function test_a_grant_for_another_key_version_is_a_conflict(): void
    {
        $url = "/api/family/{$this->family->id}/member-key";
        FamilyKey::where('family', $this->family->id)->update(['key_version' => 2]);

        $this->asUser($this->owner)
            ->postJson($url, ['user_id' => $this->member->id, 'wrapped_private_key' => self::envelope($this->owner->id), 'recipient_public_key' => $this->memberPublicKey()])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['key_version']]);

        $this->asUser($this->owner)
            ->postJson($url, ['user_id' => $this->member->id, 'wrapped_private_key' => self::envelope($this->owner->id), 'key_version' => 1, 'recipient_public_key' => $this->memberPublicKey()])
            ->assertStatus(409)
            ->assertJsonPath('data.key_version', 2);

        $this->assertDatabaseMissing('family_member_keys', ['family' => $this->family->id, 'users' => $this->member->id]);
        $this->asUser($this->member)->getJson("/api/family/{$this->family->id}/my-key")
            ->assertOk()
            ->assertJsonPath('data.key_status', 'pending');
    }

    /**
     * The admin wrapped the family key to the member's key, then the member reset their
     * credentials (new keypair) before the grant arrived. Their new private key could never open
     * the wrap, so it must not be stored nor take the member off the pending list.
     */
    public function test_a_grant_for_the_members_replaced_key_is_a_conflict(): void
    {
        $url = "/api/family/{$this->family->id}/member-key";
        $oldKey = $this->memberPublicKey();
        UserKey::where('users', $this->member->id)->update(['public_key' => self::rsaPublicKey('b')]);

        $this->asUser($this->owner)
            ->postJson($url, ['user_id' => $this->member->id, 'wrapped_private_key' => self::envelope($this->owner->id), 'key_version' => 1])
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['recipient_public_key']]);

        $this->asUser($this->owner)
            ->postJson($url, ['user_id' => $this->member->id, 'wrapped_private_key' => self::envelope($this->owner->id), 'key_version' => 1, 'recipient_public_key' => $oldKey])
            ->assertStatus(409)
            ->assertJsonPath('data.user_id', $this->member->id);

        $this->assertDatabaseMissing('family_member_keys', ['family' => $this->family->id, 'users' => $this->member->id]);
        $pending = collect($this->asUser($this->owner)->getJson("/api/family/{$this->family->id}/pending-keys")->assertOk()->json('data'))
            ->firstWhere('user_id', $this->member->id);
        $this->assertSame(self::rsaPublicKey('b'), $pending['public_key'] ?? null);

        // Wrapped again to the key pending-keys now shows: accepted.
        $this->asUser($this->owner)
            ->postJson($url, ['user_id' => $this->member->id, 'wrapped_private_key' => self::envelope($this->owner->id), 'key_version' => 1, 'recipient_public_key' => self::rsaPublicKey('b')])
            ->assertOk();
    }

    private function memberPublicKey(): string
    {
        return (string) UserKey::where('users', $this->member->id)->value('public_key');
    }

    public function test_my_key_reports_the_key_version_after_a_rotation(): void
    {
        FamilyKey::where('family', $this->family->id)->update(['key_version' => 4]);

        $this->asUser($this->member)->getJson("/api/family/{$this->family->id}/my-key")
            ->assertOk()
            ->assertJsonPath('data.key_status', 'pending')
            ->assertJsonPath('data.key_version', 4);
    }

    /** The admin's client checks both keys against the member's pinned fingerprint before wrapping. */
    public function test_pending_members_come_with_both_public_keys(): void
    {
        $memberKey = UserKey::where('users', $this->member->id)->first();

        $pending = collect($this->asUser($this->owner)->getJson("/api/family/{$this->family->id}/pending-keys")->assertOk()->json('data'))
            ->firstWhere('user_id', $this->member->id);

        $this->assertSame($memberKey->public_key, $pending['public_key']);
        $this->assertSame($memberKey->sign_public_key, $pending['sign_public_key']);
    }

    // --- GET /user/{id}/keys -----------------------------------------------------------------

    public function test_family_members_can_fetch_each_others_keys(): void
    {
        $memberKey = UserKey::where('users', $this->member->id)->first();

        $this->asUser($this->owner)->getJson("/api/user/{$this->member->id}/keys")
            ->assertOk()
            ->assertExactJson([
                'status' => 200,
                'message' => 'Success get user keys',
                'data' => [
                    'id' => $this->member->id,
                    'public_key' => $memberKey->public_key,
                    'sign_public_key' => $memberKey->sign_public_key,
                ],
            ]);
    }

    public function test_a_user_can_fetch_their_own_keys(): void
    {
        $this->asUser($this->owner)->getJson("/api/user/{$this->owner->id}/keys")
            ->assertOk()
            ->assertJsonPath('data.id', $this->owner->id);
    }

    public function test_people_sharing_only_a_wallet_can_fetch_each_others_keys(): void
    {
        $outsider = $this->createUser();
        UserKey::factory()->create(['users' => $outsider->id]);
        $wallet = $this->createWallet($outsider);
        $this->giveWalletAccess($outsider, $wallet, RoleWallet::Admin);
        $this->giveWalletAccess($this->owner, $wallet);

        $this->asUser($outsider)->getJson("/api/user/{$this->owner->id}/keys")->assertOk();
        $this->asUser($this->owner)->getJson("/api/user/{$outsider->id}/keys")->assertOk();
    }

    /** A stranger's keys answer exactly like an unknown id, so the endpoint cannot list users. */
    public function test_a_stranger_cannot_tell_a_user_from_an_unknown_id(): void
    {
        $stranger = $this->createUser();
        UserKey::factory()->create(['users' => $stranger->id]);

        $known = $this->asUser($stranger)->getJson("/api/user/{$this->owner->id}/keys")->assertNotFound();
        $unknown = $this->asUser($stranger)->getJson('/api/user/'.Str::uuid().'/keys')->assertNotFound();

        $this->assertSame($known->json(), $unknown->json());
    }

    public function test_the_keys_endpoint_needs_an_access_token(): void
    {
        $this->getJson("/api/user/{$this->owner->id}/keys")->assertUnauthorized();
    }

    // --- helpers -----------------------------------------------------------------------------

    private function ownWallet(): Wallet
    {
        $wallet = $this->createWallet($this->owner);
        $this->giveWalletAccess($this->owner, $wallet, RoleWallet::Admin);

        return $wallet;
    }

    private function rename(Wallet $wallet, int $revision, ?string $name = null, ?string $amount = null): TestResponse
    {
        return $this->asUser($this->owner)->putJson("/api/wallet/{$wallet->id}", [
            'name' => $name ?? self::envelope($this->owner->id),
            'amount' => $amount ?? self::envelope($this->owner->id),
            'revision' => $revision,
        ]);
    }

    private function record(Wallet $wallet, array $overrides = []): TestResponse
    {
        $category = $this->category();

        return $this->asUser($this->owner)->postJson('/api/transaction', array_filter([
            'transaction_id' => self::clientId(),
            'wallet' => $wallet->id,
            'category' => $category->id,
            'transaction_type' => $category->transaction_types,
            'amount' => self::envelope($this->owner->id, '25000'),
            'balance' => self::envelope($this->owner->id, '25000'),
            ...$overrides,
        ], fn ($value) => $value !== null));
    }

    private function edit(Wallet $wallet, string $id, string $snapshotId, int $revision, array $overrides = []): TestResponse
    {
        return $this->asUser($this->owner)->putJson("/api/transaction/{$id}", array_filter([
            'wallet' => $wallet->id,
            'category' => $this->category()->id,
            'snapshot_id' => $snapshotId,
            'revision' => $revision,
            'amount' => self::envelope($this->owner->id, '30000'),
            'balance' => self::envelope($this->owner->id, '30000'),
            'description' => self::envelope($this->owner->id, 'note'),
            ...$overrides,
        ], fn ($value) => $value !== null));
    }

    private function category(): Category
    {
        return Category::firstWhere('name', 'Food') ?? Category::create([
            'name' => 'Food',
            'transaction_types' => TransactionType::create(['name' => 'Expense'])->id,
        ]);
    }
}
