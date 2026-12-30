<?php

namespace App\Http\Middleware;

use App\Services\InstalledLockGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PreventAccessWhenInstalled
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (app(InstalledLockGuard::class)->ensureLock()) {
            abort(403, 'Installation already completed.');
        }

        return $next($request);
    }
}
