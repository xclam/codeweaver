<?php

namespace WildFoundry\CodeWeaver\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BuilderEntity extends Model
{
    protected $table = 'builder_entities';

    protected $fillable = [
        'uuid',
        'name',
        'table_name',
        'schema_path',
        'is_compiled',
        'compiled_at',
    ];

    protected $casts = [
        'is_compiled' => 'boolean',
        'compiled_at' => 'datetime',
    ];

    // -------------------------------------------------------------------------
    // Scopes
    // -------------------------------------------------------------------------

    public function scopeCompiled($query)
    {
        return $query->where('is_compiled', true);
    }

    public function scopeDraft($query)
    {
        return $query->where('is_compiled', false);
    }

    public function scopeSearch($query, string $term)
    {
        return $query->where(function ($q) use ($term) {
            $q->where('name', 'like', "%{$term}%")
              ->orWhere('table_name', 'like', "%{$term}%");
        });
    }

    // -------------------------------------------------------------------------
    // Relations
    // -------------------------------------------------------------------------

    public function menus(): HasMany
    {
        return $this->hasMany(BuilderMenu::class, 'entity_id');
    }

    // -------------------------------------------------------------------------
    // Accessors
    // -------------------------------------------------------------------------

    /**
     * Resolve the absolute path to the JSON schema file.
     */
    public function absoluteSchemaPath(): string
    {
        return storage_path('codeweaver/schemas/' . $this->schema_path);
    }

    /**
     * Load the raw schema data from disk.
     * Returns null if the file does not exist.
     */
    public function schemaData(): ?array
    {
        $path = $this->absoluteSchemaPath();

        if (! file_exists($path)) {
            return null;
        }

        return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }
}