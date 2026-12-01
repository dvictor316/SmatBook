<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductBranchStock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BranchInventoryService
{
    public function getActiveBranchContext(): array
    {
        return [
            'id' => session('active_branch_id') ? (string) session('active_branch_id') : null,
            'name' => session('active_branch_name') ? (string) session('active_branch_name') : null,
        ];
    }

    public function getAvailableStock(Product $product, ?array $branch = null): float
    {
        $branch = $branch ?: $this->getActiveBranchContext();
        $savedStock = (float) ($product->stock ?? $product->stock_quantity ?? 0);

        // ── Branch-specific stock (most precise) ────────────────────────────
        // product_branch_stocks.quantity is kept up-to-date by adjustBranchStock()
        // after every purchase, sale, return, and stock adjustment, so it is
        // always the correct figure for a given branch.
        $stockColumns = !empty($branch['id'])
            ? app(SchemaColumnCache::class)->columns('product_branch_stocks')
            : null;
        if ($stockColumns !== null) {
            $branchStock = $product->relationLoaded('branchStocks')
                ? $product->branchStocks->firstWhere('branch_id', (string) $branch['id'])
                : $this->branchStockQuery($product, $branch)->first();

            if ($branchStock) {
                if (in_array('is_available', $stockColumns, true) && !$branchStock->is_available) {
                    return 0.0;
                }

                // An existing zero balance is real stock information, not a missing row.
                // Falling back here can display another branch's stock after a purchase is reversed.
                return max(0.0, (float) ($branchStock->quantity ?? 0));
            }

            // Branch table exists but no row for this product/branch yet.
            // Fall through to products.stock below.
        }

        // ── products.stock is the ground truth ──────────────────────────────
        // It is decremented by both raw-DB paths (POS / Invoice sales) and
        // Eloquent paths (purchases, returns, adjustments), so it is always
        // current regardless of whether an inventory_history entry was written.
        return max(0.0, $savedStock);
    }

    private function hasTransactionalStockRecords(Product $product, array $branch): bool
    {
        if (app(SchemaColumnCache::class)->hasTable('inventory_history')) {
            $query = DB::table('inventory_history')->where('product_id', $product->id);

            if (app(SchemaColumnCache::class)->hasColumn('inventory_history', 'company_id') && !empty($product->company_id)) {
                $query->where('company_id', $product->company_id);
            }

            $this->applySingleTableBranchScope($query, 'inventory_history', $branch);

            if ($query->exists()) {
                return true;
            }
        }

        if (app(SchemaColumnCache::class)->hasTable('purchase_items') && app(SchemaColumnCache::class)->hasTable('purchases')) {
            $query = DB::table('purchase_items')
                ->join('purchases', 'purchase_items.purchase_id', '=', 'purchases.id')
                ->where('purchase_items.product_id', $product->id);

            if (app(SchemaColumnCache::class)->hasColumn('purchases', 'purchase_no')) {
                $query->where(function ($sub) {
                    $sub->whereNull('purchases.purchase_no')
                        ->orWhere('purchases.purchase_no', 'not like', 'AUTO-STK-%');
                });
            }

            if (app(SchemaColumnCache::class)->hasColumn('purchases', 'company_id') && !empty($product->company_id)) {
                $query->where('purchases.company_id', $product->company_id);
            }

            $this->applyDualTableBranchScope($query, 'purchase_items', 'purchases', $branch);

            if ($query->exists()) {
                return true;
            }
        }

        if (app(SchemaColumnCache::class)->hasTable('sale_items') && app(SchemaColumnCache::class)->hasTable('sales')) {
            $query = DB::table('sale_items')
                ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
                ->where('sale_items.product_id', $product->id);

            if (app(SchemaColumnCache::class)->hasColumn('sales', 'company_id') && !empty($product->company_id)) {
                $query->where('sales.company_id', $product->company_id);
            }

            $this->applyDualTableBranchScope($query, 'sale_items', 'sales', $branch);

            if ($query->exists()) {
                return true;
            }
        }

        return false;
    }

    private function calculateTransactionalStock(Product $product, ?array $branch = null): ?float
    {
        if (
            !app(SchemaColumnCache::class)->hasTable('products')
            || (
                !app(SchemaColumnCache::class)->hasTable('inventory_history')
                && !app(SchemaColumnCache::class)->hasTable('purchase_items')
                && !app(SchemaColumnCache::class)->hasTable('sale_items')
            )
        ) {
            return null;
        }

        $branch = $branch ?: $this->getActiveBranchContext();
        $historyTotal = $this->inventoryHistoryNet($product, $branch);
        $purchaseTotal = $this->purchaseNet($product, $branch);
        $saleTotal = $this->saleNet($product, $branch);

        return round($historyTotal + $purchaseTotal - $saleTotal, 2);
    }

    private function inventoryHistoryNet(Product $product, array $branch): float
    {
        if (!app(SchemaColumnCache::class)->hasTable('inventory_history')) {
            return 0.0;
        }

        $branchId = trim((string) ($branch['id'] ?? ''));
        $branchName = trim((string) ($branch['name'] ?? ''));

        $query = DB::table('inventory_history')
            ->where('product_id', $product->id);

        if (app(SchemaColumnCache::class)->hasColumn('inventory_history', 'company_id') && !empty($product->company_id)) {
            $query->where('company_id', $product->company_id);
        }

        if (app(SchemaColumnCache::class)->hasTable('sale_items') && app(SchemaColumnCache::class)->hasTable('sales') && app(SchemaColumnCache::class)->hasColumn('inventory_history', 'reference')) {
            $query->where(function ($sub) {
                $sub->whereNull('inventory_history.reference')
                    ->orWhereRaw("LOWER(TRIM(inventory_history.reference)) != 'sales'");
            });
        }

        if ($branchId !== '' || $branchName !== '') {
            $query->where(function ($sub) use ($branchId, $branchName) {
                $matched = false;

                if ($branchId !== '' && app(SchemaColumnCache::class)->hasColumn('inventory_history', 'branch_id')) {
                    $sub->where('inventory_history.branch_id', $branchId);
                    $matched = true;
                }

                if ($branchName !== '' && app(SchemaColumnCache::class)->hasColumn('inventory_history', 'branch_name')) {
                    $method = $matched ? 'orWhere' : 'where';
                    $sub->{$method}('inventory_history.branch_name', $branchName);
                    $matched = true;
                }

                if (app(SchemaColumnCache::class)->hasColumn('inventory_history', 'branch_id') || app(SchemaColumnCache::class)->hasColumn('inventory_history', 'branch_name')) {
                    $method = $matched ? 'orWhere' : 'where';
                    $sub->{$method}(function ($fallback) {
                        if (app(SchemaColumnCache::class)->hasColumn('inventory_history', 'branch_id')) {
                            $fallback->whereNull('inventory_history.branch_id');
                        }
                        if (app(SchemaColumnCache::class)->hasColumn('inventory_history', 'branch_name')) {
                            $fallback->whereNull('inventory_history.branch_name');
                        }
                    });
                }
            });
        }

        return (float) $query->sum(DB::raw("
            CASE
                WHEN LOWER(COALESCE(type, '')) IN ('out', 'stock out', 'damage', 'damaged', 'waste', 'spoilage', 'write_off') THEN -1 * COALESCE(quantity, 0)
                ELSE COALESCE(quantity, 0)
            END
        "));
    }

    private function purchaseNet(Product $product, array $branch): float
    {
        if (!app(SchemaColumnCache::class)->hasTable('purchase_items') || !app(SchemaColumnCache::class)->hasTable('purchases')) {
            return 0.0;
        }

        $qtyColumn = app(SchemaColumnCache::class)->hasColumn('purchase_items', 'qty')
            ? 'qty'
            : (app(SchemaColumnCache::class)->hasColumn('purchase_items', 'quantity') ? 'quantity' : null);

        if ($qtyColumn === null) {
            return 0.0;
        }

        $query = DB::table('purchase_items')
            ->join('purchases', 'purchase_items.purchase_id', '=', 'purchases.id')
            ->join('products', 'purchase_items.product_id', '=', 'products.id')
            ->where('purchase_items.product_id', $product->id);

        if (app(SchemaColumnCache::class)->hasColumn('purchases', 'purchase_no')) {
            $query->where(function ($sub) {
                $sub->whereNull('purchases.purchase_no')
                    ->orWhere('purchases.purchase_no', 'not like', 'AUTO-STK-%');
            });
        }

        if (app(SchemaColumnCache::class)->hasColumn('purchases', 'company_id') && !empty($product->company_id)) {
            $query->where('purchases.company_id', $product->company_id);
        }

        $this->applyDualTableBranchScope($query, 'purchase_items', 'purchases', $branch);

        $quantityExpression = "COALESCE(purchase_items.{$qtyColumn}, 0)";
        if (
            app(SchemaColumnCache::class)->hasColumn('products', 'purchase_unit_id')
            && app(SchemaColumnCache::class)->hasColumn('products', 'conversion_rate')
        ) {
            $quantityExpression = "
                COALESCE(purchase_items.{$qtyColumn}, 0) *
                CASE
                    WHEN products.purchase_unit_id IS NOT NULL
                        AND COALESCE(products.conversion_rate, 0) > 0
                    THEN products.conversion_rate
                    ELSE 1
                END
            ";
        }

        return (float) $query->sum(DB::raw($quantityExpression));
    }

    private function saleNet(Product $product, array $branch): float
    {
        if (!app(SchemaColumnCache::class)->hasTable('sale_items') || !app(SchemaColumnCache::class)->hasTable('sales')) {
            return 0.0;
        }

        $qtyColumn = app(SchemaColumnCache::class)->hasColumn('sale_items', 'qty')
            ? 'qty'
            : (app(SchemaColumnCache::class)->hasColumn('sale_items', 'quantity') ? 'quantity' : null);

        if ($qtyColumn === null) {
            return 0.0;
        }

        $query = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->join('products', 'sale_items.product_id', '=', 'products.id')
            ->where('sale_items.product_id', $product->id);

        if (app(SchemaColumnCache::class)->hasColumn('sales', 'company_id') && !empty($product->company_id)) {
            $query->where('sales.company_id', $product->company_id);
        }

        $this->applyDualTableBranchScope($query, 'sale_items', 'sales', $branch);

        return (float) $query->sum(DB::raw(InventoryQuantity::saleStockUnitsExpression('sale_items', 'products')));
    }

    private function applySingleTableBranchScope($query, string $table, array $branch): void
    {
        $branchId = trim((string) ($branch['id'] ?? ''));
        $branchName = trim((string) ($branch['name'] ?? ''));

        if ($branchId === '' && $branchName === '') {
            return;
        }

        $query->where(function ($sub) use ($table, $branchId, $branchName) {
            $matched = false;

            if ($branchId !== '' && app(SchemaColumnCache::class)->hasColumn($table, 'branch_id')) {
                $sub->where("{$table}.branch_id", $branchId);
                $matched = true;
            }

            if ($branchName !== '' && app(SchemaColumnCache::class)->hasColumn($table, 'branch_name')) {
                $method = $matched ? 'orWhere' : 'where';
                $sub->{$method}("{$table}.branch_name", $branchName);
            }
        });
    }

    private function applyDualTableBranchScope($query, string $itemTable, string $parentTable, array $branch): void
    {
        $branchId = trim((string) ($branch['id'] ?? ''));
        $branchName = trim((string) ($branch['name'] ?? ''));

        if ($branchId === '' && $branchName === '') {
            return;
        }

        $query->where(function ($sub) use ($itemTable, $parentTable, $branchId, $branchName) {
            $matched = false;

            if ($branchId !== '') {
                if (app(SchemaColumnCache::class)->hasColumn($itemTable, 'branch_id')) {
                    $sub->where("{$itemTable}.branch_id", $branchId);
                    $matched = true;
                }
                if (app(SchemaColumnCache::class)->hasColumn($parentTable, 'branch_id')) {
                    $method = $matched ? 'orWhere' : 'where';
                    $sub->{$method}("{$parentTable}.branch_id", $branchId);
                    $matched = true;
                }
            }

            if ($branchName !== '') {
                if (app(SchemaColumnCache::class)->hasColumn($itemTable, 'branch_name')) {
                    $method = $matched ? 'orWhere' : 'where';
                    $sub->{$method}("{$itemTable}.branch_name", $branchName);
                    $matched = true;
                }
                if (app(SchemaColumnCache::class)->hasColumn($parentTable, 'branch_name')) {
                    $method = $matched ? 'orWhere' : 'where';
                    $sub->{$method}("{$parentTable}.branch_name", $branchName);
                }
            }
        });
    }

    public function adjustBranchStock(Product|int $product, float $delta, ?array $branch = null, ?int $companyId = null, bool $seedFromProductStock = true): ?ProductBranchStock
    {
        $branch = $branch ?: $this->getActiveBranchContext();
        $schema = app(SchemaColumnCache::class);

        if (!$schema->hasTable('product_branch_stocks') || empty($branch['id'])) {
            return null;
        }

        $productModel = $product instanceof Product ? $product : Product::query()->findOrFail($product);
        $resolvedCompanyId = $companyId ?? (int) ($productModel->company_id ?? auth()->user()?->company_id ?? 0);

        $branchStock = $this->branchStockQuery($productModel, $branch, $resolvedCompanyId)->first()
            ?? new ProductBranchStock([
                'product_id' => $productModel->id,
                'branch_id' => (string) $branch['id'],
            ]);
        $seededFromCurrentProductStock = false;

        if (!$branchStock->exists && $seedFromProductStock) {
            // Callers update product stock first, then sync the branch row.
            // Seed a brand-new branch row from the already-updated product stock
            // so we do not apply the same delta twice.
            $branchStock->quantity = round(max(0, (float) ($productModel->stock ?? $productModel->stock_quantity ?? 0)), 2);
            $seededFromCurrentProductStock = true;
        } elseif ($seedFromProductStock && ((float) ($branchStock->quantity ?? 0)) === 0.0) {
            $productStock = (float) ($productModel->stock ?? $productModel->stock_quantity ?? 0);
            if ($productStock !== 0.0) {
                // Same rule here: quantity zero plus a non-zero product stock usually
                // means the branch row needs a reset to the current product stock,
                // not another delta layered on top of it.
                $branchStock->quantity = round(max(0, $productStock), 2);
                $seededFromCurrentProductStock = true;
            }
        }

        $branchStock->company_id = $resolvedCompanyId > 0 ? $resolvedCompanyId : null;
        $branchStock->branch_name = $branch['name'];
        if ($schema->hasColumn('product_branch_stocks', 'is_available')) {
            $branchStock->is_available = true;
        }
        $proposedQuantity = !$seededFromCurrentProductStock
            ? round(((float) ($branchStock->quantity ?? 0)) + $delta, 2)
            : round((float) ($branchStock->quantity ?? 0), 2);

        if ($proposedQuantity < 0) {
            $branchLabel = $branch['name'] ?? $branch['id'] ?? 'this branch';
            throw new RuntimeException("Negative stock is not allowed for {$productModel->name} in {$branchLabel}.");
        }

        $branchStock->quantity = max(0, $proposedQuantity);
        $branchStock->save();

        return $branchStock;
    }

    public function calculateBranchStock(Product|int $product, ?array $branch = null): ?float
    {
        $productModel = $product instanceof Product ? $product : Product::query()->findOrFail($product);
        $branch = $branch ?: $this->getActiveBranchContext();

        return $this->calculateTransactionalStock($productModel, $branch);
    }

    public function setBranchStock(Product|int $product, float $quantity, ?array $branch = null, ?int $companyId = null): ?ProductBranchStock
    {
        $branch = $branch ?: $this->getActiveBranchContext();

        if (!app(SchemaColumnCache::class)->hasTable('product_branch_stocks') || empty($branch['id'])) {
            return null;
        }

        $productModel = $product instanceof Product ? $product : Product::query()->findOrFail($product);
        $resolvedCompanyId = $companyId ?? (int) ($productModel->company_id ?? auth()->user()?->company_id ?? 0);

        $branchStock = $this->branchStockQuery($productModel, $branch, $resolvedCompanyId)->first()
            ?? new ProductBranchStock([
                'product_id' => $productModel->id,
                'branch_id' => (string) $branch['id'],
            ]);

        $branchStock->company_id = $resolvedCompanyId > 0 ? $resolvedCompanyId : null;
        $branchStock->branch_name = $branch['name'];
        $branchStock->quantity = round($quantity, 6);
        if (app(SchemaColumnCache::class)->hasColumn('product_branch_stocks', 'is_available')) {
            $branchStock->is_available = true;
        }
        $branchStock->save();

        return $branchStock;
    }

    private function branchStockQuery(Product $product, array $branch, ?int $companyId = null): Builder
    {
        $query = ProductBranchStock::query()
            ->withoutGlobalScope('tenant')
            ->where('product_id', $product->id)
            ->where('branch_id', (string) $branch['id']);
        $companyId ??= (int) ($product->company_id ?? auth()->user()?->company_id ?? 0);

        if ($companyId > 0 && app(SchemaColumnCache::class)->hasColumn('product_branch_stocks', 'company_id')) {
            $query->where(function (Builder $tenant) use ($companyId) {
                $tenant->where('company_id', $companyId)
                    ->orWhereNull('company_id');
            });
        }

        return $query;
    }

    public function seedOpeningStock(Product $product, float $quantity, ?array $branch = null, ?int $companyId = null): ?ProductBranchStock
    {
        $branch = $branch ?: $this->getActiveBranchContext();

        if (empty($branch['id']) || !app(SchemaColumnCache::class)->hasTable('product_branch_stocks')) {
            return null;
        }

        $existing = ProductBranchStock::query()
            ->where('product_id', $product->id)
            ->where('branch_id', (string) $branch['id'])
            ->first();

        if ($existing) {
            return $existing;
        }

        if ($quantity <= 0) {
            $resolvedCompanyId = $companyId ?? (int) ($product->company_id ?? auth()->user()?->company_id ?? 0);

            return ProductBranchStock::query()->create([
                'product_id' => $product->id,
                'company_id' => $resolvedCompanyId > 0 ? $resolvedCompanyId : null,
                'branch_id' => (string) $branch['id'],
                'branch_name' => $branch['name'] ?? null,
                'quantity' => 0,
            ]);
        }

        return $this->adjustBranchStock($product, $quantity, $branch, $companyId);
    }

    public function backfillMissingBranchStocks(?array $branch = null, ?int $companyId = null): int
    {
        $branch = $branch ?: $this->getActiveBranchContext();
        $branchId = trim((string) ($branch['id'] ?? ''));
        $branchName = trim((string) ($branch['name'] ?? ''));

        if ($branchId === '' || !app(SchemaColumnCache::class)->hasTable('product_branch_stocks') || !app(SchemaColumnCache::class)->hasTable('products')) {
            return 0;
        }

        $stockColumn = app(SchemaColumnCache::class)->hasColumn('products', 'stock')
            ? 'stock'
            : (app(SchemaColumnCache::class)->hasColumn('products', 'stock_quantity') ? 'stock_quantity' : null);

        if ($stockColumn === null) {
            return 0;
        }

        $created = 0;

        Product::query()
            ->when(
                $companyId && app(SchemaColumnCache::class)->hasColumn('products', 'company_id'),
                fn (Builder $query) => $query->where('company_id', $companyId)
            )
            ->whereDoesntHave('branchStocks', fn (Builder $query) => $query->where('branch_id', $branchId))
            ->where(function (Builder $query) use ($branchId, $branchName) {
                $query->doesntHave('branchStocks');

                if (app(SchemaColumnCache::class)->hasColumn('products', 'branch_id')) {
                    $query->orWhere('branch_id', $branchId);
                }

                if ($branchName !== '' && app(SchemaColumnCache::class)->hasColumn('products', 'branch_name')) {
                    $query->orWhere('branch_name', $branchName);
                }
            })
            ->orderBy('id')
            ->chunkById(200, function ($products) use ($branch, $companyId, &$created, $stockColumn) {
                foreach ($products as $product) {
                    $stock = (float) ($product->{$stockColumn} ?? 0);

                    $existing = ProductBranchStock::query()
                        ->where('product_id', $product->id)
                        ->where('branch_id', (string) ($branch['id'] ?? ''))
                        ->exists();

                    if ($existing) {
                        continue;
                    }

                    ProductBranchStock::query()->create([
                        'product_id' => $product->id,
                        'company_id' => $companyId ?: ($product->company_id ?? null),
                        'branch_id' => (string) ($branch['id'] ?? ''),
                        'branch_name' => $branch['name'] ?? null,
                        'quantity' => max(0, $stock),
                    ]);

                    $created++;
                }
            });

        return $created;
    }
}
