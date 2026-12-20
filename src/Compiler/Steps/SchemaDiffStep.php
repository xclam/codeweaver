<?php

namespace WildFoundry\CodeWeaver\Compiler\Steps;

use WildFoundry\CodeWeaver\Compiler\AbstractStep;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Services\SchemaDiffService;

/**
 * Compares the draft against the last compiled schema before any file
 * is written (CCT §7.1). Blocked (destructive/unsafe) changes abort the
 * compilation here; the resulting plan is consumed by MigrationGeneratorStep.
 */
class SchemaDiffStep extends AbstractStep
{
    public function __construct(private readonly SchemaDiffService $differ) {}

    public function name(): string
    {
        return 'schema_diff';
    }

    public function handle(EntityDefinition $definition, array &$context): array
    {
        $diff = $this->differ->diffOrFail($definition);

        $context['schema_diff'] = $diff;

        return ['schema_diff' => $diff];
    }
}
