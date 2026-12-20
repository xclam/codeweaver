<?php

namespace WildFoundry\CodeWeaver\Exceptions;

use WildFoundry\CodeWeaver\Exceptions\CompilationException;

/**
 * Thrown when a schema change would destroy data or risk silent loss
 * (CCT §7.3): field removal, unsafe type change, tightening nullability.
 * The compilation is blocked until the strategy is explicitly arbitrated.
 */
class UnsafeSchemaChangeException extends CompilationException
{
    /**
     * @param  string[]  $reasons
     */
    public static function blocked(string $entityName, array $reasons): self
    {
        return new self(
            $entityName,
            'schema_diff',
            "Destructive or unsafe schema changes are blocked (CCT §7.3):\n- " . implode("\n- ", $reasons),
        );
    }
}
