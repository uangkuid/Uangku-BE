<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\EditStaffProfile;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\AccountWidget;
use App\Filament\Widgets\FilamentInfoWidget;
use App\Livewire\StaffsusSidebar;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Facades\Filament;
use Filament\FontProviders\GoogleFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class StaffsusPanelProvider extends PanelProvider
{
    /**
     * Poppins for UI text and Montserrat for display headings (Uangku Design System), one request.
     */
    private const GOOGLE_FONTS_URL = 'https://fonts.googleapis.com/css2?family=Montserrat:wght@500;600;700&family=Poppins:wght@400;500;600;700&display=swap';

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->brandName('Uangku')
            ->brandLogo(asset('images/logo.svg'))
            ->brandLogoHeight('2.25rem')
            ->favicon(asset('favicon.svg'))
            ->id('staffsus')
            ->path('staffsus')
            ->viteTheme('resources/css/filament/staffsus/theme.css')
            ->font('Poppins', url: self::GOOGLE_FONTS_URL, provider: GoogleFontProvider::class)
            ->sidebarLivewireComponent(StaffsusSidebar::class)
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('22rem')
            ->spa()
            ->collapsedSidebarWidth('6rem')
            ->renderHook(PanelsRenderHook::TOPBAR_LOGO_AFTER, fn (): View => view('filament.staffsus.staff-tag'))
            ->renderHook(PanelsRenderHook::SIDEBAR_LOGO_AFTER, fn (): View => view('filament.staffsus.staff-tag'))
            ->renderHook(
                PanelsRenderHook::SIMPLE_LAYOUT_START,
                fn (): ?View => Filament::auth()->check() ? null : view('filament.staffsus.auth-brand-panel'),
            )
            ->login()
            ->passwordReset()
            ->profile(EditStaffProfile::class, isSimple: false)
            ->authPasswordBroker('staff')
            ->multiFactorAuthentication([
                AppAuthentication::make()->recoverable(),
                EmailAuthentication::make(),
            ], isRequired: false)
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->plugins([
                FilamentShieldPlugin::make()
                    ->navigationGroup(fn () => __('staffsus/navigation.groups.staff_management')),
            ]);
    }
}
