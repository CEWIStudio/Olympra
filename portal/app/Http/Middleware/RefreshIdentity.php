<?php

namespace App\Http\Middleware;

use App\Services\Identity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RefreshIdentity
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()) {
            app(Identity::class)->refresh($request->user(), ! $request->isMethodSafe());
        }

        return $next($request);
    }
}
