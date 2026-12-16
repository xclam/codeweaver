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

    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    public function __construct(array $data)
    {
        $this->id           = $data['id'] ?? (string) Str::uuid();        $this->name         = $data['entity']['name'];
        $this->tableName    = $data['entity']['table']
            ?? Str::snake(Str::plural($this->name));
        $this->hasTimestamps = $data['entity']['timestamps'] ?? true;

        $this->namespace     = 'App\\BuilderGenerated';
        $this->namespacePath = app_path('BuilderGenerated');

        $this->fields = collect($data['fields'] ?? [])
            ->map(fn(array $f) => new FieldDefinition($f));
    }

    public function modelClass(): string   { return "{$this->namespace}\\Models\\{$this->name}"; }
    public function pluralName(): string   { return Str::plural($this->name); }
    public function lowerName(): string    { return Str::lower($this->name); }
    public function lowerPluralName(): string { return Str::lower($this->pluralName()); }
}