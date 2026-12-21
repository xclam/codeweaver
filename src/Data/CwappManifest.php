<?php

namespace WildFoundry\CodeWeaver\Data;

/**
 * Value object for the .cwapp manifest (CCT §8.1).
 *
 * A package carries a whole module: every entity of the source installation
 * (compiled schema reference), its menus, views, and — only when explicitly
 * selected — the customizable child classes. It never carries business data
 * or secrets.
 */
readonly class CwappManifest
{
    public const FORMAT_VERSION = 1;

    public function __construct(
        public string $moduleUuid,
        public string $moduleName,
        public int $formatVersion,
        public string $createdAt,
        public string $compilerVersion,
        /** @var array<int, array{uuid: string, name: string, table: string, schema_file: string, compiled: bool}> */
        public array $entities,
        /** @var array<int, array{path: string, hash: string, executable: bool}> */
        public array $files,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            moduleUuid:     $data['module']['uuid'] ?? '',
            moduleName:     $data['module']['name'] ?? 'module',
            formatVersion:  (int) ($data['format_version'] ?? 0),
            createdAt:      (string) ($data['created_at'] ?? ''),
            compilerVersion: (string) ($data['compiler_version'] ?? ''),
            entities:       array_values($data['entities'] ?? []),
            files:          array_values($data['files'] ?? []),
        );
    }

    public function toArray(): array
    {
        return [
            'format_version'   => $this->formatVersion,
            'created_at'       => $this->createdAt,
            'compiler_version' => $this->compilerVersion,
            'module'           => [
                'uuid' => $this->moduleUuid,
                'name' => $this->moduleName,
            ],
            'entities' => $this->entities,
            'files'    => $this->files,
        ];
    }

    public function toJson(): string
    {
        return json_encode(
            $this->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }

    public function isSupportedFormat(): bool
    {
        return $this->formatVersion === self::FORMAT_VERSION;
    }
}
