<?php

namespace WildFoundry\CodeWeaver\Services;

use Illuminate\Support\Facades\DB;
use WildFoundry\CodeWeaver\Exceptions\CompanyContextRequired;
use WildFoundry\CodeWeaver\Models\Company;

/**
 * CompanyContext — single source of truth for the active company
 * (CDC V1.7 §2.2).
 *
 * The context is resolved server-side from the authenticated session and
 * the user's effective memberships. A company id sent by the browser is
 * never trusted on its own: switching goes through switchTo(), which
 * verifies membership.
 */
class CompanyContext
{
    public const SESSION_KEY = 'codeweaver.company_id';

    protected ?int $companyId = null;
    protected bool $resolved = false;
    protected bool $systemMode = false;

    /**
     * Resolve the context for the current request: session value verified
     * against memberships, else the user's default company, else the
     * installation default.
     */
    public function resolveFor($user): ?Company
    {
        if ($this->resolved) {
            return $this->current();
        }

        $this->resolved = true;

        if ($user === null) {
            return null;
        }

        $sessionCompanyId = session(self::SESSION_KEY);

        if ($sessionCompanyId !== null && $this->userBelongsTo($user, (int) $sessionCompanyId)) {
            $this->companyId = (int) $sessionCompanyId;

            return $this->current();
        }

        // Fall back to the user's default company, then the installation default.
        $defaultId = DB::table('company_user')
            ->where('user_id', $user->getAuthIdentifier())
            ->orderByDesc('is_default')
            ->orderBy('company_id')
            ->value('company_id')
            ?: Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

        if ($defaultId !== null) {
            $this->companyId = (int) $defaultId;
            session()->put(self::SESSION_KEY, $this->companyId);
        }

        return $this->current();
    }

    public function current(): ?Company
    {
        if ($this->companyId === null) {
            return null;
        }

        return Company::find($this->companyId);
    }

    public function id(): ?int
    {
        return $this->companyId;
    }

    public function isEstablished(): bool
    {
        return $this->companyId !== null || $this->systemMode;
    }

    /**
     * Switch to a company after verifying the user is a member (server-side
     * check — the browser value alone never establishes context).
     */
    public function switchTo($user, int $companyId): bool
    {
        if (! $this->userBelongsTo($user, $companyId)) {
            return false;
        }

        $this->companyId = $companyId;
        $this->resolved = true;
        session()->put(self::SESSION_KEY, $companyId);

        return true;
    }

    public function forget(): void
    {
        $this->companyId = null;
        $this->resolved = false;
        session()->forget(self::SESSION_KEY);
    }

    public function isSystemMode(): bool
    {
        return $this->systemMode;
    }

    /**
     * Explicit, auditable escape hatch for global system operations.
     */
    public function runAsSystem(callable $callback)
    {
        $previous = $this->systemMode;

        try {
            $this->systemMode = true;

            return $callback();
        } finally {
            $this->systemMode = $previous;
        }
    }

    /**
     * Run a callback with an explicit company context — for Jobs, queued
     * tasks, CLI and scheduled commands. The context is always restored
     * afterwards (try/finally, CDC §2.2).
     */
    public function runFor(int $companyId, callable $callback)
    {
        if (! Company::whereKey($companyId)->exists()) {
            throw CompanyContextRequired::forModel(Company::class);
        }

        $previousId = $this->companyId;
        $previousResolved = $this->resolved;
        $previousSession = session(self::SESSION_KEY);

        try {
            $this->companyId = $companyId;
            $this->resolved = true;

            return $callback($this->current());
        } finally {
            $this->companyId = $previousId;
            $this->resolved = $previousResolved;

            if ($previousSession === null) {
                session()->forget(self::SESSION_KEY);
            } else {
                session()->put(self::SESSION_KEY, $previousSession);
            }
        }
    }

    protected function userBelongsTo($user, int $companyId): bool
    {
        return DB::table('company_user')
            ->where('user_id', $user->getAuthIdentifier())
            ->where('company_id', $companyId)
            ->exists();
    }
}
