<?php

namespace WildFoundry\CodeWeaver\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema as SchemaFacade;
use RuntimeException;
use Throwable;
use WildFoundry\CodeWeaver\Data\CwappManifest;
use WildFoundry\CodeWeaver\Models\BuilderEntity;
use WildFoundry\CodeWeaver\Models\BuilderMenu;
use ZipArchive;

/**
 * Validates and applies a .cwapp package (CCT §8.2, §8.3).
 *
 * Validation never extracts to disk, never includes or executes any PHP
 * file, and never runs a migration. Paths are inspected entry by entry
 * (Zip Slip protection), every file is checksum-verified against the
 * manifest, and conflicts with the target installation are detected.
 *
 * Apply imports declarative definitions only (schemas, menus, views,
 * optionally child classes). The target installation then compiles with
 * its own pipeline (Lots D/E), which generates code and migrations.
 */
class CwappImporter
{
    private const MAX_ENTRIES      = 500;
    private const MAX_TOTAL_BYTES  = 20 * 1024 * 1024;
    private const MAX_FILE_BYTES   = 5 * 1024 * 1024;
    private const ENTRY_PREFIXES   = ['schemas/', 'resources/', 'children/'];
    private const MANIFEST_NAME    = 'manifest.json';

    /**
     * Validation-only report (CCT §8.2 "import en mode validation seule").
     *
     * @return array{ok: bool, conflicts: string[], warnings: string[], errors: string[], manifest: ?CwappManifest, files: int}
     */
    public function validate(string $archivePath): array
    {
        try {
            [$report] = $this->inspect($archivePath);

            return $report;
        } catch (Throwable $e) {
            return $this->errorReport($e->getMessage());
        }
    }

    /**
     * Imports the declarative content of a validated package. Refuses to run
     * when validation reports blocking conflicts (CCT §8.2: never silently
     * overwrite a custom class; schemas snapshot through SchemaProcessor).
     */
    public function apply(string $archivePath): array
    {
        try {
            [$report, $manifest, $contents] = $this->inspect($archivePath);
        } catch (Throwable $e) {
            return $this->errorReport($e->getMessage());
        }

        if (! $report['ok']) {
            return $report;
        }

        /** @var SchemaProcessor $schemas */
        $schemas = app(SchemaProcessor::class);

        foreach ($manifest->entities as $entityEntry) {
            $schemaData = json_decode($contents[$entityEntry['schema_file']], true, 512, JSON_THROW_ON_ERROR);
            $schemas->save($schemaData);

            if (! empty($entityEntry['menu'])) {
                BuilderMenu::updateOrCreate(
                    ['entity' => $entityEntry['name']],
                    $entityEntry['menu'] + ['is_active' => $entityEntry['menu']['is_active'] ?? true],
                );
            }
        }

        foreach ($manifest->files as $file) {
            if (! $file['executable'] && str_starts_with($file['path'], 'schemas/')) {
                continue;
            }

            $target = $this->resolveTargetPath($file['path']);

            File::ensureDirectoryExists(dirname($target));
            File::put($target, $contents[$file['path']]);
        }

        $report['applied'] = true;

        return $report;
    }

    // -------------------------------------------------------------------------

    private function errorReport(string $message): array
    {
        return [
            'ok'        => false,
            'conflicts' => [],
            'warnings'  => [],
            'errors'    => [$message],
            'manifest'  => null,
            'files'     => 0,
            'applied'   => false,
        ];
    }

