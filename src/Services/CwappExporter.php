<?php

namespace WildFoundry\CodeWeaver\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use WildFoundry\CodeWeaver\Compiler\CompilerVersion;
use WildFoundry\CodeWeaver\Data\CwappManifest;
use WildFoundry\CodeWeaver\Models\BuilderMenu;
use ZipArchive;

/**
 * Builds a .cwapp package (CCT §8.1).
 *
 * A package transports a whole module between CodeWeaver installations:
 * the compiled schema reference of every entity, its menu metadata and the
 * generated views. Child classes (executable content) are only included
 * when explicitly selected. No business data, no secrets: the file list is
 * built from whitelisted locations only.
 *
 * Archive layout:
 *   manifest.json
 *   schemas/{uuid}.schema.json
 *   resources/views/builder-generated/{plural}/{action}.blade.php
 *   children/app/Models/{Entity}.php                  (--with-children only)
 *   children/app/Livewire/{Plural}/{Class}.php        (--with-children only)
 */
class CwappExporter
{
    public function __construct(private readonly SchemaProcessor $schemas) {}

    /**
     * @return array{path: string, manifest: CwappManifest, file_count: int}
     */
    public function export(?string $moduleName = null, bool $withChildren = false, ?string $targetPath = null): array
    {
        $entities = \WildFoundry\CodeWeaver\Models\BuilderEntity::query()
            ->orderBy('name')
            ->get();

        if ($entities->isEmpty()) {
            throw new RuntimeException('Nothing to export: no entity is registered in this installation.');
        }

        $entries   = [];   // zip path => ['content' => string, 'executable' => bool]
        $manifestEntities = [];
        $entityUuids = [];

        foreach ($entities as $entity) {
            $compiled = $this->schemas->compiledSchemaArray($entity->uuid);

            if ($compiled !== null) {
                $schema = $compiled;
                $isCompiled = true;
            } else {
                $schema = $this->schemas->loadSchemaArray($entity->uuid);
                $isCompiled = false;
            }

            $entryName = "schemas/{$entity->uuid}.schema.json";
            $entries[$entryName] = [
                'content'    => json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'executable' => false,
            ];

            $menu = BuilderMenu::query()->where('entity', $entity->name)->first();

            $manifestEntities[] = [
                'uuid'        => $entity->uuid,
                'name'        => $entity->name,
                'table'       => $entity->table_name,
                'schema_file' => $entryName,
                'compiled'    => $isCompiled,
                'menu'        => $menu?->only(['label', 'slug', 'icon', 'route_name', 'sort_order', 'is_active']),
            ];
            $entityUuids[] = $entity->uuid;

            foreach (glob(resource_path("views/builder-generated/" . Str::lower(Str::plural($entity->name)) . "/*.blade.php")) ?: [] as $view) {
                $entries['resources/views/builder-generated/' . basename(dirname($view)) . '/' . basename($view)] = [
                    'content'    => File::get($view),
                    'executable' => false,
                ];
            }
        }

        if ($withChildren) {
            foreach ($entities as $entity) {
                $childModel = $entity->name;
                $childPath  = app_path("Models/{$childModel}.php");

                if (File::exists($childPath)) {
                    $entries["children/app/Models/{$childModel}.php"] = [
                        'content'    => File::get($childPath),
                        'executable' => true,
                    ];
                }

                $childDir = app_path("Livewire/" . Str::plural($entity->name));
                foreach (glob("{$childDir}/*.php") ?: [] as $component) {
                    $class = basename($component, '.php');
                    $entries["children/app/Livewire/" . Str::plural($entity->name) . "/{$class}.php"] = [
                        'content'    => File::get($component),
                        'executable' => true,
                    ];
                }
            }
        }

        $files = [];
        foreach ($entries as $zipPath => $entry) {
            $files[] = [
                'path'       => $zipPath,
                'hash'       => hash('sha256', $entry['content']),
                'executable' => $entry['executable'],
            ];
        }

        $manifest = new CwappManifest(
            moduleUuid:      $this->moduleUuid($entityUuids),
            moduleName:      $moduleName ?? 'module',
            formatVersion:   CwappManifest::FORMAT_VERSION,
            createdAt:       now()->toISOString(),
            compilerVersion: CompilerVersion::VERSION,
            entities:        $manifestEntities,
            files:           $files,
        );

        $zipPath = $targetPath ?? storage_path("codeweaver/exports/{$manifest->moduleName}-" . now()->format('Ymd_His') . '.cwapp');
        $this->writeArchive($zipPath, $manifest, $entries);

        return [
            'path'       => $zipPath,
            'manifest'   => $manifest,
            'file_count' => count($entries) + 1,
        ];
    }

    private function moduleUuid(array $entityUuids): string
    {
        sort($entityUuids);

        return hash('sha256', implode('|', $entityUuids));
    }

    /** @param  array<string, array{content: string, executable: bool}> $entries */
    private function writeArchive(string $zipPath, CwappManifest $manifest, array $entries): void
    {
        File::ensureDirectoryExists(dirname($zipPath));
        @unlink($zipPath);

        $zip = new ZipArchive();

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot create archive: {$zipPath}");
        }

        $zip->addFromString('manifest.json', $manifest->toJson());

        foreach ($entries as $zipPathEntry => $entry) {
            $zip->addFromString($zipPathEntry, $entry['content']);
        }

        $zip->close();
    }
}
