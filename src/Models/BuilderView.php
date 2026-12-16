<?php

namespace WildFoundry\CodeWeaver\Models;

use Illuminate\Database\Eloquent\Model;

class BuilderView extends Model
{
    protected $table = 'builder_views';

    protected $fillable = [
        'uuid',
        'name',
        'slug',
        'entity_uuid',
        'layout',
        'status',
        'compiled_at',
    ];

    protected $casts = [
        'compiled_at' => 'datetime',
    ];

    public const STATUS_DRAFT   = 'draft';
    public const STATUS_COMPILED = 'compiled';

    public function isCompiled(): bool
    {
        return $this->status === self::STATUS_COMPILED;
    }

    /**
     * @return array<int, array{id: string, type: string, config: array<string, mixed>}>
     */
    public function layoutElements(): array
    {
        $layout = json_decode($this->layout ?? '[]', true);

        return is_array($layout) ? $layout : [];
    }

    public function boundEntity(): ?BuilderEntity
    {
        return $this->entity_uuid
            ? BuilderEntity::where('uuid', $this->entity_uuid)->first()
            : null;
    }
}
