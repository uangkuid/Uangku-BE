<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\ListUsers;
use App\Helpers\EncryptionHelper;
use App\Models\AuditLog;
use App\Models\PinUnlock;
use App\Models\StaffAccount;
use App\Models\User;
use App\Models\UserConfig;
use App\Models\UserKey;
use App\Repositories\Redis\RedisRepository;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The admin "Reset PIN" action deletes the user's PIN, so the user can create a
 * new one through the normal POST /api/auth/pin flow.
 */
class AdminResetPinTest extends TestCase
{
    use RefreshDatabase;

    private const PIN = '123456';

    /** @var list<string> */
    private array $emails = [];

    protected function tearDown(): void
    {
        foreach ($this->emails as $email) {
            app(RedisRepository::class)->deleteRedis("pin:{$email}");
        }

        parent::tearDown();
    }

    private function makeUserWithPin(): User
    {
        $this->emails[] = $email = 'admin-reset-pin-'.uniqid().'@example.com';

        $user = User::factory()->forEmail($email)->create();
        UserKey::factory()->create([
            'users' => $user->id,
            'hashed_pin' => EncryptionHelper::hashSecret(self::PIN),
        ]);
        UserConfig::create([
            'users' => $user->id,
            'is_pin_enabled' => true,
            'start_date_month' => null,
        ]);

        return $user;
    }

    private function resetPinAsStaff(User $user): void
    {
        $staff = StaffAccount::create([
            'name' => 'Staff Test',
            'email' => 'staff-'.uniqid().'@uangku.test',
            'password' => bcrypt('password'),
        ]);
        $role = Role::findOrCreate('test-role-'.uniqid(), 'web');
        foreach (['ViewAny:User', 'User:ResetPin'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $staff->assignRole($role);

        $this->actingAs($staff, 'web');
        Filament::setCurrentPanel(Filament::getPanel('staffsus'));

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('resetPin')->table($user))
            ->assertHasNoActionErrors();
    }

    private function isPinEnabled(User $user): bool
    {
        return (bool) UserConfig::where('users', $user->id)->value('is_pin_enabled');
    }

    private function pinHash(User $user): ?string
    {
        return UserKey::where('users', $user->id)->value('hashed_pin');
    }

    public function test_reset_deletes_the_pin_and_disables_it(): void
    {
        $user = $this->makeUserWithPin();
        $bystander = $this->makeUserWithPin();
        foreach ([$user, $bystander] as $owner) {
            PinUnlock::create(['users' => $owner->id, 'secret' => 'sealed', 'expires_at' => now()->addDay()]);
        }

        $this->resetPinAsStaff($user);

        $this->assertSame([$bystander->id], PinUnlock::pluck('users')->all());

        $this->assertNull($this->pinHash($user));
        $this->assertFalse($this->isPinEnabled($user));
        $this->assertNotNull($this->pinHash($bystander));
        $this->assertTrue($this->isPinEnabled($bystander));
        $this->assertSame(1, AuditLog::where('action', 'user.reset_pin')->count());
    }

    public function test_user_can_create_a_new_pin_after_the_reset(): void
    {
        $user = $this->makeUserWithPin();
        $this->resetPinAsStaff($user);

        $token = $this->actingWithToken($user);
        $email = EncryptionHelper::decryptEmail($user->email);

        $this->withToken($token)->postJson('/api/auth/pin/init')->assertStatus(200);
        app(RedisRepository::class)->storeRedis(
            "pin:{$email}",
            json_encode(['email' => $email, 'otp' => '111111', 'uuid' => 'uuid-after-reset']),
            300
        );

        $this->withToken($token)->postJson('/api/auth/pin', [
            'pin' => '654321',
            'pin_confirmation' => '654321',
            'uuid' => 'uuid-after-reset',
            'otp' => '111111',
        ])->assertStatus(200);

        $this->withToken($token)->postJson('/api/auth/pin/verify', ['pin' => '654321'])->assertStatus(200);
    }

    /**
     * Accounts reset before this fix keep the flag on with no hash.
     */
    public function test_verify_without_a_pin_hash_is_a_400(): void
    {
        $user = $this->makeUserWithPin();
        UserKey::where('users', $user->id)->update(['hashed_pin' => null]);

        $this->withToken($this->actingWithToken($user))
            ->postJson('/api/auth/pin/verify', ['pin' => self::PIN])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Invalid PIN');
    }

    public function test_reset_repairs_an_account_left_without_a_hash_but_enabled(): void
    {
        $user = $this->makeUserWithPin();
        UserKey::where('users', $user->id)->update(['hashed_pin' => null]);

        $this->resetPinAsStaff($user);

        $this->assertFalse($this->isPinEnabled($user));
    }
}
