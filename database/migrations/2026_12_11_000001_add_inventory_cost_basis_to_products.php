<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('products') || Schema::hasColumn('products', 'inventory_cost')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            $table->decimal('inventory_cost', 18, 4)->nullable()->after('purchase_price');
        });

        if (Schema::hasTable('purchase_items') && Schema::hasTable('purchases')
            && Schema::hasColumn('purchase_items', 'product_id')
            && Schema::hasColumn('purchase_items', 'qty')
            && Schema::hasColumn('purchase_items', 'unit_price')
            && Schema::hasColumn('purchases', 'purchase_no')) {
            $weightedCosts = DB::table('purchase_items as items')
                ->join('purchases', 'purchases.id', '=', 'items.purchase_id')
                ->where('purchases.purchase_no', 'like', 'AUTO-STK-%')
                ->where('items.qty', '>', 0)
                ->groupBy('items.product_id')
                ->select('items.product_id')
                ->selectRaw('SUM(items.qty * items.unit_price) / NULLIF(SUM(items.qty), 0) as average_cost')
                ->get();

            foreach ($weightedCosts as $row) {
                DB::table('products')->where('id', $row->product_id)->update([
                    'inventory_cost' => round((float) $row->average_cost, 4),
                ]);
            }
        }

        if (Schema::hasColumn('products', 'purchase_price')) {
            DB::table('products')->whereNull('inventory_cost')->update([
                'inventory_cost' => DB::raw('NULLIF(purchase_price, 0)'),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'inventory_cost')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('inventory_cost');
            });
        }
    }
};
