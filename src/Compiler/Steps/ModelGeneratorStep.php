<?php

namespace WildFoundry\CodeWeaver\Compiler\Steps;

use Illuminate\Support\Facades\File;
use WildFoundry\CodeWeaver\Compiler\AbstractStep;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Services\StubRenderer;

/**
 * Generates the model pair (CCT §0.1, §13.2):
 *  - app/CodeWeaver/Generated/Models/Base{Entity}.php — regenerated on every compile
 *  - app/Models/{Entity}.php — created once, never overwritten (custom logic)
 */
class ModelGeneratorStep extends AbstractStep
{
    public function __construct(private readonly StubRenderer $renderer) {}

    public function name(): string
    {
        return 'model_generator';
    }

    public function handle(EntityDefinition $definition, array &$context): array
    {
        $fillable = $definition->fields
            ->map(fn($f) => "        '{$f->name}'")
            ->implode(",\n");

        $casts = $definition->fields
            ->filter(fn($f) => $f->eloquentCast !== null)
            ->map(fn($f) => "            '{$f->name}' => '{$f->eloquentCast}'")
            ->implode(",\n");

        $baseContent = $this->renderer->render('php/model-base', [
            'namespace' => $definition->namespace . '\\Models',
            'class'     => 'Base' . $definition->name,
            'table'     => $definition->tableName,
            'fillable'  => $fillable ?: "        // No fillable fields defined",
            'casts'     => $casts    ?: "            // No casts defined",
        ]);

        $basePath = $definition->baseModelPath();
        File::ensureDirectoryExists(dirname($basePath));
        File::put($basePath, $baseContent);
        $this->trackFile($context, $basePath);

        $childPath = $definition->childModelPath();
        $childCreated = false;
        if (! File::exists($childPath)) {
            $childContent = $this->renderer->render('php/model-child', [
                'namespace'     => 'App\\Models',
                'class'         => $definition->name,
                'baseClass'     => $definition->baseModelClass(),
                'baseClassName' => 'Base' . $definition->name,
            ]);

            File::ensureDirectoryExists(dirname($childPath));
            File::put($childPath, $childContent);
            $this->trackFile($context, $childPath);
            $childCreated = true;
        }

        return [
            'model_class'     => $definition->childModelClass(),
            'model_base_path' => $basePath,
            'model_child_path' => $childPath,
            'model_child_created' => $childCreated,
        ];
    }
}
