<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StockValuation
{
    public function rowsQuery(int $companyId, int $userId, array $branch): ?Builder
    {
        if (!Schema::hasTable('products')) {
            return null;
        }

        $stockColumn = collect(['stock', 'stock_quantity', 'quantity'])
            ->first(fn (string $column) => Schema::hasColumn('products', $column));
        $hasBranchStocks = Schema::hasTable('product_branch_stocks')
            && Schema::hasColumn('product_branch_stocks', 'quantity');

        if (!$stockColumn && !$hasBranchStocks) {
            return null;
        }

        $stockExpression = $stockColumn ? "products.{$stockColumn}" : '0';
        $costColumns = collect(['purchase_price', 'cost_price'])
            ->filter(fn (string $column) => Schema::hasColumn('products', $column))
            ->map(fn (string $column) => "NULLIF(products.{$column}, 0)")
            ->values()
            ->all();
        $costExpression = $costColumns ? 'COALESCE(' . implode(', ', [...$costColumns, '0']) . ')' : '0';
        $quantityExpression = "COALESCE({$stockExpression}, 0)";

        $query = DB::table('products')->select('products.*');
        if ($companyId > 0 && Schema::hasColumn('products', 'company_id')) {
            $query->where('products.company_id', $companyId);
        } elseif ($userId > 0 && Schema::hasColumn('products', 'user_id')) {
            $query->where('products.user_id', $userId);
        }
        if (Schema::hasColumn('products', 'deleted_at')) {
            $query->whereNull('products.deleted_at');
        }

        $bindings = [];
        if ($hasBranchStocks) {
            $branchId = (string) ($branch['id'] ?? '');
            $branchName = (string) ($branch['name'] ?? '');
            $branchColumn = match (true) {
                ($branch['scope'] ?? 'branch') === 'all' => null,
                $branchId !== '' && Schema::hasColumn('product_branch_stocks', 'branch_id') => 'branch_id',
                $branchName !== '' && Schema::hasColumn('product_branch_stocks', 'branch_name') => 'branch_name',
                default => null,
            };
            $branchTotals = DB::table('product_branch_stocks')
                ->when($companyId > 0 && Schema::hasColumn('product_branch_stocks', 'company_id'),
                    fn ($stocks) => $stocks->where(fn ($owner) => $owner->where('company_id', $companyId)->orWhereNull('company_id')))
                ->select('product_id')
                ->groupBy('product_id');
            if ($branchColumn) {
                $branchValue = $branchColumn === 'branch_id' ? $branchId : $branchName;
                $branchTotals->selectRaw("SUM(CASE WHEN {$branchColumn} = ? THEN COALESCE(quantity, 0) ELSE 0 END) as quantity", [$branchValue]);
                if (Schema::hasColumn('products', $branchColumn)) {
                    $stockExpression = "CASE WHEN products.{$branchColumn} IS NULL OR products.{$branchColumn} = '' OR products.{$branchColumn} = ? THEN {$stockExpression} ELSE 0 END";
                    $bindings[] = $branchValue;
                }
            } else {
                $branchTotals->selectRaw('SUM(COALESCE(quantity, 0)) as quantity');
            }
            $query->leftJoinSub($branchTotals, 'branch_totals', 'branch_totals.product_id', '=', 'products.id');
            $quantityExpression = "COALESCE(branch_totals.quantity, {$stockExpression}, 0)";
        }

        return $query
            ->selectRaw("{$quantityExpression} as qty, {$costExpression} as unit_cost, ({$quantityExpression}) * ({$costExpression}) as total_value", [...$bindings, ...$bindings])
            ->whereRaw("{$quantityExpression} > 0", $bindings);
    }

    public function summary(?Builder $query): array
    {
        if (!$query) {
            return ['quantity' => 0.0, 'value' => 0.0];
        }

        $row = DB::query()
            ->fromSub($query, 'stock_valuation')
            ->selectRaw('COALESCE(SUM(qty), 0) as quantity, COALESCE(SUM(total_value), 0) as value')
            ->first();

        return ['quantity' => (float) $row->quantity, 'value' => (float) $row->value];
    }
}
