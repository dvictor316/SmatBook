<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductUnit;

class ReceivingPurchaseCost
{
    public static function apply(Product $product, float $rate, float $factor, string $unit): void
    {
        $baseCost = round($rate / max(1, $factor), 2);
        $schema = app(SchemaColumnCache::class);
        $product->purchase_price = $baseCost;
        if ($schema->hasColumn('products', 'cost_price')) {
            $product->cost_price = $baseCost;
        }
        if ($product->isDirty()) {
            $product->save();
        }

        if (!$schema->hasTable('product_units')) {
            return;
        }

        $units = ProductUnit::where('product_id', $product->id);
        (clone $units)->where('is_base_unit', true)->update(['purchase_price' => $baseCost]);

        if ($factor > 1) {
            $symbol = strtolower(trim($unit));
            $units->where('is_base_unit', false)
                ->where(fn ($query) => $query->whereRaw('LOWER(unit_symbol) = ?', [$symbol])
                    ->orWhereRaw('LOWER(unit_name) = ?', [$symbol]))
                ->update(['purchase_price' => $rate]);
        }
    }
}
