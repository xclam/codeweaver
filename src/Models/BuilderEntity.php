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
        'status',
        'module_type',
        'locked_at',
        'compiled_at',
    ];

    protected $casts = [
        'locked_at'   => 'datetime',
        'compiled_at' => 'datetime',
    ];

    public const STATUS_DRAFT   = 'draft';
    public const STATUS_COMPILED = 'compiled';

    public const MODULE_IMMUTABLE = 'immutable';
    public const MODULE_STANDARD  = 'standard';

    // -------------------------------------------------------------------------
    // Scopes
    // -------------------------------------------------------------------------

    public function scopeCompiled($query)
    {
        return $query->where('status', self::STATUS_COMPILED);
    }

    public function scopeDraft($query)
    {
        return $query->where('status', self::STATUS_DRAFT);
    }

    public function scopeImmutable($query)
    {
        return $query->where('module_type', self::MODULE_IMMUTABLE);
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
     * The path is derived from the UUID — the single stable key shared
     * with SchemaProcessor.
     */
    public function absoluteSchemaPath(): string
    {
        return storage_path('codeweaver/schemas/' . $this->uuid . '.schema.json');
    }

    public function isCompiled(): bool
    {
        return $this->status === self::STATUS_COMPILED;
    }

    /**
     * Immutable modules (data definitions) are locked once compiled:
     * their schema can no longer be edited from the Studio.
     */
    public function isLocked(): bool
    {
        return $this->module_type === self::MODULE_IMMUTABLE
            && $this->locked_at !== null;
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