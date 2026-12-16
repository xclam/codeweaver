<?php

namespace WildFoundry\CodeWeaver\Exceptions;

use RuntimeException;
use Throwable;

class CompilationException extends RuntimeException
{
    public function __construct(
        public readonly string $entity,
        public readonly string $step,
        public readonly string $reason,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            "[CodeWeaver] Compilation of '{$entity}' failed at step '{$step}': {$reason}",
            0,
            $previous
        );
    }
}