<?php

namespace WildFoundry\CodeWeaver\Data;

use Illuminate\Support\Str;

/**
 * Normalized field definition.
 *
 * Responsible for translating the logical JSON type into:
 *  - a Blueprint method call (for migrations)
 *  - an Eloquent cast string (for models)
 *  - a default UI component hint (for view stubs)
 */
readonly class FieldDefinition
{
    public string $uuid;        // Stable identity — survives renames (CCT §5.2)
    public string $name;
    public string $type;
    public bool   $nullable;
    public mixed  $default;
    public bool   $unique;
    public bool   $searchable;
    public bool   $sortable;
    public string $label;

    public string  $blueprintMethod;
    public array   $blueprintArgs;
    public ?string $eloquentCast;
    public string  $uiComponent;

    public ?int   $length;
    public ?int   $precision;
    public ?int   $scale;
    public ?array $enumValues;

    public function __construct(array $data)
    {
        $this->uuid       = $data['uuid'] ?? (string) Str::uuid();
        $this->name       = $data['name'];
        $this->type       = strtolower($data['type'] ?? 'string');
        $this->nullable   = $data['nullable'] ?? false;
        $this->default    = $data['default'] ?? null;
        $this->unique     = $data['unique'] ?? false;
        $this->searchable = $data['searchable'] ?? false;
        $this->sortable   = $data['sortable'] ?? true;
        $this->label      = $data['label'] ?? Str::headline($data['name']);
        $this->length     = $data['length'] ?? null;
        $this->precision  = $data['precision'] ?? null;
        $this->scale      = $data['scale'] ?? null;
        $this->enumValues = $data['values'] ?? null;

        [$this->blueprintMethod, $this->blueprintArgs] = $this->resolveBlueprintType();
        $this->eloquentCast = $this->resolveEloquentCast();
        $this->uiComponent  = $this->resolveUiComponent();
    }

    /**
     * Resolve Blueprint method + args from logical JSON type.
     * Critical: types like decimal REQUIRE precision/scale arguments.
     *
     * @return array{0: string, 1: array<mixed>}
     */
    private function resolveBlueprintType(): array
    {
        return match ($this->type) {
            'string'                        => ['string', [$this->length ?? 255]],
            'text'                          => ['text', []],
            'longtext'                      => ['longText', []],
            'integer', 'int'                => ['integer', []],
            'biginteger', 'bigint'          => ['bigInteger', []],
            'smallinteger'                  => ['smallInteger', []],
            'unsignedinteger'               => ['unsignedInteger', []],
            'unsignedbiginteger'            => ['unsignedBigInteger', []],
            'decimal', 'float'              => ['decimal', [$this->precision ?? 10, $this->scale ?? 2]],
            'double'                        => ['double', [$this->precision ?? 15, $this->scale ?? 8]],
            'boolean', 'bool'               => ['boolean', []],
            'date'                          => ['date', []],
            'datetime', 'timestamp'         => ['timestamp', []],
            'time'                          => ['time', []],
            'json'                          => ['json', []],
            'uuid'                          => ['uuid', []],
            'enum'                          => ['enum', [$this->enumValues ?? []]],
            default                         => ['string', [255]],
        };
    }

    private function resolveEloquentCast(): ?string
    {
        return match ($this->type) {
            'boolean', 'bool'               => 'boolean',
            'integer', 'int',
            'biginteger', 'bigint'          => 'integer',
            'decimal', 'float'              => 'decimal:' . ($this->scale ?? 2),
            'double'                        => 'float',
            'date'                          => 'date',
            'datetime', 'timestamp'         => 'datetime',
            'json'                          => 'array',
            default                         => null,
        };
    }

    private function resolveUiComponent(): string
    {
        return match ($this->type) {
            'text', 'longtext'              => 'textarea',
            'boolean', 'bool'               => 'toggle',
            'date'                          => 'date-picker',
            'datetime', 'timestamp'         => 'datetime-picker',
            'enum'                          => 'select',
            'integer', 'int', 'biginteger',
            'decimal', 'float', 'double'    => 'input-number',
            default                         => 'input-text',
        };
    }

    /**
     * Index-filter capability of this field (CCT §6.5):
     * null → not filterable, otherwise the filter widget + query operator family.
     */
    public function filterType(): ?string
    {
        return match ($this->type) {
            'enum'                          => 'enum',
            'boolean', 'bool'               => 'boolean',
            'integer', 'int', 'biginteger',
            'smallinteger', 'unsignedinteger',
            'unsignedbiginteger', 'decimal',
            'float', 'double'               => 'numeric',
            'date'                          => 'date',
            'datetime', 'timestamp'         => 'datetime',
            default                         => null,
        };
    }

    public function toArray(): array
    {
        return [
            'uuid'       => $this->uuid,
            'name'       => $this->name,
            'type'       => $this->type,
            'nullable'   => $this->nullable,
            'default'    => $this->default,
            'unique'     => $this->unique,
            'searchable' => $this->searchable,
            'sortable'   => $this->sortable,
            'label'      => $this->label,
            'length'     => $this->length,
            'precision'  => $this->precision,
            'scale'      => $this->scale,
            'values'     => $this->enumValues,
        ];
    }

    /**
     * Renders the complete Blueprint call for this field.
     * e.g. $table->decimal('amount', 10, 2)->nullable()->default(0.00);
     */
    public function toBlueprintLine(): string
    {
        $renderedArgs = array_map(function (mixed $arg): string {
            if (is_array($arg)) {
                $items = implode("', '", $arg);
                return "['{$items}']";
            }
            return is_string($arg) ? "'{$arg}'" : (string) $arg;
        }, $this->blueprintArgs);

        $allArgs = array_filter(["'{$this->name}'", ...$renderedArgs]);
        $line    = "\$table->{$this->blueprintMethod}(" . implode(', ', $allArgs) . ')';

        if ($this->nullable) {
            $line .= '->nullable()';
        }
        if ($this->unique) {
            $line .= '->unique()';
        }
        if ($this->default !== null) {
            $val   = is_string($this->default) ? "'{$this->default}'" : var_export($this->default, true);
            $line .= "->default({$val})";
        }

        return $line . ';';
    }
}