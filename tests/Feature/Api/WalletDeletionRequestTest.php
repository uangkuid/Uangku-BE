<?php

namespace Tests\Feature\Api;

use App\Enums\RoleWallet;
use App\Models\Category;
use App\Models\TransactionType;
use App\Models\WalletDeletionRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\BuildsDeletableWallets;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

class WalletDeletionRequestTest extends TestCase
{
    use BuildsDeletableWallets;
    use BuildsFamilies;
    use CryptoFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
    }

    public function test_returns_401_without_a_token(): void
    {
        $wallet = $this->createSleepingWallet($this->owner);

        $this->postJson("/api/wallet/{$wallet->id}/delete-request")->assertStatus(401);
    }

    #[TestWith([false], 'personal wallet')]
    #[TestWith([true], 'family wallet')]
    public function test_wallet_admin_can_request_deletion_of_a_sleeping_empty_wallet(bool $isFamily): void
    {
        $wallet = $this->createSleepingWallet($this->owner, $isFamily);

        $this->asUser($this->owner)
            ->postJson("/api/wallet/{$wallet->id}/delete-request")
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'requested');

        $this->assertDatabaseHas('wallet_deletion_requests', [
            'wallet' => $wallet->id,
            'requested_by' => $this->owner->id,
            'status' => 'requested',
        ]);
    }

    public function test_wallet_member_cannot_request_deletion(): void
    {
        $wallet = $this->createSleepingWallet($this->owner, isFamily: true);
        $this->giveWalletAccess($this->member, $wallet, RoleWallet::Member);

        $this->asUser($this->member)
            ->postJson("/api/wallet/{$wallet->id}/delete-request")
            ->assertStatus(403);

        $this->assertDatabaseCount('wallet_deletion_requests', 0);
    }

    public function test_rejects_an_awake_wallet(): void
    {
        $wallet = $this->createSleepingWallet($this->owner);
        $wallet->update(['status' => 'active']);

        $this->asUser($this->owner)
            ->postJson("/api/wallet/{$wallet->id}/delete-request")
            ->assertStatus(400)
            ->assertJsonPath('message', 'Only a sleeping wallet can be deleted');
    }

    public function test_rejects_a_wallet_with_a_transaction(): void
    {
        $wallet = $this->createSleepingWallet($this->owner);
        $this->recordTransaction($this->owner, $wallet);

        $this->asUser($this->owner)
            ->postJson("/api/wallet/{$wallet->id}/delete-request")
            ->assertStatus(400)
            ->assertJsonPath('message', 'A wallet with transactions cannot be deleted');
    }

    public function test_deleted_transactions_do_not_block_the_request(): void
    {
        $wallet = $this->createSleepingWallet($this->owner);
        $this->deleteRecorded($this->recordTransaction($this->owner, $wallet));

        $this->asUser($this->owner)
            ->postJson("/api/wallet/{$wallet->id}/delete-request")
            ->assertStatus(201);
    }

    public function test_returns_409_when_already_requested(): void
    {
        $wallet = $this->createSleepingWallet($this->owner);
        $url = "/api/wallet/{$wallet->id}/delete-request";

        $this->asUser($this->owner)->postJson($url)->assertStatus(201);
        $this->asUser($this->owner)->postJson($url)->assertStatus(409);

        $this->assertDatabaseCount('wallet_deletion_requests', 1);
    }

    public function test_wallet_list_tells_whether_deletion_can_be_or_was_requested(): void
    {
        $empty = $this->createSleepingWallet($this->owner);
        $used = $this->createSleepingWallet($this->owner);
        $this->recordTransaction($this->owner, $used);
        $requested = $this->createSleepingWallet($this->owner);
        $this->asUser($this->owner)->postJson("/api/wallet/{$requested->id}/delete-request")->assertStatus(201);

        $wallets = collect($this->asUser($this->owner)->getJson('/api/wallet')->assertOk()->json('data'))
            ->keyBy('id');

        $this->assertSame([true, false], [$wallets[$empty->id]['can_request_delete'], $wallets[$empty->id]['delete_requested']]);
        $this->assertSame([false, false], [$wallets[$used->id]['can_request_delete'], $wallets[$used->id]['delete_requested']]);
        $this->assertSame([false, true], [$wallets[$requested->id]['can_request_delete'], $wallets[$requested->id]['delete_requested']]);
    }

    public function test_waking_the_wallet_cancels_the_request(): void
    {
        $wallet = $this->createSleepingWallet($this->owner);
        $this->asUser($this->owner)->postJson("/api/wallet/{$wallet->id}/delete-request")->assertStatus(201);

        $this->asUser($this->owner)
            ->postJson("/api/wallet/{$wallet->id}/status", ['status' => 'active'])
            ->assertOk();

        $this->assertDatabaseCount('wallet_deletion_requests', 0);
    }

    public function test_refuses_a_new_transaction_while_deletion_is_requested(): void
    {
        $wallet = $this->createSleepingWallet($this->owner);
        WalletDeletionRequest::create(['wallet' => $wallet->id, 'requested_by' => $this->owner->id, 'status' => 'requested']);
        $type = TransactionType::create(['name' => 'Expense']);
        $category = Category::create(['name' => 'Food', 'transaction_types' => $type->id]);

        $this->asUser($this->owner)
            ->postJson('/api/transaction', [
                'wallet' => $wallet->id,
                'category' => $category->id,
                'transaction_id' => self::clientId(),
                'transaction_type' => $type->id,
                'amount' => self::envelope($this->owner->id),
                'balance' => self::envelope($this->owner->id),
            ])
            ->assertStatus(409);

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
    }

    public function test_refuses_a_transfer_into_a_wallet_waiting_for_deletion(): void
    {
        $source = $this->createSleepingWallet($this->owner);
        $target = $this->createSleepingWallet($this->owner);
        WalletDeletionRequest::create(['wallet' => $target->id, 'requested_by' => $this->owner->id, 'status' => 'requested']);

        $side = fn (string $walletId) => [
            'transaction_id' => self::clientId(),
            'wallet' => $walletId,
            'amount' => self::envelope($this->owner->id),
            'balance' => self::envelope($this->owner->id),
        ];

        $this->asUser($this->owner)
            ->postJson('/api/transaction/transfer', [
                'transfer_id' => self::clientId(),
                'out' => $side($source->id),
                'in' => $side($target->id),
            ])
            ->assertStatus(409);

        $this->assertDatabaseCount('transactions', 0);
    }
}
