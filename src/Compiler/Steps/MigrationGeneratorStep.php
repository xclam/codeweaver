<?php

namespace WildFoundry\CodeWeaver\Compiler\Steps;

use Illuminate\Support\Facades\File;
use RuntimeException;
use WildFoundry\CodeWeaver\Compiler\AbstractStep;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Data\SchemaDiff;
use WildFoundry\CodeWeaver\Models\BuilderMigrationLog;
use WildFoundry\CodeWeaver\Services\SchemaDiffService;
use WildFoundry\CodeWeaver\Services\StubRenderer;

/**
 * Generates the controlled migration for a compilation (CCT §7.1/§7.3):
 *  - first compilation  → CREATE migration for the whole table;
 *  - recompilation      → DIFFERENTIAL migration carrying only the
 *    non-destructive operations planned by SchemaDiffService (add /
 *    rename by UUID / whitelisted change), never drop+create;
 *  - no effective change → no migration file at all.
 *
 * Every generated migration is journaled in builder_migration_logs.
 * Migration files are immutable: an existing filename is never rewritten.
 */
class MigrationGeneratorStep extends AbstractStep
{
    public function __construct(
        private readonly StubRenderer $renderer,
        private readonly SchemaDiffService $differ,
    ) {}

    public function name(): string
    {
        return 'migration_generator';
    }

    public function handle(EntityDefinition $definition, array &$context): array
    {
        $isRedeploy = $context['is_redeploy'] ?? false;

        return $isRedeploy
            ? $this->generateAlter($definition, $context)
            : $this->generateCreate($definition, $context);
    }

    public function rollback(EntityDefinition $definition, array $context): void
    {
        // The pipeline already deletes the generated file (written_files);
        // the journal row is kept as evidence with status 'failed' by the
        // pipeline itself.
    }

    private function generateCreate(EntityDefinition $definition, array &$context): array
    {
        $fieldsBlock = $definition->fields
            ->map(fn($field) => '            ' . $field->toBlueprintLine())
            ->implode("\n");

        $timestampsLine = $definition->hasTimestamps
            ? '            $table->timestamps();'
            : '            // No timestamps (hasTimestamps: false)';

        $companyIdLine = '            $table->unsignedBigInteger(\'company_id\')->nullable();'
            . "\n" . '            $table->index(\'company_id\');';

        [$relationLines, $pivotBlock] = $this->relationBlueprint($definition, '            ');

        $content = $this->renderer->render('php/migration-create', [
            'table'          => $definition->tableName,
            'companyIdLine'  => $companyIdLine,
            'fields'         => trim($fieldsBlock . "\n" . $relationLines),
            'timestamps'     => $timestampsLine,
            'pivotBlock'     => $pivotBlock,
        ]);

        $path = $this->writeMigration($definition, "create_{$definition->tableName}_table", $content, $context);

        $this->journal($definition, 'create', $path, [], $context);

        $context['migration_path'] = $path;

        return ['migration_path' => $path];
    }

    private function generateAlter(EntityDefinition $definition, array &$context): array
    {
        /** @var SchemaDiff|null $diff */
        $diff = $context['schema_diff'] ?? null;

        if ($diff === null) {
            $diff = $this->differ->diffOrFail($definition);
        }

        if (! $diff->hasChanges()) {
            // Nothing to do — do not write an empty migration.
            $context['migration_path'] = null;

            return ['migration_path' => null];
        }

        $lines = [];

        foreach ($diff->renamed as $rename) {
            $lines[] = "            \$table->renameColumn('{$rename['from']}', '{$rename['to']}');";
        }

        foreach ($diff->added as $field) {
            $lines[] = '            ' . $field->toBlueprintLine();
        }

        foreach ($diff->changed as $change) {
            $lines[] = '            ' . rtrim($change['field']->toBlueprintLine(), ';') . '->change();';
        }

        [$relationLines, $pivotBlock] = $this->relationBlueprint($definition, '            ');
        $lines = array_merge($lines, $relationLines === '' ? [] : [$relationLines]);

        $content = $this->renderer->render('php/migration-alter', [
            'table'  => $definition->tableName,
            'fields' => implode("\n", $lines),
            'extraBlock' => $pivotBlock,
        ]);

        $path = $this->writeMigration($definition, "alter_{$definition->tableName}_table", $content, $context);

        $this->journal($definition, 'alter', $path, $diff->operations(), $context);

        $context['migration_path'] = $path;

        return ['migration_path' => $path];
    }

