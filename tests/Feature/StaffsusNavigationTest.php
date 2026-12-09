<?php

namespace Tests\Feature;

use App\Livewire\StaffsusSidebar;
use App\Models\StaffAccount;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * On desktop the staffsus sidebar is a navigation rail of categories beside a panel with the
 * selected category's items (decision 030).
 */
class StaffsusNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_panel_uses_the_railed_sidebar(): void
    {
        $this->assertSame(StaffsusSidebar::class, Filament::getPanel('staffsus')->getSidebarLivewireComponent());
    }

    public function test_rail_lists_the_categories_and_marks_the_current_one(): void
    {
        $role = Role::findOrCreate('test-role-'.uniqid(), 'web');
        $role->givePermissionTo([
            Permission::findOrCreate('ViewAny:Wallet', 'web'),
            Permission::findOrCreate('ViewAny:SystemConfig', 'web'),
        ]);

        $staff = StaffAccount::create([
            'name' => 'Staff Test',
            'email' => 'staff-'.uniqid().'@uangku.test',
            'password' => bcrypt('password'),
        ]);
        $staff->assignRole($role);

        $response = $this->actingAs($staff, 'web')->get('/staffsus/wallets')->assertOk();

        $response->assertSee('uk-rail', escape: false)
            ->assertSeeInOrder([
                __('staffsus/navigation.groups.operations'),
                __('staffsus/navigation.groups.settings'),
            ]);

        // Settings holds one menu here (System Configs), so its rail item links straight to it.
        $this->assertMatchesRegularExpression(
            '/<a[^>]*href="[^"]*\/staffsus\/system-configs"[^>]*class="uk-rail-item"[^>]*>.*?'.preg_quote(__('staffsus/navigation.groups.settings'), '/').'/s',
            $response->getContent(),
        );

        $this->assertMatchesRegularExpression(
            '/<button[^>]*aria-current="true"[^>]*>.*?'.preg_quote(__('staffsus/navigation.groups.operations'), '/').'/s',
            $response->getContent(),
        );
    }

    public function test_category_icon_maps_known_groups_and_falls_back_for_others(): void
    {
        $this->assertSame('fluentui-settings-24-o', StaffsusSidebar::categoryIcon(__('staffsus/navigation.groups.settings')));
        $this->assertSame('fluentui-settings-24', StaffsusSidebar::categoryIcon(__('staffsus/navigation.groups.settings'), isActive: true));
        $this->assertSame('fluentui-apps-24-o', StaffsusSidebar::categoryIcon('Something else'));
        $this->assertLessThan(
            StaffsusSidebar::categoryPosition(__('staffsus/navigation.groups.settings')),
            StaffsusSidebar::categoryPosition(__('staffsus/navigation.groups.operations')),
        );
        $this->assertSame(PHP_INT_MAX, StaffsusSidebar::categoryPosition('Something else'));
    }
}
