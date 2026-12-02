<?php

namespace App\Observers;

use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Product;
use App\Support\ActiveBranchResolver;
use App\Support\LedgerService;
use App\Support\SchemaColumnCache;
use Illuminate\Support\Facades\DB;

class ProductObserver
{
    // Automatically logs when a NEW product is added
    public function created(Product $product)
    {
        $payload = [
            'product_id' => $product->id,
            'quantity'   => $product->stock ?? 0,
            'type'       => 'in',
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $schema = app(SchemaColumnCache::class);
        if ($schema->hasColumn('inventory_history', 'reference')) {
            $payload['reference'] = 'Initial Stock';
        }
        if ($schema->hasColumn('inventory_history', 'user_id')) {
            $payload['user_id'] = auth()->id() ?? (int) DB::table('users')->min('id');
        }
        if ($schema->hasColumn('inventory_history', 'company_id')) {
            $payload['company_id'] = $product->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id;
        }
        $payload += $schema->filterPayload('inventory_history', $this->branchAttributes($product, creating: true));

        DB::transaction(function () use ($product, $payload) {
            $historyId = DB::table('inventory_history')->insertGetId($payload);
            $quantity = (float) $payload['quantity'];
            if ($quantity <= 0) {
                return;
            }

            LedgerService::postProductOpeningStock(
                $product,
                $quantity,
                $payload['branch_id'] ?? null,
                $payload['branch_name'] ?? null,
                $payload['company_id'] ?? null,
                $payload['user_id'] ?? null,
                $product->created_at?->toDateString()
            );
            $this->mirrorStockInToPurchase($product, $quantity, (int) $historyId, $payload);
        });
    }

    // Automatically logs when STOCK changes on an existing product
    public function updated(Product $product)
    {
        if ($product->skipInventoryHistory) {
            return;
        }
        if ($product->isDirty('stock')) {
            $oldStock = $product->getOriginal('stock');
            $newStock = $product->stock;
            $diff = $newStock - $oldStock;
            $contextLabel = Product::consumeInventoryContext();

            $payload = [
                'product_id' => $product->id,
                'quantity'   => abs($diff),
                'type'       => $diff > 0 ? 'in' : 'out',
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $schema = app(SchemaColumnCache::class);
            if ($schema->hasColumn('inventory_history', 'reference')) {
                $payload['reference'] = $contextLabel ?? ($diff > 0 ? 'Stock In' : 'Stock Out');
            }
            if ($schema->hasColumn('inventory_history', 'user_id')) {
                $payload['user_id'] = auth()->id() ?? (int) DB::table('users')->min('id');
            }
            if ($schema->hasColumn('inventory_history', 'company_id')) {
                $payload['company_id'] = $product->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id;
            }
            $payload += $schema->filterPayload('inventory_history', $this->branchAttributes($product));

            $historyId = DB::table('inventory_history')->insertGetId($payload);

            if ($diff > 0 && $this->shouldMirrorStockInToPurchase($contextLabel)) {
                $this->mirrorStockInToPurchase($product, (float) abs($diff), (int) $historyId, $payload);
            }
        }
    }

    /** Record an explicit branch stock count within the product edit transaction. */
    public function recordManualStockEdit(Product $product, float $delta, array $branch): void
    {
        if (abs($delta) < 0.000001) {
            return;
        }
        $schema = app(SchemaColumnCache::class);
        $payload = $schema->filterPayload('inventory_history', [
            'product_id' => $product->id, 'quantity' => abs($delta), 'type' => $delta > 0 ? 'in' : 'out',
            'reference' => 'Product Edit Stock Adjustment', 'company_id' => $product->company_id,
            'user_id' => auth()->id(), 'branch_id' => $branch['id'] ?? null,
            'branch_name' => $branch['name'] ?? null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $historyId = DB::table('inventory_history')->insertGetId($payload);
        LedgerService::postInventoryCountAdjustment($product, $delta, $historyId, $branch);
        if ($delta > 0) {
            $this->mirrorStockInToPurchase($product, $delta, (int) $historyId, $payload);
        }
    }

    private function shouldMirrorStockInToPurchase(?string $contextLabel): bool
    {
        $context = strtolower(trim((string) $contextLabel));

        if ($context === '') {
            return true;
        }

        return !str_contains($context, 'return')
            && !str_contains($context, 'transfer');
    }

    private function branchAttributes(Product $product, bool $creating = false): array
    {
        $companyId = (int) ($product->company_id ?? 0);
        $workspaceId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $productBranch = ['id' => $product->branch_id, 'name' => $product->branch_name];
        $activeBranch = !$companyId || $companyId === $workspaceId
            ? ['id' => session('active_branch_id'), 'name' => session('active_branch_name')]
            : [];
        $candidates = $creating ? [$productBranch, $activeBranch] : [$activeBranch, $productBranch];

        $branch = $product->inventoryMovementBranch;
        foreach ($candidates as $candidate) {
            if (!empty($branch['id'])) {
                break;
            }
            if (!empty($candidate['id'])) {
                $branch = $candidate;
            }
        }
        if ((empty($branch['id']) || empty($branch['name'])) && $companyId > 0
            && app(SchemaColumnCache::class)->hasTable('settings')) {
            $branch = app(ActiveBranchResolver::class)->resolveCompanyBranch($companyId, $branch['id'] ?? null) ?? $branch;
        }

        return ['branch_id' => $branch['id'] ?? null, 'branch_name' => $branch['name'] ?? null];
    }

    private function mirrorStockInToPurchase(Product $product, float $quantity, int $historyId, array $movement): void
    {
        $schema = app(SchemaColumnCache::class);
        if (!$schema->hasTable('purchases') || !$schema->hasTable('purchase_items') || $quantity <= 0) {
            return;
        }

        $purchaseNo = 'AUTO-STK-' . $historyId;
        if (Purchase::withoutGlobalScope('tenant')->where('purchase_no', $purchaseNo)->exists()) {
            return;
        }

        $unitPrice = (float) ($product->purchase_price ?? $product->price ?? 0);
        $amount = round($unitPrice * $quantity, 2);

        $ownership = array_intersect_key($movement, array_flip(['company_id', 'user_id', 'branch_id', 'branch_name']));
        DB::transaction(function () use ($purchaseNo, $product, $quantity, $unitPrice, $amount, $ownership, $schema) {
            $purchase = Purchase::create($schema->filterPayload('purchases', $ownership + [
                'purchase_no' => $purchaseNo,
                'supplier_id' => null,
                'total_amount' => $amount,
                'tax_amount' => 0,
                'status' => 'received',
            ]));

            unset($ownership['user_id']);
            PurchaseItem::create($schema->filterPayload('purchase_items', $ownership + [
                'purchase_id' => $purchase->id,
                'product_id' => $product->id,
                'qty' => $quantity,
                'unit_price' => $unitPrice,
            ]));
        });
    }
}
