<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('banks') || ! Schema::hasColumn('banks', 'account_number')) {
            return;
        }

        Schema::table('banks', function (Blueprint $table) {
            $table->dropUnique('banks_account_number_unique');
        });

        Schema::table('banks', function (Blueprint $table) {
            $table->string('account_number')->nullable()->change();
        });

        if (Schema::hasColumn('banks', 'company_id')) {
            Schema::table('banks', function (Blueprint $table) {
                $table->unique(['company_id', 'account_number'], 'banks_company_account_number_unique');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('banks') || ! Schema::hasColumn('banks', 'account_number')) {
            return;
        }

        $hasNullAccountNumber = DB::table('banks')->whereNull('account_number')->exists();
        $hasDuplicateAccountNumber = DB::table('banks')
            ->select('account_number')
            ->whereNotNull('account_number')
            ->groupBy('account_number')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasNullAccountNumber || $hasDuplicateAccountNumber) {
            throw new RuntimeException(
                'Cannot restore global bank account number uniqueness while null or duplicate account numbers exist.'
            );
        }

        if (Schema::hasColumn('banks', 'company_id')) {
            Schema::table('banks', function (Blueprint $table) {
                $table->dropUnique('banks_company_account_number_unique');
            });
        }

        Schema::table('banks', function (Blueprint $table) {
            $table->string('account_number')->nullable(false)->change();
            $table->unique('account_number', 'banks_account_number_unique');
        });
    }
};
