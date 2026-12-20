<?php

namespace WildFoundry\CodeWeaver\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Journal of successful compilations, keyed by entity UUID (CCT §7.2).
 * One row per successful compilation; the latest row of an entity carries
 * the hashes the idempotence gate compares against.
 */
class BuilderCompilation extends Model
{
    protected $table = 'builder_compilations';

    protected $fillable = [
        'entity_uuid',
        'schema_hash',
        'layout_hash',
        'compiler_hash',
        'generated_code_hash',
        'files',
        'compiled_at',
    ];

    protected $casts = [
        'files'       => 'array',
        'compiled_at' => 'datetime',
    ];

    public function latestForEntity(string $entityUuid): ?self
    {
        /** @var static|null $row */
        $row = static::query()
            ->where('entity_uuid', $entityUuid)
            ->orderByDesc('id')
            ->first();

        return $row;
    }
}
