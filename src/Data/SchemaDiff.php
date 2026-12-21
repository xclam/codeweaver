<?php

namespace WildFoundry\CodeWeaver\Data;

use Illuminate\Support\Collection;

/**
 * Result of comparing a draft definition against the last compiled
 * reference (CCT §7.1). Only non-destructive operations are carried:
 * destructive ones are reported in $blocked and must abort compilation.
 */
readonly class SchemaDiff
{
    /**
     * @param  Collection<int, FieldDefinition>  $added  New fields (addColumn).
     * @param  Collection<int, array{from: string, to: string, field: FieldDefinition}>  $renamed  UUID-matched renames (renameColumn).
     * @param  Collection<int, array{field: FieldDefinition, from: array}>  $changed  Safe type/nullability/default changes (change()).
     * @param  string[]  $blocked  Human-readable reasons the compilation is refused.
     */
    public function __construct(
        public Collection $added,
        public Collection $renamed,
        public Collection $changed,
        public array $blocked = [],
        public Collection $relations = new Collection(),
    ) {}

    public function hasChanges(): bool
    {
        return $this->added->isNotEmpty()
            || $this->renamed->isNotEmpty()
            || $this->changed->isNotEmpty()
            || $this->relations->isNotEmpty();
    }

    public function isBlocked(): bool
    {
        return $this->blocked !== [];
    }

    /**
     * @return array<int, array{op: string, detail: string}>
     */
    public function operations(): array
    {
        $ops = [];

        foreach ($this->added as $field) {
            $ops[] = ['op' => 'add_field', 'detail' => "{$field->name} ({$field->type})"];
        }

        foreach ($this->renamed as $rename) {
            $ops[] = ['op' => 'rename_field', 'detail' => "{$rename['from']} → {$rename['to']}"];
        }

        foreach ($this->changed as $change) {
            $ops[] = ['op' => 'change_field', 'detail' => "{$change['field']->name}: {$change['from']['type']} → {$change['field']->type}"];
        }

        foreach ($this->relations as $relation) {
            $ops[] = ['op' => 'add_relation', 'detail' => "{$relation->name} ({$relation->type} → {$relation->target})"];
        }

        return $ops;
    }
}
