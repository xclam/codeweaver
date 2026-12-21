<?php

namespace WildFoundry\CodeWeaver\Http\Livewire\Studio\Development;

use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use WildFoundry\CodeWeaver\Concerns\AuthorizesStudioAccess;
use WildFoundry\CodeWeaver\Compiler\CompilerPipeline;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Exceptions\CompilationException;
use WildFoundry\CodeWeaver\Exceptions\ImmutableModuleException;
use WildFoundry\CodeWeaver\Models\BuilderEntity;
use WildFoundry\CodeWeaver\Services\SchemaProcessor;

/**
 * EntityEditor — Studio editor for entity schemas (immutable modules).
 *
 * Flow:
 *   1. The user defines the entity and its fields.
 *   2. saveSchema()      → persists the schema JSON (no compilation).
 *   3. validateEntity()  → saves + compiles (+ migrate).
 */
class EntityEditor extends Component
{
    use AuthorizesStudioAccess;

    // ── State ─────────────────────────────────────────────────────────────────

    public string $entityName  = '';
    public string $tableName   = '';
    public array  $fields      = [];
    public array  $relations   = [];
    public ?string $schemaUuid = null;
    public string $moduleType  = BuilderEntity::MODULE_STANDARD;
    public bool   $hasTimestamps = true;

    // UI state
    public bool   $isDirty           = false;
    public bool   $isCompiling       = false;
    public bool   $isLocked          = false;
    public bool   $showSuccessPanel  = false;
    public ?array $compilationResult = null;
    public ?string $compilationError = null;

    // ── Init ──────────────────────────────────────────────────────────────────

    public function mount(?string $uuid = null): void
    {
        if ($uuid) {
            $this->loadSchema($uuid);
        }
    }

    public function loadSchema(string $uuid): void
    {
        $entity = BuilderEntity::where('uuid', $uuid)->first();

        if (! $entity) {
            $this->dispatch('notify', type: 'error', message: "Entity not found: {$uuid}");
            return;
        }

        /** @var SchemaProcessor $processor */
        $processor = app(SchemaProcessor::class);

        try {
            $schema = $processor->loadSchemaArray($uuid);
        } catch (\Throwable $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());
            return;
        }

