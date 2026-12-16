<?php

namespace WildFoundry\CodeWeaver\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use WildFoundry\CodeWeaver\Data\EntityDefinition;

class FileGenerator
{
    /**
     * Generate all Laravel artifacts from definition
     * 
     * @return array<string, string> Paths of generated files
     */
    public function generate(EntityDefinition $definition): array
    {
        $files = [
            'model'     => $this->createModel($definition),
            'migration' => $this->createMigration($definition),
        ];

        $files = array_merge($files, $this->createLivewireIndex($definition));
        $files = array_merge($files, $this->createLivewireCreate($definition));
        $files = array_merge($files, $this->createLivewireEdit($definition));

        return $files;
    }

    protected function createModel(EntityDefinition $definition): string
    {
        $stub = $this->getStub('model');

        $fillable = $definition->fields
            ->map(fn($field) => "'{$field->name}'")
            ->implode(",\n        ");

        $castItems = $definition->fields
            ->map(function ($field) {
                $castType = match ($field->type) {
                    'boolean', 'bool' => 'boolean',
                    'json'            => 'array',
                    'datetime', 'timestamp' => 'datetime',
                    'date'            => 'date',
                    'decimal', 'float' => 'decimal:2',
                    default           => null
                };
                return $castType ? "'{$field->name}' => '{$castType}'" : null;
            })
            ->filter()
            ->values();

        $castsContent = $castItems->isEmpty() ? "// No casts" : $castItems->implode(",\n            ");

        $content = str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ table }}', '{{ fillable }}', '{{ casts }}'],
            ['App\\Models', $definition->name, $definition->tableName, $fillable, $castsContent],
            $stub
        );

        $path = app_path("Models/{$definition->name}.php");
        File::put($path, $content);

        return $path;
    }

    protected function createMigration(EntityDefinition $definition): string
    {
        $stub = $this->getStub('migration');
        $tableName = $definition->tableName;
        $migrationPath = $this->findExistingMigration($tableName);

        $fields = $definition->fields->map(function ($field) {
            $line = "\$table->{$field->type}('{$field->name}')";
            if ($field->nullable) $line .= "->nullable()";
            if ($field->default !== null) {
                $value = is_string($field->default) ? "'{$field->default}'" : $field->default;
                $line .= "->default({$value})";
            }
            return $line . ";";
        })->implode("\n            ");

        $content = str_replace(['{{ table }}', '{{ fields }}'], [$tableName, $fields], $stub);

        if (!$migrationPath) {
            $migrationPath = database_path("migrations/" . date('Y_m_d_His') . "_create_{$tableName}_table.php");
        }

        File::put($migrationPath, $content);
        return $migrationPath;
    }

    protected function createLivewireIndex(EntityDefinition $definition): array
    {
        $replacements = $this->getSharedLivewireReplacements($definition, 'index');
        
        $entityPluralLower = Str::lower(Str::plural($definition->name));
        $firstField = $definition->fields->first()->name ?? 'id';

        $headersMap = $definition->fields->map(function($f) {
            return "'{$f->name}' => '" . Str::headline($f->name) . "'";
        })->implode(", ");

        $tableRows = $definition->fields->map(function($f) use ($entityPluralLower) {
            return '<td onclick="window.location=\'{{ route(\'' . $entityPluralLower . '.show\', $item->id) }}\'" class="px-6 py-4 text-sm text-gray-900 whitespace-nowrap cursor-pointer hover:text-indigo-600 text-left">
                        {{ $item->' . $f->name . ' }}
                    </td>';
        })->implode("\n                ");

        $replacements['{{ headersMap }}'] = "[{$headersMap}]";
        $replacements['{{ tableRows }}'] = $tableRows;
        $replacements['{{ firstField }}'] = $firstField;

        return $this->writeLivewireFiles($definition, 'index', "Index" . Str::plural($definition->name), $replacements);
    }

    protected function createLivewireCreate(EntityDefinition $definition): array
    {
        $replacements = $this->getSharedLivewireReplacements($definition, 'create');
        return $this->writeLivewireFiles($definition, 'create', "Create{$definition->name}", $replacements);
    }

    protected function createLivewireEdit(EntityDefinition $definition): array
    {
        $replacements = $this->getSharedLivewireReplacements($definition, 'edit');
        
        // Ajout spécifique à l'édition : remplissage du mount()
        $replacements['{{ fillProperties }}'] = $definition->fields
            ->map(fn($f) => "\$this->{$f->name} = \$record->{$f->name};")
            ->implode("\n        ");

        return $this->writeLivewireFiles($definition, 'edit', "Edit{$definition->name}", $replacements);
    }

    private function getSharedLivewireReplacements(EntityDefinition $definition, string $action): array
    {
        $entityPlural = Str::plural($definition->name);
        $entityLower = Str::lower($definition->name);
        $entityPluralLower = Str::lower($entityPlural);

        $properties = $definition->fields->map(fn($f) => "public \${$f->name};")->implode("\n    ");
        $rules = $definition->fields->map(fn($f) => "'{$f->name}' => 'required',")->implode("\n            ");
        $viewName = "{$entityPluralLower}.{$action}-" . Str::lower($definition->name);

        $inputs = $definition->fields->map(function($f) {
            $label = Str::headline($f->name);
            return "
            <div class=\"mt-4\">
                <label class=\"block text-sm font-medium text-gray-700\">{$label}</label>
                <input type=\"text\" wire:model=\"{$f->name}\" class=\"mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm\">
                @error('{$f->name}') <p class=\"mt-1 text-xs text-red-600\">{{ \$message }}</p> @enderror
            </div>";
        })->implode("\n");

        return [
            '{{ entity }}' => $definition->name,
            '{{ entityLower }}' => $entityLower,
            '{{ entityPlural }}' => $entityPlural,
            '{{ entityPluralLower }}' => $entityPluralLower,
            '{{ properties }}' => $properties,
            '{{ rules }}' => $rules,
            '{{ inputs }}' => $inputs,
            '{{ route }}' => $entityPluralLower,
            '{{ view }}' => $viewName,
            '{{ viewPath }}' => $viewName,
        ];
    }

    private function writeLivewireFiles(EntityDefinition $definition, string $action, string $className, array $replacements): array
    {
        $classContent = str_replace(array_keys($replacements), array_values($replacements), $this->getStub("{$action}.class"));
        $viewContent = str_replace(array_keys($replacements), array_values($replacements), $this->getStub("{$action}.view"));

        $entityPlural = Str::plural($definition->name);
        $classDir = app_path("Livewire/{$entityPlural}");
        $viewDir = resource_path("views/livewire/" . Str::lower($entityPlural));

        if (!File::isDirectory($classDir)) File::makeDirectory($classDir, 0755, true);
        if (!File::isDirectory($viewDir)) File::makeDirectory($viewDir, 0755, true);

        $classPath = "{$classDir}/{$className}.php";
        $viewPath = "{$viewDir}/{$action}-" . Str::lower($definition->name) . ".blade.php";

        File::put($classPath, $classContent);
        File::put($viewPath, $viewContent);

        return ["{$action}_class" => $classPath, "{$action}_view" => $viewPath];
    }

    protected function findExistingMigration(string $tableName): ?string
    {
        $files = glob(database_path("migrations/*_create_{$tableName}_table.php"));
        return $files ? $files[0] : null;
    }

    protected function getStub(string $name): string
    {
        $path = __DIR__ . "/../../stubs/{$name}.stub";
        if (!File::exists($path)) throw new \RuntimeException("Stub not found: {$name}");
        return File::get($path);
    }
}