<?php

namespace WildFoundry\CodeWeaver\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Company extends Model
{
    protected $fillable = ['uuid', 'name', 'code', 'is_default'];

    protected static function booted(): void
    {
        static::creating(function (self $company) {
            if (empty($company->uuid)) {
                $company->uuid = (string) \Illuminate\Support\Str::uuid();
            }
        });
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(
            config('auth.providers.users.model', \App\Models\User::class),
            'company_user',
            'company_id',
            'user_id'
        )->withPivot('is_default')->withTimestamps();
    }
}