        $this->schemaUuid  = $schema['id'] ?? $entity->uuid;
        $this->entityName  = $schema['entity']['name']  ?? $entity->name;
        $this->tableName   = $schema['entity']['table'] ?? $entity->table_name;
        $this->fields     = array_values($schema['fields'] ?? []);
        $this->relations  = array_values($schema['relations'] ?? []);
        $this->hasTimestamps = $schema['entity']['timestamps'] ?? true;
        $this->moduleType    = $entity->module_type;
        $this->isLocked    = $entity->isLocked();
        $this->isDirty     = false;
    }

    #[Computed]
    public function availableTypes(): array
    {
        return [
            'string'    => 'String (VARCHAR)',
            'text'      => 'Text (TEXT)',
            'longtext'  => 'Long text',
            'integer'   => 'Integer',
            'biginteger'=> 'Big integer',
            'decimal'   => 'Decimal',
            'float'     => 'Float',
            'double'    => 'Double',
            'boolean'   => 'Boolean',
            'date'      => 'Date',
            'datetime'  => 'Datetime',
            'timestamp' => 'Timestamp',
            'json'      => 'JSON',
            'uuid'      => 'UUID',
            'enum'      => 'Enum',
        ];
    }

    /** Only compiled entities can be relation targets (their tables exist). */
    #[Computed]
    public function compiledEntities(): array
    {
        return BuilderEntity::query()
            ->where('status', BuilderEntity::STATUS_COMPILED)
            ->when($this->schemaUuid, fn ($q) => $q->where('uuid', '!=', $this->schemaUuid))
            ->orderBy('name')
            ->pluck('name')
            ->all();
    }

    // ── Fields ────────────────────────────────────────────────────────────────

    public function addField(): void
    {
        if ($this->isLocked) {
            return;
        }

        $this->fields[] = [
            'name'       => '',
            'type'       => 'string',
            'nullable'   => false,
            'unique'     => false,
            'searchable' => false,
            'label'      => '',
        ];
        $this->isDirty = true;
    }

    public function removeField(int $index): void
    {
        if ($this->isLocked) {
            return;
        }

        unset($this->fields[$index]);
        $this->fields  = array_values($this->fields);
        $this->isDirty = true;
    }

    public function moveFieldUp(int $index): void
    {
        $this->moveField($index, -1);
    }

    public function moveFieldDown(int $index): void
    {
        $this->moveField($index, 1);
    }

    private function moveField(int $index, int $direction): void
    {
        if ($this->isLocked) {
            return;
        }

        $target = $index + $direction;

        if ($target < 0 || $target >= count($this->fields)) {
            return;
        }

        [$this->fields[$index], $this->fields[$target]] = [$this->fields[$target], $this->fields[$index]];
        $this->fields = array_values($this->fields);
        $this->isDirty = true;
    }

    public function discard(): void
    {
        if ($this->schemaUuid) {
            $this->loadSchema($this->schemaUuid);
        } else {
            $this->entityName = '';
            $this->tableName  = '';
            $this->fields     = [];
            $this->relations  = [];
            $this->isDirty    = false;
        }
    }

    public function addRelation(): void
    {
        if ($this->isLocked) {
            return;
        }

        $this->relations[] = [
            'name'        => '',
            'type'        => 'belongsTo',
            'target'      => '',
            'foreign_key' => '',
        ];
        $this->isDirty = true;
    }

    public function removeRelation(int $index): void
    {
        if ($this->isLocked) {
            return;
        }

        unset($this->relations[$index]);
        $this->relations = array_values($this->relations);
        $this->isDirty   = true;
    }

    public function deleteEntity(): void
    {
        $this->authorizeStudioPermission('studio.entities.manage');

        if (! $this->schemaUuid) {
            return;
        }

        $entity = BuilderEntity::where('uuid', $this->schemaUuid)->first();

        if (! $entity) {
            return;
        }

        try {
            app(SchemaProcessor::class)->delete($entity);
            $this->redirect(route('codeweaver.studio.development.entities.index'));
        } catch (ImmutableModuleException $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());
        }
    }

    public function updatedEntityName(string $value): void
    {
        if (empty($this->tableName) || $this->tableName === $this->deriveTableName($this->entityName)) {
            $this->tableName = $this->deriveTableName($value);
        }
        $this->isDirty = true;
    }

    public function updated(): void
    {
        $this->isDirty = true;
    }

    // ── Schema persistence (no compilation) ───────────────────────────────────

    public function saveSchema(): void
    {
        $this->authorizeStudioPermission('studio.entities.manage');

        $this->resetValidation();
        $this->sanitizeInputs();
        $this->validate($this->rules(), $this->messages());

        /** @var SchemaProcessor $processor */
        $processor = app(SchemaProcessor::class);
        $schemaData = $this->buildSchemaArray();

        $this->persistSchema($processor, $schemaData);

        $this->isDirty = false;
        $this->dispatch('schema-saved', uuid: $this->schemaUuid);
        $this->dispatch('notify', type: 'success', message: 'Schema saved.');
    }

    // ── Validate = save + compile + migrate ───────────────────────────────────

    public function validateEntity(): void
    {
        $this->authorizeStudioPermission('compile');

        $this->resetValidation();
        $this->sanitizeInputs();
        $this->validate($this->rules(), $this->messages());

        $this->isCompiling       = true;
        $this->compilationError  = null;
        $this->compilationResult = null;

        try {
            /** @var SchemaProcessor $processor */
            $processor  = app(SchemaProcessor::class);
            $schemaData = $this->buildSchemaArray();

            $this->persistSchema($processor, $schemaData);
            $this->isDirty = false;

            $entity   = EntityDefinition::fromArray($schemaData);
            $pipeline = app(CompilerPipeline::class);

            $result = $pipeline->run($entity, runMigrate: true);

            $this->loadGeneratedRoutes();

            $this->compilationResult = [
                'entity'         => $entity->name,
                'route'          => $result->routeIndex(),
                'menu_action'    => $result->menuEntryAction(),
                'migration_path' => $result->migrationPath(),
                'migrate_output' => $result->migrateOutput,
                'summary'        => $result->summary(),
            ];

            if ($this->moduleType === BuilderEntity::MODULE_IMMUTABLE) {
                $this->isLocked = true;
            }

            $this->showSuccessPanel = true;
            $this->dispatch('entity-compiled', entityName: $entity->name);
            $this->dispatch('notify', type: 'success', message: "Entity {$entity->name} compiled.");

        } catch (ImmutableModuleException $e) {
            $this->isLocked = true;
            $this->compilationError = $e->getMessage();
            $this->dispatch('notify', type: 'error', message: 'Immutable module is locked.');
        } catch (CompilationException $e) {
            $this->compilationError = "[{$e->step}] {$e->reason}";
            $this->dispatch('notify', type: 'error', message: 'Compilation failed.');
        } catch (\Throwable $e) {
            $this->compilationError = $e->getMessage();
            $this->dispatch('notify', type: 'error', message: 'Unexpected error during compilation.');
        } finally {
            $this->isCompiling = false;
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function persistSchema(SchemaProcessor $processor, array $schemaData): void
    {
        if ($this->schemaUuid) {
            $entity = BuilderEntity::where('uuid', $this->schemaUuid)->first();

            if ($entity) {
                $processor->assertMutable($entity);
            }

            $processor->save($schemaData);
        } else {
            $saved            = $processor->save($schemaData);
            $this->schemaUuid = $saved->id;
        }
    }

    private function buildSchemaArray(): array
    {
        return [
            'id'     => $this->schemaUuid ?? (string) Str::uuid(),
            'entity' => [
                'name'        => $this->entityName,
                'table'       => $this->tableName,
                'timestamps'  => $this->hasTimestamps,
                'module_type' => $this->moduleType,
            ],
            'fields' => $this->fields,
            'relations' => $this->relations,
        ];
    }

    private function deriveTableName(string $entityName): string
    {
        return Str::snake(Str::plural($entityName));
    }

    /**
     * The pipeline writes routes/codeweaver.php during THIS request, after
     * the route collection was already loaded at boot. Reload it so
     * route('entity.index') resolves immediately (sidebar, redirects).
     */
    private function loadGeneratedRoutes(): void
    {
        \WildFoundry\CodeWeaver\Support\GeneratedCodeLoader::loadRoutes();
    }

    private function sanitizeInputs(): void
    {
        $this->entityName = $this->toPascalCase($this->entityName);
        $this->tableName  = $this->toSnakeCase($this->tableName);

        foreach ($this->fields as $index => $field) {
            if (isset($field['name']) && trim((string) $field['name']) !== '') {
                $this->fields[$index]['name'] = $this->toSnakeCase((string) $field['name']);
            }
        }

        foreach ($this->relations as $index => $relation) {
            if (trim((string) ($relation['target'] ?? '')) !== '') {
                $this->relations[$index]['name']   = Str::camel(Str::ascii(trim((string) $relation['name'])));
                $this->relations[$index]['target'] = $this->toPascalCase((string) $relation['target']);

                if (trim((string) ($relation['foreign_key'] ?? '')) !== '') {
                    $this->relations[$index]['foreign_key'] = $this->toSnakeCase((string) $relation['foreign_key']);
                } else {
                    $this->relations[$index]['foreign_key'] = '';
                }
            }
        }
    }

    private function toPascalCase(string $value): string
    {
        $words = preg_split('/[^a-zA-Z0-9]+/', Str::ascii(trim($value)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode('', array_map(function (string $word) {
            // Already-cased words (EditorNote, ClientContact, Invoice2PDF)
            // keep their internal casing; plain words are normalized.
            if (preg_match('/^[A-Z][a-z]/', $word) || preg_match('/[a-z][A-Z]/', $word)) {
                return $word;
            }

            return ucfirst(strtolower($word));
        }, $words));
    }

    private function toSnakeCase(string $value): string
    {
        $ascii = Str::ascii(trim($value));
        $snake = (string) preg_replace('/[^a-zA-Z0-9]+/', '_', $ascii);
        $snake = strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $snake));

        return trim((string) preg_replace('/_+/', '_', $snake), '_');
    }

    private function rules(): array
    {
        return [
            'entityName'    => ['required', 'string', 'regex:/^[A-Z][a-zA-Z0-9]+$/'],
            'tableName'     => ['required', 'string', 'regex:/^[a-z][a-z0-9_]+$/'],
            'moduleType'    => ['required', 'in:immutable,standard'],
            'fields'        => ['array', 'min:1'],
            'fields.*.name' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]*$/'],
            'fields.*.type' => ['required', 'string', 'in:string,text,longtext,integer,int,biginteger,decimal,float,double,boolean,bool,date,datetime,timestamp,json,uuid,enum'],
            'relations'            => ['array'],
            'relations.*.name'     => ['required_with:relations.*.target', 'string', 'regex:/^[a-z][a-zA-Z0-9]*$/'],
            'relations.*.type'     => ['required_with:relations.*.target', 'string', 'in:belongsTo,hasMany,belongsToMany'],
            'relations.*.target'   => ['required_with:relations.*.name', 'string', 'regex:/^[A-Z][a-zA-Z0-9]+$/'],
            'relations.*.foreign_key' => ['nullable', 'string', 'regex:/^[a-z][a-z0-9_]*$/'],
        ];
    }

    private function messages(): array
    {
        return [
            'entityName.required' => 'The entity name is required.',
            'entityName.regex'    => 'The entity name could not be normalized to PascalCase (e.g. "Invoice"). Accents, spaces and dashes are converted automatically, but the name must contain at least one letter.',
            'tableName.required'  => 'The table name is required.',
            'tableName.regex'     => 'The table name must be snake_case (e.g. "invoices"): lowercase letters, digits and underscores, starting with a letter.',
            'fields.min'          => 'Add at least one field before saving.',
            'fields.*.name.required' => 'Every field needs a name.',
            'fields.*.name.regex' => 'Field names must be snake_case (lowercase letters, digits and underscores), e.g. "invoice_number".',
            'relations.*.name.required' => 'Every relation needs a name.',
            'relations.*.name.regex' => 'Relation names must be camelCase, e.g. "author" or "orderLines".',
            'relations.*.target.required' => 'Every relation needs a target entity.',
            'relations.*.target.regex' => 'The relation target must be an entity name in PascalCase, e.g. "Author".',
        ];
    }

    public function render()
    {
        return view('codeweaver::livewire.studio.development.entity-editor')
            ->layout('codeweaver::layouts.studio');
    }
}
