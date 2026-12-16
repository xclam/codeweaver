<?php

namespace WildFoundry\CodeWeaver\Http\Livewire\Studio\Settings;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use WildFoundry\CodeWeaver\Models\BuilderPermission;
use WildFoundry\CodeWeaver\Models\BuilderRole;

/**
 * AccessControl — users & rights management (standard module).
 *
 * Panel 1: assign roles to users of the host application.
 * Panel 2: toggle permissions per role.
 */
class AccessControl extends Component
{
    public ?int $editingRoleId = null;

    public function rolesProperty()
    {
        return BuilderRole::orderBy('id')->get();
    }

    public function permissionsProperty()
    {
        return BuilderPermission::orderBy('slug')->get();
    }

    public function usersProperty()
    {
        $userModel = config('auth.providers.users.model', \App\Models\User::class);

        if (! class_exists($userModel)) {
            return collect();
        }

        $userRoleRows = DB::table('builder_user_role')->get();
        $byUser       = $userRoleRows->groupBy('user_id');

        return $userModel::query()
            ->orderBy('name')
            ->limit(200)
            ->get()
            ->map(function ($user) use ($byUser) {
                $user->builderRoleIds = $byUser->get($user->getAuthIdentifier(), collect())
                    ->pluck('role_id')
                    ->all();

                return $user;
            });
    }

    public function rolePermissionMatrixProperty(): array
    {
        $rows = DB::table('builder_permission_role')->get();

        $matrix = [];

        foreach ($rows as $row) {
            $matrix[$row->role_id][$row->permission_id] = true;
        }

        return $matrix;
    }

    public function toggleUserRole(int $userId, int $roleId): void
    {
        $this->authorizeManage();

        $exists = DB::table('builder_user_role')
            ->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->exists();

        if ($exists) {
            DB::table('builder_user_role')
                ->where('user_id', $userId)
                ->where('role_id', $roleId)
                ->delete();
        } else {
            DB::table('builder_user_role')->insert([
                'user_id' => $userId,
                'role_id' => $roleId,
            ]);
        }

        Cache::forget('codeweaver.user.roles.' . $userId);
    }

    public function toggleRolePermission(int $roleId, int $permissionId): void
    {
        $this->authorizeManage();

        $exists = DB::table('builder_permission_role')
            ->where('role_id', $roleId)
            ->where('permission_id', $permissionId)
            ->exists();

        if ($exists) {
            DB::table('builder_permission_role')
                ->where('role_id', $roleId)
                ->where('permission_id', $permissionId)
                ->delete();
        } else {
            DB::table('builder_permission_role')->insert([
                'role_id'       => $roleId,
                'permission_id' => $permissionId,
            ]);
        }
    }

    private function authorizeManage(): void
    {
        if (! auth()->user()?->can('studio.users.manage')) {
            abort(403);
        }
    }

    public function render()
    {
        return view('codeweaver::livewire.studio.settings.access-control', [
            'roles'       => $this->rolesProperty(),
            'permissions' => $this->permissionsProperty(),
            'users'       => $this->usersProperty(),
            'matrix'      => $this->rolePermissionMatrixProperty(),
        ])->layout('codeweaver::layouts.studio');
    }
}
