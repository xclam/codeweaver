<?php

namespace WildFoundry\CodeWeaver\Data;

use Illuminate\Support\Str;

/**
 * Normalized relation definition (CCT §5.2/§6.3).
 *
 * Stable UUID identity, independent of the technical name. Three
 * fundamental types in the POC: belongsTo, hasMany, belongsToMany.
 */
readonly class RelationDefinition
{
    public const TYPES = ['belongsTo', 'hasMany', 'belongsToMany'];

    public string $uuid;
    public string $name;       // relation method name, camelCase
    public string $type;       // belongsTo | hasMany | belongsToMany
    public string $target;     // target entity name, PascalCase
    public ?string $foreignKey;

    public function __construct(array $data)
    {
        $this->uuid       = $data['uuid'] ?? (string) Str::uuid();
        $this->name       = $data['name'];
        $this->type       = $data['type'];
        $this->target     = $data['target'];
        $this->foreignKey = ($data['foreign_key'] ?? null) ?: null;
    }

    public function toArray(): array
    {
        return [
            'uuid'        => $this->uuid,
            'name'        => $this->name,
            'type'        => $this->type,
            'target'      => $this->target,
            'foreign_key' => $this->foreignKey,
        ];
    }

    /** Default FK column for belongsTo: snake(singular target) + _id. */
    public function defaultForeignKey(): string
    {
        return Str::snake(Str::singular($this->target)) . '_id';
    }

    public function foreignKeyOrGuess(): string
    {
        return $this->foreignKey ?? $this->defaultForeignKey();
    }

    /**
     * Default FK on THIS table for hasMany declared on the target side:
     * snake(singular of the declaring entity) + _id.
     */
    public static function defaultForeignKeysFor(string $declaringEntityName): string
    {
        return Str::snake(Str::singular($declaringEntityName)) . '_id';
    }

    /** Deterministic pivot table name: both tables, alphabetical, joined. */
    public static function pivotTableName(string $tableA, string $tableB): string
    {
        $tables = [$tableA, $tableB];
        sort($tables, SORT_STRING);

        return implode('_', $tables);
    }
}
