<?php

namespace WildFoundry\CodeWeaver\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class BuilderPermission extends Model
{
    protected $table = 'builder_permissions';

    protected $fillable = ['slug', 'label', 'module'];

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(
            BuilderRole::class,
            'builder_permission_role',
            'permission_id',
            'role_id'
        );
    }
}
