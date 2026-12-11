<?php

namespace App\Http\Controllers;

use App\Models\GoodsReceivedNote;
use App\Models\LandedCost;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\ProductLot;
use App\Models\Purchase;
use App\Models\SerialNumber;
use App\Models\Supplier;
use App\Models\Transaction;
use App\Support\BranchInventoryService;
use App\Support\LedgerService;
use App\Support\ReceivingPurchaseCost;
use App\Support\ReceivingSellingPrice;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class GoodsReceivedNoteController extends Controller
{
    public function __construct(private readonly BranchInventoryService $branchInventory)
    {
    }

    private function grnBranchColumnUsesNumericIds(): bool
    {
        if (!Schema::hasColumn('goods_received_notes', 'branch_id')) {
            return false;
        }

        $columnType = strtolower((string) Schema::getColumnType('goods_received_notes', 'branch_id'));

        return in_array($columnType, ['integer', 'bigint', 'biginteger', 'smallint', 'mediumint', 'tinyint'], true);
    }

    private function persistableGrnBranchId(?string $branchId)
    {
        $branchId = trim((string) $branchId);
        if ($branchId === '') {
            return null;
        }

        if ($this->grnBranchColumnUsesNumericIds()) {
            return is_numeric($branchId) ? (int) $branchId : null;
        }

        return $branchId;
    }

    private function applyGrnScope($query)
    {
        $scope = $this->scopeContext();

        if ($scope['company_id'] > 0 && Schema::hasColumn('goods_received_notes', 'company_id')) {
            $query->where('goods_received_notes.company_id', $scope['company_id']);
        }

        if (!Schema::hasColumn('goods_received_notes', 'branch_id')) {
            return $query;
        }

        if ($scope['branch_id'] !== '') {
            $persistableBranchId = $this->persistableGrnBranchId($scope['branch_id']);
            $query->where(fn ($query) => $query->where('stock_branch_id', $scope['branch_id'])
                ->orWhere(fn ($legacy) => $legacy->whereNull('stock_branch_id')->where('branch_id', $persistableBranchId)));
        }

        return $query;
    }

    public function index(Request $request)
    {
        $grns = GoodsReceivedNote::query()
            ->with(['supplier', 'purchaseOrder', 'createdBy'])
            ->tap(fn ($query) => $this->applyGrnScope($query))
            ->latest('received_date')
            ->paginate(\App\Support\PageSize::resolve())->withQueryString();

        return view('grn.index', compact('grns'));
    }

    public function create()
    {
        $requestedPurchaseOrderId = (int) request('purchase_order_id', 0);
        $suppliers = Supplier::query()
            ->tap(fn ($query) => $this->applyTenantBranchScope($query, 'suppliers'))
            ->orderBy('name')
            ->get();
        $products  = Product::query()
            ->tap(fn ($query) => $this->applyTenantBranchScope($query, 'products'))
            ->when(Schema::hasTable('units'), fn ($query) => $query->with(['baseUnit', 'unit']))
            ->orderBy('name')
            ->get();
        $purchaseOrders = Purchase::query()
            ->with(['supplier', 'items.product'])
            ->tap(fn ($query) => $this->applyTenantBranchScope($query, 'purchases'))
            ->where(function ($query) {
                $query->whereNull('status')
                    ->orWhereNotIn('status', ['received', 'closed', 'cancelled', 'canceled']);
            })
            ->orderByDesc('id')
            ->get();
        $purchaseOrders = $purchaseOrders->filter(function ($purchaseOrder) {
            $items = $purchaseOrder->items ?? collect();

            return $items->contains(function ($item) {
                $ordered = (float) ($item->qty ?? 0);
                $received = Schema::hasColumn('purchase_items', 'received_qty')
                    ? (float) ($item->received_qty ?? 0)
                    : 0;

                return $ordered - $received > 0.0001;
            });
        })->values();

        $selectedPurchaseOrder = $requestedPurchaseOrderId > 0
            ? $purchaseOrders->firstWhere('id', $requestedPurchaseOrderId)
            : null;

        return view('grn.create', compact('suppliers', 'products', 'purchaseOrders', 'selectedPurchaseOrder'));
    }

    public function store(Request $request)
    {
        $scope = $this->scopeContext();
        $companyId = $scope['company_id'];
        $branchId = $scope['branch_id'] !== '' ? $scope['branch_id'] : (Auth::user()->branch_id ?? null);
        $grnBranchId = $this->persistableGrnBranchId($branchId);

        $data = $request->validate([
            'supplier_id'           => 'required|exists:suppliers,id',
            'purchase_order_id'     => 'nullable|exists:purchases,id',
            'received_date'         => 'required|date',
            'notes'                 => 'nullable|string',
            'items'                 => 'required|array|min:1',
            'items.*.purchase_item_id' => 'nullable|integer',
            'items.*.product_id'    => 'required|exists:products,id',
            'items.*.product_name'  => 'required|string|max:255',
            'items.*.ordered_quantity'  => 'nullable|numeric|min:0',
            'items.*.received_quantity' => 'required|numeric|min:0.001',
            'items.*.unit_cost'     => 'nullable|numeric|min:0',
            'items.*.sales_price'   => ReceivingSellingPrice::RULE,
            'items.*.lot_number'    => 'nullable|string|max:100',
            'items.*.serial_number' => 'nullable|string|max:200',
            'items.*.expiry_date'   => 'nullable|date',
        ]);
        ReceivingSellingPrice::authorize($data['items'], $request->user());

        DB::transaction(function () use ($data, $companyId, $branchId, $grnBranchId) {
            $supplier = Supplier::query()
                ->tap(fn ($query) => $this->applyTenantBranchScope($query, 'suppliers'))
                ->findOrFail($data['supplier_id']);

            $purchaseOrder = null;
            if (!empty($data['purchase_order_id'])) {
                $purchaseOrder = Purchase::query()
                    ->with('items')
                    ->tap(fn ($query) => $this->applyTenantBranchScope($query, 'purchases'))
                    ->lockForUpdate()
                    ->findOrFail($data['purchase_order_id']);

                if ((int) $purchaseOrder->supplier_id !== (int) $supplier->id) {
                    throw new \RuntimeException('Selected supplier does not match the selected purchase order.');
                }
                if (Schema::hasColumn('purchases', 'is_purchase_order') && $purchaseOrder->is_purchase_order !== null
                    && !$purchaseOrder->is_purchase_order) {
                    throw ValidationException::withMessages(['purchase_order_id' => 'Select a purchase order. A direct bill already records its own stock and liability.']);
                }
                if (in_array($purchaseOrder->status, ['closed', 'cancelled', 'canceled', 'returned'], true)) {
                    throw ValidationException::withMessages(['purchase_order_id' => 'This purchase order is closed for receiving.']);
                }
                if (Schema::hasTable('transactions') && Transaction::withoutGlobalScopes()->whereNull('deleted_at')->where('company_id', $companyId)
                    ->where('related_type', Purchase::class)->where('related_id', $purchaseOrder->id)
                    ->where('transaction_type', Transaction::TYPE_PURCHASE)->exists()) {
                    throw ValidationException::withMessages(['purchase_order_id' => 'This order already has a purchase journal. Review its postings in General Ledger before receiving it to avoid counting inventory and payables twice.']);
                }
            }

            $grn = GoodsReceivedNote::create([
                'company_id'        => $companyId,
                'branch_id'         => $grnBranchId,
                'stock_branch_id'   => (string) $branchId,
                'grn_number'        => $this->nextGrnNumber(),
                'supplier_id'       => $supplier->id,
                'purchase_order_id' => $data['purchase_order_id'] ?? null,
                'received_date'     => $data['received_date'],
                'status'            => 'received',
                'notes'             => $data['notes'] ?? null,
                'received_by'       => Schema::hasColumn('goods_received_notes', 'received_by') ? Auth::id() : null,
                'received_by_name'  => Schema::hasColumn('goods_received_notes', 'received_by_name') ? (Auth::user()->name ?? null) : null,
                'created_by'        => Auth::id(),
            ]);

            $products = Product::query()
                ->tap(fn ($query) => $this->applyTenantBranchScope($query, 'products'))
                ->when(Schema::hasTable('units'), fn ($query) => $query->with('purchaseUnit'))
                ->whereKey(array_column($data['items'], 'product_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($data['items'] as $item) {
                $product = $products->get($item['product_id']);
                abort_unless($product, 404);
                $orderedQuantity = (float) ($item['ordered_quantity'] ?? 0);
                $receivedQuantity = (float) $item['received_quantity'];
                $stockQuantity = $product->purchaseQuantityToBase($receivedQuantity);
                $purchaseItem = null;

                if ($purchaseOrder) {
                    $purchaseItemId = (int) ($item['purchase_item_id'] ?? 0);
                    $purchaseItem = $purchaseItemId > 0
                        ? $purchaseOrder->items->firstWhere('id', $purchaseItemId)
                        : $purchaseOrder->items->firstWhere('product_id', $product->id);

                    if (!$purchaseItem || (int) $purchaseItem->product_id !== (int) $product->id) {
                        throw new \RuntimeException("{$product->name} is not on the selected purchase order.");
                    }

                    $orderedQuantity = (float) ($purchaseItem->qty ?? 0);
                    $alreadyReceived = Schema::hasColumn('purchase_items', 'received_qty')
                        ? (float) ($purchaseItem->received_qty ?? 0)
                        : 0;
                    $remaining = max(0, $orderedQuantity - $alreadyReceived);

                    if ($receivedQuantity > $remaining) {
                        throw new \RuntimeException("Received quantity for {$product->name} exceeds the outstanding purchase order quantity.");
                    }

                    if (Schema::hasColumn('purchase_items', 'received_qty')) {
                        $purchaseItem->received_qty = round($alreadyReceived + $receivedQuantity, 4);
                        $purchaseItem->save();
                    }
                }

                $unitCost = (float) ($item['unit_cost'] ?? $purchaseItem?->unit_price ?? 0);
                $grn->items()->create([
                    'product_id'          => $product->id,
                    'purchase_item_id'    => $purchaseItem?->id,
                    'stock_units'         => $stockQuantity,
                    'product_name'        => $item['product_name'] ?: $product->name,
                    'unit'                => Schema::hasColumn('grn_items', 'unit') ? ($product->unit_type ?? null) : null,
                    'ordered_quantity'    => $orderedQuantity,
                    'received_quantity'   => $receivedQuantity,
                    'accepted_quantity'   => Schema::hasColumn('grn_items', 'accepted_quantity') ? $receivedQuantity : null,
                    'rejected_quantity'   => 0,
                    'unit_cost'           => $unitCost,
                    'lot_number'          => $item['lot_number'] ?? null,
                    'serial_numbers'      => $item['serial_number'] ?? null,
                    'expiry_date'         => $item['expiry_date'] ?? null,
                    'total_cost'          => round($receivedQuantity * $unitCost, 2),
                ]);

                if (isset($item['unit_cost']) || $unitCost > 0) {
                    ReceivingPurchaseCost::apply(
                        $product,
                        $unitCost,
                        $stockQuantity / $receivedQuantity,
                        $product->purchaseUnit?->symbol ?? '',
                        $stockQuantity,
                        (float) ($product->stock ?? $product->stock_quantity ?? 0)
                    );
                }

                $product->inventoryMovementBranch = ['id' => $branchId, 'name' => session('active_branch_name')];
                if (Schema::hasColumn('products', 'stock')) {
                    Product::setInventoryContext("Goods received {$grn->grn_number}");
                    $product->increment('stock', $stockQuantity);
                }
                if (Schema::hasColumn('products', 'stock_quantity')) {
                    $product->increment('stock_quantity', $stockQuantity);
                }

                $this->branchInventory->adjustBranchStock(
                    $product,
                    $stockQuantity,
                    [
                        'id' => $branchId,
                        'name' => session('active_branch_name'),
                    ],
                    (int) ($product->company_id ?? $companyId)
                );
                ReceivingSellingPrice::apply($product, $item['sales_price'] ?? null);
            }

            LedgerService::postGoodsReceipt($grn, $branchId === null ? null : (string) $branchId, session('active_branch_name'));
            if ($purchaseOrder) {
                $hasOutstanding = $purchaseOrder->items->contains(function ($item) {
                    $ordered = (float) ($item->qty ?? 0);
                    $received = Schema::hasColumn('purchase_items', 'received_qty')
                        ? (float) ($item->received_qty ?? 0)
                        : 0;

                    return $ordered - $received > 0.0001;
                });

                $purchaseOrder->status = $hasOutstanding ? 'partially_received' : 'received';
                $purchaseOrder->save();
            }
        });

        return redirect()->route('grn.index')
            ->with('success', 'Goods Received Note created.');
    }

    public function show(GoodsReceivedNote $goodsReceivedNote)
    {
        $this->authorizeGrnAccess($goodsReceivedNote);
        $goodsReceivedNote->load(['supplier', 'purchaseOrder', 'createdBy', 'items.product']);
        $grn = $goodsReceivedNote;
        return view('grn.show', compact('grn'));
    }

    public function destroy(GoodsReceivedNote $goodsReceivedNote)
    {
        $this->authorizeGrnAccess($goodsReceivedNote);
        DB::transaction(function () use ($goodsReceivedNote) {
            $grn = GoodsReceivedNote::query()->lockForUpdate()->findOrFail($goodsReceivedNote->id);
            $this->authorizeGrnAccess($grn);
            $companyId = (int) $grn->company_id;

            foreach ([LandedCost::class => 'landed costs', ProductLot::class => 'product lots', SerialNumber::class => 'serial numbers'] as $model => $label) {
                if ($model::withoutGlobalScope('tenant')->where('company_id', $companyId)->where('grn_id', $grn->id)->exists()) {
                    throw ValidationException::withMessages(['grn' => "This receipt is linked to {$label}. Remove those links before deleting it."]);
                }
            }

            $posted = in_array($grn->status, ['received', 'accepted', 'partially_received', 'posted', 'complete', 'completed', 'partial'], true);
            $items = $grn->items->filter(fn ($line) => $line->stock_units !== null || $posted);
            if ($items->isNotEmpty()) {
                $this->reverseReceipt($grn, $items);
            }

            LedgerService::reverseGoodsReceipt($grn);
            $grn->delete();
        }, 3);

        return redirect()->route('grn.index')->with('success', 'Goods Received Note deleted.');
    }

    private function reverseReceipt(GoodsReceivedNote $grn, Collection $items): void
    {
        $companyId = (int) $grn->company_id;
        $purchaseOrder = null;
        if ($grn->purchase_order_id) {
            $purchaseOrder = Purchase::withoutGlobalScope('tenant')->where('company_id', $companyId)
                ->with(['items' => fn ($query) => $query->withoutGlobalScope('tenant')
                    ->where(fn ($query) => $query->where('company_id', $companyId)->orWhereNull('company_id'))])
                ->lockForUpdate()->find($grn->purchase_order_id);
        }

        if ($purchaseOrder && ((float) $purchaseOrder->paid_amount > 0
            || (Schema::hasTable('supplier_payments') && $purchaseOrder->supplierPayments()->exists()))) {
            throw ValidationException::withMessages(['grn' => 'Reverse the linked supplier payments before reversing this receipt.']);
        }

        $products = Product::withoutGlobalScope('company_id')->where('company_id', $companyId)
            ->whereKey($items->pluck('product_id')->filter()->unique()->all())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $branchStocks = ProductBranchStock::withoutGlobalScope('tenant')
            ->whereIn('product_id', $products->keys())
            ->where(fn ($query) => $query->where('company_id', $companyId)->orWhereNull('company_id'));
        $branchId = $grn->stock_branch_id ?? $grn->branch_id ?? $purchaseOrder?->branch_id;
        if ($branchId === null) {
            // Older receipts could not record a nonnumeric branch ID.
            $branches = (clone $branchStocks)->distinct()->pluck('branch_id');
            if ($branches->count() > 1) {
                throw ValidationException::withMessages(['grn' => 'The original receiving branch cannot be determined for this receipt.']);
            }
            $branchId = $branches->first();
        }
        $activeBranchId = $this->scopeContext()['branch_id'];
        abort_if(filled($branchId) && $activeBranchId !== '' && (string) $branchId !== $activeBranchId, 403);
        $receivingStocks = filled($branchId)
            ? $branchStocks->where('branch_id', $branchId)->orderBy('id')->lockForUpdate()->get()->keyBy('product_id')
            : collect();

        $orphanWithoutJournal = $grn->purchase_order_id && !$purchaseOrder
            && (!Schema::hasTable('transactions') || !Transaction::withoutGlobalScopes()->whereNull('deleted_at')
                ->where('company_id', $companyId)->where('related_type', GoodsReceivedNote::class)
                ->where('related_id', $grn->id)->exists());

        foreach ($items as $line) {
            $product = $products->get($line->product_id);
            if (!$product && $orphanWithoutJournal && $line->product_id && !Product::withoutGlobalScopes()->whereKey($line->product_id)->exists()) {
                continue;
            }
            if (!$product) {
                throw ValidationException::withMessages(['grn' => "The product {$line->product_name} could not be found."]);
            }

            $receivedQuantity = (float) $line->received_quantity;
            $stockUnits = (float) ($line->stock_units ?? $product->purchaseQuantityToBase($receivedQuantity));
            if ($purchaseOrder) {
                $candidates = $purchaseOrder->items->where('product_id', $product->id);
                if (!$line->purchase_item_id && $candidates->count() > 1) {
                    $candidates = $candidates->where('qty', (float) $line->ordered_quantity);
                }
                $purchaseItem = $line->purchase_item_id
                    ? $candidates->firstWhere('id', $line->purchase_item_id)
                    : ($candidates->count() === 1 ? $candidates->first() : null);
                if (!$purchaseItem || round((float) $purchaseItem->received_qty - $receivedQuantity, 4) < 0) {
                    throw ValidationException::withMessages(['grn' => "The received quantity for {$product->name} no longer matches the purchase order."]);
                }
                $purchaseItem->received_qty = round((float) $purchaseItem->received_qty - $receivedQuantity, 4);
                $purchaseItem->save();
            }

            $remaining = round((float) ($product->stock ?? $product->stock_quantity) - $stockUnits, 6);
            if ($remaining < 0) {
                throw ValidationException::withMessages(['grn' => "There is not enough stock to reverse this receipt for {$product->name}."]);
            }
            $branchStock = $receivingStocks->get($product->id);
            if (filled($branchId) && round($stockUnits, 2) > 0) {
                $branchRemaining = round((float) ($branchStock?->quantity ?? 0) - round($stockUnits, 2), 2);
                if ($branchRemaining < 0) {
                    throw ValidationException::withMessages(['grn' => "There is not enough stock in the receiving branch to reverse {$product->name}."]);
                }
                $branchStock->update(['quantity' => $branchRemaining]);
            }
            if ($stockUnits > 0) {
                $product->inventoryMovementBranch = ['id' => $branchId, 'name' => $branchStock?->branch_name];
                Product::setInventoryContext("Reversed goods receipt {$grn->grn_number}");
                $product->update(['stock' => $remaining, 'stock_quantity' => $remaining]);
            }
        }

        if ($purchaseOrder && !in_array($purchaseOrder->status, ['paid', 'partial', 'closed', 'cancelled', 'canceled', 'returned'], true)) {
            $hasReceived = $purchaseOrder->items->contains(fn ($item) => (float) $item->received_qty > 0);
            $hasOutstanding = $purchaseOrder->items->contains(fn ($item) => $item->qty - (float) $item->received_qty > 0.0001);
            $purchaseOrder->status = !$hasReceived ? 'pending' : ($hasOutstanding ? 'partially_received' : 'received');
            $purchaseOrder->save();
        }
    }

    private function nextGrnNumber(): string
    {
        // grn_number has a global unique index, so the sequence must be checked globally
        // even though the records themselves remain tenant/branch scoped.
        $globalGrns = GoodsReceivedNote::withoutGlobalScope('tenant')->withTrashed();
        $next = (clone $globalGrns)->count() + 1;

        do {
            $grnNumber = 'GRN-' . str_pad($next, 5, '0', STR_PAD_LEFT);
            $next++;
        } while ((clone $globalGrns)->where('grn_number', $grnNumber)->exists());

        return $grnNumber;
    }

    private function authorizeGrnAccess(GoodsReceivedNote $grn): void
    {
        $scope = $this->scopeContext();

        abort_unless($scope['company_id'] > 0 && (int) $grn->company_id === $scope['company_id'], 403);

        if ($grn->stock_branch_id !== null && $scope['branch_id'] !== '') {
            abort_unless($grn->stock_branch_id === $scope['branch_id'], 403);
        } elseif (Schema::hasColumn('goods_received_notes', 'branch_id')) {
            $persistableBranchId = $this->persistableGrnBranchId($scope['branch_id'] ?? '');
            if ($persistableBranchId !== null) {
                abort_unless((string) $grn->branch_id === (string) $persistableBranchId, 403);
            }
        }
    }
}
