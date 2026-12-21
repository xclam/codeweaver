<?php

namespace WildFoundry\CodeWeaver\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Data\FieldDefinition;
use WildFoundry\CodeWeaver\Data\RelationDefinition;
use WildFoundry\CodeWeaver\Data\SchemaDiff;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;
use WildFoundry\CodeWeaver\Exceptions\UnsafeSchemaChangeException;

/**
 * Compares a draft entity definition against the schema as last
 * compiled (CCT §7.1) and produces a typed, non-destructive plan:
 * add_field, rename_field (matched by field UUID, never drop+create),
 * and whitelisted safe type widenings (CCT §7.3).
 *
 * Destructive or data-losing changes are collected and reported as
 * blocked — they abort the compilation until explicitly arbitrated.
 */
class SchemaDiffService
{
    /**
     * Safe type widenings (from → to). Any other SQL-type change is
     * refused: a conversion strategy must be arbitrated first.
     */
    private const SAFE_TYPE_CHANGES = [
        'string'       => ['text', 'longtext'],
        'text'         => ['longtext'],
        'smallinteger' => ['integer', 'biginteger', 'unsignedinteger', 'unsignedbiginteger'],
        'integer'      => ['biginteger', 'unsignedbiginteger'],
        'biginteger'   => ['unsignedbiginteger'],
    ];

    public function __construct(private readonly SchemaProcessor $processor) {}

    /**
     * @throws UnsafeSchemaChangeException when a blocked change exists
     */
    public function diffOrFail(EntityDefinition $desired): SchemaDiff
    {
        $diff = $this->diff($desired);

        if ($diff->isBlocked()) {
            throw UnsafeSchemaChangeException::blocked($desired->name, $diff->blocked);
        }

        return $diff;
    }

    public function diff(EntityDefinition $desired): SchemaDiff
    {
        $reference = $this->processor->compiledSchemaArray($desired->id);

        if ($reference === null) {
            return $this->diffWithoutReference($desired);
        }

        $added    = collect();
        $renamed  = collect();
        $changed  = collect();
        $blocked  = [];
        $relations = $this->newRelations($desired, $reference['relations'] ?? []);

        $refFields = collect($reference['fields'] ?? []);
        $refByUuid = $refFields->filter(fn (array $f) => ! empty($f['uuid']));
        $refByName = $refFields->keyBy(fn (array $f) => $f['name']);
        $matched   = collect();

        foreach ($desired->fields as $field) {
            $ref = $refByUuid->firstWhere('uuid', $field->uuid)
                ?? $refByName->get($field->name);

            if ($ref === null) {
                $added->push($field);
                continue;
            }

            $matched->push($ref);

            if ($ref['name'] !== $field->name) {
                if ($this->signature($ref) !== $this->signature($field->toArray())) {
                    $blocked[] = "Field '{$ref['name']}' → '{$field->name}': a rename must not "
                        . 'also change the definition. Rename first, then change the definition.';
                    continue;
                }

                $renamed->push(['from' => $ref['name'], 'to' => $field->name, 'field' => $field]);
                continue;
            }

            $verdict = $this->classifyChange($ref, $field);

            if ($verdict === 'unchanged' || $verdict === 'safe') {
                if ($verdict === 'safe') {
                    $changed->push(['field' => $field, 'from' => $ref]);
                }
                continue;
            }

            $blocked[] = $verdict;
        }

        // Reference fields no longer present in the draft: physical removal
        // destroys data (CCT §7.3) — blocked in this POC (DECISIONS.md).
        foreach ($refFields as $ref) {
            if (! $matched->contains($ref)) {
                $blocked[] = "Field '{$ref['name']}' was removed from the entity. Dropping a "
                    . 'column destroys data; removal requires an explicit, verified backup '
                    . 'strategy that is not part of this POC.';
            }
        }

        return new SchemaDiff(added: $added, renamed: $renamed, changed: $changed, blocked: $blocked, relations: $relations);
    }

