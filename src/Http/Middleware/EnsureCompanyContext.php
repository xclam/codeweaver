<?php

namespace WildFoundry\CodeWeaver\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use WildFoundry\CodeWeaver\Services\CompanyContext;

/**
 * Establish, verify and release the CompanyContext for the request
 * (CDC V1.7 §2.2).
 *
 * Studio routes require an established context. Guests are redirected to
 * the login; authenticated users without any membership get a 403.
 */
class EnsureCompanyContext
{
    public function handle(Request $request, Closure $next)
    {
        $context = app(CompanyContext::class);
        $user = $request->user();

        if ($user === null) {
            return redirect()->guest(route('codeweaver.login'));
        }

        $context->resolveFor($user);

        if (! $context->isEstablished()) {
            abort(403, 'No company context available for this account.');
        }

        return $next($request);
    }
}
