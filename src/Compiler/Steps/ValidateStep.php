<?php

namespace WildFoundry\CodeWeaver\Compiler\Steps;

use WildFoundry\CodeWeaver\Compiler\AbstractStep;
use WildFoundry\CodeWeaver\Data\EntityDefinition;

/**
 * Validates the entity definition before any file is written.
 * Checks naming, reserved words, and cross-field coherence.
 */
class ValidateStep extends AbstractStep
{
    // PHP reserved words that cannot be used as class names
    private const PHP_RESERVED = [
        'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch',
        'class', 'clone', 'const', 'continue', 'declare', 'default', 'die', 'do',
        'echo', 'else', 'elseif', 'empty', 'enddeclare', 'endfor', 'endforeach',
        'endif', 'endswitch', 'endwhile', 'eval', 'exit', 'extends', 'final',
        'finally', 'fn', 'for', 'foreach', 'function', 'global', 'goto', 'if',
        'implements', 'include', 'include_once', 'instanceof', 'insteadof',
        'interface', 'isset', 'list', 'match', 'namespace', 'new', 'or', 'print',
        'private', 'protected', 'public', 'readonly', 'require', 'require_once',
        'return', 'static', 'switch', 'throw', 'trait', 'try', 'unset', 'use',
        'var', 'while', 'xor', 'yield',
    ];

    // MySQL/PostgreSQL reserved identifiers (partial, most critical ones)
    private const SQL_RESERVED = [
        'add', 'all', 'alter', 'and', 'as', 'asc', 'between', 'by', 'case',
        'check', 'column', 'constraint', 'create', 'cross', 'current_date',
        'current_time', 'current_timestamp', 'database', 'default', 'delete',
        'desc', 'distinct', 'drop', 'else', 'end', 'exists', 'false', 'for',
        'foreign', 'from', 'full', 'group', 'having', 'if', 'in', 'index',
        'inner', 'insert', 'into', 'is', 'join', 'key', 'left', 'like',
        'limit', 'match', 'natural', 'not', 'null', 'on', 'or', 'order',
        'outer', 'primary', 'references', 'right', 'row', 'select', 'set',
        'table', 'then', 'to', 'trigger', 'true', 'union', 'unique', 'update',
        'using', 'values', 'view', 'when', 'where', 'with',
    ];

    public function name(): string
    {
        return 'validate';
    }

    public function handle(EntityDefinition $definition, array &$context): array
    {
        $errors = [];

        // Entity name validation
        if (in_array(strtolower($definition->name), self::PHP_RESERVED, true)) {
            $errors[] = "Entity name '{$definition->name}' is a PHP reserved word.";
        }

        // Table name validation
        if (strlen($definition->tableName) > 64) {
            $errors[] = "Table name '{$definition->tableName}' exceeds MySQL's 64-character limit.";
        }
        if (in_array(strtolower($definition->tableName), self::SQL_RESERVED, true)) {
            $errors[] = "Table name '{$definition->tableName}' is a SQL reserved word.";
        }

        // Field-level validation
        $fieldNames = [];
        foreach ($definition->fields as $field) {
            if (in_array($field->name, $fieldNames, true)) {
                $errors[] = "Duplicate field name: '{$field->name}'.";
            }
            $fieldNames[] = $field->name;

            if (in_array($field->name, ['id', 'created_at', 'updated_at'], true)) {
                $errors[] = "Field '{$field->name}' is reserved by Eloquent and must not be declared manually.";
            }
        }

        // Relation-level validation (CCT §6.3)
        $relationNames = [];
        foreach ($definition->relations as $relation) {
            if (! in_array($relation->type, \WildFoundry\CodeWeaver\Data\RelationDefinition::TYPES, true)) {
                $errors[] = "Relation '{$relation->name}': unknown type '{$relation->type}' "
                    . '(belongsTo, hasMany, belongsToMany).';
            }

            if (! preg_match('/^[a-z][a-zA-Z0-9]*$/', $relation->name)) {
                $errors[] = "Relation name '{$relation->name}' must be camelCase.";
            }

            if (in_array($relation->name, $relationNames, true)) {
                $errors[] = "Duplicate relation name: '{$relation->name}'.";
            }
            $relationNames[] = $relation->name;

            if (! \Illuminate\Support\Facades\Schema::hasTable(\Illuminate\Support\Str::snake(\Illuminate\Support\Str::plural($relation->target)))) {
                $errors[] = "Relation '{$relation->name}' targets entity '{$relation->target}' which has no "
                    . 'compiled table yet — compile the target entity first.';
            }
        }

        if (! empty($errors)) {
            throw new \InvalidArgumentException(implode(' | ', $errors));
        }

        return ['validate' => 'passed'];
    }
}