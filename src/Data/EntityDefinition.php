<?php

namespace WildFoundry\CodeWeaver\Data;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Immutable value object produced by SchemaProcessor.
 * All string helpers are computed once at construction.
 */
readonly class EntityDefinition
{
    public string $id;          // UUID — stable link between JSON and BuilderEntity
    public string $name;        // PascalCase, e.g. "Invoice"
    public string $tableName;
    public bool   $hasTimestamps;

    public string $namespace;
    public string $namespacePath;

    /** @var Collection<int, FieldDefinition> */
    public Collection $fields;

    /** @var Collection<int, RelationDefinition> */
    public Collection $relations;

    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    public function __construct(array $data)
    {
        $this->id           = $data['id'] ?? (string) Str::uuid();
        $this->name         = $data['entity']['name'];
        $this->tableName    = $data['entity']['table']
            ?? Str::snake(Str::plural($this->name));
        $this->hasTimestamps = $data['entity']['timestamps'] ?? true;

        $this->namespace     = 'App\\CodeWeaver\\Generated';
        $this->namespacePath = app_path('CodeWeaver/Generated');

        $this->fields = collect($data['fields'] ?? [])
            ->map(fn(array $f) => new FieldDefinition($f));

        $this->relations = collect($data['relations'] ?? [])
            ->filter(fn(array $r) => is_array($r) && ($r['name'] ?? '') !== '' && ($r['target'] ?? '') !== '')
            ->map(fn(array $r) => new RelationDefinition($r));
    }

    public function pluralName(): string   { return Str::plural($this->name); }
    public function lowerName(): string    { return Str::lower($this->name); }
    public function lowerPluralName(): string { return Str::lower($this->pluralName()); }

    // -------------------------------------------------------------------------
    // Base* / child class layout (CCT §0.1)
    //
    // Base* classes are regenerated on every compile and live in
    // app/CodeWeaver/Generated. Child classes are created once, live in the
    // host application (app/Models, app/Livewire) and are never overwritten.
    // -------------------------------------------------------------------------

    /** The customizable child model — the class the rest of the app binds to. */
    public function modelClass(): string
    {
        return $this->childModelClass();
    }

    public function baseModelClass(): string
    {
        return "{$this->namespace}\\Models\\Base{$this->name}";
    }

    public function childModelClass(): string
    {
        return "App\\Models\\{$this->name}";
    }

    public function baseModelPath(): string
    {
        return "{$this->namespacePath}/Models/Base{$this->name}.php";
    }

    public function childModelPath(): string
    {
        return app_path("Models/{$this->name}.php");
    }

    public function baseLivewireNamespace(): string
    {
        return "{$this->namespace}\\Http\\Livewire\\{$this->pluralName()}";
    }

    public function baseLivewireDir(): string
    {
        return "{$this->namespacePath}/Http/Livewire/{$this->pluralName()}";
    }

    public function childLivewireNamespace(): string
    {
        return "App\\Livewire\\{$this->pluralName()}";
    }

    public function childLivewireDir(): string
    {
        return app_path("Livewire/{$this->pluralName()}");
    }

    /** e.g. $action = 'IndexInvoices' → class BaseIndexInvoices. */
    public function baseLivewireClass(string $childClass): string
    {
        return "Base{$childClass}";
    }

    public function baseLivewirePath(string $childClass): string
    {
        return "{$this->baseLivewireDir()}/{$this->baseLivewireClass($childClass)}.php";
    }

    public function childLivewirePath(string $childClass): string
    {
        return "{$this->childLivewireDir()}/{$childClass}.php";
    }
}
