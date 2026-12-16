<?php

namespace WildFoundry\CodeWeaver\Compiler\Steps;

use Illuminate\Support\Facades\File;
use WildFoundry\CodeWeaver\Compiler\AbstractStep;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Services\StubRenderer;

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

        $content = $this->renderer->render('php/model', [
            'namespace' => $definition->namespace . '\\Models',
            'class'     => $definition->name,
            'table'     => $definition->tableName,
            'fillable'  => $fillable ?: "        // No fillable fields defined",
            'casts'     => $casts    ?: "            // No casts defined",
        ]);

        $dir  = "{$definition->namespacePath}/Models";
        $path = "{$dir}/{$definition->name}.php";

        File::ensureDirectoryExists($dir);
        File::put($path, $content);
        $this->trackFile($context, $path);

        return ['model_path' => $path];
    }
}