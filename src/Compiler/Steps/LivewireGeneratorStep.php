<?php

namespace WildFoundry\CodeWeaver\Compiler\Steps;

use Illuminate\Support\Facades\File;
use WildFoundry\CodeWeaver\Compiler\AbstractStep;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Services\StubRenderer;

class LivewireGeneratorStep extends AbstractStep
{
    public function __construct(private readonly StubRenderer $renderer) {}

    public function name(): string
    {
        return 'livewire_generator';
    }

    public function handle(EntityDefinition $definition, array &$context): array
    {
        $results = [];

        $results = array_merge($results, $this->generateIndex($definition, $context));
        $results = array_merge($results, $this->generateCreate($definition, $context));
        $results = array_merge($results, $this->generateEdit($definition, $context));

        return $results;
    }

    private function generateIndex(EntityDefinition $definition, array &$context): array
    {
        $firstSearchableField = $definition->fields->firstWhere('searchable', true)?->name
            ?? $definition->fields->first()?->name
            ?? 'id';

        $content = $this->renderer->render('livewire/index.class', [
            'namespace'        => $definition->baseLivewireNamespace(),
            'entity'           => $definition->name,
            'entityPlural'     => $definition->pluralName(),
            'modelClass'       => $definition->modelClass(),
            'routePrefix'      => $definition->lowerPluralName(),
            'viewName'         => $this->viewName($definition, 'index'),
            'firstSearchField' => $firstSearchableField,
        ]);

        return ['livewire_index_path' => $this->writeClass($definition, $context, 'Index' . $definition->pluralName(), $content)];
    }

    private function generateCreate(EntityDefinition $definition, array &$context): array
    {
        $properties = $this->renderProperties($definition);
        $rules      = $this->renderRules($definition);
        $syncBlock  = $this->renderSyncFromForm($definition);

        $content = $this->renderer->render('livewire/create.class', [
            'namespace'    => $definition->baseLivewireNamespace(),
            'entity'       => $definition->name,
            'entityPlural' => $definition->pluralName(),
            'modelClass'   => $definition->modelClass(),
            'routePrefix'  => $definition->lowerPluralName(),
            'viewName'     => $this->viewName($definition, 'create'),
            'properties'   => $properties,
            'rules'        => $rules,
            'syncBlock'    => $syncBlock,
        ]);

        return ['livewire_create_path' => $this->writeClass($definition, $context, 'Create' . $definition->name, $content)];
    }

    private function generateEdit(EntityDefinition $definition, array &$context): array
    {
        $properties   = $this->renderProperties($definition);
        $rules        = $this->renderRules($definition);
        $fillBlock    = $this->renderFillFromRecord($definition);
        $syncBlock    = $this->renderSyncFromForm($definition);

        $content = $this->renderer->render('livewire/edit.class', [
            'namespace'    => $definition->baseLivewireNamespace(),
            'entity'       => $definition->name,
            'entityPlural' => $definition->pluralName(),
            'modelClass'   => $definition->modelClass(),
            'routePrefix'  => $definition->lowerPluralName(),
            'viewName'     => $this->viewName($definition, 'edit'),
            'properties'   => $properties,
            'rules'        => $rules,
            'fillBlock'    => $fillBlock,
            'syncBlock'    => $syncBlock,
        ]);

        return ['livewire_edit_path' => $this->writeClass($definition, $context, 'Edit' . $definition->name, $content)];
    }

    // -------------------------------------------------------------------------
    // Code block builders — these produce PHP code strings, not HTML
    // -------------------------------------------------------------------------

    private function renderProperties(EntityDefinition $definition): string
    {
        return $definition->fields
            ->map(fn($f) => "    public mixed \${$f->name} = null;")
            ->implode("\n");
    }

    private function renderRules(EntityDefinition $definition): string
    {
        return $definition->fields
            ->map(function ($f) {
                $required = $f->nullable ? 'nullable' : 'required';
                $typeRule = match ($f->type) {
                    'integer', 'int', 'biginteger', 'smallinteger' => 'integer',
                    'decimal', 'float', 'double'                   => 'numeric',
                    'boolean', 'bool'                              => 'boolean',
                    'date'                                         => 'date',
                    'datetime', 'timestamp'                        => 'date',
                    'email'                                        => 'email',
                    'url'                                          => 'url',
                    default                                        => 'string',
                };
                $maxRule  = in_array($f->type, ['string']) ? '|max:' . ($f->length ?? 255) : '';
                return "            '{$f->name}' => '{$required}|{$typeRule}{$maxRule}',";
            })
            ->implode("\n");
    }

    private function renderFillFromRecord(EntityDefinition $definition): string
    {
        return $definition->fields
            ->map(fn($f) => "        \$this->{$f->name} = \$record->{$f->name};")
            ->implode("\n");
    }

    private function renderSyncFromForm(EntityDefinition $definition): string
    {
        return $definition->fields
            ->map(fn($f) => "            '{$f->name}' => \$this->{$f->name},")
            ->implode("\n");
    }

    // -------------------------------------------------------------------------
    // Filesystem helpers
    // -------------------------------------------------------------------------

    /**
     * Writes the component pair (CCT §0.1, §13.2):
     *  - Base{Class} in app/CodeWeaver/Generated/Http/Livewire/{Plural} — regenerated
     *  - {Class} in app/Livewire/{Plural} — created once, never overwritten
     */
    private function writeClass(EntityDefinition $definition, array &$context, string $className, string $content): string
    {
        $baseClass = $definition->baseLivewireClass($className);

        $basePath = $definition->baseLivewirePath($className);
        File::ensureDirectoryExists(dirname($basePath));
        File::put($basePath, $content);
        $this->trackFile($context, $basePath);
        $context['livewire_base_paths'][] = $basePath;

        $childPath = $definition->childLivewirePath($className);
        if (! File::exists($childPath)) {
            $childContent = $this->renderer->render('livewire/child.class', [
                'namespace'     => $definition->childLivewireNamespace(),
                'class'         => $className,
                'baseClass'     => $definition->baseLivewireNamespace() . '\\' . $baseClass,
                'baseClassName' => $baseClass,
            ]);

            File::ensureDirectoryExists(dirname($childPath));
            File::put($childPath, $childContent);
            $this->trackFile($context, $childPath);
        }
        $context['livewire_child_paths'][] = $childPath;

        return $childPath;
    }

    private function viewName(EntityDefinition $definition, string $action): string
    {
        return "builder-generated.{$definition->lowerPluralName()}.{$action}";
    }
}