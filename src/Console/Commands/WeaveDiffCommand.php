<?php

namespace WildFoundry\CodeWeaver\Console\Commands;

use Illuminate\Console\Command;
use WildFoundry\CodeWeaver\Data\SchemaDiff;
use WildFoundry\CodeWeaver\Exceptions\UnsafeSchemaChangeException;
use WildFoundry\CodeWeaver\Models\BuilderEntity;
use WildFoundry\CodeWeaver\Services\SchemaDiffService;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;

/**
 * Preview the differential migration plan for an entity without
 * compiling or writing anything (CCT §7.1 "Prévisualisation / Diff").
 */
class WeaveDiffCommand extends Command
{
    protected $signature   = 'weave:diff {entity : Entity name or UUID}';
    protected $description = 'Preview the schema diff (add / rename / change) for an entity, without compiling';

    public function handle(SchemaDiffService $differ, SchemaProcessor $processor): int
    {
        $needle = (string) $this->argument('entity');

        $entity = BuilderEntity::where('uuid', $needle)
            ->orWhere('name', $needle)
            ->first();

        if (! $entity) {
            $this->error("Entity not found: {$needle}");

            return self::FAILURE;
        }

        $definition = $processor->loadFromEntity($entity);

        try {
            $diff = $differ->diffOrFail($definition);
        } catch (UnsafeSchemaChangeException $e) {
            $this->error($e->reason);

            return self::FAILURE;
        }

        if (! $diff->hasChanges()) {
            $this->info("Entity [{$definition->name}]: no schema changes since the last compilation.");

            return self::SUCCESS;
        }

        $this->info("Entity [{$definition->name}] — pending schema operations:");

        $rows = collect($diff->operations())
            ->map(fn (array $op) => [$op['op'], $op['detail']])
            ->all();

        $this->table(['Operation', 'Detail'], $rows);

        return self::SUCCESS;
    }
}
