<?php

namespace WildFoundry\CodeWeaver\Concerns;

use WildFoundry\CodeWeaver\Services\AuthorizationService;

/**
 * Server-side permission check for Studio Livewire components (CCT §4.2):
 * UI visibility never replaces the server check, and Livewire action calls
 * hit this code path directly.
 */
trait AuthorizesStudioAccess
{
    protected function authorizeStudioPermission(string $slug): void
    {
        if (! app(AuthorizationService::class)->can(auth()->user(), $slug)) {
            abort(403, "Missing CodeWeaver permission: {$slug}");
        }
    }
}
