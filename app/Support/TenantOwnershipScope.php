<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class TenantOwnershipScope
{
    public static function apply(
        Builder|QueryBuilder $query,
        string $table,
        int $companyId,
        int $userId,
        bool $includeWorkspaceOwners,
        array $ownerColumns = ['user_id'],
    ): Builder|QueryBuilder {
        $hasCompanyId = Schema::hasColumn($table, 'company_id');
        $ownerColumns = array_values(array_filter(
            $ownerColumns,
            fn (string $column) => Schema::hasColumn($table, $column),
        ));
        $includeWorkspaceOwners = $includeWorkspaceOwners
            && $companyId > 0
            && Schema::hasTable('users')
            && Schema::hasColumn('users', 'company_id');

        if ($companyId > 0 && $hasCompanyId) {
            $query->where(function ($tenant) use ($table, $companyId, $userId, $ownerColumns, $includeWorkspaceOwners) {
                $tenant->where("{$table}.company_id", $companyId);

                if ($ownerColumns !== []) {
                    $tenant->orWhere(function ($legacy) use ($table, $userId, $ownerColumns, $includeWorkspaceOwners, $companyId) {
                        $legacy->whereNull("{$table}.company_id");
                        self::applyOwnerFilter($legacy, $table, $ownerColumns, $companyId, $userId, $includeWorkspaceOwners);
                    });
                }
            });

            return $query;
        }

        if ($ownerColumns === []) {
            return $query->whereRaw('1 = 0');
        }

        self::applyOwnerFilter($query, $table, $ownerColumns, $companyId, $userId, $includeWorkspaceOwners);

        return $query;
    }

    private static function applyOwnerFilter(
        Builder|QueryBuilder $query,
        string $table,
        array $ownerColumns,
        int $companyId,
        int $userId,
        bool $includeWorkspaceOwners,
    ): void {
        $query->where(function ($owners) use ($table, $ownerColumns, $companyId, $userId, $includeWorkspaceOwners) {
            foreach ($ownerColumns as $index => $column) {
                $method = $index === 0 ? 'where' : 'orWhere';
                $owners->{$method}(function ($owner) use ($table, $column, $companyId, $userId, $includeWorkspaceOwners) {
                    if ($includeWorkspaceOwners) {
                        $owner->whereIn(
                            "{$table}.{$column}",
                            DB::table('users')->where('company_id', $companyId)->select('id'),
                        );
                    } elseif ($userId > 0) {
                        $owner->where("{$table}.{$column}", $userId);
                    } else {
                        $owner->whereRaw('1 = 0');
                    }
                });
            }
        });
    }
}
