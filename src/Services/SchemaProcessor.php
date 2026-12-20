<?php

namespace WildFoundry\CodeWeaver\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use WildFoundry\CodeWeaver\Data\EntityDefinition;
use WildFoundry\CodeWeaver\Exceptions\ImmutableModuleException;
use WildFoundry\CodeWeaver\Models\BuilderEntity;

/**
 * Single source of truth for schema persistence.
 *
 * Invariant: every operation that writes a JSON schema file also updates
 * the corresponding BuilderEntity row. The two storage layers are never
 * out of sync after a call to this class.
 *
 * File layout:
 *   Active  : storage/codeweaver/schemas/{uuid}.schema.json
 *   Versions: storage/codeweaver/schemas/versions/{uuid}.schema.v{n}.json
 */
class SchemaProcessor
{
    private string $schemasPath;
    private string $versionsPath;
    private int    $maxVersions;

    public function __construct()
    {
        $this->schemasPath  = storage_path('codeweaver/schemas');
        $this->versionsPath = storage_path('codeweaver/schemas/versions');
        $this->maxVersions  = config('codeweaver.storage.max_versions', 10);
    }

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Load from a BuilderEntity model instance.
     * This is the preferred method from Livewire components.
     */
    public function loadFromEntity(BuilderEntity $entity): EntityDefinition
    {
        $path = $this->absoluteSchemaPath($entity->uuid);

        if (! File::exists($path)) {
            throw new InvalidArgumentException(
                "Schema file missing for entity '{$entity->name}' (uuid: {$entity->uuid}). "
                . 'The JSON file may have been deleted outside of CodeWeaver.'
            );
        }

        return $this->parseFile($path);
    }

    /**
     * Load by entity name or UUID string.
     * Used by CLI commands.
     */
    public function load(string $nameOrUuid): EntityDefinition
    {
        // Try UUID lookup in BuilderEntity first (authoritative registry)
        if (Str::isUuid($nameOrUuid)) {
            $entity = BuilderEntity::where('uuid', $nameOrUuid)->first();
            if ($entity) {
                return $this->loadFromEntity($entity);
            }
        } else {
            $entity = BuilderEntity::where('name', $nameOrUuid)->first();
            if ($entity) {
                return $this->loadFromEntity($entity);
            }
        }

        // Fallback: direct file path (import workflow)
        $directPath = Str::isUuid($nameOrUuid)
            ? $this->absoluteSchemaPath($nameOrUuid)
            : "{$this->schemasPath}/{$nameOrUuid}.json";

        if (File::exists($directPath)) {
            return $this->parseFile($directPath);
        }

        throw new InvalidArgumentException("Entity not found: {$nameOrUuid}");
    }

    /**
     * Load from an arbitrary file path (CLI initial import).
     */
    public function loadFromPath(string $absolutePath): EntityDefinition
    {
        if (! File::exists($absolutePath)) {
            throw new InvalidArgumentException("Schema file not found: {$absolutePath}");
        }

        return $this->parseFile($absolutePath);
    }

    /**
     * Persist a schema array and sync the BuilderEntity registry.
     *
     * - Assigns a UUID if not present.
     * - Snapshots the previous version before overwriting.
     * - Updates or creates the BuilderEntity row.
     *
     * Returns the persisted EntityDefinition.
     */
    public function save(array $data): EntityDefinition
    {
        $this->validate($data);

        // Assign stable UUID
        if (empty($data['id'])) {
            $data['id'] = (string) Str::uuid();
        }

        // Fields need a stable UUID too (CCT §5.2): renames are detected by
        // UUID, so it must be persisted in the JSON contract, never derived
        // from the name. Legacy schemas get theirs on first re-save.
        foreach (($data['fields'] ?? []) as $i => $field) {
            if (empty($field['uuid'])) {
                $data['fields'][$i]['uuid'] = (string) Str::uuid();
            }
        }

        $uuid = $data['id'];
        $path = $this->absoluteSchemaPath($uuid);

        // Snapshot before overwriting
        if (File::exists($path)) {
            $this->snapshot($uuid);
        }

        $this->ensureSchemasDir();
        $this->writeAtomic($path, $data);

        // Sync registry — single upsert, keyed on uuid.
        // Any schema write resets the compiled status.
        $existing = BuilderEntity::where('uuid', $uuid)->first();

        BuilderEntity::updateOrCreate(
            ['uuid' => $uuid],
            [
                'name'        => $data['entity']['name'],
                'table_name'  => $data['entity']['table']
                    ?? Str::snake(Str::plural($data['entity']['name'])),
                'module_type' => $existing?->module_type
                    ?? ($data['entity']['module_type'] ?? BuilderEntity::MODULE_STANDARD),
                'status'      => BuilderEntity::STATUS_DRAFT,
                'compiled_at' => null,
            ]
        );

        return new EntityDefinition($data);
    }

