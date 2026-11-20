<?php

namespace App\Providers;

use App\Models\AuditEvent;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use SocialiteProviders\Authentik\Provider;
use SocialiteProviders\Manager\SocialiteWasCalled;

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
        Event::listen(Login::class,
            static fn ($event) => AuditEvent::record($event->user->subject ?? 'unknown', 'login.succeeded'));
        Event::listen(SocialiteWasCalled::class,
            static fn ($event) => $event->extendSocialite('authentik', Provider::class));
        if (config('app.env') !== 'testing' && config('app.url')) {
            URL::forceRootUrl(config('app.url'));
            URL::forceScheme('https');
        }
    }
}
