<?php

namespace WildFoundry\CodeWeaver\Compiler;

use WildFoundry\CodeWeaver\Data\EntityDefinition;

/**
 * Each step in the compiler pipeline implements this interface.
 * Steps are executed sequentially; a thrown exception halts the pipeline.
 *
 * @return array<string, string> Partial result to merge into the compilation manifest
 */
interface StepInterface
{
    /**
     * @param  EntityDefinition        $definition  The entity being compiled
     * @param  array<string, mixed>    $context     Shared mutable context passed between steps
     * @return array<string, string>   Files written or actions taken (key => path/message)
     */
    public function handle(EntityDefinition $definition, array &$context): array;

    public function name(): string;
}