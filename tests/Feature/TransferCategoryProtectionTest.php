<?php

namespace Tests\Feature;

use App\Filament\Resources\Categories\Pages\EditCategory;
use App\Filament\Resources\Categories\Pages\ListCategories;
use App\Models\Category;
use App\Models\StaffAccount;
use App\Models\TransactionType;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Transfers are recorded under a fixed category: without it none can be. Not even staff who may
 * delete categories can remove it.
 */
class TransferCategoryProtectionTest extends TestCase
{
    use RefreshDatabase;

    private Category $ordinary;

    protected function setUp(): void
    {
        parent::setUp();

        $staff = StaffAccount::create([
            'name' => 'Staff Test',
            'email' => 'staff@uangku.test',
            'password' => bcrypt('password'),
        ]);
        $role = Role::findOrCreate('category-manager', 'web');

        foreach (['ViewAny', 'View', 'Update', 'Delete', 'DeleteAny'] as $ability) {
            $role->givePermissionTo(Permission::findOrCreate("{$ability}:Category", 'web'));
        }

        $staff->assignRole($role);
        $this->actingAs($staff, 'web');
        Filament::setCurrentPanel('staffsus');

        $this->ordinary = Category::create(['name' => 'Food', 'transaction_types' => TransactionType::TRANSFER_ID]);
    }

    public function test_a_bulk_delete_keeps_the_transfer_category_and_deletes_the_others(): void
    {
        Livewire::test(ListCategories::class)
            ->loadTable()
            ->callTableBulkAction(DeleteBulkAction::class, [Category::TRANSFER_ID, $this->ordinary->id]);

        $this->assertDatabaseHas('categories', ['id' => Category::TRANSFER_ID]);
        $this->assertDatabaseMissing('categories', ['id' => $this->ordinary->id]);
    }

    public function test_the_edit_page_offers_no_delete_for_the_transfer_category(): void
    {
        Livewire::test(EditCategory::class, ['record' => Category::TRANSFER_ID])->assertActionHidden('delete');
        Livewire::test(EditCategory::class, ['record' => $this->ordinary->id])->assertActionVisible('delete');
    }

    public function test_the_transfer_category_cannot_be_deleted_through_the_model(): void
    {
        $this->assertFalse(Category::findOrFail(Category::TRANSFER_ID)->delete());
        $this->assertTrue($this->ordinary->delete());

        $this->assertDatabaseHas('categories', ['id' => Category::TRANSFER_ID]);
    }
}
