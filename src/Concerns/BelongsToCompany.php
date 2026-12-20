<?php

namespace WildFoundry\CodeWeaver\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use WildFoundry\CodeWeaver\Exceptions\CompanyContextRequired;
use WildFoundry\CodeWeaver\Services\CompanyContext;

/**
 * BelongsToCompany — structural tenant isolation (CDC V1.7 §2.3).
 *
 * - Global Scope: every read is filtered by the active CompanyContext.
 * - Creating: company_id is filled from the context; a client-supplied
 *   value is never trusted.
 * - No context → business access fails by default (exception), unless the
 *   explicit system path is used.
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope('codeweaverCompany', function (Builder $builder) {
            $context = app(CompanyContext::class);

            if ($context->isSystemMode()) {
                return;
            }

            if (! $context->isEstablished()) {
                throw CompanyContextRequired::forModel(static::class);
            }

            $builder->where($builder->getModel()->qualifyColumn('company_id'), $context->id());
        });

        static::creating(function (Model $model) {
            $context = app(CompanyContext::class);

            if ($context->isSystemMode()) {
                return;
            }

            // A client-supplied company_id is never trusted (CDC §2.3):
            // in non-system mode the context always wins.
            $model->company_id = $context->id();
        });
    }

    public function company()
    {
        return $this->belongsTo(\WildFoundry\CodeWeaver\Models\Company::class);
    }

    /**
     * Explicit, auditable escape hatch for system-wide queries.
     */
    public static function withoutCompanyScoping(callable $callback)
    {
        return app(CompanyContext::class)->runAsSystem(fn () => $callback());
    }
}
