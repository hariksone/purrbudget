<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\AccountsBalanceOverview;
use App\Filament\Widgets\BudgetOverview;
use App\Filament\Widgets\BudgetsProgressOverview;
use App\Filament\Widgets\CashflowTrendChart;
use App\Filament\Widgets\ExpensesByCategoryChart;
use App\Filament\Widgets\SavingsGoalsOverview;
use App\Filament\Widgets\UpcomingRecurringWidget;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Css;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentTimezone;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use MarcelWeidum\Passkeys\PasskeysPlugin;
use Prunacatalin\FilamentLocaleSwitcher\Http\Middleware\ApplyLocale;
use Prunacatalin\FilamentLocaleSwitcher\LocaleSwitchPlugin;

class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $customStylesheetPath = public_path('css/app/custom-stylesheet.css');

        if (is_file($customStylesheetPath)) {
            FilamentAsset::appVersion((string) filemtime($customStylesheetPath));
        }

        FilamentAsset::register([
            Css::make('custom-stylesheet', $customStylesheetPath),
        ]);

        FilamentTimezone::set(function (): string {
            $user = auth()->user();

            return $user instanceof User
                ? $user->preferredTimezone()
                : User::DEFAULT_TIMEZONE;
        });

        return $panel
            ->default()
            ->id('app')
            ->path('/')
            ->login()
            ->brandName(__('budget.logo.pur').__('budget.logo.budget'))
            ->brandLogo(fn () => view('filament.admin.logo'))
            ->brandLogoHeight('3.8rem')
            ->favicon('favicon.png')
            ->topNavigation()
            ->profile(EditProfile::class, isSimple: false)
            ->spa()
            ->registration()
            ->darkMode(true)
            ->renderHook(
                PanelsRenderHook::HEAD_START,
                fn (): string => view('filament.components.privacy-mode-head')->render(),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => view('filament.components.pwa-head')->render()
                    .view('filament.components.timeline-density-styles')->render(),
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => view('filament.components.mobile-quick-add-fab')->render(),
            )
            ->renderHook(
                PanelsRenderHook::SIMPLE_LAYOUT_START,
                fn (): string => view('filament.auth.language-switcher')->render(),
                scopes: Login::class,
            )
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
                fn (): string => view('filament.auth.telegram-login')->render(),
                scopes: Login::class,
            )
            ->colors([
                'primary' => '#4d7c3f',
                'gray' => Color::Stone,
                'success' => Color::Emerald,
                'danger' => Color::Rose,
                'warning' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                BudgetOverview::class,
                AccountsBalanceOverview::class,
                CashflowTrendChart::class,
                ExpensesByCategoryChart::class,
                BudgetsProgressOverview::class,
                UpcomingRecurringWidget::class,
                SavingsGoalsOverview::class,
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
                ApplyLocale::class,
            ])
            ->plugin(
                LocaleSwitchPlugin::make()
                    ->locales(['uk', 'en'])
                    ->labels([
                        'uk' => 'Українська',
                        'en' => 'English',
                    ])
                    ->persist('user'),
            )
            ->plugin(PasskeysPlugin::make())
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
