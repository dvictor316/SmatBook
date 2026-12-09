<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PRICE_PERMISSIONS = [
        'sales.pricing.select_retail',
        'sales.pricing.select_list',
    ];

    private const SALES_CREATE_PERMISSIONS = [
        'sales.invoices.create',
        'sales.pos.create',
        'sales.quotations.create',
    ];

    private const LEGACY_REPORT_PERMISSION = 'reports.reports.view';

    public function up(): void
    {
        if (!Schema::hasTable('permissions')) {
            return;
        }

        $now = now();
        $reportPermissions = $this->reportPermissionNames();
        $newReportPermissions = $this->newReportPermissionNames();
        DB::table('permissions')->insertOrIgnore(array_map(
            fn ($name) => ['name' => $name, 'created_at' => $now, 'updated_at' => $now],
            array_values(array_unique(array_merge(self::PRICE_PERMISSIONS, $newReportPermissions)))
        ));

        if (Schema::hasTable('roles') && Schema::hasTable('role_has_permissions')) {
            $salesCreateIds = DB::table('permissions')->whereIn('name', self::SALES_CREATE_PERMISSIONS)->pluck('id');
            $roleIds = DB::table('role_has_permissions')->whereIn('permission_id', $salesCreateIds)
                ->distinct()->pluck('role_id');
            $pricePermissionIds = DB::table('permissions')->whereIn('name', self::PRICE_PERMISSIONS)->pluck('id');

            foreach ($roleIds as $roleId) {
                foreach ($pricePermissionIds as $permissionId) {
                    DB::table('role_has_permissions')->updateOrInsert(
                        ['role_id' => $roleId, 'permission_id' => $permissionId],
                        []
                    );
                }
            }

            $legacyReportId = DB::table('permissions')->where('name', self::LEGACY_REPORT_PERMISSION)->value('id');
            if ($legacyReportId) {
                $legacyReportRoleIds = DB::table('role_has_permissions')
                    ->where('permission_id', $legacyReportId)
                    ->distinct()->pluck('role_id');
                $reportPermissionIds = DB::table('permissions')->whereIn('name', $reportPermissions)->pluck('id');

                foreach ($legacyReportRoleIds as $roleId) {
                    foreach ($reportPermissionIds as $permissionId) {
                        DB::table('role_has_permissions')->updateOrInsert(
                            ['role_id' => $roleId, 'permission_id' => $permissionId],
                            []
                        );
                    }
                }
            }
        }

        if (!Schema::hasTable('users') || !Schema::hasColumn('users', 'permissions_override')) {
            return;
        }

        DB::table('users')->whereNotNull('permissions_override')
            ->select(['id', 'permissions_override'])->orderBy('id')
            ->chunkById(200, function ($users) {
                foreach ($users as $user) {
                    $permissions = json_decode((string) $user->permissions_override, true);
                    if (!is_array($permissions)) {
                        throw new RuntimeException("Invalid permissions_override JSON for user {$user->id}.");
                    }

                    $normalized = array_map('strtolower', array_filter($permissions, 'is_string'));
                    if (array_intersect(self::SALES_CREATE_PERMISSIONS, $normalized)) {
                        foreach (self::PRICE_PERMISSIONS as $permission) {
                            if (!in_array($permission, $normalized, true)) {
                                $permissions[] = $permission;
                            }
                        }
                    }

                    if (in_array(self::LEGACY_REPORT_PERMISSION, $normalized, true)) {
                        foreach ($this->reportPermissionNames() as $permission) {
                            if (!in_array($permission, $normalized, true)) {
                                $permissions[] = $permission;
                            }
                        }
                    }

                    DB::table('users')->where('id', $user->id)->update([
                        'permissions_override' => json_encode(array_values(array_unique($permissions))),
                    ]);
                }
            });
    }

    public function down(): void
    {
        if (!Schema::hasTable('permissions')) {
            return;
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'permissions_override')) {
            DB::table('users')->whereNotNull('permissions_override')
                ->select(['id', 'permissions_override'])->orderBy('id')
                ->chunkById(200, function ($users) {
                    foreach ($users as $user) {
                        $permissions = json_decode((string) $user->permissions_override, true);
                        if (!is_array($permissions)) {
                            continue;
                        }

                        $removePermissions = array_merge(self::PRICE_PERMISSIONS, $this->newReportPermissionNames());
                        $remaining = array_values(array_filter($permissions, fn ($permission) =>
                            !in_array(strtolower((string) $permission), $removePermissions, true)
                        ));
                        if ($remaining !== $permissions) {
                            DB::table('users')->where('id', $user->id)->update([
                                'permissions_override' => json_encode($remaining),
                            ]);
                        }
                    }
                });
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('name', array_merge(self::PRICE_PERMISSIONS, $this->newReportPermissionNames()))
            ->pluck('id');
        if (Schema::hasTable('role_has_permissions')) {
            DB::table('role_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
        }
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
    }

    private function reportPermissionNames(): array
    {
        return array_values(array_unique(array_map(
            fn ($key) => \App\Support\ReportPermissionCatalog::permissionName($key),
            array_keys(\App\Support\ReportPermissionCatalog::definitions())
        )));
    }

    private function newReportPermissionNames(): array
    {
        return array_values(array_map(
            fn ($key) => \App\Support\ReportPermissionCatalog::permissionName($key),
            array_keys(array_filter(
                \App\Support\ReportPermissionCatalog::definitions(),
                fn ($definition) => !isset($definition['permission'])
            ))
        ));
    }
};
