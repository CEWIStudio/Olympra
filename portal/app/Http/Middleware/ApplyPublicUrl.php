<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

class ApplyPublicUrl
{
    public function handle(Request $request, Closure $next): Response
    {
        $publicUrl = Setting::current()['publicUrl'] ?? '';
        if (\App\Services\AccessPolicy::local($request)) {
            $publicUrl = 'https://'.$request->headers->get('host');
        }
        if ($publicUrl === '') {
            return $next($request);
        }

        URL::forceRootUrl($publicUrl);
        URL::forceScheme('https');

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        // Livewire can inject its script and update URLs after the route returns.
        $defaultUrl = app()->environment('testing') ? null : config('app.url');
        URL::forceRootUrl($defaultUrl);
        URL::forceScheme($defaultUrl ? 'https' : null);
    }
}
