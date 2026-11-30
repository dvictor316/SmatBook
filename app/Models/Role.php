<?php

namespace App\Models;

use App\Support\RoleNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    use HasFactory;

    // This tells Laravel to use YOUR table, not Spatie's
    protected $table = 'roles'; 

    protected $fillable = [
        'company_id',
        'name', 
        'description', 
        'role_group', 
        'is_system_role'
    ];

    public function scopeInWorkspace(Builder $query, ?int $companyId): Builder
    {
        if (!$companyId) {
            return $query->whereNull('company_id');
        }

        return $query->where(fn (Builder $roles) => $roles->where('company_id', $companyId)
            ->orWhere(fn (Builder $shared) => $shared->whereNull('company_id')
                ->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(TRIM(name))'), RoleNames::builtInAliases())));
    }

    public function isAvailableTo(?int $companyId): bool
    {
        return $this->company_id === null
            ? !$companyId || RoleNames::isBuiltIn($this->name)
            : (int) $this->company_id === $companyId;
    }

    /**
     * Relationship: A role can be assigned to many users
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'role_id');
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_has_permissions');
    }
}
