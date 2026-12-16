<?php

namespace WildFoundry\CodeWeaver\Exceptions;

use RuntimeException;

/**
 * Thrown when an immutable module (data definition) is edited, deleted
 * or re-saved after being locked at compile time.
 */
class ImmutableModuleException extends RuntimeException
{
    public function __construct(string $entityName)
    {
        parent::__construct(
            "Entity '{$entityName}' belongs to an immutable module and is locked. "
            . 'Data definitions cannot be edited once compiled. Create a new module instead.'
        );
    }
}
