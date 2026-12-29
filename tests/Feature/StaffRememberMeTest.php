<?php

namespace Tests\Feature;

use App\Models\StaffAccount;
use Filament\Auth\Pages\Login;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * "Remember me" on the staffsus login: the cookie alone signs a staff member back in for 30 days.
 */
class StaffRememberMeTest extends TestCase
{
    use RefreshDatabase;

    private StaffAccount $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('staffsus');
    }

    public function test_login_with_remember_me_queues_a_cookie_that_lasts_30_days(): void
    {
        $this->createStaff();
        $this->freezeTime();

        $cookie = $this->logInRemembered();

        $this->assertAuthenticatedAs($this->staff, 'web');
        $this->assertNotNull($this->storedRememberToken());
        $this->assertSame(now()->addDays(30)->getTimestamp(), $cookie->getExpiresTime());
    }

    public function test_remember_cookie_alone_opens_the_panel(): void
    {
        $this->createStaff();
        $cookie = $this->logInRemembered();
        $this->closeBrowser();

        $this->withCookie($cookie->getName(), $cookie->getValue())
            ->get('/staffsus/profile')
            ->assertOk();

        $this->assertAuthenticatedAs($this->staff, 'web');
    }

    public function test_a_second_remembered_login_keeps_the_token_of_the_first_device(): void
    {
        $this->createStaff();
        $this->logInRemembered();
        $firstToken = $this->storedRememberToken();
        $this->closeBrowser();

        $this->logInRemembered();

        $this->assertNotNull($firstToken);
        $this->assertSame($firstToken, $this->storedRememberToken());
    }

    public function test_remember_cookie_is_rejected_after_logout(): void
    {
        $this->createStaff();
        $cookie = $this->logInRemembered();
        $this->closeBrowser();
        $this->withCookie($cookie->getName(), $cookie->getValue())
            ->post(route('filament.staffsus.auth.logout'))
            ->assertRedirect();
        $this->closeBrowser();

        $this->withCookie($cookie->getName(), $cookie->getValue())
            ->get('/staffsus/profile')
            ->assertRedirect('/staffsus/login');

        $this->assertGuest('web');
    }

    public function test_password_reset_saves_the_password_and_rejects_the_old_remember_cookie(): void
    {
        $this->createStaff();
        $cookie = $this->logInRemembered();
        $this->closeBrowser();

        Livewire::test(ResetPassword::class, [
            'email' => $this->staff->email,
            'token' => Password::broker('staff')->createToken($this->staff),
        ])
            ->fillForm(['password' => 'new-password-123', 'passwordConfirmation' => 'new-password-123'])
            ->call('resetPassword')
            ->assertHasNoFormErrors();

        $this->assertTrue(Hash::check('new-password-123', $this->staff->fresh()->password));

        $this->closeBrowser();
        $this->withCookie($cookie->getName(), $cookie->getValue())
            ->get('/staffsus/profile')
            ->assertRedirect('/staffsus/login');
    }

    public function test_the_remember_token_is_left_out_of_the_serialized_staff_account(): void
    {
        $this->createStaff();
        $this->logInRemembered();

        $this->assertArrayNotHasKey('remember_token', $this->staff->fresh()->toArray());
    }

    private function createStaff(): void
    {
        $this->staff = StaffAccount::create([
            'name' => 'Staff Test',
            'email' => 'staff@uangku.test',
            'password' => bcrypt('password'),
        ]);
        $this->staff->assignRole(Role::findOrCreate('test-role', 'web'));
    }

    private function logInRemembered(): \Symfony\Component\HttpFoundation\Cookie
    {
        Livewire::test(Login::class)
            ->fillForm(['email' => $this->staff->email, 'password' => 'password', 'remember' => true])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        return Cookie::queued(Auth::guard('web')->getRecallerName());
    }

    /**
     * Drops the session, the queued cookies and the resolved guard, so only the cookie a test
     * sends identifies the next request.
     */
    private function closeBrowser(): void
    {
        $this->flushSession();
        Cookie::flushQueuedCookies();
        $this->app['auth']->forgetGuards();
    }

    private function storedRememberToken(): ?string
    {
        return DB::table('staff_accounts')->where('id', $this->staff->id)->value('remember_token');
    }
}
