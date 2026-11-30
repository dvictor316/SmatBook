<?php

namespace App\Support;

use App\Models\Role;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class RoleNames
{
    private const BUILT_IN_KEYS = ['super_admin', 'administrator', 'state_manager', 'agent', 'finance_manager',
        'store_manager', 'sales_manager', 'accountant', 'cashier', 'user', 'editor', 'manager'];
    public static function key(?string $name): ?string
    {
        $name = strtolower(trim(preg_replace('/[\s_-]+/u', ' ', (string) $name)));
        if ($name === '') {
            return null;
        }

        return match ($name) {
            'super admin', 'super_admin', 'superadmin' => 'super_admin',
            'administrator', 'admin' => 'administrator',
            'state manager', 'state_manager', 'deployment manager', 'deployment_manager' => 'state_manager',
            'agent', 'sales agent', 'sales_agent' => 'agent',
            'account officer', 'account_officer', 'accountant' => 'accountant',
            default => Str::snake(str_replace('-', ' ', $name)),
        };
    }

    public static function aliases(string $name): array
    {
        $key = self::key($name);

        return array_values(array_unique(array_merge([
            strtolower(trim($name)), $key, str_replace('_', ' ', (string) $key),
        ], match ($key) {
            'super_admin' => ['superadmin'],
            'administrator' => ['admin'],
            'state_manager' => ['deployment_manager', 'deployment manager'],
            'agent' => ['sales_agent', 'sales agent'],
            'accountant' => ['account_officer', 'account officer'],
            default => [],
        })));
    }

    public static function builtInAliases(): array
    {
        return array_merge(...array_map(self::aliases(...), self::BUILT_IN_KEYS));
    }

    public static function isBuiltIn(string $name): bool
    {
        return in_array(self::key($name), self::BUILT_IN_KEYS, true);
    }

    public static function find(?string $name, ?int $companyId = null): ?Role
    {
        $key = self::key($name);
        if (!$key || !Schema::hasTable('roles')) {
            return null;
        }

        return Role::inWorkspace($companyId)
            ->orderByRaw('CASE WHEN company_id IS NULL THEN 1 ELSE 0 END')
            ->orderByRaw('CASE WHEN LOWER(TRIM(name)) = ? THEN 0 ELSE 1 END', [strtolower(trim($name))])
            ->orderBy('id')
            ->get()
            ->first(fn (Role $role) => self::key($role->name) === $key);
    }
}
