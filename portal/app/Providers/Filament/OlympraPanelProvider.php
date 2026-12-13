<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Login;
use App\Filament\Pages\Workspace;
use App\Http\Middleware\ApplyPublicUrl;
use App\Http\Middleware\RefreshIdentity;
use App\Models\Setting;
use App\Services\AppAuthentication;
use App\Services\Branding;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Css;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class OlympraPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->default()->id('olympra')->path('')->login(Login::class)
            ->multiFactorAuthentication(fn (): AppAuthentication => AppAuthentication::forLocalLogin())
            ->defaultThemeMode(ThemeMode::Dark)
            ->brandLogo(fn () => view('filament.brand'))
            ->favicon(fn () => Branding::publicSettings()['faviconUrl'])
            ->assets([Css::make('olympra-brand', asset('css/brand.css').'?v='.filemtime(public_path('css/brand.css')))])
            ->brandName(fn () => Setting::current()['name'])->colors(['primary' => Color::Teal])
            ->font('Inter')->pages([Workspace::class])->sidebarCollapsibleOnDesktop()
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.branding'))
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE, fn () => view('auth.authentik-button'))
            ->middleware([ApplyPublicUrl::class, EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class,
                \App\Http\Middleware\RequireFactor::class, AuthenticateSession::class, ShareErrorsFromSession::class, ValidateCsrfToken::class, SubstituteBindings::class,
                DisableBladeIconComponents::class, DispatchServingFilamentEvent::class])
            ->authMiddleware([Authenticate::class, RefreshIdentity::class], isPersistent: true);
    }
}
