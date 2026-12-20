<?php

namespace WildFoundry\CodeWeaver\Compiler;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Throwable;
use WildFoundry\CodeWeaver\Compiler\Steps\BladeGeneratorStep;
use WildFoundry\CodeWeaver\Compiler\Steps\ConflictCheckStep;
use WildFoundry\CodeWeaver\Compiler\Steps\LivewireGeneratorStep;
use WildFoundry\CodeWeaver\Compiler\Steps\MenuRegistrationStep;
use WildFoundry\CodeWeaver\Compiler\Steps\MigrationGeneratorStep;
use WildFoundry\CodeWeaver\Compiler\Steps\ModelGeneratorStep;
use WildFoundry\CodeWeaver\Compiler\Steps\RouteRegistrationStep;
use WildFoundry\CodeWeaver\Compiler\Steps\SchemaDiffStep;
use WildFoundry\CodeWeaver\Compiler\Steps\ValidateStep;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Exceptions\CompilationException;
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
    public function run(EntityDefinition $entity, bool $runMigrate = false): CompilationResult
    {
        $context       = [];
        $executedSteps = [];

        foreach ($this->steps as $step) {
            try {
                $result = $step->handle($entity, $context);

                if (is_array($result)) {
                    $context = array_merge($context, $result);
                }

                $executedSteps[] = $step;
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

        $migrateOutput = $context['migrate_output'] ?? null;

        return new CompilationResult(
            entity:        $entity,
            context:       $context,
            migrateOutput: is_string($migrateOutput) ? $migrateOutput : null,
        );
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