    /**
     * Blueprint lines for the entity's relations (CCT §6.3):
     *  - belongsTo → FK column + index + constraint (nullOnDelete);
     *  - belongsToMany → deterministic pivot table (created only if missing);
     *  - hasMany → no SQL on this table.
     *
     * @return array{0: string, 1: string} [inside-Schema::table lines, outside block]
     */
    private function relationBlueprint(EntityDefinition $definition, string $indent): array
    {
        $lines      = [];
        $pivotBlock = '';

        foreach ($definition->relations as $relation) {
            if ($relation->type === 'belongsTo') {
                $fk      = $relation->foreignKeyOrGuess();
                $target  = \Illuminate\Support\Str::snake(\Illuminate\Support\Str::plural($relation->target));

                $lines[] = "{$indent}\$table->unsignedBigInteger('{$fk}')->nullable();";
                $lines[] = "{$indent}\$table->index('{$fk}');";

                if (\Illuminate\Support\Facades\Schema::hasTable($target)) {
                    $lines[] = "{$indent}\$table->foreign('{$fk}')->references('id')->on('{$target}')->nullOnDelete();";
                }
            }

            if ($relation->type === 'belongsToMany') {
                $pivotBlock .= $this->pivotBlueprint($definition, $relation);
            }
        }

        return [implode("\n", $lines), $pivotBlock];
    }

    private function pivotBlueprint(EntityDefinition $definition, $relation): string
    {
        $pivot      = \WildFoundry\CodeWeaver\Data\RelationDefinition::pivotTableName(
            $definition->tableName,
            \Illuminate\Support\Str::snake(\Illuminate\Support\Str::plural($relation->target))
        );
        $foreignKey = \Illuminate\Support\Str::snake(\Illuminate\Support\Str::singular($definition->name)) . '_id';
        $relatedKey = \Illuminate\Support\Str::snake(\Illuminate\Support\Str::singular($relation->target)) . '_id';
        $target     = \Illuminate\Support\Str::snake(\Illuminate\Support\Str::plural($relation->target));

        return "        if (! Schema::hasTable('{$pivot}')) {\n"
            . "            Schema::create('{$pivot}', function (Blueprint \$table) {\n"
            . "                \$table->id();\n"
            . "                \$table->unsignedBigInteger('{$foreignKey}')->index();\n"
            . "                \$table->unsignedBigInteger('{$relatedKey}')->index();\n"
            . "                \$table->foreign('{$foreignKey}')->references('id')->on('{$definition->tableName}')->cascadeOnDelete();\n"
            . "                \$table->foreign('{$relatedKey}')->references('id')->on('{$target}')->cascadeOnDelete();\n"
            . "                \$table->unique(['{$foreignKey}', '{$relatedKey}']);\n"
            . "            });\n"
            . "        }\n";
    }

    /**
     * Write the migration file. Historical migrations are immutable
     * (CCT §7.3): an existing target file is never rewritten.
     */
    private function writeMigration(EntityDefinition $definition, string $suffix, string $content, array &$context): string
    {
        // Millisecond precision: two compilations within the same second
        // must never share a filename (the migrator caches by path, and
        // historical migrations are immutable).
        $filename = now()->format('Y_m_d_Hisv') . "_{$suffix}.php";
        $path     = database_path("migrations/{$filename}");

        if (File::exists($path)) {
            throw new RuntimeException(
                "Migration file already exists and will not be rewritten: {$filename}. "
                . 'Historical migrations are immutable; compile again to generate a new file.'
            );
        }

        File::ensureDirectoryExists(database_path('migrations'));
        File::put($path, $content);
        $this->trackFile($context, $path);

        return $path;
    }

    private function journal(EntityDefinition $definition, string $operationType, string $path, array $operations, array &$context): void
    {
        $log = BuilderMigrationLog::create([
            'entity_uuid'    => $definition->id,
            'entity_name'    => $definition->name,
            'operation_type' => $operationType,
            'migration_file' => basename($path),
            'operations'     => $operations,
            'status'         => BuilderMigrationLog::STATUS_GENERATED,
        ]);

        // Needed by CompilerPipeline to update the status after migrate.
        $context['migration_log_id'] = $log->id;
    }
}
