<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasIndex('accounts', 'accounts_company_code_unique')) {
            Schema::table('accounts', fn (Blueprint $table) => $table->unique(['company_id', 'code'], 'accounts_company_code_unique'));
        }

        if (Schema::hasIndex('accounts', 'accounts_code_unique')) {
            Schema::table('accounts', fn (Blueprint $table) => $table->dropUnique('accounts_code_unique'));
        }
    }

    public function down(): void
    {
        if (DB::table('accounts')->select('code')->groupBy('code')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Company account codes overlap. A global unique index cannot be restored.');
        }

        if (!Schema::hasIndex('accounts', 'accounts_code_unique')) {
            Schema::table('accounts', fn (Blueprint $table) => $table->unique('code'));
        }

        if (Schema::hasIndex('accounts', 'accounts_company_code_unique')) {
            Schema::table('accounts', fn (Blueprint $table) => $table->dropUnique('accounts_company_code_unique'));
        }
    }
};
