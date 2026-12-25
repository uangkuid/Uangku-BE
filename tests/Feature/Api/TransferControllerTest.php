<?php

namespace Tests\Feature\Api;

use App\Enums\RoleWallet;
use App\Models\Category;
use App\Models\FamilyKeyRotation;
use App\Models\TransactionType;
use App\Models\User;
use App\Models\Wallet;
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
