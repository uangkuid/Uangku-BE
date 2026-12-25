<?php

namespace Tests\Feature\Api;

use App\Enums\RoleWallet;
use App\Models\Category;
use App\Models\TransactionType;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * `transaction_date` is the day a transaction happened; `created_at` is when it was recorded.
 */
class TransactionDateTest extends TestCase
{
    use BuildsFamilies;
    use CryptoFixtures;
    use RefreshDatabase;

    private Wallet $wallet;

    /** The wallet's last snapshot, which the next write has to name. */
    private ?string $snapshotId = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
        $this->wallet = $this->createWallet($this->owner);
        $this->giveWalletAccess($this->owner, $this->wallet, RoleWallet::Admin);
    }

    public function test_a_transaction_can_be_recorded_for_an_earlier_day(): void
    {
        $response = $this->record('2026-11-30')
            ->assertCreated()
            ->assertJsonPath('data.transaction_date', '2026-11-30');

        $this->assertDatabaseHas('transactions', ['id' => $response->json('data.id'), 'transaction_date' => '2026-11-30']);
    }

    public function test_the_date_defaults_to_today_in_jakarta(): void
    {
        // 06:30 on the 23rd in Jakarta, still the 22nd in UTC.
        $this->travelTo('2026-12-22T23:30:00+00:00');

        $this->record()->assertCreated()->assertJsonPath('data.transaction_date', '2026-12-23');

        $this->listBetween('2026-12-23', '2026-12-23')->assertJsonPath('meta.total_data', 1);
        $this->listBetween('2026-12-22', '2026-12-22')->assertJsonPath('meta.total_data', 0);
    }

    public function test_a_writer_that_does_not_know_the_date_yet_can_still_insert(): void
    {
        $id = $this->record('2026-11-30')->assertCreated()->json('data.id');
        $row = (array) DB::table('transactions')->where('id', $id)->first();
        unset($row['transaction_date']);

        DB::table('transactions')->insert(['id' => $newId = (string) Str::uuid()] + $row);

        $this->assertNotNull(DB::table('transactions')->where('id', $newId)->value('transaction_date'));
    }

    #[DataProvider('invalidDates')]
    public function test_an_invalid_date_is_rejected_with_400(string $date): void
    {
        $this->record($date)
            ->assertBadRequest()
            ->assertJsonStructure(['data' => ['transaction_date']]);

        $this->assertDatabaseCount('transactions', 0);
    }

    public static function invalidDates(): array
    {
        return [
            'a day that does not exist' => ['2026-02-30'],
            'a date with a time' => ['2026-12-01T10:00:00+07:00'],
            'a year before 1970' => ['0001-01-01'],
        ];
    }

    public function test_the_list_includes_both_ends_of_the_range_and_puts_the_newest_date_first(): void
    {
        $lastDay = $this->record('2026-11-30')->json('data.id');
        $firstDay = $this->record('2026-11-01')->json('data.id');
        $this->record('2026-10-31');
        $this->record('2026-12-01');

        $response = $this->listBetween('2026-11-01', '2026-11-30')
            ->assertJsonPath('data.0.transaction_date', '2026-11-30');

        $this->assertSame([$lastDay, $firstDay], $response->json('data.*.id'));
    }

    public function test_transactions_of_one_day_are_listed_newest_recorded_first(): void
    {
        $this->travelTo('2026-12-20T08:00:00+00:00');
        $earlier = $this->record('2026-12-01')->json('data.id');
        $this->travelTo('2026-12-20T09:00:00+00:00');
        $later = $this->record('2026-12-01')->json('data.id');

        $response = $this->listBetween('2026-12-01', '2026-12-01');

        $this->assertSame([$later, $earlier], $response->json('data.*.id'));
    }

    public function test_an_update_can_move_a_transaction_to_another_day(): void
    {
        $id = $this->record('2026-12-01')->json('data.id');

        $this->edit($id, ['transaction_date' => '2026-11-15'])
            ->assertOk()
            ->assertJsonPath('data.transaction_date', '2026-11-15');

        $this->assertDatabaseHas('transactions', ['id' => $id, 'transaction_date' => '2026-11-15']);
    }

    public function test_an_update_without_a_date_keeps_the_stored_one(): void
    {
        $id = $this->record('2026-12-01')->json('data.id');

        $this->edit($id)->assertOk()->assertJsonPath('data.transaction_date', '2026-12-01');
    }

    public function test_an_update_with_an_invalid_date_is_rejected_with_400(): void
    {
        $id = $this->record('2026-12-01')->json('data.id');

        $this->edit($id, ['transaction_date' => '2026-02-30'])
            ->assertBadRequest()
            ->assertJsonStructure(['data' => ['transaction_date']]);

        $this->assertDatabaseHas('transactions', ['id' => $id, 'transaction_date' => '2026-12-01', 'revision' => 1]);
    }

    private function record(?string $date = null): TestResponse
    {
        $category = $this->category();

        $response = $this->asUser($this->owner)->postJson('/api/transaction', [
            'transaction_id' => self::clientId(),
            'wallet' => $this->wallet->id,
            'category' => $category->id,
            'transaction_type' => $category->transaction_types,
            'amount' => self::envelope($this->owner->id, '25000'),
            'balance' => self::envelope($this->owner->id, '25000'),
            'snapshot_id' => $this->snapshotId,
            ...($date === null ? [] : ['transaction_date' => $date]),
        ]);

        $this->snapshotId = $response->json('data.snapshot.id') ?? $this->snapshotId;

        return $response;
    }

    private function edit(string $id, array $overrides = []): TestResponse
    {
        return $this->asUser($this->owner)->putJson("/api/transaction/{$id}", [
            'wallet' => $this->wallet->id,
            'category' => $this->category()->id,
            'snapshot_id' => $this->snapshotId,
            'revision' => 2,
            'amount' => self::envelope($this->owner->id, '30000'),
            'balance' => self::envelope($this->owner->id, '30000'),
            ...$overrides,
        ]);
    }

    private function listBetween(string $start, string $end): TestResponse
    {
        return $this->asUser($this->owner)
            ->getJson('/api/transaction?'.http_build_query(['start_date' => $start, 'end_date' => $end]))
            ->assertOk();
    }

    private function category(): Category
    {
        return Category::firstWhere('name', 'Food') ?? Category::create([
            'name' => 'Food',
            'transaction_types' => TransactionType::create(['name' => 'Expense'])->id,
        ]);
    }
}
