<?php

namespace WildFoundry\CodeWeaver\Compiler;

use WildFoundry\CodeWeaver\Data\EntityDefinition;

/**
 * Base class for pipeline steps: provides a no-op rollback and a helper
 * to register written files so the pipeline can clean up on failure.
 */
abstract class AbstractStep implements StepInterface
{
    public function rollback(EntityDefinition $definition, array $context): void
    {
        // Default: nothing to undo beyond files tracked in written_files,
        // which the pipeline deletes itself.
    }

    /**
     * Record a written file so the pipeline can remove it on rollback.
     */
    protected function trackFile(array &$context, string $path): void
    {
        $context['written_files'] ??= [];
        $context['written_files'][] = $path;
    }
}
