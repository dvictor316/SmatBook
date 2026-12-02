<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_received_notes', function (Blueprint $table) {
            $table->string('stock_branch_id', 64)->nullable();
        });

        Schema::table('grn_items', function (Blueprint $table) {
            $table->unsignedBigInteger('purchase_item_id')->nullable();
            $table->decimal('stock_units', 18, 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('grn_items', function (Blueprint $table) {
            $table->dropColumn(['purchase_item_id', 'stock_units']);
        });

        Schema::table('goods_received_notes', function (Blueprint $table) {
            $table->dropColumn('stock_branch_id');
        });
    }
};
