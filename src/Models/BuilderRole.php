<?php

namespace WildFoundry\CodeWeaver\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class BuilderRole extends Model
{
    protected $table = 'builder_roles';

    protected $fillable = ['slug', 'label', 'is_system'];

    protected $casts = ['is_system' => 'boolean'];

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(
            BuilderPermission::class,
            'builder_permission_role',
            'role_id',
            'permission_id'
        );
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(
            config('auth.providers.users.model', \App\Models\User::class),
            'builder_user_role',
            'role_id',
            'user_id'
        );
    }
}
