<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->boolean('is_purchase_order')->nullable();
        });
        Schema::table('goods_received_notes', function (Blueprint $table) {
            $table->index(['purchase_order_id', 'company_id']);
        });
    }

    public function down(): void
    {
        Schema::table('goods_received_notes', function (Blueprint $table) {
            $table->dropIndex(['purchase_order_id', 'company_id']);
        });
        Schema::table('purchases', function (Blueprint $table) {
            $table->dropColumn('is_purchase_order');
        });
    }
};