    /**
     * No compiled reference (never compiled, or compiled before field
     * UUIDs existed): the live database is the only reference. Columns
     * that disappear from the draft are blocked as destructive; renames
     * cannot be detected and surface as add + blocked drop.
     */
    private function diffWithoutReference(EntityDefinition $desired): SchemaDiff
    {
        if (! Schema::hasTable($desired->tableName)) {
            return new SchemaDiff(added: collect(), renamed: collect(), changed: collect());
        }

        $dbColumns = collect(Schema::getColumnListing($desired->tableName));
        $added     = collect();
        $blocked   = [];

        $declaredForeignKeys = $desired->relations
            ->filter(fn (RelationDefinition $relation) => $relation->type === 'belongsTo')
            ->map(fn (RelationDefinition $relation) => $relation->foreignKeyOrGuess())
            ->all();

        foreach ($desired->fields as $field) {
            if (! $dbColumns->contains($field->name)) {
                $added->push($field);
            }
        }

        foreach ($dbColumns as $column) {
            if (in_array($column, ['id', 'created_at', 'updated_at'], true)) {
                continue;
            }

            // A belongsTo foreign key is owned by its relation, not by a
            // field: it must never surface as an unknown column.
            if (in_array($column, $declaredForeignKeys, true)) {
                continue;
            }

            if (! $desired->fields->contains('name', $column)) {
                $blocked[] = "Column '{$column}' exists in the database but is no longer defined "
                    . "on entity '{$desired->name}'. Dropping a column destroys data; removal "
                    . 'requires an explicit, verified backup strategy that is not part of this POC.';
            }
        }

        $relations = $desired->relations->filter(function (RelationDefinition $relation) use ($desired, $dbColumns) {
            if ($relation->type === 'belongsTo') {
                return ! $dbColumns->contains($relation->foreignKeyOrGuess());
            }

            if ($relation->type === 'belongsToMany') {
                $pivot = RelationDefinition::pivotTableName(
                    $desired->tableName,
                    \Illuminate\Support\Str::snake(\Illuminate\Support\Str::plural($relation->target))
                );

                return ! Schema::hasTable($pivot);
            }

            return false;
        });

        return new SchemaDiff(added: $added, renamed: collect(), changed: collect(), blocked: $blocked, relations: $relations);
    }

    /**
     * Relations present in the draft but absent from the compiled
     * reference (matched by UUID, or name + type for pre-UUID schemas).
     *
     * @param  array  $referenceRelations
     */
    private function newRelations(EntityDefinition $desired, array $referenceRelations): Collection
    {
        return $desired->relations->reject(function (RelationDefinition $relation) use ($referenceRelations) {
            foreach ($referenceRelations as $ref) {
                if (($ref['uuid'] ?? null) !== null && $ref['uuid'] === $relation->uuid) {
                    return true;
                }

                if (($ref['name'] ?? null) === $relation->name && ($ref['type'] ?? null) === $relation->type) {
                    return true;
                }
            }

            return false;
        })->values();
    }

    /**
     * Verdict for a same-name field change: 'unchanged', 'safe' or a
     * blocking reason (CCT §7.3).
     *
     * @param  array  $ref  Reference field array from the compiled schema.
     */
    private function classifyChange(array $ref, FieldDefinition $field): string
    {
        if ($this->signature($ref) === $this->signature($field->toArray())) {
            return 'unchanged';
        }

        $refType     = $this->normaliseType($ref['type'] ?? 'string');
        $newType     = $this->normaliseType($field->type);
        $refNullable = (bool) ($ref['nullable'] ?? false);

        if ($refNullable && ! $field->nullable) {
            return "Field '{$field->name}': making a column NOT NULL can fail on existing "
                . 'NULL rows. Keep it nullable or arbitrate a conversion strategy first.';
        }

        if ($refType !== $newType) {
            $allowed = self::SAFE_TYPE_CHANGES[$refType] ?? [];

            if (! in_array($newType, $allowed, true)) {
                return "Field '{$field->name}': {$refType} → {$newType} is not a whitelisted "
                    . 'safe widening (CCT §7.3). A conversion strategy must be validated first.';
            }
        } elseif ($refType === 'string'
            && ($field->length ?? 255) < ($ref['length'] ?? 255)) {
            return "Field '{$field->name}': shrinking a VARCHAR "
                . "({$ref['length']} → {$field->length}) can truncate existing data.";
        } elseif ($refType === 'enum'
            && array_values($ref['values'] ?? []) !== array_values($field->enumValues ?? [])) {
            return "Field '{$field->name}': changing enum values may violate existing rows.";
        }

        return 'safe';
    }

    /**
     * Stable signature of the SQL-affecting properties, used to detect
     * renames that also change the definition, and no-op saves.
     *
     * @param  array  $field
     */
    private function signature(array $field): string
    {
        return implode('|', [
            $this->normaliseType($field['type'] ?? 'string'),
            (string) ($field['length'] ?? ''),
            (string) ($field['precision'] ?? ''),
            (string) ($field['scale'] ?? ''),
            implode(',', array_values($field['values'] ?? [])),
            (string) ($field['nullable'] ?? false),
            (string) ($field['unique'] ?? false),
            json_encode($field['default'] ?? null),
        ]);
    }

    private function normaliseType(string $type): string
    {
        $type = strtolower($type);

        return $type === 'int' ? 'integer' : $type;
    }
}