    /**
     * Mark a BuilderEntity as compiled. Called by the CompilerPipeline.
     */
    public function markCompiled(string $uuid): void
    {
        $entity = BuilderEntity::where('uuid', $uuid)->first();

        if (! $entity) {
            return;
        }

        // Freeze the schema that was actually compiled: the diff engine
        // (Lot D) compares the next draft against this reference, not
        // against intermediate draft saves (CCT §7.1 "schéma compilé").
        $path = $this->absoluteSchemaPath($uuid);
        if (File::exists($path)) {
            $this->ensureVersionsDir();
            $this->writeAtomic("{$this->versionsPath}/{$uuid}.schema.compiled.json", $this->loadSchemaArray($uuid));
        }

        $entity->update([
            'status'      => BuilderEntity::STATUS_COMPILED,
            'compiled_at' => now(),
            // Immutable modules lock on first successful compile.
            'locked_at'   => $entity->locked_at
                ?? ($entity->module_type === BuilderEntity::MODULE_IMMUTABLE ? now() : null),
        ]);
    }

    /**
     * The schema as it stood at the last successful compile — the
     * "compiled schema" reference state (CCT §7.1). Null when the
     * entity was never compiled (first compilation generates a CREATE).
     */
    public function compiledSchemaArray(string $uuid): ?array
    {
        $path = "{$this->versionsPath}/{$uuid}.schema.compiled.json";

        if (! File::exists($path)) {
            return null;
        }

        return json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Load the raw schema array of an entity (for the Studio editor).
     */
    public function loadSchemaArray(string $uuid): array
    {
        $path = $this->absoluteSchemaPath($uuid);

        if (! File::exists($path)) {
            throw new InvalidArgumentException("Schema file missing for entity uuid: {$uuid}");
        }

        return json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Guard: refuse any write on a locked immutable module.
     */
    public function assertMutable(BuilderEntity $entity): void
    {
        if ($entity->isLocked()) {
            throw new ImmutableModuleException($entity->name);
        }
    }

    /**
     * Delete a schema and its BuilderEntity record.
     * Does NOT delete generated files (those are the developer's responsibility).
     */
    public function delete(BuilderEntity $entity): void
    {
        $this->assertMutable($entity);

        $path = $this->absoluteSchemaPath($entity->uuid);

        if (File::exists($path)) {
            File::delete($path);
        }

        // Delete all snapshots, including the compiled reference
        $snapshots = glob("{$this->versionsPath}/{$entity->uuid}.schema.v*.json") ?: [];
        foreach ($snapshots as $snapshot) {
            File::delete($snapshot);
        }

        $compiledRef = "{$this->versionsPath}/{$entity->uuid}.schema.compiled.json";
        if (File::exists($compiledRef)) {
            File::delete($compiledRef);
        }

        $entity->delete();
    }

    /**
     * Restore a schema version and reset compiled status.
     */
    public function restore(string $uuid, int $version): EntityDefinition
    {
        $snapshotPath = "{$this->versionsPath}/{$uuid}.schema.v{$version}.json";

        if (! File::exists($snapshotPath)) {
            throw new InvalidArgumentException("Version {$version} not found for entity {$uuid}.");
        }

        $data = json_decode(File::get($snapshotPath), true, 512, JSON_THROW_ON_ERROR);

        $this->writeAtomic($this->absoluteSchemaPath($uuid), $data);

        BuilderEntity::where('uuid', $uuid)->update([
            'is_compiled' => false,
            'compiled_at' => null,
        ]);

        return new EntityDefinition($data);
    }

    /**
     * @return int[]
     */
    public function listVersions(string $uuid): array
    {
        $files = glob("{$this->versionsPath}/{$uuid}.schema.v*.json") ?: [];

        return collect($files)
            ->map(fn(string $f) => (int) preg_replace('/.*\.v(\d+)\.json$/', '$1', $f))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return array<array{uuid: string, name: string, path: string}>
     */
    public function listAll(): array
    {
        return BuilderEntity::orderBy('name')
            ->get()
            ->map(fn($e) => [
                'id'   => $e->uuid,
                'name' => $e->name,
                'path' => $this->absoluteSchemaPath($e->uuid),
            ])
            ->all();
    }

    // -------------------------------------------------------------------------
    // Validation
    // -------------------------------------------------------------------------

    public function validate(array $data): void
    {
        $validator = Validator::make($data, [
            'entity.name'   => ['required', 'string', 'min:2', 'regex:/^[A-Z][a-zA-Z0-9]+$/'],
            'fields'        => ['required', 'array', 'min:1'],
            'fields.*.name' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]*$/'],
            'fields.*.type' => ['required', 'string'],
            'fields.*.uuid' => ['nullable', 'string', 'max:64'],
        ], [
            'entity.name.regex'   => 'Entity name must be PascalCase (e.g. Invoice, ProductLine).',
            'fields.*.name.regex' => 'Field names must be snake_case.',
        ]);

        if ($validator->fails()) {
            throw new InvalidArgumentException(
                'Invalid schema: ' . implode(' | ', $validator->errors()->all())
            );
        }

        foreach ($data['fields'] as $field) {
            if (($field['type'] ?? '') === 'enum' && empty($field['values'])) {
                throw new InvalidArgumentException(
                    "Field \"{$field['name']}\" is type \"enum\" but has no \"values\" defined."
                );
            }
        }
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    private function parseFile(string $path): EntityDefinition
    {
        $data = json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);
        $this->validate($data);
        return new EntityDefinition($data);
    }

    private function snapshot(string $uuid): void
    {
        $this->ensureVersionsDir();

        $versions    = $this->listVersions($uuid);
        $nextVersion = empty($versions) ? 1 : (max($versions) + 1);

        File::copy(
            $this->absoluteSchemaPath($uuid),
            "{$this->versionsPath}/{$uuid}.schema.v{$nextVersion}.json"
        );

        $this->pruneVersions($uuid);
    }

    private function pruneVersions(string $uuid): void
    {
        $versions = $this->listVersions($uuid);
        $toDelete = array_slice($versions, 0, max(0, count($versions) - $this->maxVersions));

        foreach ($toDelete as $v) {
            File::delete("{$this->versionsPath}/{$uuid}.schema.v{$v}.json");
        }
    }

    private function writeAtomic(string $path, array $data): void
    {
        $tmp = $path . '.tmp';
        File::put($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        File::move($tmp, $path);
    }

    private function absoluteSchemaPath(string $uuid): string
    {
        return "{$this->schemasPath}/{$uuid}.schema.json";
    }

    private function ensureSchemasDir(): void
    {
        if (! File::isDirectory($this->schemasPath)) {
            File::makeDirectory($this->schemasPath, 0755, true);
        }
    }

    private function ensureVersionsDir(): void
    {
        if (! File::isDirectory($this->versionsPath)) {
            File::makeDirectory($this->versionsPath, 0755, true);
        }
    }
}