<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->decimal('qty', 15, 2)->default(1)->change();
        });
    }

    public function down(): void
    {
        if (DB::table('sale_items')->whereRaw('qty <> ROUND(qty, 0)')->exists()) {
            throw new RuntimeException('Sale items with fractional quantities cannot be converted to whole quantities.');
        }

        Schema::table('sale_items', function (Blueprint $table) {
            $table->integer('qty')->default(1)->change();
        });
    }
};
