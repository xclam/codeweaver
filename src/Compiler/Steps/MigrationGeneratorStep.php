<?php

namespace WildFoundry\CodeWeaver\Compiler\Steps;

use Illuminate\Support\Facades\File;
use WildFoundry\CodeWeaver\Compiler\AbstractStep;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Services\StubRenderer;

class MigrationGeneratorStep extends AbstractStep
{
    public function __construct(private readonly StubRenderer $renderer) {}

    public function name(): string
    {
        return 'migration_generator';
    }

    public function handle(EntityDefinition $definition, array &$context): array
    {
        $isRedeploy = $context['is_redeploy'] ?? false;
        $stub       = $isRedeploy ? 'php/migration-alter' : 'php/migration-create';

        $fieldsBlock = $definition->fields
            ->map(fn($field) => '            ' . $field->toBlueprintLine())
            ->implode("\n");

        $timestampsLine = $definition->hasTimestamps
            ? '            $table->timestamps();'
            : '            // No timestamps (hasTimestamps: false)';

        $content = $this->renderer->render($stub, [
            'table'      => $definition->tableName,
            'fields'     => $fieldsBlock,
            'timestamps' => $timestampsLine,
        ]);

        $prefix   = date('Y_m_d_His');
        $suffix   = $isRedeploy ? "alter_{$definition->tableName}_table" : "create_{$definition->tableName}_table";
        $filename = "{$prefix}_{$suffix}.php";
        $path     = database_path("migrations/{$filename}");

        File::ensureDirectoryExists(database_path('migrations'));
        File::put($path, $content);
        $this->trackFile($context, $path);

        $context['migration_path'] = $path;

        return ['migration_path' => $path];
    }
}