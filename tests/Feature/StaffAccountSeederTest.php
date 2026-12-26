<?php

namespace Tests\Feature;

use App\Models\StaffAccount;
use Database\Seeders\StaffAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffAccountSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeded_staff_account_is_a_super_admin_on_the_orata_domain(): void
    {
        $this->seed(StaffAccountSeeder::class);

        $staff = StaffAccount::query()->sole();

        $this->assertSame('admin@orata.id', $staff->email);
        $this->assertTrue($staff->hasRole('super_admin'));
    }
}
