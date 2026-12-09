<?php

namespace Tests\Feature;

use App\Models\StaffAccount;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The staffsus panel wears the Uangku Design System theme.
 */
class StaffsusThemeTest extends TestCase
{
    use RefreshDatabase;

    public function test_panel_uses_the_uangku_theme_and_font(): void
    {
        $panel = Filament::getPanel('staffsus');

        $this->assertSame('resources/css/filament/staffsus/theme.css', $panel->getViteTheme());
        $this->assertSame('Poppins', $panel->getFontFamily());
        $this->assertTrue($panel->isSidebarCollapsibleOnDesktop());
    }

    public function test_guest_auth_pages_show_the_brand_panel(): void
    {
        $this->get('/staffsus/login')
            ->assertOk()
            ->assertSee('uk-auth-brand', escape: false)
            ->assertSee(__('staffsus/brand.points.zero_knowledge'));

        $this->get('/staffsus/password-reset/request')
            ->assertOk()
            ->assertSee('uk-auth-brand', escape: false);
    }

    public function test_signed_in_pages_show_the_staff_tag_without_the_brand_panel(): void
    {
        $staff = StaffAccount::create([
            'name' => 'Staff Test',
            'email' => 'staff-'.uniqid().'@uangku.test',
            'password' => bcrypt('password'),
        ]);
        $staff->assignRole(Role::findOrCreate('test-role-'.uniqid(), 'web'));

        $this->actingAs($staff, 'web')
            ->get('/staffsus/profile')
            ->assertOk()
            ->assertSee('uk-staff-tag', escape: false)
            ->assertDontSee('uk-auth-brand', escape: false);
    }
}
