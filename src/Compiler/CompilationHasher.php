<?php

namespace WildFoundry\CodeWeaver\Compiler;

use Illuminate\Support\Facades\File;
use WildFoundry\CodeWeaver\Data\EntityDefinition;

/**
 * Computes the idempotence hashes of a compilation (CCT §7.2):
 * schema_hash, layout_hash, compiler_hash and generated_code_hash.
 *
 * Hashes are taken over a canonical serialization (keys sorted recursively,
 * stable JSON flags) so the same logical input always produces the same hash,
 * regardless of key order or formatting in the source JSON.
 */
class CompilationHasher
{
    public function schemaHash(EntityDefinition $definition): string
    {
        $schema = [
            'entity' => [
                'name'       => $definition->name,
                'table'      => $definition->tableName,
                'timestamps' => $definition->hasTimestamps,
            ],
            'fields' => $definition->fields
                ->map(fn($f) => $f->toArray())
                ->values()
                ->all(),
            'relations' => $definition->relations
                ->map(fn ($r) => [
                    'name'        => $r->name,
                    'type'        => $r->type,
                    'target'      => $r->target,
                    'foreign_key' => $r->foreignKey,
                ])
                ->values()
                ->all(),
        ];

        return hash('sha256', $this->canonicalJson($schema));
    }

    /**
     * Layouts are not part of the POC (CCT §14 Phase 2); the hash is a stable
     * placeholder so the compilation record is layout-ready.
     */
    public function layoutHash(EntityDefinition $definition): string
    {
        return hash('sha256', '');
    }

    public function compilerHash(): string
    {
        return hash('sha256', CompilerVersion::VERSION);
    }

    /**
     * Hash over the set of generated files: relative path => sha256 of content.
     *
     * @param  array<string, string|null> $manifest
     */
    public function manifestHash(array $manifest): string
    {
        return hash('sha256', $this->canonicalJson($manifest));
    }

    public function fileHash(string $absolutePath): ?string
    {
        if (! File::exists($absolutePath)) {
            return null;
        }

        return hash_file('sha256', $absolutePath) ?: null;
    }

    /** Path relative to the host application root (stable across environments). */
    public function relative(string $absolutePath): string
    {
        $base = base_path();

        return str_starts_with($absolutePath, $base . DIRECTORY_SEPARATOR)
            ? substr($absolutePath, strlen($base) + 1)
            : $absolutePath;
    }

    private function canonicalJson(mixed $value): string
    {
        $value = $this->sortKeys($value);

        return json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }

    private function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(fn($v) => $this->sortKeys($v), $value);
        ksort($value);

        return $value;
    }
}
