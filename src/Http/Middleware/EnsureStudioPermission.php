<?php

namespace WildFoundry\CodeWeaver\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate a Studio route behind a CodeWeaver permission slug.
 *
 * Usage: ->middleware('codeweaver.can:studio.views.manage')
 */
class EnsureStudioPermission
{
    public function __construct(private readonly \WildFoundry\CodeWeaver\Services\AccessManager $access)
    {
    }

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        if (! $this->access->userCan($request->user(), $permission)) {
            abort(403, "Missing CodeWeaver permission: {$permission}");
        }

        return $next($request);
    }
}
