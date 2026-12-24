<?php

namespace Tests\Feature\Api;

use App\Enums\FamilyMemberStatus;
use App\Enums\RoleWallet;
use App\Models\Category;
use App\Models\FamilyKey;
use App\Models\FamilyMember;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAccess;
use App\Models\WalletSnapshot;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * The `wallet` middleware authorizes the wallet named in the request body, so
 * every transaction endpoint has to make sure that what it touches belongs to
 * that same wallet.
 */
class TransactionAuthorizationTest extends TestCase
{
    use BuildsFamilies {
        asUser as private authenticate;
    }
    use CryptoFixtures;
    use RefreshDatabase;

    private Category $category;

    /** Who the next request is from: the writer (kid) of the envelopes in its payload. */
    private User $actor;

    /** The payload most recently built, to compare stored envelopes with. */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();

        $type = TransactionType::create(['name' => 'Expense']);
        $this->category = Category::create(['name' => 'Food', 'transaction_types' => $type->id]);
    }

    public function test_cannot_update_a_transaction_of_another_wallet(): void
    {
        [$victimWallet, $victimAccess] = $this->createPersonalWallet($this->owner);
        $victim = $this->recordTransaction($this->owner, $victimWallet, $victimAccess);

        $attacker = $this->createUser();
        [$ownWallet, $ownAccess] = $this->createPersonalWallet($attacker);
        $own = $this->recordTransaction($attacker, $ownWallet, $ownAccess);

        $this->asUser($attacker)
            ->putJson("/api/transaction/{$victim['transaction']->id}", $this->updatePayload($ownWallet, $own['snapshot']))
            ->assertStatus(400)
            ->assertJsonPath('message', 'Wallet transaction not found');

        $this->assertUntouched($victim);
    }

    public function test_cannot_delete_a_transaction_of_another_wallet(): void
    {
        [$victimWallet, $victimAccess] = $this->createPersonalWallet($this->owner);
        $victim = $this->recordTransaction($this->owner, $victimWallet, $victimAccess);

        $attacker = $this->createUser();
        [$ownWallet, $ownAccess] = $this->createPersonalWallet($attacker);
        $own = $this->recordTransaction($attacker, $ownWallet, $ownAccess);

        $this->asUser($attacker)
            ->deleteJson("/api/transaction/{$victim['transaction']->id}", $this->deletePayload($ownWallet, $own['snapshot']))
            ->assertStatus(400)
            ->assertJsonPath('message', 'Transaction not found');

        $this->assertUntouched($victim);
    }

    /**
     * Access to both wallets is not enough: the named wallet is the one whose
     * balance snapshot changes.
     */
    public function test_cannot_change_a_transaction_through_another_wallet_of_your_own(): void
    {
        [$first, $firstAccess] = $this->createPersonalWallet($this->owner);
        [$second, $secondAccess] = $this->createPersonalWallet($this->owner);
        $target = $this->recordTransaction($this->owner, $first, $firstAccess);
        $other = $this->recordTransaction($this->owner, $second, $secondAccess);
        $url = "/api/transaction/{$target['transaction']->id}";

        $this->asUser($this->owner)
            ->putJson($url, $this->updatePayload($second, $other['snapshot']))
            ->assertStatus(400);

        $this->asUser($this->owner)
            ->deleteJson($url, $this->deletePayload($second, $other['snapshot']))
            ->assertStatus(400);

        $this->assertUntouched($target);
    }

    #[DataProvider('departures')]
    public function test_former_family_member_cannot_change_family_transactions(string $departure): void
    {
        $familyWallet = $this->createWallet($this->owner, $this->family);
        $familyAccess = $this->giveWalletAccess($this->member, $familyWallet);
        $target = $this->recordTransaction($this->member, $familyWallet, $familyAccess);

        [$ownWallet, $ownAccess] = $this->createPersonalWallet($this->member);
        $own = $this->recordTransaction($this->member, $ownWallet, $ownAccess);

        $this->depart($this->member, $departure);

        $url = "/api/transaction/{$target['transaction']->id}";

        $this->asUser($this->member)
            ->putJson($url, $this->updatePayload($ownWallet, $own['snapshot']))
            ->assertStatus(400);

        $this->asUser($this->member)
            ->deleteJson($url, $this->deletePayload($ownWallet, $own['snapshot']))
            ->assertStatus(400);

        $this->asUser($this->member)
            ->putJson($url, $this->updatePayload($familyWallet, $target['snapshot']))
            ->assertStatus(403);

        $this->asUser($this->member)
            ->deleteJson($url, $this->deletePayload($familyWallet, $target['snapshot']))
            ->assertStatus(403);

        $this->assertUntouched($target);
    }

    /**
     * A foreign transaction answers like one that does not exist.
     */
    public function test_unknown_transaction_is_not_found(): void
    {
        [$wallet, $access] = $this->createPersonalWallet($this->owner);
        $own = $this->recordTransaction($this->owner, $wallet, $access);
        $url = '/api/transaction/'.Str::uuid();

        $this->asUser($this->owner)
            ->putJson($url, $this->updatePayload($wallet, $own['snapshot']))
            ->assertStatus(400)
            ->assertJsonPath('message', 'Wallet transaction not found');

        $this->asUser($this->owner)
            ->deleteJson($url, $this->deletePayload($wallet, $own['snapshot']))
            ->assertStatus(400)
            ->assertJsonPath('message', 'Transaction not found');
    }

    public function test_wallet_member_can_update_a_transaction_of_that_wallet(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $access = $this->giveWalletAccess($this->member, $wallet);
        $target = $this->recordTransaction($this->member, $wallet, $access);

        $this->asUser($this->member)
            ->putJson("/api/transaction/{$target['transaction']->id}", $this->updatePayload($wallet, $target['snapshot']))
            ->assertOk();

        $this->assertDatabaseHas('transactions', ['id' => $target['transaction']->id, 'amount' => $this->sent['amount'], 'note' => $this->sent['description'], 'revision' => 2]);
        $this->assertDatabaseHas('wallet_transactions', [
            'id' => $target['walletTransaction']->id,
            'amount' => $this->sent['amount'],
        ]);
        $this->assertDatabaseHas('wallet_snapshots', ['wallet' => $wallet->id, 'balance' => $this->sent['balance'], 'revision' => 2]);
    }

    public function test_wallet_member_can_delete_a_transaction_of_that_wallet(): void
    {
        [$wallet, $access] = $this->createPersonalWallet($this->owner);
        $target = $this->recordTransaction($this->owner, $wallet, $access);

        $this->asUser($this->owner)
            ->deleteJson("/api/transaction/{$target['transaction']->id}", $this->deletePayload($wallet, $target['snapshot']))
            ->assertOk();

        $this->assertSoftDeleted('transactions', ['id' => $target['transaction']->id]);
        $this->assertSoftDeleted('wallet_transactions', ['id' => $target['walletTransaction']->id]);
        $this->assertDatabaseCount('wallet_snapshots', 2);
    }

    public function test_cannot_create_a_transaction_with_a_family_for_a_personal_wallet(): void
    {
        [$wallet] = $this->createPersonalWallet($this->member);

        $this->asUser($this->member)
            ->postJson('/api/transaction', $this->storePayload($wallet, ['family_id' => $this->family->id]))
            ->assertStatus(400)
            ->assertJsonPath('status', 400)
            ->assertJsonPath('message', 'Family does not match this wallet');

        $this->assertNothingCreated();
    }

    public function test_cannot_create_a_transaction_with_the_family_of_another_wallet(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $otherFamily = $this->createFamily($this->createUser());
        $this->addToFamily($this->owner, $otherFamily);

        $this->asUser($this->owner)
            ->postJson('/api/transaction', $this->storePayload($wallet, ['family_id' => $otherFamily->id]))
            ->assertStatus(400)
            ->assertJsonPath('message', 'Family does not match this wallet');

        $this->assertNothingCreated();
    }

    public function test_can_create_a_transaction_with_the_family_of_the_wallet(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);

        $this->asUser($this->owner)
            ->postJson('/api/transaction', $this->storePayload($wallet, ['family_id' => $this->family->id]))
            ->assertStatus(201);

        $this->assertDatabaseHas('wallet_transactions', ['wallets' => $wallet->id]);
    }

    /**
     * `family_id` stays optional, also for a family wallet.
     */
    public function test_can_create_a_family_wallet_transaction_without_family_id(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);

        $this->asUser($this->owner)
            ->postJson('/api/transaction', $this->storePayload($wallet))
            ->assertStatus(201);
    }

    public function test_store_answers_400_for_a_family_the_user_does_not_belong_to(): void
    {
        [$wallet] = $this->createPersonalWallet($this->owner);
        $otherFamily = $this->createFamily($this->createUser());

        $this->asUser($this->owner)
            ->postJson('/api/transaction', $this->storePayload($wallet, ['family_id' => $otherFamily->id]))
            ->assertStatus(400)
            ->assertJsonPath('status', 400)
            ->assertJsonPath('message', "You don't have access to this family");

        $this->assertNothingCreated();
    }

    public function test_store_answers_400_for_a_missing_snapshot(): void
    {
        [$wallet, $access] = $this->createPersonalWallet($this->owner);
        $this->recordTransaction($this->owner, $wallet, $access);

        $this->asUser($this->owner)
            ->postJson('/api/transaction', $this->storePayload($wallet))
            ->assertStatus(400)
            ->assertJsonPath('status', 400)
            ->assertJsonPath('message', 'Wallet Snapshot is required for this wallet');

        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_a_family_list_has_every_members_transactions_in_the_wallets_the_caller_can_use(): void
    {
        $shared = $this->createWallet($this->owner, $this->family);
        $memberAccess = $this->giveWalletAccess($this->member, $shared);
        $byOwner = $this->recordTransaction($this->owner, $shared, $this->accessOf($this->owner, $shared))['transaction'];
        $byMember = $this->recordTransaction($this->member, $shared, $memberAccess)['transaction'];
        // The member was never added to this one, and the personal wallet is not the family's.
        $ownersOnly = $this->createWallet($this->owner, $this->family);
        $this->recordTransaction($this->owner, $ownersOnly, $this->accessOf($this->owner, $ownersOnly));
        [$personal, $personalAccess] = $this->createPersonalWallet($this->member);
        $this->recordTransaction($this->member, $personal, $personalAccess);

        $response = $this->listAs($this->member, ['family_id' => $this->family->id])->assertJsonCount(2, 'data');

        $this->assertEqualsCanonicalizing(
            [[$byOwner->id, $this->owner->id], [$byMember->id, $this->member->id]],
            array_map(fn (array $item) => [$item['id'], $item['recorded_by']], $response->json('data')),
        );
        $response->assertJsonPath('data.0.wallet.family_id', $this->family->id)
            ->assertJsonPath('data.0.wallet.key_version', 1);
    }

    public function test_a_list_without_a_family_has_only_the_callers_own_transactions(): void
    {
        $shared = $this->createWallet($this->owner, $this->family);
        $memberAccess = $this->giveWalletAccess($this->member, $shared);
        $this->recordTransaction($this->owner, $shared, $this->accessOf($this->owner, $shared));
        $own = $this->recordTransaction($this->member, $shared, $memberAccess)['transaction'];

        $this->listAs($this->member)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id);
    }

    public function test_a_personal_transaction_names_no_family(): void
    {
        [$wallet, $access] = $this->createPersonalWallet($this->owner);
        $this->recordTransaction($this->owner, $wallet, $access);

        $this->listAs($this->owner)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.recorded_by', $this->owner->id)
            ->assertJsonPath('data.0.wallet.family_id', null)
            ->assertJsonPath('data.0.wallet.key_version', null);
    }

    public function test_who_recorded_a_transaction_stays_when_another_member_changes_it(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $this->giveWalletAccess($this->member, $wallet);
        $target = $this->recordTransaction($this->owner, $wallet, $this->accessOf($this->owner, $wallet));

        $this->asUser($this->member)
            ->putJson("/api/transaction/{$target['transaction']->id}", $this->updatePayload($wallet, $target['snapshot']))
            ->assertOk();

        $this->listAs($this->owner, ['family_id' => $this->family->id])
            ->assertJsonPath('data.0.recorded_by', $this->owner->id)
            ->assertJsonPath('data.0.users', $this->member->id)
            ->assertJsonPath('data.0.amount', $this->sent['amount'])
            ->assertJsonPath('data.0.note', $this->sent['description']);
    }

    public function test_a_family_list_returns_the_key_version_of_the_requested_family(): void
    {
        $otherFamily = $this->createFamily($this->owner);
        $this->addToFamily($this->member, $otherFamily);
        FamilyKey::where('family', $otherFamily->id)->sole()->update(['key_version' => 3]);

        $firstWallet = $this->createWallet($this->owner, $this->family);
        $this->giveWalletAccess($this->member, $firstWallet);
        $this->recordTransaction($this->owner, $firstWallet, $this->accessOf($this->owner, $firstWallet));

        $otherWallet = $this->createWallet($this->owner, $otherFamily);
        $this->giveWalletAccess($this->member, $otherWallet);
        $target = $this->recordTransaction($this->owner, $otherWallet, $this->accessOf($this->owner, $otherWallet))['transaction'];

        $this->listAs($this->member, ['family_id' => $otherFamily->id])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->id)
            ->assertJsonPath('data.0.wallet.family_id', $otherFamily->id)
            ->assertJsonPath('data.0.wallet.key_version', 3);

        $this->listAs($this->member, ['family_id' => $otherFamily->id, 'wallet_id' => $firstWallet->id])
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total_data', 0);
    }

    public function test_a_family_list_respects_the_wallet_filter_when_both_wallets_are_usable(): void
    {
        $firstWallet = $this->createWallet($this->owner, $this->family);
        $this->giveWalletAccess($this->member, $firstWallet);
        $this->recordTransaction($this->owner, $firstWallet, $this->accessOf($this->owner, $firstWallet));

        $secondWallet = $this->createWallet($this->owner, $this->family);
        $this->giveWalletAccess($this->member, $secondWallet);
        $target = $this->recordTransaction($this->owner, $secondWallet, $this->accessOf($this->owner, $secondWallet))['transaction'];

        $this->listAs($this->member, ['family_id' => $this->family->id, 'wallet_id' => $secondWallet->id])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total_data', 1)
            ->assertJsonPath('data.0.id', $target->id);
    }

    public function test_inactive_wallet_access_hides_transactions_even_for_an_active_family_member(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $access = $this->giveWalletAccess($this->member, $wallet);
        $this->recordTransaction($this->member, $wallet, $access);
        $this->recordTransaction($this->owner, $wallet, $this->accessOf($this->owner, $wallet));
        $access->update(['is_active' => false]);

        $this->listAs($this->member, ['family_id' => $this->family->id, 'wallet_id' => $wallet->id])
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total_data', 0);

        $this->listAs($this->member)
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total_data', 0);
    }

    #[DataProvider('departures')]
    public function test_a_family_list_is_empty_for_a_former_member_and_keeps_their_transactions(string $departure): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $access = $this->giveWalletAccess($this->member, $wallet);
        $this->recordTransaction($this->member, $wallet, $access);

        $this->depart($this->member, $departure);

        $this->listAs($this->member, ['family_id' => $this->family->id])->assertJsonCount(0, 'data');
        $this->listAs($this->owner, ['family_id' => $this->family->id])->assertJsonCount(1, 'data');
    }

    public function test_a_family_list_is_empty_for_someone_outside_the_family(): void
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $this->recordTransaction($this->owner, $wallet, $this->accessOf($this->owner, $wallet));

        $this->listAs($this->createUser(), ['family_id' => $this->family->id, 'wallet_id' => $wallet->id])
            ->assertJsonCount(0, 'data');
    }

    public function test_a_family_list_does_not_give_away_a_subcategory_the_caller_has_no_access_to(): void
    {
        $this->recordSharedWithSubCategory(null);
        $family = ['family_id' => $this->family->id];

        $this->listAs($this->member, $family)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sub_categories', null);
        $this->listAs($this->member, [...$family, 'search' => 'Klinik'])
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total_data', 0);

        $this->listAs($this->owner, [...$family, 'search' => 'Klinik'])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sub_categories.name', 'Klinik');
    }

    public function test_a_family_list_does_not_give_away_a_subcategory_of_another_family(): void
    {
        $this->recordSharedWithSubCategory($this->createFamily($this->owner)->id);

        $this->listAs($this->member, ['family_id' => $this->family->id])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sub_categories', null);
    }

    public function test_a_family_list_names_a_subcategory_of_the_family(): void
    {
        $subCategory = $this->recordSharedWithSubCategory($this->family->id);

        $this->listAs($this->member, ['family_id' => $this->family->id, 'search' => 'Klinik'])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sub_categories', ['id' => $subCategory->id, 'name' => 'Klinik']);
    }

    public function test_a_family_list_hides_a_subcategory_from_a_family_the_caller_left(): void
    {
        $otherFamily = $this->createFamily($this->owner);
        $this->addToFamily($this->member, $otherFamily);
        $subCategory = $this->recordSharedWithSubCategory($otherFamily->id);
        $query = ['family_id' => $this->family->id];

        $this->listAs($this->member, $query)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sub_categories.id', $subCategory->id);

        FamilyMember::where('family', $otherFamily->id)->where('user', $this->member->id)->sole()
            ->update(['status' => FamilyMemberStatus::Left->value]);

        $this->listAs($this->member, $query)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sub_categories', null);
        $this->listAs($this->member, [...$query, 'search' => $subCategory->name])
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total_data', 0);
    }

    /** The owner's transaction in a wallet shared with the member, under a subcategory the owner made. */
    private function recordSharedWithSubCategory(?string $familyId): SubCategory
    {
        $wallet = $this->createWallet($this->owner, $this->family);
        $this->giveWalletAccess($this->member, $wallet);
        $subCategory = SubCategory::create([
            'name' => 'Klinik',
            'categories' => $this->category->id,
            'users' => $this->owner->id,
            'families' => $familyId,
        ]);
        $this->recordTransaction($this->owner, $wallet, $this->accessOf($this->owner, $wallet))['transaction']
            ->update(['sub_categories' => $subCategory->id]);

        return $subCategory;
    }

    /** @param  array<string, string>  $query */
    private function listAs(User $user, array $query = []): TestResponse
    {
        return $this->asUser($user)
            ->getJson('/api/transaction?'.http_build_query(['start_date' => '2000-01-01', 'end_date' => '2099-12-31', ...$query]))
            ->assertOk();
    }

    private function accessOf(User $user, Wallet $wallet): WalletAccess
    {
        return WalletAccess::where('users', $user->id)->where('wallets', $wallet->id)->sole();
    }

    /**
     * @return array{Wallet, WalletAccess}
     */
    private function asUser(User $user): static
    {
        $this->actor = $user;

        return $this->authenticate($user);
    }

    private function createPersonalWallet(User $user): array
    {
        $wallet = $this->createWallet($user);

        return [$wallet, $this->giveWalletAccess($user, $wallet, RoleWallet::Admin)];
    }

    /**
     * A transaction as `POST /transaction` leaves it behind.
     *
     * @return array{transaction: Transaction, walletTransaction: WalletTransaction, snapshot: WalletSnapshot}
     */
    private function recordTransaction(User $user, Wallet $wallet, WalletAccess $access): array
    {
        $transaction = Transaction::create([
            'users' => $user->id,
            'categories' => $this->category->id,
            'transaction_type' => $this->category->transaction_types,
            'amount' => 'old-amount',
            'note' => 'old-note',
        ]);

        $walletTransaction = WalletTransaction::create([
            'wallets' => $wallet->id,
            'access' => $access->id,
            'transaction_type' => $this->category->transaction_types,
            'transaction_id' => $transaction->id,
            'amount' => 'old-amount',
            'updated_by' => $user->id,
        ]);

        $snapshot = WalletSnapshot::forceCreate([
            'wallet' => $wallet->id,
            'wallet_transaction' => $walletTransaction->id,
            'balance' => 'old-balance',
            'revision' => 1 + (int) WalletSnapshot::where('wallet', $wallet->id)->max('revision'),
        ]);

        return compact('transaction', 'walletTransaction', 'snapshot');
    }

    private function storePayload(Wallet $wallet, array $extra = []): array
    {
        return [
            // Changed with the contract (docs/encryption.md §9.1): writes to family data name the family key version they
            // were sealed to; personal wallets ignore it.
            'key_version' => 1,
            'wallet' => $wallet->id,
            'category' => $this->category->id,
            'transaction_id' => self::clientId(),
            'transaction_type' => $this->category->transaction_types,
            'amount' => self::envelope($this->actor->id, 'new-amount'),
            'balance' => self::envelope($this->actor->id, 'new-balance'),
            ...$extra,
        ];
    }

    private function updatePayload(Wallet $wallet, WalletSnapshot $snapshot): array
    {
        return $this->sent = [
            // Changed with the contract (docs/encryption.md §9.1): writes to family data name the family key version they
            // were sealed to; personal wallets ignore it.
            'key_version' => 1,
            'wallet' => $wallet->id,
            'category' => $this->category->id,
            'snapshot_id' => $snapshot->id,
            'revision' => 2,
            'amount' => self::envelope($this->actor->id, 'new-amount'),
            'balance' => self::envelope($this->actor->id, 'new-balance'),
            'description' => self::envelope($this->actor->id, 'new-note'),
        ];
    }

    private function deletePayload(Wallet $wallet, WalletSnapshot $snapshot): array
    {
        return [
            // Changed with the contract (docs/encryption.md §9.1): writes to family data name the family key version they
            // were sealed to; personal wallets ignore it.
            'key_version' => 1,
            'wallet' => $wallet->id,
            'snapshot_id' => $snapshot->id,
            'balance' => self::envelope($this->actor->id, 'new-balance'),
        ];
    }

    /**
     * @param  array{transaction: Transaction, walletTransaction: WalletTransaction, snapshot: WalletSnapshot}  $record
     */
    private function assertUntouched(array $record): void
    {
        ['transaction' => $transaction, 'walletTransaction' => $walletTransaction] = $record;

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'users' => $transaction->users,
            'amount' => 'old-amount',
            'note' => 'old-note',
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'id' => $walletTransaction->id,
            'amount' => 'old-amount',
            'updated_by' => $walletTransaction->updated_by,
            'deleted_at' => null,
        ]);
        $this->assertSame(
            1,
            WalletSnapshot::where('wallet_transaction', $walletTransaction->id)->count()
        );
    }

    private function assertNothingCreated(): void
    {
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('wallet_transactions', 0);
        $this->assertDatabaseCount('wallet_snapshots', 0);
    }
}
