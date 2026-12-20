<?php

namespace WildFoundry\CodeWeaver\Compiler;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Throwable;
use WildFoundry\CodeWeaver\Compiler\Steps\BladeGeneratorStep;
use WildFoundry\CodeWeaver\Compiler\Steps\ConflictCheckStep;
use WildFoundry\CodeWeaver\Compiler\Steps\IdempotenceGateStep;
use WildFoundry\CodeWeaver\Compiler\Steps\LivewireGeneratorStep;
use WildFoundry\CodeWeaver\Compiler\Steps\MenuRegistrationStep;
use WildFoundry\CodeWeaver\Compiler\Steps\MigrationGeneratorStep;
use WildFoundry\CodeWeaver\Compiler\Steps\ModelGeneratorStep;
use WildFoundry\CodeWeaver\Compiler\Steps\RouteRegistrationStep;
use WildFoundry\CodeWeaver\Compiler\Steps\SchemaDiffStep;
use WildFoundry\CodeWeaver\Compiler\Steps\ValidateStep;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Exceptions\CompilationException;
use WildFoundry\CodeWeaver\Models\BuilderCompilation;
use WildFoundry\CodeWeaver\Models\BuilderMigrationLog;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;

/**
 * CompilerPipeline
 * ────────────────
 * Runs the compilation steps in order. On error, every step already
 * executed is rolled back in reverse order: step-specific rollback first,
 * then deletion of every file tracked in $context['written_files'].
 *
 * Option $runMigrate: run `artisan migrate` after a successful compile.
 * On success the BuilderEntity row is marked as compiled.
 */
class CompilerPipeline
{
    /** @var StepInterface[] */
    private array $steps;

    public function __construct()
    {
        $this->steps = [
            app(ValidateStep::class),
            app(IdempotenceGateStep::class),
            app(ConflictCheckStep::class),
            app(SchemaDiffStep::class),
            app(MigrationGeneratorStep::class),
            app(ModelGeneratorStep::class),
            app(LivewireGeneratorStep::class),
            app(BladeGeneratorStep::class),
            app(RouteRegistrationStep::class),
            app(MenuRegistrationStep::class),
        ];
    }

    /**
     * @throws CompilationException
     */
    public function run(EntityDefinition $entity, bool $runMigrate = false, bool $force = false): CompilationResult
    {
        $context       = $force ? ['force_compile' => true] : [];
        $executedSteps = [];

        foreach ($this->steps as $step) {
            try {
                $result = $step->handle($entity, $context);

                if (is_array($result)) {
                    $context = array_merge($context, $result);
                }

                $executedSteps[] = $step;

                if (! empty($context['idempotent_no_op'])) {
                    app(SchemaProcessor::class)->markCompiled($entity->id);

                    return new CompilationResult(
                        entity:  $entity,
                        context: $context,
                        noOp:    true,
                    );
                }
            } catch (CompilationException $e) {
                $this->setMigrationLogStatus($context, BuilderMigrationLog::STATUS_FAILED, $e->getMessage());
                $this->rollback(array_reverse($executedSteps), $entity, $context);
                throw $e;
            } catch (Throwable $e) {
                $this->setMigrationLogStatus($context, BuilderMigrationLog::STATUS_FAILED, $e->getMessage());
                $this->rollback(array_reverse($executedSteps), $entity, $context);
                throw new CompilationException(
                    $entity->name,
                    $step->name(),
                    $e->getMessage(),
                    previous: $e,
                );
            }
        }

        if ($runMigrate) {
            try {
                Artisan::call('migrate', ['--force' => true]);
                $context['migrate_output'] = trim(Artisan::output());
            } catch (Throwable $e) {
                $this->setMigrationLogStatus($context, BuilderMigrationLog::STATUS_FAILED, $e->getMessage());
                throw $e;
            }
        }

        $this->setMigrationLogStatus($context, BuilderMigrationLog::STATUS_MIGRATED);

        app(SchemaProcessor::class)->markCompiled($entity->id);
        $this->recordCompilation($entity, $context);

        $migrateOutput = $context['migrate_output'] ?? null;

        return new CompilationResult(
            entity:        $entity,
            context:       $context,
            migrateOutput: is_string($migrateOutput) ? $migrateOutput : null,
        );
    }

    /**
     * Persists the idempotence hashes of this successful compilation
     * (CCT §7.2). The manifest covers every generated file, rewritten or not.
     */
    private function recordCompilation(EntityDefinition $entity, array $context): void
    {
        $hasher   = app(CompilationHasher::class);
        $manifest = [];

        foreach ($this->manifestPaths($context) as $path) {
            if (is_string($path) && ($hash = $hasher->fileHash($path)) !== null) {
                $manifest[$hasher->relative($path)] = $hash;
            }
        }

        BuilderCompilation::create([
            'entity_uuid'         => $entity->id,
            'schema_hash'         => $hasher->schemaHash($entity),
            'layout_hash'         => $hasher->layoutHash($entity),
            'compiler_hash'       => $hasher->compilerHash(),
            'generated_code_hash' => $hasher->manifestHash($manifest),
            'files'               => $manifest,
            'compiled_at'         => now(),
        ]);
    }

    /**
     * Absolute paths of every file belonging to the generated set of the
     * entity — Base* classes, child classes, views, routes, migration.
     *
     * @return string[]
     */
    private function manifestPaths(array $context): array
    {
        return array_values(array_filter([
            $context['model_base_path'] ?? null,
            $context['model_child_path'] ?? null,
            ...($context['livewire_base_paths'] ?? []),
            ...($context['livewire_child_paths'] ?? []),
            $context['blade_index_path'] ?? null,
            $context['blade_create_path'] ?? null,
            $context['blade_edit_path'] ?? null,
            $context['route_file_path'] ?? null,
            $context['migration_path'] ?? null,
        ]));
    }

    /**
     * @param StepInterface[] $steps
     */
    private function rollback(array $steps, EntityDefinition $entity, array $context): void
    {
        foreach ($steps as $step) {
            try {
                $step->rollback($entity, $context);
            } catch (Throwable) {
                // Rollback errors must never mask the original failure.
            }
        }

        foreach ($context['written_files'] ?? [] as $path) {
            try {
                if (is_string($path) && File::exists($path)) {
                    File::delete($path);
                }
            } catch (Throwable) {
                // Same: never mask the original failure.
            }
        }
    }

    /**
     * Keep the migration journal truthful (CCT §12): the row created by
     * MigrationGeneratorStep reflects what actually happened to the
     * generated migration file.
     */
    private function setMigrationLogStatus(array $context, string $status, ?string $error = null): void
    {
        $logId = $context['migration_log_id'] ?? null;

        if (! $logId) {
            return;
        }

        try {
            BuilderMigrationLog::whereKey($logId)->update([
                'status' => $status,
                'error'  => $error,
            ]);
        } catch (Throwable) {
            // Journaling must never break the pipeline itself.
        }
    }
}
