<?php

namespace Tests\Feature;

use App\Filament\Resources\WalletDeletionRequests\Pages\ListWalletDeletionRequests;
use App\Filament\Resources\Wallets\Pages\ListWallets;
use App\Models\AuditLog;
use App\Models\StaffAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletDeletionRequest;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\BuildsDeletableWallets;
use Tests\Concerns\BuildsFamilies;
use Tests\TestCase;

class WalletDeletionRequestPanelTest extends TestCase
{
    use BuildsDeletableWallets;
    use BuildsFamilies;
    use RefreshDatabase;

    private const VIEW = 'ViewAny:WalletDeletionRequest';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
        Filament::setCurrentPanel(Filament::getPanel('staffsus'));
    }

    #[TestWith([false], 'personal wallet')]
    #[TestWith([true], 'family wallet')]
    public function test_approving_deletes_the_wallet_with_its_leftovers(bool $isFamily): void
    {
        $wallet = $this->createSleepingWallet($this->owner, $isFamily);
        $transaction = $this->recordTransaction($this->owner, $wallet);
        $this->deleteRecorded($transaction);
        $request = $this->requestDeletion($wallet, $this->owner);

        $this->listAs([self::VIEW, 'Delete:Wallet'])
            ->callAction(TestAction::make('approve')->table($request))
            ->assertNotified(__('staffsus/wallet_deletion_requests.notifications.approved'));

        $this->assertDatabaseMissing('wallets', ['id' => $wallet->id]);
        $this->assertDatabaseMissing('wallet_accesses', ['wallets' => $wallet->id]);
        $this->assertDatabaseMissing('wallet_transactions', ['wallets' => $wallet->id]);
        $this->assertDatabaseMissing('wallet_snapshots', ['wallet' => $wallet->id]);
        $this->assertDatabaseMissing('transactions', ['id' => $transaction->id]);
        $this->assertDatabaseMissing('wallet_deletion_requests', ['wallet' => $wallet->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'wallet.delete_approved', 'target_id' => $wallet->id]);
    }

    public function test_rejecting_keeps_the_wallet_asleep(): void
    {
        $wallet = $this->createSleepingWallet($this->owner);
        $request = $this->requestDeletion($wallet, $this->owner);

        $this->listAs([self::VIEW, 'Delete:Wallet'])
            ->callAction(TestAction::make('reject')->table($request))
            ->assertNotified(__('staffsus/wallet_deletion_requests.notifications.rejected'));

        $this->assertDatabaseHas('wallets', ['id' => $wallet->id, 'status' => 'inactive']);
        $this->assertDatabaseCount('wallet_deletion_requests', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'wallet.delete_rejected', 'target_id' => $wallet->id]);
    }

    public function test_staff_without_delete_wallet_permission_can_only_look(): void
    {
        $request = $this->requestDeletion($this->createSleepingWallet($this->owner), $this->owner);

        $this->listAs([self::VIEW])
            ->assertCanSeeTableRecords([$request])
            ->assertActionHidden(TestAction::make('approve')->table($request))
            ->assertActionHidden(TestAction::make('reject')->table($request));
    }

    public function test_staff_without_view_permission_cannot_open_the_list(): void
    {
        $this->actingAs($this->staff(['ViewAny:Wallet']), 'web')
            ->get('/staffsus/wallet-deletion-requests')
            ->assertForbidden();
    }

    public function test_does_not_delete_a_wallet_that_got_a_transaction_after_the_request(): void
    {
        $wallet = $this->createSleepingWallet($this->owner);
        $request = $this->requestDeletion($wallet, $this->owner);
        $this->recordTransaction($this->owner, $wallet);

        $this->listAs([self::VIEW, 'Delete:Wallet'])
            ->callAction(TestAction::make('approve')->table($request))
            ->assertNotified(__('staffsus/wallet_deletion_requests.notifications.failed'));

        $this->assertDatabaseHas('wallets', ['id' => $wallet->id]);
        $this->assertDatabaseCount('wallet_deletion_requests', 1);
    }

    public function test_the_list_shows_when_the_wallet_was_last_frozen(): void
    {
        $wallet = $this->createSleepingWallet($this->owner);
        $request = $this->requestDeletion($wallet, $this->owner);
        $this->travelTo('2026-12-01 09:00:00', fn () => AuditLog::record('wallet.freeze', $wallet));

        $this->listAs([self::VIEW])
            ->assertTableColumnStateSet('last_frozen_at', '2026-12-01 09:00:00', $request);
    }

    public function test_unfreezing_a_wallet_takes_the_request_back(): void
    {
        $wallet = $this->createSleepingWallet($this->owner);
        $this->requestDeletion($wallet, $this->owner);
        $this->actingAs($this->staff(['ViewAny:Wallet', 'Wallet:Freeze']), 'web');

        Livewire::test(ListWallets::class)
            ->loadTable()
            ->callAction(TestAction::make('unfreeze')->table($wallet))
            ->assertNotified(__('staffsus/wallets.notifications.unfrozen'));

        $this->assertDatabaseHas('wallets', ['id' => $wallet->id, 'status' => 'active']);
        $this->assertDatabaseCount('wallet_deletion_requests', 0);
    }

    /**
     * SQLite, which CI runs on, has no row locks: there only the order of the reads inside the
     * approval's transaction is checked.
     */
    public function test_approval_locks_the_family_key_first_and_the_requester_access(): void
    {
        $wallet = $this->createSleepingWallet($this->owner, true);
        $request = $this->requestDeletion($wallet, $this->owner);
        $list = $this->listAs([self::VIEW, 'Delete:Wallet']);
        $outerLevel = DB::transactionLevel();
        $reads = [];
        DB::listen(function (QueryExecuted $query) use (&$reads, $outerLevel) {
            if ($query->connection->transactionLevel() > $outerLevel
                && preg_match('/^select .*? from [`"](\w+)[`"]/', $query->sql, $match)) {
                $reads[] = ['table' => $match[1], 'sql' => $query->sql];
            }
        });

        $list->callAction(TestAction::make('approve')->table($request));

        $this->assertSame('family_keys', $reads[0]['table']);
        $access = collect($reads)->firstWhere('table', 'wallet_accesses');
        $this->assertNotNull($access);

        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->assertStringEndsWith('for update', $access['sql']);
        }
    }

    private function requestDeletion(Wallet $wallet, User $user): WalletDeletionRequest
    {
        return WalletDeletionRequest::create(['wallet' => $wallet->id, 'requested_by' => $user->id, 'status' => 'requested']);
    }

    /** @param  list<string>  $permissions */
    private function staff(array $permissions): StaffAccount
    {
        $role = Role::findOrCreate('test-role-'.uniqid(), 'web');

        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $staff = StaffAccount::create([
            'name' => 'Staff Test',
            'email' => 'staff-'.uniqid().'@uangku.test',
            'password' => bcrypt('password'),
        ]);
        $staff->assignRole($role);

        return $staff;
    }

    /** @param  list<string>  $permissions */
    private function listAs(array $permissions): Testable
    {
        $this->actingAs($this->staff($permissions), 'web');

        return Livewire::test(ListWalletDeletionRequests::class)->loadTable();
    }
}