    /**
     * @return array{0: array, 1: ?CwappManifest, 2: array<string, string>}
     */
    private function inspect(string $archivePath): array
    {
        $report = [
            'ok'        => false,
            'conflicts' => [],
            'warnings'  => [],
            'errors'    => [],
            'manifest'  => null,
            'files'     => 0,
            'applied'   => false,
        ];

        if (! is_file($archivePath)) {
            $report['errors'][] = "Archive not found: {$archivePath}";

            return [$report, null, []];
        }

        $zip = new ZipArchive();

        if ($zip->open($archivePath, ZipArchive::RDONLY) !== true) {
            $report['errors'][] = 'Not a readable .cwapp archive.';

            return [$report, null, []];
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                $report['errors'][] = "Too many entries ({$zip->numFiles} > " . self::MAX_ENTRIES . ').';
            }

            if (($total = $this->totalUncompressedSize($zip)) > self::MAX_TOTAL_BYTES) {
                $report['errors'][] = 'Archive too large (' . number_format($total) . ' bytes).';
            }

            $manifest = $this->readManifest($zip, $report);

            if ($manifest === null) {
                return [$report, null, []];
            }

            $report['manifest'] = $manifest;
            $report['files']    = count($manifest->files);

            if (! $manifest->isSupportedFormat()) {
                $report['errors'][] = "Unsupported .cwapp format version: {$manifest->formatVersion}.";
            }

            $contents = $this->readEntries($zip, $manifest, $report);

            if (! empty($report['errors'])) {
                return [$report, $manifest, []];
            }

            $this->verifyHashes($manifest, $contents, $report);
            $this->detectConflicts($manifest, $report);

            $report['ok'] = empty($report['errors']) && empty($report['conflicts']);

            return [$report, $manifest, $contents];
        } finally {
            $zip->close();
        }
    }

    private function totalUncompressedSize(ZipArchive $zip): int
    {
        $total = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat  = $zip->statIndex($i);
            $total += (int) ($stat['size'] ?? 0);

            if (($stat['size'] ?? 0) > self::MAX_FILE_BYTES) {
                throw new RuntimeException("Entry too large: {$stat['name']}");
            }
        }

        return $total;
    }

    private function readManifest(ZipArchive $zip, array &$report): ?CwappManifest
    {
        $raw = $zip->getFromName(self::MANIFEST_NAME);

        if ($raw === false) {
            $report['errors'][] = 'manifest.json missing from the archive.';

            return null;
        }

        $data = json_decode($raw, true);

        if (! is_array($data)) {
            $report['errors'][] = 'manifest.json is not valid JSON.';

            return null;
        }

        $manifest = CwappManifest::fromArray($data);

        if (empty($manifest->moduleUuid) || empty($manifest->entities)) {
            $report['errors'][] = 'manifest.json is incomplete (module uuid or entities missing).';

            return null;
        }

        return $manifest;
    }

    /**
     * Reads every manifest-declared entry into memory after path checks.
     * Nothing is extracted to disk (CCT §8.3 step 3: inspect without executing).
     *
     * @return array<string, string>
     */
    private function readEntries(ZipArchive $zip, CwappManifest $manifest, array &$report): array
    {
        $contents  = [];
        $declared  = [];
        $presented = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);

            if ($name === self::MANIFEST_NAME) {
                continue;
            }

            if (isset($presented[$name])) {
                $report['errors'][] = "Duplicate archive entry: {$name}";

                continue;
            }
            $presented[$name] = true;

            if (! $this->isSafeEntryName($name)) {
                $report['errors'][] = "Unsafe path rejected (Zip Slip guard): {$name}";

                continue;
            }

            if (! in_array($this->topSegment($name), self::ENTRY_PREFIXES, true)) {
                $report['errors'][] = "Unexpected entry outside whitelisted folders: {$name}";

                continue;
            }

            $contents[$name] = (string) $zip->getFromIndex($i);

            if (strlen($contents[$name]) > self::MAX_FILE_BYTES) {
                $report['errors'][] = "Entry too large: {$name}";
            }
        }

        foreach ($manifest->files as $file) {
            if (isset($declared[$file['path']])) {
                $report['errors'][] = "Duplicate manifest entry: {$file['path']}";
            }
            $declared[$file['path']] = true;

            if (! isset($contents[$file['path']])) {
                $report['errors'][] = "Manifest file missing from archive: {$file['path']}";
            }
        }

        foreach (array_keys($contents) as $name) {
            if (! isset($declared[$name])) {
                $report['errors'][] = "Archive entry not declared in manifest: {$name}";
            }
        }

        foreach ($manifest->entities as $entityEntry) {
            if (! isset($contents[$entityEntry['schema_file']])) {
                $report['errors'][] = "Entity schema missing from archive: {$entityEntry['schema_file']}";
            }
        }

        return $contents;
    }

    private function isSafeEntryName(string $name): bool
    {
        if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\')) {
            return false;
        }

        if ($name !== $this->normalize($name)) {
            return false;
        }

        foreach (explode('/', $name) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return ! str_starts_with($name, '/');
    }

    private function normalize(string $name): string
    {
        $normalized = [];

        foreach (explode('/', $name) as $segment) {
            if ($segment === '.' || $segment === '') {
                continue;
            }

            if ($segment === '..') {
                array_pop($normalized);

                continue;
            }

            $normalized[] = $segment;
        }

        return implode('/', $normalized);
    }

    private function topSegment(string $name): string
    {
        return substr($name, 0, (int) strpos($name, '/') + 1);
    }

    private function verifyHashes(CwappManifest $manifest, array $contents, array &$report): void
    {
        foreach ($manifest->files as $file) {
            if (! isset($contents[$file['path']])) {
                continue;
            }

            if (hash('sha256', $contents[$file['path']]) !== $file['hash']) {
                $report['errors'][] = "Checksum mismatch: {$file['path']}";
            }
        }
    }

    /**
     * Conflicts against the target installation (CCT §8.3 step 4).
     * Child class conflicts are blocking: a custom class is never overwritten.
     */
    private function detectConflicts(CwappManifest $manifest, array &$report): void
    {
        foreach ($manifest->entities as $entityEntry) {
            if (BuilderEntity::query()->where('uuid', $entityEntry['uuid'])->exists()) {
                $report['conflicts'][] = "entity_uuid_exists: {$entityEntry['name']} ({$entityEntry['uuid']})";
            }

            if (BuilderEntity::query()->where('name', $entityEntry['name'])->exists()) {
                $report['conflicts'][] = "entity_name_exists: {$entityEntry['name']}";
            }

            if (SchemaFacade::hasTable($entityEntry['table'])) {
                $report['conflicts'][] = "table_exists: {$entityEntry['table']}";
            }

            if (! empty($entityEntry['menu']) && BuilderMenu::query()->where('entity', $entityEntry['name'])->exists()) {
                $report['warnings'][] = "menu_will_be_updated: {$entityEntry['name']}";
            }
        }

        foreach ($manifest->files as $file) {
            if ($file['executable'] && File::exists($this->resolveTargetPath($file['path']))) {
                $report['conflicts'][] = "child_class_exists: {$file['path']} (never overwritten — CCT §8.2)";
            }
        }
    }

    /** Maps an archive entry to its safe absolute path in the host app. */
    private function resolveTargetPath(string $entry): string
    {
        if (! $this->isSafeEntryName($entry)) {
            throw new RuntimeException("Refusing unsafe archive path: {$entry}");
        }

        if (str_starts_with($entry, 'resources/')) {
            return base_path($entry);
        }

        if (str_starts_with($entry, 'children/')) {
            return base_path(substr($entry, strlen('children/')));
        }

        if (str_starts_with($entry, 'schemas/')) {
            // Schemas go through SchemaProcessor, never raw extraction.
            throw new RuntimeException('Schema files are imported through SchemaProcessor, not extracted.');
        }

        throw new RuntimeException("Refusing unknown entry type: {$entry}");
    }
}
