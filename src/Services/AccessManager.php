<?php

namespace WildFoundry\CodeWeaver\Services;

use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use WildFoundry\CodeWeaver\Models\BuilderPermission;
use WildFoundry\CodeWeaver\Models\BuilderRole;

/**
 * AccessManager
 * ─────────────
 * Bridges the CodeWeaver roles/permissions tables with Laravel's Gate.
 *
 * Design:
 *  - Permissions are stored in builder_permissions and attached to roles
 *    through builder_permission_role.
 *  - Users are attached to roles through builder_user_role (host app users).
 *  - The admin role bypasses every check (Gate::before).
 *  - Permission definitions are cached for the current request only.
 */
class AccessManager
{
    public const ADMIN_ROLE = 'admin';

    public function registerGates(): void
    {
        if (! $this->tablesExist()) {
            return;
        }

        Gate::before(function ($user, string $ability) {
            if ($this->userIsAdmin($user)) {
                return true;
            }

            return null;
        });

        foreach ($this->permissionSlugs() as $slug) {
            Gate::define($slug, function ($user) use ($slug) {
                return $this->userCan($user, $slug);
            });
        }
    }

    public function userCan($user, string $permissionSlug): bool
    {
        if ($user === null) {
            return false;
        }

        if ($this->userIsAdmin($user)) {
            return true;
        }

        $roleIds = $this->roleIdsForUser($user);

        if (empty($roleIds)) {
            return false;
        }

        $permission = BuilderPermission::query()
            ->where('slug', $permissionSlug)
            ->first();

        if (! $permission) {
            return false;
        }

        return $permission->roles()->whereIn('builder_roles.id', $roleIds)->exists();
    }

    public function userIsAdmin($user): bool
    {
        if ($user === null) {
            return false;
        }

        return in_array(
            self::ADMIN_ROLE,
            $this->roleSlugsForUser($user),
            true
        );
    }

    /**
     * @return string[]
     */
    public function roleSlugsForUser($user): array
    {
        if ($user === null || ! $this->tablesExist()) {
            return [];
        }

        return Cache::remember(
            'codeweaver.user.roles.' . $user->getAuthIdentifier(),
            now()->addMinutes(5),
            fn () => BuilderRole::query()
                ->whereHas('users', fn ($q) => $q->where('builder_user_role.user_id', $user->getAuthIdentifier()))
                ->pluck('slug')
                ->all()
        );
    }

    /**
     * @return int[]
     */
    public function roleIdsForUser($user): array
    {
        if ($user === null || ! $this->tablesExist()) {
            return [];
        }

        return BuilderRole::query()
            ->whereHas('users', fn ($q) => $q->where('builder_user_role.user_id', $user->getAuthIdentifier()))
            ->pluck('id')
            ->all();
    }

    /**
     * @return string[]
     */
    public function permissionSlugs(): array
    {
        if (! $this->tablesExist()) {
            return [];
        }

        return BuilderPermission::query()->pluck('slug')->all();
    }

    public function assignRole($user, string $roleSlug): void
    {
        $role = BuilderRole::where('slug', $roleSlug)->first();

        if ($role && $user !== null) {
            \Illuminate\Support\Facades\DB::table('builder_user_role')->updateOrInsert(
                ['user_id' => $user->getAuthIdentifier(), 'role_id' => $role->id],
                []
            );

            Cache::forget('codeweaver.user.roles.' . $user->getAuthIdentifier());
        }
    }

    private function tablesExist(): bool
    {
        return Schema::hasTable('builder_roles')
            && Schema::hasTable('builder_permissions')
            && Schema::hasTable('builder_user_role');
    }
}
