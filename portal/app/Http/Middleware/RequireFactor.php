<?php

namespace App\Http\Middleware;

use App\Services\AccessPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! AccessPolicy::active()) {
            return $next($request);
        }

        // Only local Filament login currently proves the second factor.
        abort_if($request->is('auth/authentik/*'), 403, 'Gebruik lokale aanmelding met MFA.');
        $user = $request->user();
        if ($request->headers->get('host') === (AccessPolicy::settings()['host'] ?? '') && ! AccessPolicy::local($request)) {
            abort(403);
        }
        if (! $user) {
            return $next($request);
        }
        $emergency = $user->subject === 'local:breakglass';
        if (! $user->is_active || ($emergency && ! AccessPolicy::local($request))
            || (! $emergency && $request->session()->get('factor.user') !== $user->id)) {
            auth()->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson() ? response()->json([], 401) : redirect('/login');
        }
        if (! $emergency && ! $user->getAppAuthenticationSecret()) {
            abort_unless(($request->isMethod('GET') && $request->is('workspace', 'api/me', '/'))
                || ($request->isMethod('POST') && $request->is('api/me/mfa/setup', 'api/me/mfa', 'api/logout', 'logout')),
                403, 'Stel eerst MFA in.');
        }

        return $next($request);
    }
}
