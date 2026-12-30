<?php

namespace App\Http\Middleware;

use App\Services\InstalledLockGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RedirectIfNotInstalled
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! app(InstalledLockGuard::class)->ensureLock()) {
            return redirect('/install');
        }

        return $next($request);
    }
}
