<?php

namespace WildFoundry\CodeWeaver\Compiler\Steps;

use WildFoundry\CodeWeaver\Compiler\AbstractStep;
use WildFoundry\CodeWeaver\Compiler\CompilationHasher;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Models\BuilderCompilation;

/**
 * Idempotence gate (CCT §7.2): when the schema, the layout and the compiler
 * version are unchanged since the last successful compilation AND every
 * recorded generated file still matches its recorded hash, the compilation
 * is a no-op: no file is written and no migration is generated.
 *
 * The pipeline short-circuits on $context['idempotent_no_op'].
 */
class IdempotenceGateStep extends AbstractStep
{
    public function __construct(private readonly CompilationHasher $hasher) {}

    public function name(): string
    {
        return 'idempotence_gate';
    }

    public function handle(EntityDefinition $definition, array &$context): array
    {
        if ($context['force_compile'] ?? false) {
            $context['idempotence_skipped'] = 'forced';

            return [];
        }

        $last = app(BuilderCompilation::class)->latestForEntity($definition->id);

        if ($last === null) {
            $context['idempotence_skipped'] = 'first_compilation';

            return [];
        }

        if ($last->schema_hash !== $this->hasher->schemaHash($definition)
            || $last->layout_hash !== $this->hasher->layoutHash($definition)
            || $last->compiler_hash !== $this->hasher->compilerHash()
        ) {
            $context['idempotence_skipped'] = 'input_changed';

            return [];
        }

        foreach (($last->files ?? []) as $relativePath => $recordedHash) {
            $absolutePath = base_path($relativePath);

            if ($this->hasher->fileHash($absolutePath) !== $recordedHash) {
                $context['idempotence_skipped'] = "generated file drifted: {$relativePath}";

                return [];
            }
        }

        $context['idempotent_no_op']  = true;
        $context['compilation_ref']   = $last->id;

        return [];
    }
}
