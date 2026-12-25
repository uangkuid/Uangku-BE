<?php

namespace Tests\Feature\Api;

use App\Enums\RoleWallet;
use App\Http\Middleware\TransferMiddleware;
use App\Models\Category;
use App\Models\FamilyKeyRotation;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAccess;
use App\Models\WalletSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * A transfer is two transactions sharing a `transfer_id`, one in each wallet.
 */
class TransferControllerTest extends TestCase
{
    use BuildsFamilies;
    use CryptoFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
    }

    /** @return array<string, array{bool, bool}> whether the source and the destination are a family's */
    public static function walletKinds(): array
    {
        return [
            'personal to personal' => [false, false],
            'personal to family' => [false, true],
            'family to personal' => [true, false],
            'family to family' => [true, true],
        ];
    }

    #[DataProvider('walletKinds')]
    public function test_a_transfer_records_one_transaction_and_snapshot_in_each_wallet(bool $fromFamily, bool $toFamily): void
    {
        $from = $this->walletOf($this->owner, $fromFamily);
        $to = $this->walletOf($this->owner, $toFamily);
        $payload = $this->payload($from, $to, ['transaction_date' => '2026-12-01', 'key_version' => 1]);

        $response = $this->transfer($payload)
            ->assertCreated()
            ->assertJsonPath('data.transfer_id', $payload['transfer_id'])
            ->assertJsonPath('data.transaction_date', '2026-12-01')
            ->assertJsonPath('data.out.snapshot.revision', 1)
            ->assertJsonPath('data.in.snapshot.revision', 1);

        foreach (['out' => $from, 'in' => $to] as $side => $wallet) {
            $this->assertDatabaseHas('transactions', [
                'id' => $payload[$side]['transaction_id'],
                'users' => $this->owner->id,
                'transfer_id' => $payload['transfer_id'],
                'transfer_direction' => $side,
                'transaction_type' => TransactionType::TRANSFER_ID,
                'categories' => Category::TRANSFER_ID,
                'amount' => $payload[$side]['amount'],
                'transaction_date' => '2026-12-01',
                'revision' => 1,
            ]);
            $this->assertDatabaseHas('wallet_transactions', [
                'transaction_id' => $payload[$side]['transaction_id'],
                'wallets' => $wallet->id,
                'amount' => $payload[$side]['amount'],
            ]);
            $this->assertDatabaseHas('wallet_snapshots', [
                'id' => $response->json("data.{$side}.snapshot.id"),
                'wallet' => $wallet->id,
                'balance' => $payload[$side]['balance'],
            ]);
        }
    }

    public function test_a_second_transfer_builds_on_the_snapshots_of_the_first(): void
    {
        [$from, $to] = $this->personalWallets();
        $first = $this->transfer($this->payload($from, $to))->assertCreated();

        $payload = $this->payload($from, $to);
        $payload['out']['snapshot_id'] = $first->json('data.out.snapshot.id');
        $payload['in']['snapshot_id'] = $first->json('data.in.snapshot.id');

        $this->transfer($payload)
            ->assertCreated()
            ->assertJsonPath('data.out.snapshot.revision', 2)
            ->assertJsonPath('data.in.snapshot.revision', 2);
    }

    /** @return array<string, array{string}> */
    public static function sides(): array
    {
        return ['source' => ['out'], 'destination' => ['in']];
    }

    #[DataProvider('sides')]
    public function test_an_outdated_snapshot_on_either_side_records_nothing_and_returns_400(string $side): void
    {
        [$from, $to] = $this->personalWallets();
        $first = $this->transfer($this->payload($from, $to))->assertCreated();

        $payload = $this->payload($from, $to);
        $payload['out']['snapshot_id'] = $first->json('data.out.snapshot.id');
        $payload['in']['snapshot_id'] = $first->json('data.in.snapshot.id');
        $payload[$side]['snapshot_id'] = self::clientId();

        $this->transfer($payload)
            ->assertBadRequest()
            ->assertJsonPath('message', 'Snapshot not found or does not match the last snapshot');

        $this->assertDatabaseCount('transactions', 2);
        $this->assertDatabaseCount('wallet_transactions', 2);
        $this->assertSame(2, WalletSnapshot::count());
    }

    #[DataProvider('sides')]
    public function test_a_wallet_the_caller_has_no_access_to_returns_403(string $side): void
    {
        $own = $this->walletOf($this->owner);
        $foreign = $this->walletOf($this->member);

        $this->transfer($side === 'out' ? $this->payload($foreign, $own) : $this->payload($own, $foreign))
            ->assertForbidden();

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_a_transfer_without_a_token_returns_401(): void
    {
        $this->postJson('/api/transaction/transfer')->assertUnauthorized();
    }

    public function test_a_transfer_to_the_same_wallet_returns_400(): void
    {
        $wallet = $this->walletOf($this->owner);

        $this->transfer($this->payload($wallet, $wallet))
            ->assertBadRequest()
            ->assertJsonStructure(['data' => ['in.wallet']]);

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_sending_a_recorded_transfer_again_returns_400_naming_the_transfer_id(): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to);
        $this->transfer($payload)->assertCreated();

        $this->transfer($payload)
            ->assertBadRequest()
            ->assertJsonStructure(['data' => ['transfer_id']]);

        $this->assertDatabaseCount('transactions', 2);
    }

    public function test_using_the_same_transaction_id_for_both_sides_returns_400(): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to);
        $payload['in']['transaction_id'] = $payload['out']['transaction_id'];

        $this->transfer($payload)
            ->assertBadRequest()
            ->assertJsonStructure(['data' => ['in.transaction_id']]);

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('wallet_snapshots', 0);
    }

    public function test_wallets_in_different_families_return_400_even_when_the_caller_can_access_both(): void
    {
        $from = $this->walletOf($this->owner, true);
        $otherFamily = $this->createFamily($this->owner);
        $to = $this->createWallet($this->owner, $otherFamily);

        $this->transfer($this->payload($from, $to, ['key_version' => 1]))
            ->assertBadRequest()
            ->assertJsonPath('message', 'Both family wallets must belong to the same family');

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('wallet_snapshots', 0);
    }

    public function test_missing_fields_return_400_naming_both_sides(): void
    {
        [$from, $to] = $this->personalWallets();

        $this->transfer(['out' => ['wallet' => $from->id], 'in' => ['wallet' => $to->id]])
            ->assertBadRequest()
            ->assertJsonStructure(['data' => [
                'transfer_id',
                'out.transaction_id', 'out.amount', 'out.balance',
                'in.transaction_id', 'in.amount', 'in.balance',
            ]]);
    }

    public function test_an_envelope_signed_by_someone_else_returns_400(): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to);
        $payload['in']['amount'] = self::envelope($this->member->id);

        $this->transfer($payload)
            ->assertBadRequest()
            ->assertJsonStructure(['data' => ['in.amount']]);

        $this->assertDatabaseCount('transactions', 0);
    }

    #[DataProvider('sides')]
    public function test_a_family_wallet_on_either_side_needs_the_current_key_version(string $side): void
    {
        $personal = $this->walletOf($this->owner);
        $shared = $this->walletOf($this->owner, true);
        $payload = $side === 'out' ? $this->payload($shared, $personal) : $this->payload($personal, $shared);

        $this->transfer($payload)->assertBadRequest()->assertJsonStructure(['data' => ['key_version']]);
        $this->transfer(['key_version' => 2] + $payload)->assertConflict()->assertJsonPath('data.key_version', 1);

        $this->assertDatabaseCount('transactions', 0);
    }

    #[DataProvider('sides')]
    public function test_a_family_wallet_on_either_side_returns_423_while_its_key_is_rotated(string $side): void
    {
        $personal = $this->walletOf($this->owner);
        $shared = $this->walletOf($this->owner, true);
        FamilyKeyRotation::create([
            'family' => $this->family->id,
            'started_by' => $this->owner->id,
            'key_version' => 2,
            'expires_at' => now()->addMinutes(5),
        ]);
        $payload = $side === 'out' ? $this->payload($shared, $personal) : $this->payload($personal, $shared);

        $this->transfer(['key_version' => 1] + $payload)->assertStatus(423);

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_the_transaction_endpoint_refuses_the_transfer_type_with_400(): void
    {
        $wallet = $this->walletOf($this->owner);

        $this->asUser($this->owner)->postJson('/api/transaction', [
            'transaction_id' => self::clientId(),
            'wallet' => $wallet->id,
            'category' => Category::TRANSFER_ID,
            'transaction_type' => strtoupper(TransactionType::TRANSFER_ID),
            'amount' => self::envelope($this->owner->id),
            'balance' => self::envelope($this->owner->id),
        ])->assertBadRequest()->assertJsonPath('message', 'A transfer needs two wallets, use /transaction/transfer');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_one_side_of_a_transfer_cannot_be_changed_or_deleted_alone(): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to);
        $snapshotId = $this->transfer($payload)->assertCreated()->json('data.out.snapshot.id');
        $url = "/api/transaction/{$payload['out']['transaction_id']}";
        $write = [
            'wallet' => $from->id,
            'snapshot_id' => $snapshotId,
            'balance' => self::envelope($this->owner->id),
        ];
        $message = 'A transfer cannot be changed or deleted one wallet at a time';

        $this->asUser($this->owner)->putJson($url, $write + [
            'category' => Category::TRANSFER_ID,
            'revision' => 2,
            'amount' => self::envelope($this->owner->id),
        ])->assertBadRequest()->assertJsonPath('message', $message);
        $this->asUser($this->owner)->deleteJson($url, $write)->assertBadRequest()->assertJsonPath('message', $message);

        $this->assertDatabaseHas('transactions', [
            'id' => $payload['out']['transaction_id'],
            'amount' => $payload['out']['amount'],
            'revision' => 1,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'transaction_id' => $payload['out']['transaction_id'],
            'amount' => $payload['out']['amount'],
            'deleted_at' => null,
        ]);
        $this->assertSame(2, WalletSnapshot::count());
    }

    public function test_the_list_names_the_other_side_of_a_transfer(): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to, ['transaction_date' => '2026-12-01']);
        $this->transfer($payload)->assertCreated();

        $items = $this->listed($this->owner);

        $this->assertCount(2, $items);
        $this->assertSame([
            'id' => $payload['transfer_id'],
            'direction' => 'out',
            'counterpart' => ['transaction_id' => $payload['in']['transaction_id'], 'wallet_id' => $to->id],
        ], $items[$payload['out']['transaction_id']]['transfer']);
        $this->assertSame([
            'id' => $payload['transfer_id'],
            'direction' => 'in',
            'counterpart' => ['transaction_id' => $payload['out']['transaction_id'], 'wallet_id' => $from->id],
        ], $items[$payload['in']['transaction_id']]['transfer']);
    }

    public function test_filtering_the_list_by_wallet_still_names_the_accessible_counterpart(): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to, ['transaction_date' => '2026-12-01']);
        $this->transfer($payload)->assertCreated();

        $items = $this->listed($this->owner, ['wallet_id' => $from->id]);

        $this->assertSame([$payload['out']['transaction_id']], array_keys($items));
        $this->assertSame(
            ['transaction_id' => $payload['in']['transaction_id'], 'wallet_id' => $to->id],
            $items[$payload['out']['transaction_id']]['transfer']['counterpart'],
        );
    }

    public function test_the_list_hides_a_personal_wallet_from_other_family_members(): void
    {
        $personal = $this->walletOf($this->owner);
        $shared = $this->walletOf($this->owner, true);
        $this->giveWalletAccess($this->member, $shared);
        $payload = $this->payload($personal, $shared, ['transaction_date' => '2026-12-01', 'key_version' => 1]);
        $this->transfer($payload)->assertCreated();

        $items = $this->listed($this->member, ['family_id' => $this->family->id]);

        $this->assertSame([$payload['in']['transaction_id']], array_keys($items));
        $this->assertSame(
            ['id' => $payload['transfer_id'], 'direction' => 'in', 'counterpart' => null],
            $items[$payload['in']['transaction_id']]['transfer'],
        );
    }

    public function test_an_update_changes_both_sides_and_adds_a_snapshot_to_each_wallet(): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to, ['transaction_date' => '2026-12-01']);
        $created = $this->transfer($payload)->assertCreated();
        $change = $this->change($payload, $created, 2) + ['transaction_date' => '2026-12-02'];

        $this->asUser($this->owner)->putJson($this->url($payload), $change)
            ->assertOk()
            ->assertJsonPath('data.transaction_date', '2026-12-02')
            ->assertJsonPath('data.out.revision', 2)
            ->assertJsonPath('data.in.snapshot.revision', 2);

        foreach (['out', 'in'] as $side) {
            $id = $payload[$side]['transaction_id'];
            $this->assertDatabaseHas('transactions', [
                'id' => $id,
                'amount' => $change[$side]['amount'],
                'transaction_date' => '2026-12-02',
                'categories' => Category::TRANSFER_ID,
                'revision' => 2,
            ]);
            $this->assertDatabaseHas('wallet_transactions', ['transaction_id' => $id, 'amount' => $change[$side]['amount']]);
            $this->assertDatabaseHas('wallet_snapshots', [
                'wallet' => $payload[$side]['wallet'],
                'balance' => $change[$side]['balance'],
                'revision' => 2,
            ]);
        }
    }

    public function test_an_update_without_a_date_keeps_the_stored_one(): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to, ['transaction_date' => '2026-12-01']);
        $created = $this->transfer($payload)->assertCreated();

        $this->asUser($this->owner)->putJson($this->url($payload), $this->change($payload, $created, 2))
            ->assertOk()
            ->assertJsonPath('data.transaction_date', '2026-12-01');

        $this->assertDatabaseHas('transactions', ['id' => $payload['in']['transaction_id'], 'transaction_date' => '2026-12-01']);
    }

    #[DataProvider('sides')]
    public function test_a_wrong_revision_on_either_side_changes_nothing_and_returns_409(string $side): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to);
        $created = $this->transfer($payload)->assertCreated();
        $change = $this->change($payload, $created, 2);
        $change[$side]['revision'] = 3;
        $removal = $this->change($payload, $created, 1);
        $removal[$side]['revision'] = 2;

        $this->asUser($this->owner)->putJson($this->url($payload), $change)
            ->assertConflict()
            ->assertJsonPath('data.revisions', ['out' => 1, 'in' => 1]);
        $this->asUser($this->owner)->deleteJson($this->url($payload), $removal)
            ->assertConflict()
            ->assertJsonPath('data.revisions', ['out' => 1, 'in' => 1]);

        $this->assertUntouched($payload);
    }

    /** @return array<string, array{string, int, int}> */
    public static function revisionsBelowMinimum(): array
    {
        return [
            'update with stored revision' => ['PUT', 2, 1],
            'delete with revision zero' => ['DELETE', 1, 0],
        ];
    }

    #[DataProvider('revisionsBelowMinimum')]
    public function test_a_revision_below_the_minimum_returns_400(string $method, int $validRevision, int $invalidRevision): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to);
        $created = $this->transfer($payload)->assertCreated();
        $change = $this->change($payload, $created, $validRevision);
        $change['in']['revision'] = $invalidRevision;

        $this->asUser($this->owner)->json($method, $this->url($payload), $change)
            ->assertBadRequest()
            ->assertJsonStructure(['data' => ['in.revision']]);

        $this->assertUntouched($payload);
    }

    public function test_a_delete_removes_both_sides_and_adds_a_snapshot_to_each_wallet(): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to, ['transaction_date' => '2026-12-01']);
        $created = $this->transfer($payload)->assertCreated();
        $removal = $this->change($payload, $created, 1);

        $this->asUser($this->owner)->deleteJson($this->url($payload), $removal)->assertOk();

        foreach (['out', 'in'] as $side) {
            $this->assertSoftDeleted('transactions', ['id' => $payload[$side]['transaction_id']]);
            $this->assertSoftDeleted('wallet_transactions', [
                'transaction_id' => $payload[$side]['transaction_id'],
                'deleted_by' => $this->owner->id,
            ]);
            $this->assertDatabaseHas('wallet_snapshots', [
                'wallet' => $payload[$side]['wallet'],
                'balance' => $removal[$side]['balance'],
                'revision' => 2,
            ]);
        }
        $this->assertSame([], $this->listed($this->owner));
        $this->transfer($payload)->assertBadRequest()->assertJsonStructure(['data' => ['transfer_id']]);
    }

    public function test_a_second_delete_returns_400_without_adding_any_snapshots(): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to);
        $created = $this->transfer($payload)->assertCreated();
        $removal = $this->change($payload, $created, 1);
        $this->asUser($this->owner)->deleteJson($this->url($payload), $removal)->assertOk();

        foreach (['out' => $from, 'in' => $to] as $side => $wallet) {
            $removal[$side]['snapshot_id'] = WalletSnapshot::where('wallet', $wallet->id)->where('revision', 2)->sole()->id;
        }

        $this->asUser($this->owner)->deleteJson($this->url($payload), $removal)
            ->assertBadRequest()
            ->assertJsonPath('message', 'Transfer not found');

        $this->assertSame(4, WalletSnapshot::count());
    }

    #[DataProvider('sides')]
    public function test_an_outdated_snapshot_on_either_side_leaves_a_transfer_as_it_was(string $side): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to);
        $created = $this->transfer($payload)->assertCreated();
        $change = $this->change($payload, $created, 2);
        $change[$side]['snapshot_id'] = self::clientId();
        $removal = $this->change($payload, $created, 1);
        $removal[$side]['snapshot_id'] = self::clientId();
        $message = 'Snapshot not found or does not match the last snapshot';

        $this->asUser($this->owner)->putJson($this->url($payload), $change)
            ->assertBadRequest()->assertJsonPath('message', $message);
        $this->asUser($this->owner)->deleteJson($this->url($payload), $removal)
            ->assertBadRequest()->assertJsonPath('message', $message);

        $this->assertUntouched($payload);
    }

    public function test_naming_other_wallets_than_those_of_the_transfer_returns_400(): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to);
        $created = $this->transfer($payload)->assertCreated();
        $swapped = fn (int $revision): array => [
            'out' => $this->change($payload, $created, $revision)['in'],
            'in' => $this->change($payload, $created, $revision)['out'],
        ];

        $this->asUser($this->owner)->putJson($this->url($payload), $swapped(2))
            ->assertBadRequest()->assertJsonPath('message', 'Transfer not found');
        $this->asUser($this->owner)->deleteJson($this->url($payload), $swapped(1))
            ->assertBadRequest()->assertJsonPath('message', 'Transfer not found');

        $this->assertUntouched($payload);
    }

    public function test_someone_without_access_to_the_personal_side_cannot_change_or_delete_a_transfer(): void
    {
        $personal = $this->walletOf($this->owner);
        $shared = $this->walletOf($this->owner, true);
        $this->giveWalletAccess($this->member, $shared);
        $payload = $this->payload($personal, $shared, ['key_version' => 1]);
        $created = $this->transfer($payload)->assertCreated();

        $this->asUser($this->member)
            ->putJson($this->url($payload), ['key_version' => 1] + $this->change($payload, $created, 2))
            ->assertForbidden();
        $this->asUser($this->member)
            ->deleteJson($this->url($payload), ['key_version' => 1] + $this->change($payload, $created, 1))
            ->assertForbidden();

        $this->assertUntouched($payload);
    }

    public function test_a_key_rotation_re_seals_only_the_family_side_and_the_transfer_can_still_be_changed(): void
    {
        $personal = $this->walletOf($this->owner);
        $shared = $this->walletOf($this->owner, true);
        $payload = $this->payload($personal, $shared, ['key_version' => 1]);
        $created = $this->transfer($payload)->assertCreated();

        $this->rotateFamilyKey($this->owner, $this->family, [[
            'user_id' => $this->owner->id,
            'wrapped_private_key' => self::envelope($this->owner->id),
            'recipient_public_key' => $this->recipientKey($this->owner),
        ]], self::rsaPublicKey('b'))->assertOk();

        $this->assertDatabaseHas('transactions', [
            'id' => $payload['out']['transaction_id'], 'amount' => $payload['out']['amount'], 'revision' => 1,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'transaction_id' => $payload['out']['transaction_id'], 'amount' => $payload['out']['amount'],
        ]);
        $this->assertDatabaseHas('transactions', ['id' => $payload['in']['transaction_id'], 'revision' => 2]);
        $this->assertDatabaseMissing('transactions', ['amount' => $payload['in']['amount']]);

        $change = $this->change($payload, $created, 2);
        $change['in']['revision'] = 3;
        $change['in']['snapshot_id'] = WalletSnapshot::where('wallet', $shared->id)->where('revision', 2)->value('id');

        $this->asUser($this->owner)->putJson($this->url($payload), ['key_version' => 2] + $change)
            ->assertOk()
            ->assertJsonPath('data.out.revision', 2)
            ->assertJsonPath('data.in.revision', 3);
    }

    public function test_the_transaction_endpoint_refuses_the_transfer_category_with_400(): void
    {
        $wallet = $this->walletOf($this->owner);
        $spending = TransactionType::create(['name' => 'Spending']);
        $food = Category::create(['name' => 'Food', 'transaction_types' => $spending->id]);
        $write = [
            'wallet' => $wallet->id,
            'category' => $food->id,
            'amount' => self::envelope($this->owner->id),
            'balance' => self::envelope($this->owner->id),
        ];
        $id = self::clientId();
        $new = $write + ['transaction_id' => $id, 'transaction_type' => $spending->id];
        $message = 'The Transfer category is only for transfers, use /transaction/transfer';

        $this->asUser($this->owner)->postJson('/api/transaction', ['category' => strtoupper(Category::TRANSFER_ID)] + $new)
            ->assertBadRequest()->assertJsonPath('message', $message);
        $snapshotId = $this->asUser($this->owner)->postJson('/api/transaction', $new)
            ->assertSuccessful()->json('data.snapshot.id');
        $this->asUser($this->owner)
            ->putJson("/api/transaction/{$id}", ['category' => Category::TRANSFER_ID, 'snapshot_id' => $snapshotId, 'revision' => 2] + $write)
            ->assertBadRequest()->assertJsonPath('message', $message);

        $this->assertDatabaseMissing('transactions', ['categories' => Category::TRANSFER_ID]);
    }

    #[DataProvider('sides')]
    public function test_a_wallet_id_that_is_not_a_uuid_returns_400(string $side): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to);
        $payload[$side]['wallet'] = 'not-a-uuid';

        $this->transfer($payload)->assertBadRequest()->assertJsonPath('message', 'A valid Wallet ID is required!');
    }

    public function test_a_transfer_id_that_is_not_a_uuid_returns_400(): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to);
        $created = $this->transfer($payload)->assertCreated();
        $url = '/api/transaction/transfer/not-a-uuid';

        $this->asUser($this->owner)->putJson($url, $this->change($payload, $created, 2))
            ->assertBadRequest()->assertJsonPath('message', 'Transfer not found');
        $this->asUser($this->owner)->deleteJson($url, $this->change($payload, $created, 1))
            ->assertBadRequest()->assertJsonPath('message', 'Transfer not found');
    }

    public function test_both_sides_get_the_same_default_date_when_midnight_passes_in_between(): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to);
        unset($payload['transaction_date']);
        $this->travelTo('2026-12-01 23:59:59 Asia/Jakarta');
        Transaction::created(fn () => $this->travelTo('2026-12-02 00:00:01 Asia/Jakarta'));

        $this->transfer($payload)->assertCreated()->assertJsonPath('data.transaction_date', '2026-12-01');

        $this->assertSame(['2026-12-01', '2026-12-01'], Transaction::pluck('transaction_date')->all());
    }

    #[DataProvider('sides')]
    public function test_access_revoked_after_the_route_check_still_stops_every_write(string $side): void
    {
        [$from, $to] = $this->personalWallets();
        $payload = $this->payload($from, $to);
        $created = $this->transfer($payload)->assertCreated();
        $next = $this->payload($from, $to);
        $next['out']['snapshot_id'] = $created->json('data.out.snapshot.id');
        $next['in']['snapshot_id'] = $created->json('data.in.snapshot.id');
        // The route's check passed; the revocation lands before the service takes its locks.
        $this->withoutMiddleware(TransferMiddleware::class);
        WalletAccess::where('wallets', $payload[$side]['wallet'])->update(['is_active' => false]);

        $this->transfer($next)->assertForbidden();
        $this->asUser($this->owner)->putJson($this->url($payload), $this->change($payload, $created, 2))->assertForbidden();
        $this->asUser($this->owner)->deleteJson($this->url($payload), $this->change($payload, $created, 1))->assertForbidden();

        $this->assertDatabaseCount('transactions', 2);
        $this->assertUntouched($payload);
    }

    private function url(array $payload): string
    {
        return "/api/transaction/transfer/{$payload['transfer_id']}";
    }

    /**
     * The body of the next write to a recorded transfer, with new envelopes and $revision on both sides.
     *
     * @return array<string, array<string, mixed>>
     */
    private function change(array $payload, TestResponse $created, int $revision): array
    {
        $side = fn (string $side): array => [
            'wallet' => $payload[$side]['wallet'],
            'amount' => self::envelope($this->owner->id, '30000'),
            'balance' => self::envelope($this->owner->id, '70000'),
            'snapshot_id' => $created->json("data.{$side}.snapshot.id"),
            'revision' => $revision,
        ];

        return ['out' => $side('out'), 'in' => $side('in')];
    }

    /** @return array<string, array<string, mixed>> the listed transactions of December 1st, by id */
    private function listed(User $user, array $query = []): array
    {
        return $this->asUser($user)
            ->getJson('/api/transaction?'.http_build_query(['start_date' => '2026-12-01', 'end_date' => '2026-12-01'] + $query))
            ->assertOk()
            ->collect('data')
            ->keyBy('id')
            ->all();
    }

    /** Both sides are stored as they were recorded, and no wallet got another snapshot. */
    private function assertUntouched(array $payload): void
    {
        foreach (['out', 'in'] as $side) {
            $stored = ['amount' => $payload[$side]['amount'], 'deleted_at' => null];
            $this->assertDatabaseHas('transactions', $stored + ['id' => $payload[$side]['transaction_id'], 'revision' => 1]);
            $this->assertDatabaseHas('wallet_transactions', $stored + ['transaction_id' => $payload[$side]['transaction_id']]);
        }

        $this->assertSame(2, WalletSnapshot::count());
    }

    private function walletOf(User $user, bool $shared = false): Wallet
    {
        $wallet = $this->createWallet($user, $shared ? $this->family : null);

        if (! $shared) {
            $this->giveWalletAccess($user, $wallet, RoleWallet::Admin);
        }

        return $wallet;
    }

    /** @return array{Wallet, Wallet} */
    private function personalWallets(): array
    {
        return [$this->walletOf($this->owner), $this->walletOf($this->owner)];
    }

    /** @return array<string, mixed> */
    private function payload(Wallet $from, Wallet $to, array $overrides = []): array
    {
        $side = fn (Wallet $wallet): array => [
            'transaction_id' => self::clientId(),
            'wallet' => $wallet->id,
            'amount' => self::envelope($this->owner->id, '25000'),
            'balance' => self::envelope($this->owner->id, '75000'),
        ];

        return ['transfer_id' => self::clientId(), 'out' => $side($from), 'in' => $side($to), ...$overrides];
    }

    private function transfer(array $payload): TestResponse
    {
        return $this->asUser($this->owner)->postJson('/api/transaction/transfer', $payload);
    }
}
