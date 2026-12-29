<?php

namespace App\Providers;

use App\Auth\CachedEloquentStaffProvider;
use App\Exceptions\EncryptionException;
use App\Helpers\WebAuthCookie;
use App\Helpers\WebAuthn;
use BezhanSalleh\LanguageSwitch\Events\LocaleChanged;
use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Filament\Actions\View\ActionsIconAlias;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\View\SupportIconAlias;
use Filament\Tables\Table;
use Filament\Tables\View\TablesIconAlias;
use Filament\View\PanelsIconAlias;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use PHPOpenSourceSaver\JWTAuth\Http\Parser\AuthHeaders;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->assertMinimumPepperLength();
        WebAuthCookie::assertValidConfig();
        WebAuthn::assertValidConfig();
        $this->restrictJwtSourcesToBearerHeader();
        $this->configurePublicOtpRateLimiters();
        $this->configureFamilyRateLimiters();
        $this->configurePasskeyRateLimiter();

        Auth::provider('cached_eloquent', function ($app, array $config) {
            return new CachedEloquentStaffProvider($app['hash'], $config['model']);
        });

        Password::defaults(function () {
            $rule = Password::min(8);

            return $this->app->isProduction()
                ? $rule->mixedCase()
                    ->symbols()
                    ->uncompromised()
                : $rule;
        });

        DB::listen(function ($query) {
            Log::debug("SQL: {$query->sql}, Bindings: ".json_encode($query->bindings));
        });

        /**
         * Setup Filament
         */
        Table::configureUsing(function (Table $table): void {
            $table
                ->deferLoading()
                ->paginationPageOptions([10, 25, 50]);
        });
        $this->registerFilamentColors();
        $this->registerFilamentIcons();

        LanguageSwitch::configureUsing(function (LanguageSwitch $switch): void {
            $switch
                ->locales(['en', 'id'])
                ->userPreferredLocale(fn () => Auth::guard('web')->user()?->locale);
        });

        Event::listen(LocaleChanged::class, function (LocaleChanged $event): void {
            Auth::guard('web')->user()?->update(['locale' => $event->locale]);
        });
    }

    /**
     * The library also reads tokens from the query string, request body, route
     * parameters and cookies. Query strings end up in access logs, browser
     * history and Referer headers, so only `Authorization: Bearer` is allowed.
     *
     * Runs after the package provider has added its own parsers. The parser is
     * a singleton resolved at boot, so under Octane this holds for the whole
     * life of the worker.
     */
    private function restrictJwtSourcesToBearerHeader(): void
    {
        $this->app['tymon.jwt.parser']->setChain([new AuthHeaders]);
    }

    /**
     * Limits for the public routes that send or check an e-mailed OTP. Each
     * limiter counts per IP address and per e-mail address, in its own bucket:
     * the second bound still holds when guesses come from many addresses.
     */
    /**
     * Limits for the family routes that hand out or guess at access (docs/handover-reply.md §5.6),
     * per user and per IP address, each in its own bucket. Joining is also capped per invitation
     * by FamilyInviteAttempts; these only slow a single account or address down.
     */
    private function configureFamilyRateLimiters(): void
    {
        $limits = [
            // [per user per minute, per IP per minute, per user per hour]
            'family-invite' => [10, 30, 60],
            'family-join' => [10, 30, 60],
            'family-invite-preview' => [30, 60, 300],
            'family-member-key' => [30, 60, 300],
            'family-secret-wrap' => [5, 20, 30],
        ];

        foreach ($limits as $name => [$perUser, $perIp, $perHour]) {
            RateLimiter::for($name, function (Request $request) use ($name, $perUser, $perIp, $perHour): array {
                $user = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');

                return [
                    Limit::perMinute($perUser)->by("{$name}:user:{$user}"),
                    Limit::perMinute($perIp)->by("{$name}:ip:".$request->ip()),
                    Limit::perHour($perHour)->by("{$name}:user-hour:{$user}"),
                ];
            });
        }
    }

    /**
     * The routes that e-mail a code for adding or removing a passkey, one bucket for both. Adding
     * checks the password first, so this also bounds guesses at it.
     */
    private function configurePasskeyRateLimiter(): void
    {
        RateLimiter::for('passkey-code', function (Request $request): array {
            $user = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');

            return [
                Limit::perMinute(5)->by("passkey-code:user:{$user}"),
                Limit::perMinute(20)->by('passkey-code:ip:'.$request->ip()),
                Limit::perHour(20)->by("passkey-code:user-hour:{$user}"),
            ];
        });
    }

    private function configurePublicOtpRateLimiters(): void
    {
        $names = ['auth-register', 'auth-reset-password', 'otp-send-register', 'otp-send-forgot-password'];

        foreach ($names as $name) {
            RateLimiter::for($name, function (Request $request): array {
                $limits = [Limit::perMinute(10)->by('ip:'.$request->ip())];
                $email = $request->input('email');

                if (is_string($email) && $email !== '') {
                    $limits[] = Limit::perMinute(5)->by('email:'.Str::lower($email));
                }

                return $limits;
            });
        }
    }

    /**
     * A configured-but-too-short MAIN_SALT_KEY silently defeats PIN/authKey
     * hashing (see docs/encryption.md §4 — a 72+ byte pepper used to truncate
     * the secret entirely out of the bcrypt input before EncryptionHelper's
     * HMAC pre-hash fix). Fail fast at boot rather than only when first used.
     *
     * Only rejects keys that ARE set but too weak — an unset key is left to
     * the lazy `empty()` checks in EncryptionHelper, so commands that run
     * before secrets are provisioned (e.g. `migrate` in a fresh CI env) don't
     * break.
     *
     * @throws EncryptionException
     */
    private function assertMinimumPepperLength(): void
    {
        $keys = [
            'MAIN_SALT_KEY' => 'uangku.salt_key',
            'MAIN_SYSTEM_KEY' => 'uangku.system_key',
            'MAIN_BLIND_INDEX_KEY' => 'uangku.blind_index_key',
        ];

        foreach ($keys as $name => $configKey) {
            $value = config($configKey);
            if (! empty($value) && strlen($value) < 32) {
                throw new EncryptionException("{$name} must be at least 32 characters long.");
            }
        }
    }

    /**
     * Uangku Design System palettes for the admin panel (Material 3 tonal palettes).
     *
     * Shade 600 is the light `primary` token (#276389) and the neutral shades are the design's
     * surface / outline / on-surface tones, so Filament's own shade choices land on tokens. Filled
     * buttons and badges use the token pairs directly in `resources/css/filament/staffsus`.
     */
    private function registerFilamentColors(): void
    {
        FilamentColor::register([
            'primary' => [
                50 => '#e6f2ff',
                100 => '#cae6ff',
                200 => '#96cdf8',
                300 => '#7bb1da',
                400 => '#6096be',
                500 => '#457ca3',
                600 => '#276389',
                700 => '#004b6f',
                800 => '#00344e',
                900 => '#001e30',
                950 => '#00131f',
            ],
            'gray' => [
                50 => '#f1f4f9',
                100 => '#ebeef3',
                200 => '#e0e3e8',
                300 => '#c1c7ce',
                400 => '#8b9198',
                500 => '#72787e',
                600 => '#595f65',
                700 => '#41474d',
                800 => '#2d3135',
                900 => '#1c2024',
                950 => '#101417',
            ],
            'danger' => '#ba1a1a',
            'success' => '#306a42',
            'warning' => '#88511e',
            'info' => '#415e91',
        ]);
    }

    /**
     * Fluent UI System Icons (regular) for Filament's own UI, matching the Uangku apps.
     */
    private function registerFilamentIcons(): void
    {
        FilamentIcon::register([
            PanelsIconAlias::GLOBAL_SEARCH_FIELD => 'fluentui-search-24-o',
            PanelsIconAlias::PAGES_DASHBOARD_NAVIGATION_ITEM => 'fluentui-home-24-o',
            PanelsIconAlias::SIDEBAR_COLLAPSE_BUTTON => 'fluentui-panel-left-contract-24-o',
            PanelsIconAlias::SIDEBAR_EXPAND_BUTTON => 'fluentui-panel-left-expand-24-o',
            PanelsIconAlias::TOPBAR_OPEN_SIDEBAR_BUTTON => 'fluentui-navigation-24-o',
            PanelsIconAlias::TOPBAR_CLOSE_SIDEBAR_BUTTON => 'fluentui-dismiss-24-o',
            PanelsIconAlias::TOPBAR_OPEN_DATABASE_NOTIFICATIONS_BUTTON => 'fluentui-alert-24-o',
            PanelsIconAlias::USER_MENU_PROFILE_ITEM => 'fluentui-person-24-o',
            PanelsIconAlias::USER_MENU_LOGOUT_BUTTON => 'fluentui-sign-out-24-o',
            PanelsIconAlias::THEME_SWITCHER_LIGHT_BUTTON => 'fluentui-weather-sunny-24-o',
            PanelsIconAlias::THEME_SWITCHER_DARK_BUTTON => 'fluentui-weather-moon-24-o',
            PanelsIconAlias::THEME_SWITCHER_SYSTEM_BUTTON => 'fluentui-desktop-24-o',
            TablesIconAlias::SEARCH_FIELD => 'fluentui-search-24-o',
            TablesIconAlias::ACTIONS_FILTER => 'fluentui-filter-24-o',
            TablesIconAlias::ACTIONS_COLUMN_MANAGER => 'fluentui-column-triple-24-o',
            ActionsIconAlias::ACTION_GROUP => 'fluentui-more-vertical-24-o',
            ActionsIconAlias::EDIT_ACTION => 'fluentui-edit-24-o',
            ActionsIconAlias::VIEW_ACTION => 'fluentui-eye-24-o',
            ActionsIconAlias::DELETE_ACTION => 'fluentui-delete-24-o',
            SupportIconAlias::MODAL_CLOSE_BUTTON => 'fluentui-dismiss-24-o',
        ]);
    }
}
