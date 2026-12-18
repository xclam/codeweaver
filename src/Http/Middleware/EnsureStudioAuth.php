<?php

namespace WildFoundry\CodeWeaver\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Studio authentication guard.
 *
 * Replaces Laravel's default `auth` middleware on CodeWeaver routes so the
 * package works in host applications that do not define a route named
 * `login` (bare Laravel installs, custom auth, etc.). Guests are redirected
 * to the package login page with the intended URL preserved.
 */
class EnsureStudioAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return redirect()->guest(route('codeweaver.login'));
        }

        return $next($request);
    }
}
