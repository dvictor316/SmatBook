<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductUnit;

class ReceivingPurchaseCost
{
    public static function apply(
        Product $product,
        float $rate,
        float $factor,
        string $unit,
        ?float $receivedStockUnits = null,
        ?float $stockBeforeReceipt = null,
        bool $updateInventoryCost = true
    ): void
    {
        $baseCost = round($rate / max(1, $factor), 2);
        $schema = app(SchemaColumnCache::class);
        $product->purchase_price = $baseCost;
        if ($updateInventoryCost && $schema->hasColumn('products', 'inventory_cost')) {
            $currentCost = (float) ($product->inventory_cost ?? 0);
            if ($currentCost <= 0) {
                $currentCost = (float) ($product->purchase_price ?? 0);
            }
            $receivedStockUnits = max(0, (float) ($receivedStockUnits ?? 0));
            $stockBeforeReceipt = max(0, (float) ($stockBeforeReceipt ?? 0));
            $inventoryCost = $currentCost > 0 ? $currentCost : $baseCost;
            if ($receivedStockUnits > 0) {
                $inventoryCost = $stockBeforeReceipt > 0 && $currentCost > 0
                    ? (($stockBeforeReceipt * $currentCost) + ($receivedStockUnits * $baseCost)) / ($stockBeforeReceipt + $receivedStockUnits)
                    : $baseCost;
            }
            $product->inventory_cost = round($inventoryCost, 4);
        }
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
