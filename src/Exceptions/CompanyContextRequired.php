<?php

namespace WildFoundry\CodeWeaver\Exceptions;

use RuntimeException;

/**
 * Thrown when business (tenant-aware) data is accessed without an
 * established CompanyContext — CDC V1.7 §2.2: business access fails
 * by default when no company context exists.
 */
class CompanyContextRequired extends RuntimeException
{
    public static function forModel(string $model): self
    {
        return new self(
            "No active CompanyContext: tenant-aware access to [{$model}] is denied. "
            . 'Establish a context (HTTP middleware, CompanyContext::runFor, or runAsSystem).'
        );
    }
}
