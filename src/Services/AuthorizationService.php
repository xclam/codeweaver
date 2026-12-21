<?php

namespace WildFoundry\CodeWeaver\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use WildFoundry\CodeWeaver\Models\BuilderPermission;

/**
 * AuthorizationService — the single server-side authorization point (CCT §4.2).
 *
 * Resolution order (CCT §4.2, all defaults closed):
 *   1. An explicit individual DENY is final — it beats everything.
 *   2. An explicit individual ALLOW (derogation) beats role denials.
 *   3. Any role DENY beats every role allow.
 *   4. Any role ALLOW grants access.
 *   5. Default: deny.
 *
 * No role bypasses this service. System guardrails (unsafe schema changes,
 * immutable modules, …) live outside of it and can be neutralized by nobody,
 * including Super Admin (CCT §4.1/§4.2).
 *
 * Record scopes: 'own' (records created by the user), 'company' (structural
 * tenant scoping — the default) and 'all' (every record within the active
 * company context — never cross-company, §2.2 isolation stays structural).
 */
class AuthorizationService
{
    public const SCOPE_OWN = 'own';
    public const SCOPE_COMPANY = 'company';
    public const SCOPE_ALL = 'all';

    public const SCOPES = [self::SCOPE_OWN, self::SCOPE_COMPANY, self::SCOPE_ALL];

    /** Per-request memo: [user id][permission slug] => bool. */
    private array $resolved = [];

    /** Per-request memo: [user id][permission slug] => scope. */
    private array $scopes = [];

    public function can(?Authenticatable $user, string $action, ?string $entity = null, $record = null, array $context = []): bool
    {
        if ($user === null) {
            return false;
        }

        $userId = $user->getAuthIdentifier();

        if (! array_key_exists($userId, $this->resolved) || ! array_key_exists($action, $this->resolved[$userId])) {
            $this->resolve($user, $action);
        }

        if (! $this->resolved[$userId][$action]) {
            return false;
        }

        if ($record !== null && $this->recordScope($user, $action) === self::SCOPE_OWN) {
            return $this->ownsRecord($user, $record);
        }

        return true;
    }

    /**
     * Effective record scope for an action the user is allowed to perform:
     * the most restrictive scope across every allowing source (roles and
     * individual derogations).
     */
    public function recordScope(?Authenticatable $user, string $action): string
    {
        if ($user === null) {
            return self::SCOPE_OWN;
        }

        $userId = $user->getAuthIdentifier();

        if (! array_key_exists($userId, $this->scopes) || ! array_key_exists($action, $this->scopes[$userId])) {
            $this->resolve($user, $action);
        }

        return $this->scopes[$userId][$action];
    }

    /**
     * Apply the effective record scope to an Eloquent query (CCT §4.2:
     * record restrictions are enforced server-side, never in the UI only).
     * Company isolation stays structural (BelongsToCompany); 'own' adds the
     * ownership filter when the table carries a created_by column.
     */
    public function applyRecordScope(Builder $query, ?Authenticatable $user, string $action): Builder
    {
        if ($this->recordScope($user, $action) !== self::SCOPE_OWN || $user === null) {
            return $query;
        }

        $model = $query->getModel();

        if (! Schema::hasColumn($model->getTable(), 'created_by')) {
            return $query;
        }

        return $query->where($model->qualifyColumn('created_by'), $user->getAuthIdentifier());
    }

    private function resolve(Authenticatable $user, string $action): void
    {
        $userId = $user->getAuthIdentifier();

        $permissionId = BuilderPermission::query()->where('slug', $action)->value('id');

        if ($permissionId === null) {
            $this->resolved[$userId][$action] = false;
            $this->scopes[$userId][$action] = self::SCOPE_OWN;

            return;
        }

        $individual = DB::table('builder_user_permission')
            ->where('user_id', $userId)
            ->where('permission_id', $permissionId)
            ->first();

        if ($individual !== null && $individual->effect === 'deny') {
            $this->resolved[$userId][$action] = false;
            $this->scopes[$userId][$action] = self::SCOPE_OWN;

            return;
        }

        $roleGrants = DB::table('builder_permission_role')
            ->join('builder_user_role', 'builder_user_role.role_id', '=', 'builder_permission_role.role_id')
            ->where('builder_user_role.user_id', $userId)
            ->where('builder_permission_role.permission_id', $permissionId)
            ->get(['builder_permission_role.effect as effect', 'builder_permission_role.record_scope as record_scope']);

        $roleAllows = $roleGrants->filter(fn ($grant) => $grant->effect === 'allow');

        if ($individual !== null && $individual->effect === 'allow') {
            $this->resolved[$userId][$action] = true;
            $this->scopes[$userId][$action] = $individual->record_scope ?? $this->mostRestrictive($roleAllows);

            return;
        }

        if ($roleGrants->contains(fn ($grant) => $grant->effect === 'deny')) {
            $this->resolved[$userId][$action] = false;
            $this->scopes[$userId][$action] = self::SCOPE_OWN;

            return;
        }

        if ($roleAllows->isNotEmpty()) {
            $this->resolved[$userId][$action] = true;
            $this->scopes[$userId][$action] = $this->mostRestrictive($roleAllows);

            return;
        }

        $this->resolved[$userId][$action] = false;
        $this->scopes[$userId][$action] = self::SCOPE_OWN;
    }

    /**
     * @param iterable<object{record_scope: ?string}> $grants
     */
    private function mostRestrictive(iterable $grants): string
    {
        $effective = self::SCOPE_ALL;

        foreach ($grants as $grant) {
            $scope = $grant->record_scope ?? self::SCOPE_COMPANY;

            if ($scope === self::SCOPE_OWN) {
                return self::SCOPE_OWN;
            }

            if ($scope === self::SCOPE_COMPANY) {
                $effective = self::SCOPE_COMPANY;
            }
        }

        return $effective;
    }

    private function ownsRecord(Authenticatable $user, $record): bool
    {
        if (! is_object($record)) {
            return false;
        }

        if (method_exists($record, 'getAttribute') && array_key_exists('created_by', $record->getAttributes() ?: [])) {
            return $record->getAttribute('created_by') === $user->getAuthIdentifier()
                || (int) $record->getAttribute('created_by') === (int) $user->getAuthIdentifier();
        }

        if (isset($record->created_by)) {
            return (int) $record->created_by === (int) $user->getAuthIdentifier();
        }

        return false;
    }
}
