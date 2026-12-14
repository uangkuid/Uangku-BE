<?php

namespace Tests\Feature\Api;

use App\Enums\RoleWallet;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionType;
use App\Models\UserKey;
use App\Models\WalletTransaction;
use App\Services\Family\FamilyServiceImplement;
use App\Services\Transaction\TransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * Contract corrections asked for in the FE handover (docs/handover-reply.md §2, §3).
 */
class FamilyContractFixesTest extends TestCase
{
    use BuildsFamilies, RefreshDatabase;
    use CryptoFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
    }

    public function test_an_invitation_reports_its_expiry_as_iso_8601_in_jakarta_time(): void
    {
        $data = $this->asUser($this->owner)
            ->postJson("/api/family/{$this->family->id}/invite")
            ->assertOk()
            ->json('data');

        $expiry = Carbon::parse($data['expired_at_datetime']);

        $this->assertSame('+07:00', $expiry->format('P'));
        $this->assertSame($data['expired_at_timestamp'], $expiry->getTimestamp());
        $this->assertEqualsWithDelta(now()->getTimestamp() + FamilyServiceImplement::INVITATION_TTL, $data['expired_at_timestamp'], 2);
    }

    public function test_an_invitation_cannot_be_used_once_its_advertised_expiry_has_passed(): void
    {
        $outsider = $this->createUser();
        $invitationId = $this->asUser($this->owner)
            ->postJson("/api/family/{$this->family->id}/invite")
            ->assertOk()
            ->json('data.id');

        $this->travel(FamilyServiceImplement::INVITATION_TTL)->seconds();

        $this->asUser($outsider)->postJson('/api/family/join', [
            'invitation_id' => $invitationId,
            'family_id' => $this->family->id,
        ])->assertStatus(400);

        $this->assertDatabaseMissing('family_members', ['user' => $outsider->id]);
    }

    public function test_the_wallet_list_reports_the_number_of_pages(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $wallet = $this->createWallet($this->owner);
            $this->giveWalletAccess($this->owner, $wallet, RoleWallet::Admin);
        }

        $this->asUser($this->owner)->getJson('/api/wallet')
            ->assertOk()
            ->assertJsonPath('meta.total_data', 11)
            ->assertJsonPath('meta.total_page', 2);
    }

    public function test_the_transaction_list_returns_the_revision_an_update_builds_on(): void
    {
        $wallet = $this->createWallet($this->owner);
        $access = $this->giveWalletAccess($this->owner, $wallet, RoleWallet::Admin);
        $type = TransactionType::create(['name' => 'Expense']);
        $category = Category::create(['name' => 'Food', 'transaction_types' => $type->id]);

        $transaction = Transaction::create([
            'users' => $this->owner->id,
            'categories' => $category->id,
            'transaction_type' => $type->id,
            'amount' => 'ciphertext-amount',
        ]);
        $transaction->forceFill(['revision' => 3])->save();

        WalletTransaction::create([
            'wallets' => $wallet->id,
            'access' => $access->id,
            'transaction_type' => $type->id,
            'transaction_id' => $transaction->id,
            'amount' => 'ciphertext-amount',
            'updated_by' => $this->owner->id,
        ]);

        $this->asUser($this->owner)
            ->getJson('/api/transaction?'.http_build_query([
                'start_date' => now()->subDay()->toDateString(),
                'end_date' => now()->addDay()->toDateString(),
            ]))
            ->assertOk()
            ->assertJsonPath('data.0.id', $transaction->id)
            ->assertJsonPath('data.0.revision', 3);
    }

    public function test_the_transaction_list_caps_its_page_size(): void
    {
        $this->asUser($this->owner)
            ->getJson('/api/transaction?'.http_build_query([
                'start_date' => now()->subDay()->toDateString(),
                'end_date' => now()->addDay()->toDateString(),
                'per_page' => 101,
            ]))
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['per_page']]);
    }

    /** The page size used is the one validated: a query value cannot override a checked body value. */
    public function test_the_transaction_list_uses_the_validated_page_size(): void
    {
        $this->mock(TransactionService::class)
            ->shouldReceive('getTransactionPaging')
            ->once()
            ->withArgs(fn (...$args) => ($args[8] ?? null) === 7)
            ->andReturn(JsonResource::collection(new LengthAwarePaginator([], 0, 7)));

        $this->asUser($this->owner)
            ->json('GET', '/api/transaction?per_page=10000', [
                'start_date' => now()->subDay()->toDateString(),
                'end_date' => now()->addDay()->toDateString(),
                'per_page' => 7,
            ])
            ->assertOk();
    }

    /** §5.2 audit: a former member is no longer someone whose keys you need. */
    public function test_a_former_member_cannot_fetch_the_keys_of_the_family(): void
    {
        UserKey::factory()->create(['users' => $this->owner->id]);
        UserKey::factory()->create(['users' => $this->member->id]);

        $this->asUser($this->member)->getJson("/api/user/{$this->owner->id}/keys")->assertOk();

        $this->depart($this->member, 'leave');

        $this->asUser($this->member)->getJson("/api/user/{$this->owner->id}/keys")->assertNotFound();
        $this->asUser($this->owner)->getJson("/api/user/{$this->member->id}/keys")->assertNotFound();
    }
}
