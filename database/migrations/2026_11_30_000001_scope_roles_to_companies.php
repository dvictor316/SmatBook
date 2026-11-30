<?php

use App\Support\RoleNames;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();
            $table->dropUnique(['name']);
            $table->unique(['company_id', 'name']);
        });

        DB::transaction(function () {
            foreach (DB::table('roles')->orderBy('id')->get() as $role) {
                $legacyUsers = DB::table('users')->whereNull('role_id')->whereNotNull('company_id')
                    ->whereIn(DB::raw('LOWER(TRIM(role))'), RoleNames::aliases($role->name));
                $assignedUsers = DB::table('users')->where('role_id', $role->id);
                $companyIds = (clone $assignedUsers)->whereNotNull('company_id')->distinct()->pluck('company_id')
                    ->merge((clone $legacyUsers)->distinct()->pluck('company_id'))->unique()->sort()->values();
                $keepShared = RoleNames::isBuiltIn($role->name) || (clone $assignedUsers)->whereNull('company_id')->exists();

                foreach ($companyIds as $companyId) {
                    if (!$keepShared && $companyIds->count() === 1) {
                        DB::table('roles')->where('id', $role->id)->update(['company_id' => $companyId]);
                        $roleId = $role->id;
                    } else {
                        $attributes = (array) $role;
                        unset($attributes['id']);
                        $attributes['company_id'] = $companyId;
                        $roleId = DB::table('roles')->insertGetId($attributes);
                        DB::table('role_has_permissions')->insertUsing(['role_id', 'permission_id'],
                            DB::table('role_has_permissions')->where('role_id', $role->id)
                                ->selectRaw('? as role_id, permission_id', [$roleId]));
                    }

                    (clone $assignedUsers)->where('company_id', $companyId)->update(['role_id' => $roleId]);
                    (clone $legacyUsers)->where('company_id', $companyId)->update(['role_id' => $roleId]);
                }
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Company-scoped roles cannot be merged back into a shared role catalog safely.');
    }
};
