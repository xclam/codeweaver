<?php

namespace WildFoundry\CodeWeaver\Compiler;

use WildFoundry\CodeWeaver\Data\EntityDefinition;

/**
 * Each step in the compiler pipeline implements this interface.
 * Steps are executed sequentially; a thrown exception halts the pipeline
 * and every already-executed step is rolled back in reverse order.
 *
 * Convention: any file a step writes must be registered in
 * $context['written_files'][] so the pipeline can clean up on rollback.
 */
interface StepInterface
{
    /**
     * @param  EntityDefinition      $definition  The entity being compiled
     * @param  array<string, mixed>  $context     Shared mutable context passed between steps
     * @return array<string, mixed>  Result keys merged into the compilation manifest
     */
    public function handle(EntityDefinition $definition, array &$context): array;

    /**
     * Undo what handle() did. Called only on failure, in reverse order.
     * Implementations must be idempotent and never throw.
     */
    public function rollback(EntityDefinition $definition, array $context): void;

    public function name(): string;
}
