<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Models\Vendor;
use App\Models\Supplier;
use App\Models\Product;
use App\Models\ProductBranchStock;
use App\Models\TaxCode;
use App\Models\Bank;
use App\Models\PurchaseItem;
use App\Models\SupplierPayment;
use App\Models\PurchaseReturn;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Models\Setting;
use Illuminate\Support\Str;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\PurchaseExport;
use App\Models\Transaction;
use App\Support\BranchInventoryService;
use App\Support\LedgerService;
use App\Support\PurchaseSignature;
use App\Support\ReceivingPurchaseCost;
use App\Support\ReceivingSellingPrice;
use App\Models\Transaction as LedgerTransaction;
use Illuminate\Database\Eloquent\Builder;
// -----------------------------

class PurchaseController extends Controller
{
public function applyTenantScope($query, string $table)
    {
        $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $userId = (int) (auth()->id() ?? 0);

        if ($companyId > 0 && Schema::hasColumn($table, 'company_id')) {
            $query->where("{$table}.company_id", $companyId);
        } elseif ($userId > 0 && Schema::hasColumn($table, 'user_id')) {
            $query->where("{$table}.user_id", $userId);
        }

        return $query;
    }

public function __construct(private readonly BranchInventoryService $branchInventory)
    {
    }

public function getActiveBranchContext(bool $forBrowsing = false): array
    {
        if ($forBrowsing && strtolower(trim((string) session('active_branch_scope'))) === 'all') {
            return ['id' => null, 'name' => null];
        }

        $branchId = session('active_branch_id') ? (string) session('active_branch_id') : null;
        $branchName = session('active_branch_name') ? (string) session('active_branch_name') : null;

        if (!$branchId && !$branchName && Schema::hasTable('settings')) {
            $branch = app(\App\Support\ActiveBranchResolver::class)->resolvePostingBranch((int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0));
            $branchId = $branch['id'] ?? null;
            $branchName = $branch['name'] ?? null;
        }

        return [
            'id' => $branchId,
            'name' => $branchName,
        ];
    }

private function applyBranchScope($query, string $table = 'purchases', ?array $activeBranch = null)
    {
        $activeBranch ??= $this->getActiveBranchContext();

        $branchId = trim((string) ($activeBranch['id'] ?? ''));
        $branchName = trim((string) ($activeBranch['name'] ?? ''));

        if ($branchId === '' && $branchName === '') {
            return $query;
        }

        return $query->where(function ($sub) use ($table, $branchId, $branchName) {
            if ($branchId !== '' && Schema::hasColumn($table, 'branch_id')) {
                $sub->where("{$table}.branch_id", $branchId);
            }
            if ($branchName !== '' && Schema::hasColumn($table, 'branch_name')) {
                $sub->orWhere("{$table}.branch_name", $branchName);
            }
        });
    }

    private function excludeSyntheticStockReceipts(Builder $query): Builder
    {
        return $query->where(function (Builder $query) {
            $query->whereNull('purchases.purchase_no')
                ->orWhere(function (Builder $query) {
                    $query->where('purchases.purchase_no', 'not like', 'AUTO-STK-%')
                        ->where('purchases.purchase_no', 'not like', 'HIST-INV-%');
                });
        });
    }

    private function findScopedPurchase(int|string $purchaseId, array $with = [])
    {
        $baseQuery = Purchase::query()->with($with);
        $this->applyTenantScope($baseQuery, 'purchases');
        $this->applyPurchaseOwnerPermissionScope($baseQuery);

        $branchQuery = clone $baseQuery;
        $this->applyBranchScope($branchQuery, 'purchases');
        $purchase = $branchQuery->find($purchaseId);

        return $purchase ?: $baseQuery->find($purchaseId);
    }

    private function applyPurchaseOwnerPermissionScope($query): void
    {
        $user = auth()->user();
        if (!$user || !Schema::hasColumn('purchases', 'user_id')) {
            return;
        }

        $canViewAll = $user->isSuperAdmin()
            || ($user->permissions_override === null && ($user->hasRole('administrator') || $user->hasRole('admin')))
            || $user->hasPermissionTo('purchases.purchases.view_all')
            || $user->hasPermissionTo('purchases.purchases.view');

        if (!$canViewAll && $user->hasPermissionTo('purchases.purchases.view_own')) {
            $query->where('purchases.user_id', $user->id);
        }
    }

    private function productUnitChoices(Product $product): array
    {
        $choices = collect();
        $baseCost = (float) ($product->purchase_price ?? 0);
        if ($baseCost <= 0) {
            $baseCost = (float) ($product->cost_price ?? 0);
        }

        if ($product->relationLoaded('activeProductUnits')) {
            $choices = $product->activeProductUnits
                ->map(function ($unit) use ($product, $baseCost) {
                    $symbol = (string) ($unit->unit_symbol ?: $unit->unit_name);
                    $factor = max(1, (float) $unit->conversion_factor);
                    if ($factor <= 1 && in_array(strtolower($symbol), ['carton', 'ctn'], true)) {
                        $factor = max(1, $product->unitsPerCarton());
                    }
                    return [
                        'name' => (string) ($unit->unit_name ?: $unit->unit_symbol),
                        'symbol' => $symbol,
                        'conversion_factor' => $factor,
                        'purchase_price' => $factor <= 1 ? $baseCost : ($unit->purchase_price ?? round($baseCost * $factor, 2)),
                        'selling_price' => $unit->selling_price,
                        'is_purchase_unit' => (bool) $unit->is_purchase_unit,
                        'is_default_sales_unit' => (bool) $unit->is_default_sales_unit,
                    ];
                });
        }

        if ($choices->isEmpty()) {
            $baseUnit = $product->stockUnitSymbol();
            $choices->push([
                'name' => $baseUnit,
                'symbol' => $baseUnit,
                'conversion_factor' => 1,
                'purchase_price' => $baseCost,
                'selling_price' => $product->price ?? 0,
                'is_purchase_unit' => empty($product->purchase_unit_id),
                'is_default_sales_unit' => true,
            ]);

            $legacyUnits = [
                'roll' => $product->unitsPerRoll(),
                'carton' => $product->unitsPerCarton(),
            ];

            foreach ($legacyUnits as $unitName => $factor) {
                if ($factor > 1) {
                    $choices->push([
                        'name' => $unitName,
                        'symbol' => $unitName === 'carton' ? 'ctn' : $unitName,
                        'conversion_factor' => $factor,
                        'purchase_price' => round($baseCost * $factor, 2),
                        'selling_price' => $product->price ? round((float) $product->price * $factor, 2) : null,
                        'is_purchase_unit' => $product->unit_type === $unitName,
                        'is_default_sales_unit' => $product->unit_type === $unitName,
                    ]);
                }
            }
        }

        return $choices
            ->unique(fn ($unit) => strtolower($unit['name'] ?: $unit['symbol']))
            ->values()
            ->all();
    }

    private function preparePurchaseProducts($products)
    {
        return $products->map(function (Product $product) {
            $unitChoices = $this->productUnitChoices($product);
            $purchaseUnit = collect($unitChoices)->firstWhere('is_purchase_unit', true)
                ?: collect($unitChoices)->first();
            $product->setAttribute('available_units', $unitChoices);
            $product->setAttribute('purchase_rate', (float) ($purchaseUnit['purchase_price'] ?? 0));
            $product->setAttribute('purchase_unit_label', $purchaseUnit['name']
                ?? $purchaseUnit['symbol']
                ?? $product->purchaseUnit?->symbol
                ?? $product->baseUnit?->symbol
                ?? $product->base_unit_name
                ?? $product->unit_type
                ?? 'pcs');
            $product->setAttribute('sales_price_unit', $product->stockUnitSymbol());

            return $product;
        });
    }

    private function resolvePurchaseLineUnit(Product $product, array $item): array
    {
        $requestedUnit = trim((string) ($item['unit'] ?? ''));
        if ($requestedUnit === '') {
            $requestedUnit = $product->purchaseUnit?->symbol
                ?? $product->baseUnit?->symbol
                ?? $product->unit?->symbol
                ?? $product->base_unit_name
                ?? $product->unit_type
                ?? 'pcs';
        }

        $conversion = method_exists($product, 'resolveUnitConversion')
            ? $product->resolveUnitConversion($requestedUnit)
            : ['unit_name' => $requestedUnit, 'conversion_factor' => 1];

        $factor = max(1, (float) ($conversion['conversion_factor'] ?? 1));
        $quantity = max(0, (float) ($item['quantity'] ?? $item['qty'] ?? 0));

        return [
            'unit' => (string) (($conversion['unit_name'] ?? null) ?: $requestedUnit),
            'conversion_factor' => $factor,
            'stock_units' => round($quantity * $factor, 6),
        ];
    }

    private function purchaseItemStockUnits(PurchaseItem $item): float
    {
        if (Schema::hasColumn('purchase_items', 'stock_units') && (float) ($item->stock_units ?? 0) > 0) {
            return round((float) $item->stock_units, 6);
        }

        $qty = (float) ($item->qty ?? $item->quantity ?? 0);
        $factor = (float) ($item->conversion_factor ?? 0);

        return round($qty * max(1, $factor ?: 1), 6);
    }

    private function purchaseInventoryLineSignatures(iterable $items, bool $stored): array
    {
        $signatures = [];

        foreach ($items as $item) {
            if ($stored) {
                $quantity = (float) ($item->qty ?? $item->quantity ?? 0);
                $stockUnits = $this->purchaseItemStockUnits($item);
                $rate = (float) ($item->unit_price ?? $item->rate ?? 0);
                $discount = (float) ($item->unit_discount ?? $item->discount ?? 0);
                $productId = (int) $item->product_id;
                $taxId = (string) ($item->tax_id ?? '');
            } else {
                $product = Product::query()->with(['unit', 'baseUnit', 'purchaseUnit'])
                    ->findOrFail((int) ($item['product_id'] ?? 0));
                $lineUnit = $this->resolvePurchaseLineUnit($product, $item);
                $quantity = (float) ($item['quantity'] ?? $item['qty'] ?? 0);
                $stockUnits = (float) $lineUnit['stock_units'];
                $rate = (float) ($item['rate'] ?? 0);
                $discount = $this->purchaseUnitDiscount($item);
                $productId = (int) $product->id;
                $taxId = (string) ($item['tax_id'] ?? '');
            }

            $signatures[] = implode('|', [
                $productId,
                number_format($stockUnits, 6, '.', ''),
                number_format(round($quantity * ($rate - $discount), 2), 2, '.', ''),
                $taxId,
            ]);
        }

        sort($signatures, SORT_STRING);

        return $signatures;
    }

    /** Product rows must be locked by the caller and changed inside the purchase transaction. */
    private function applyPurchaseStockChange(Product $product, float $delta, array $branch): void
    {
        $currentStock = (float) ($product->stock ?? $product->stock_quantity ?? 0);
        $nextStock = round($currentStock + $delta, 6);
        if ($nextStock < 0) {
            throw new \RuntimeException("This change would leave negative stock for {$product->name}.");
        }

        $companyId = (int) ($product->company_id ?: session('current_tenant_id') ?: auth()->user()?->company_id);
        $branchStock = null;
        $branchQuantity = null;
        if (!empty($branch['id']) && Schema::hasTable('product_branch_stocks')) {
            // Explicit tenant scope allows checking whether other branches already own stock.
            $branchRows = ProductBranchStock::withoutGlobalScope('tenant')
                ->where('product_id', $product->id)
                ->where(fn ($query) => $query->where('company_id', $companyId)->orWhereNull('company_id'));
            $branchStock = (clone $branchRows)->where('branch_id', (string) $branch['id'])->lockForUpdate()->first();
            $openingQuantity = $branchStock
                ? (float) $branchStock->quantity
                : ((clone $branchRows)->exists() ? 0.0 : $currentStock);
            $branchQuantity = round($openingQuantity + $delta, 6);
            if ($branchQuantity < 0) {
                throw new \RuntimeException("This change would leave negative stock for {$product->name} in the receiving branch.");
            }
        }

        // Save one canonical total to both fields, including legacy rows whose fields drifted apart.
        $product->stock = $nextStock;
        if (Schema::hasColumn('products', 'stock_quantity')) {
            $product->stock_quantity = $nextStock;
        }
        Product::setInventoryContext($delta >= 0 ? 'Purchase' : 'Purchase Return');
        $product->save();
        if ($branchQuantity !== null) {
            $branchStock ??= new ProductBranchStock(['product_id' => $product->id, 'branch_id' => (string) $branch['id']]);
            $branchStock->fill(['company_id' => $companyId, 'branch_name' => $branch['name'] ?? null, 'quantity' => $branchQuantity]);
            $branchStock->save();
        }
    }

    public function index()
    {
        $activeBranch = $this->getActiveBranchContext(forBrowsing: true);
        // 1. Fetch Purchases (using 'vendor' or 'supplier' based on your model relation)
        $purchaseQuery = Purchase::with(['supplier', 'items.product']);
        if (app(\App\Support\SchemaColumnCache::class)->hasTable('supplier_payments')) {
            $purchaseQuery->with('supplierPayments');
        }
        $this->applyTenantScope($purchaseQuery, 'purchases');
        $this->applyBranchScope($purchaseQuery, 'purchases', $activeBranch);
        $this->applyPurchaseOwnerPermissionScope($purchaseQuery);
        $this->excludeSyntheticStockReceipts($purchaseQuery);
        $purchases = $purchaseQuery->orderBy('created_at', 'desc')->paginate(\App\Support\PageSize::resolve())->withQueryString();
        $purchases->getCollection()->transform(function (Purchase $purchase) {
            $normalizedTotalAmount = abs((float) ($purchase->total_amount ?? 0));
            $paidAmount = $this->resolvePurchasePaidAmount($purchase);
            $purchase->setAttribute('resolved_total_amount', $normalizedTotalAmount);
            $purchase->setAttribute('paid_amount', $paidAmount);
            $purchase->setAttribute('balance_amount', max(0, $normalizedTotalAmount - $paidAmount));
            $purchase->setAttribute('status', $this->resolvePurchaseStatus($purchase, $paidAmount));

            return $purchase;
        });

        // 2. Fetch Products (CRITICAL: This fixes the "Product data not loaded" error)
        $productQuery = Product::with('category')->latest();
        $this->applyTenantScope($productQuery, 'products');
        if (!empty($activeBranch['id']) && Schema::hasTable('product_branch_stocks')) {
            $productQuery->whereHas('branchStocks', fn ($q) => $q->where('branch_id', $activeBranch['id']));
        } else {
            $this->applyBranchScope($productQuery, 'products', $activeBranch);
        }
        $products = $productQuery->paginate(\App\Support\PageSize::resolve())->withQueryString();
            
        // 3. Pass BOTH variables to the view
        return view('Purchases.purchases', compact('purchases', 'products', 'activeBranch'));
    }

    /**
     * Specific Report Method
     */
    public function purchaseReport(Request $request)
    {
        $activeBranch = $this->getActiveBranchContext(forBrowsing: true);
        $search = $request->input('search');

        $productQuery = Product::with('category');
        $this->applyTenantScope($productQuery, 'products');
        if (!empty($activeBranch['id']) && Schema::hasTable('product_branch_stocks')) {
            $productQuery->whereHas('branchStocks', fn ($q) => $q->where('branch_id', $activeBranch['id']));
        } else {
            $this->applyBranchScope($productQuery, 'products', $activeBranch);
        }
        $products = $productQuery
            ->when($search, function ($query) use ($search) {
                return $query->where('name', 'like', "%{$search}%")
                             ->orWhere('sku', 'like', "%{$search}%");
            })
            ->latest()
            ->paginate(\App\Support\PageSize::resolve())->withQueryString();

        $purchaseQuery = Purchase::with(['supplier', 'items.product']);
        if (app(\App\Support\SchemaColumnCache::class)->hasTable('supplier_payments')) {
            $purchaseQuery->with('supplierPayments');
        }
        $this->applyTenantScope($purchaseQuery, 'purchases');
        $this->applyBranchScope($purchaseQuery, 'purchases', $activeBranch);
        $this->applyPurchaseOwnerPermissionScope($purchaseQuery);
        $this->excludeSyntheticStockReceipts($purchaseQuery);
        $purchaseDateColumn = Schema::hasColumn('purchases', 'purchase_date')
            ? DB::raw('COALESCE(purchases.purchase_date, purchases.created_at)')
            : 'purchases.created_at';
        if ($request->filled('date_from')) {
            $purchaseQuery->whereDate($purchaseDateColumn, '>=', $request->input('date_from'));
        }
        if ($request->filled('date_to')) {
            $purchaseQuery->whereDate($purchaseDateColumn, '<=', $request->input('date_to'));
        }
        $purchases = $purchaseQuery->latest()->paginate(\App\Support\PageSize::resolve())->withQueryString();
        $purchases->getCollection()->transform(function (Purchase $purchase) {
            $normalizedTotalAmount = abs((float) ($purchase->total_amount ?? 0));
            $paidAmount = $this->resolvePurchasePaidAmount($purchase);
            $purchase->setAttribute('resolved_total_amount', $normalizedTotalAmount);
            $purchase->setAttribute('paid_amount', $paidAmount);
            $purchase->setAttribute('balance_amount', max(0, $normalizedTotalAmount - $paidAmount));
            $purchase->setAttribute('status', $this->resolvePurchaseStatus($purchase, $paidAmount));

            return $purchase;
        });

        return view('Purchases.purchases', [
            'products'  => $products,
            'purchases' => $purchases,
            'search'    => $search,
            'dateFrom' => $request->input('date_from'),
            'dateTo' => $request->input('date_to'),
            'page'      => 'products',
            'activeBranch' => $activeBranch,
        ]);
    }

    /**
     * Show the form for creating a new purchase.
     */
    public function create()
    {
        $activeBranch = $this->getActiveBranchContext();
        $vendorsQuery = Vendor::orderBy('name');
        $this->applyTenantScope($vendorsQuery, 'vendors');
        $this->applyBranchScope($vendorsQuery, 'vendors');
        $vendors = $vendorsQuery->get();
        $suppliers = collect();
        if (Schema::hasTable('suppliers')) {
            $suppliersQuery = Supplier::orderBy('name');
            $this->applyTenantScope($suppliersQuery, 'suppliers');
            $this->applyBranchScope($suppliersQuery, 'suppliers');
            $suppliers = $suppliersQuery->get();
        }
        $productsQuery = Product::orderBy('name');
        $this->applyTenantScope($productsQuery, 'products');
        if (!empty($activeBranch['id']) && Schema::hasTable('product_branch_stocks')) {
            $productsQuery->whereHas('branchStocks', fn ($q) => $q->where('branch_id', $activeBranch['id']));
        } else {
            $this->applyBranchScope($productsQuery, 'products');
        }
        if (Schema::hasTable('units')) {
            $productsQuery->with(['unit', 'baseUnit', 'purchaseUnit']);
        }
        if (Schema::hasTable('product_units')) {
            $productsQuery->with('activeProductUnits');
        }

        $products = $this->preparePurchaseProducts($productsQuery->get());
        $taxOptions = collect();
        if (class_exists(TaxCode::class) && Schema::hasTable('tax_codes')) {
            $orderColumn = Schema::hasColumn('tax_codes', 'name')
                ? 'name'
                : (Schema::hasColumn('tax_codes', 'description') ? 'description' : 'code');
            $taxQuery = TaxCode::query();
            if (Schema::hasColumn('tax_codes', 'is_active')) {
                $taxQuery->where('is_active', true);
            }
            $taxOptions = $taxQuery->orderBy($orderColumn)->get();
        }
        $banksQuery = Bank::orderBy('name');
        $this->applyTenantScope($banksQuery, 'banks');
        $this->applyBranchScope($banksQuery, 'banks');
        $banks = $banksQuery->get();
        
        // Generate a unique purchase ID
        $purchaseId = 'PUR-' . date('Ymd') . '-' . strtoupper(Str::random(6));
        $referenceNo = 'REF-' . date('ymd') . '-' . strtoupper(Str::random(4));
        $invoiceSerialNo = 'INV-' . date('ymd') . '-' . strtoupper(Str::random(4));
        
        return view('Purchases.add-purchases', compact(
            'vendors',
            'suppliers',
            'products',
            'taxOptions',
            'banks',
            'purchaseId',
            'referenceNo',
            'invoiceSerialNo',
            'activeBranch'
        ));
    }

    /**
     * Store a newly created purchase in storage.
     */
    public function store(Request $request)
    {
        $activeBranch = $this->getActiveBranchContext();
        $request->merge([
            'round_off' => $request->boolean('round_off'),
        ]);
        $filteredProducts = collect($request->input('products', []))
            ->filter(function ($item) {
                return filled($item['product_id'] ?? null);
            })
            ->values()
            ->all();

        $request->merge(['products' => $filteredProducts]);

        // Validate the request (schema-safe)
        $validated = $request->validate([
            'purchase_id' => 'nullable|string|max:50',
            'purchase_no' => 'nullable|string|max:50',
            'vendor_id' => 'nullable|exists:vendors,id',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'purchase_date' => 'nullable|date',
            'due_date' => 'nullable|date|after_or_equal:purchase_date',
            'reference_no' => 'nullable|string|max:50',
            'invoice_serial_no' => 'nullable|string|max:50',
            'products' => 'required|array|min:1',
            'products.*.product_id' => 'required|exists:products,id',
            'products.*.quantity' => 'required|numeric|min:0.01',
            'products.*.rate' => 'required|numeric|min:0',
            'products.*.sales_price' => ReceivingSellingPrice::RULE,
            'products.*.unit' => 'nullable|string|max:80',
            'products.*.discount' => 'nullable|numeric|min:0',
            'products.*.tax_id' => 'nullable|exists:tax_codes,id',
            'discount_type' => 'in:percentage,fixed',
            'discount_value' => 'nullable|numeric|min:0',
            'tax_id' => 'nullable|exists:tax_codes,id',
            'bank_id' => 'nullable|exists:banks,id',
            'notes' => 'nullable|string|max:500',
            'terms_conditions' => 'nullable|string',
            'round_off' => 'boolean',
            'signature_name' => 'nullable|string|max:100',
            'signature_image' => 'nullable|image|max:2048',
        ]);

        if (empty($validated['supplier_id']) && empty($validated['vendor_id'])) {
            return back()->withErrors([
                'supplier_id' => 'Please select a supplier before saving this purchase.',
            ])->withInput();
        }

        ReceivingSellingPrice::authorize($validated['products'], $request->user());

        $totals = $this->calculateTotals($request);

        DB::beginTransaction();
        
        try {
            $signature = PurchaseSignature::resolve($request);

            // Calculate totals
            $totals = $this->calculateTotals($request);
            
            // Create purchase using actual purchases schema
            $purchaseNo = $validated['purchase_no']
                ?? $validated['purchase_id']
                ?? ('PUR-' . now()->format('ymd') . '-' . strtoupper(Str::random(4)));

            if (Purchase::where('purchase_no', $purchaseNo)->exists()) {
                $purchaseNo = 'PUR-' . now()->format('ymdHis') . '-' . strtoupper(Str::random(3));
            }

            $purchasePayload = [
                'purchase_no' => $purchaseNo,
                'total_amount' => $totals['total_amount'],
                'tax_amount' => $totals['vat_amount'],
                'status' => 'received',
                'is_purchase_order' => false,
            ];

            if (Schema::hasColumn('purchases', 'branch_id')) {
                $purchasePayload['branch_id'] = $activeBranch['id'];
            }
            if (Schema::hasColumn('purchases', 'branch_name')) {
                $purchasePayload['branch_name'] = $activeBranch['name'];
            }

            if (Schema::hasColumn('purchases', 'supplier_id')) {
                $purchasePayload['supplier_id'] = $validated['supplier_id'] ?? $validated['vendor_id'] ?? null;
            }
            if (Schema::hasColumn('purchases', 'vendor_id')) {
                $purchasePayload['vendor_id'] = $validated['vendor_id'] ?? null;
            }
            if (Schema::hasColumn('purchases', 'company_id')) {
                $purchasePayload['company_id'] = session('current_tenant_id') ?? auth()->user()?->company_id;
            }
            if (Schema::hasColumn('purchases', 'user_id')) {
                $purchasePayload['user_id'] = auth()->id();
            }

            $purchase = Purchase::create(array_merge($purchasePayload, $signature));

            // Create purchase items
            foreach ($request->products as $item) {
                $unitDiscount = $this->purchaseUnitDiscount($item);
                $itemAmount = $item['quantity'] * ($item['rate'] - $unitDiscount);
                $product = Product::with(['unit', 'baseUnit', 'purchaseUnit'])->lockForUpdate()->findOrFail($item['product_id']);
                $quantity = (float) $item['quantity'];
                $lineUnit = $this->resolvePurchaseLineUnit($product, $item);
                $stockQuantity = $lineUnit['stock_units'];

                $itemPayload = [
                    'purchase_id' => $purchase->id,
                    'product_id' => $product->id,
                    'qty' => $quantity,
                    'unit_price' => (float) $item['rate'],
                    'unit_discount' => $unitDiscount,
                ];

                // Optional compatibility if extra columns exist in a different schema
                if (Schema::hasColumn('purchase_items', 'quantity')) {
                    $itemPayload['quantity'] = (float) $item['quantity'];
                }
                if (Schema::hasColumn('purchase_items', 'rate')) {
                    $itemPayload['rate'] = (float) $item['rate'];
                }
                if (Schema::hasColumn('purchase_items', 'discount')) {
                    $itemPayload['discount'] = (float) ($item['discount'] ?? 0);
                }
                if (Schema::hasColumn('purchase_items', 'tax_id')) {
                    $itemPayload['tax_id'] = $item['tax_id'] ?? null;
                }
                if (Schema::hasColumn('purchase_items', 'amount')) {
                    $itemPayload['amount'] = $itemAmount;
                }
                if (Schema::hasColumn('purchase_items', 'unit')) {
                    $itemPayload['unit'] = $lineUnit['unit'];
                }
                if (Schema::hasColumn('purchase_items', 'unit_type')) {
                    $itemPayload['unit_type'] = $lineUnit['unit'];
                }
                if (Schema::hasColumn('purchase_items', 'conversion_factor')) {
                    $itemPayload['conversion_factor'] = $lineUnit['conversion_factor'];
                }
                if (Schema::hasColumn('purchase_items', 'stock_units')) {
                    $itemPayload['stock_units'] = $stockQuantity;
                }
                if (Schema::hasColumn('purchase_items', 'line_total')) {
                    $itemPayload['line_total'] = $itemAmount;
                }
                if (Schema::hasColumn('purchase_items', 'company_id')) {
                    $itemPayload['company_id'] = $purchase->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id;
                }
                if (Schema::hasColumn('purchase_items', 'branch_id')) {
                    $itemPayload['branch_id'] = $purchase->branch_id ?? $activeBranch['id'];
                }
                if (Schema::hasColumn('purchase_items', 'branch_name')) {
                    $itemPayload['branch_name'] = $purchase->branch_name ?? $activeBranch['name'];
                }

                ReceivingPurchaseCost::apply(
                    $product,
                    (float) $item['rate'],
                    $lineUnit['conversion_factor'],
                    $lineUnit['unit'],
                    $stockQuantity,
                    (float) ($product->stock ?? $product->stock_quantity ?? 0)
                );
                ReceivingSellingPrice::apply($product, $item['sales_price'] ?? null);
                PurchaseItem::create($itemPayload);
                $this->applyPurchaseStockChange($product, $stockQuantity, $activeBranch);
            }

            LedgerService::postPurchase($purchase->fresh());

            DB::commit();
            
            return redirect()->route('purchases.show', $purchase->id)
                ->with('success', 'Purchase created successfully!');

        } catch (\Exception $e) {
            DB::rollBack();
            
            return back()->withInput()
                ->with('error', 'Failed to create purchase: ' . $e->getMessage());
        }
    }

    /**
     * Display the specified purchase.
 * Display the specified purchase detail.
 *
 * @param  int  $id
 * @return \Illuminate\View\View
 */
public function show($id)
{
    $purchase = $this->findScopedPurchase($id, ['vendor', 'supplier', 'bank', 'items.product', 'supplierPayments']);
    abort_if(!$purchase, 404);
    $activeBranch = $this->getActiveBranchContext();

    // Logic: Look for the vendor's specific logo first.
    // If the vendor doesn't have a logo, fall back to the site-wide logo.
    $vendorLogo = $purchase->vendor->logo ?? null;
    
    if (!$vendorLogo) {
        $logo = \App\Models\Setting::businessProfile()['site_logo'] ?: 'assets/img/logo.png';
    } else {
        $logo = $vendorLogo;
    }

    $banks = Schema::hasTable('banks')
        ? Bank::query()->orderBy('name')->get()
        : collect();

    $normalizedTotalAmount = abs((float) ($purchase->total_amount ?? 0));
    $paidAmount = $this->resolvePurchasePaidAmount($purchase);
    $purchase->setAttribute('resolved_total_amount', $normalizedTotalAmount);
    $purchase->setAttribute('paid_amount', $paidAmount);
    $purchase->setAttribute('balance_amount', max(0, $normalizedTotalAmount - $paidAmount));
    $purchase->setAttribute('status', $this->resolvePurchaseStatus($purchase, $paidAmount));

    return view('Purchases.purchase-details', [
        'purchase' => $purchase,
        'logo'     => $logo,
        'page'     => 'purchase-details',
        'activeBranch' => $activeBranch,
        'banks' => $banks,
    ]);
}


    /**
     * Generate PDF for a specific purchase
     */
    public function downloadPDF($id)
    {
        $purchaseQuery = Purchase::with(['vendor', 'bank', 'items.product']);
        $this->applyTenantScope($purchaseQuery, 'purchases');
        $this->applyBranchScope($purchaseQuery, 'purchases', $this->getActiveBranchContext(forBrowsing: true));
        $this->applyPurchaseOwnerPermissionScope($purchaseQuery);
        $purchase = $purchaseQuery->findOrFail($id);
        
        // Use the dynamic logo logic we built
        $vendorLogo = $purchase->vendor->logo ?? null;
        $logo = $vendorLogo ?: ((\App\Models\Setting::businessProfile()['site_logo'] ?? null) ?: 'assets/img/logo.png');

        // Load the view and pass the data
        $normalizedTotalAmount = abs((float) ($purchase->total_amount ?? 0));
        $paidAmount = $this->resolvePurchasePaidAmount($purchase);
        $purchase->setAttribute('resolved_total_amount', $normalizedTotalAmount);
        $purchase->setAttribute('paid_amount', $paidAmount);
        $purchase->setAttribute('balance_amount', max(0, $normalizedTotalAmount - $paidAmount));
        $purchase->setAttribute('status', $this->resolvePurchaseStatus($purchase, $paidAmount));

        $signatureImageUrl = PurchaseSignature::pdfImage($purchase->signature_image);
        $pdf = Pdf::loadView('Purchases.purchase-details', compact('purchase', 'logo', 'signatureImageUrl'));
        
        // Return the file for download
        return $pdf->download('Purchase_'.$purchase->purchase_no.'.pdf');
    }

    /**
     * Export Purchase to Excel
     */
    public function exportExcel($id)
    {
        $purchaseQuery = Purchase::query();
        $this->applyTenantScope($purchaseQuery, 'purchases');
        $this->applyBranchScope($purchaseQuery, 'purchases');
        $this->applyPurchaseOwnerPermissionScope($purchaseQuery);
        $purchaseQuery->findOrFail($id);

        return Excel::download(new PurchaseExport($id), 'Purchase_Export_'.time().'.xlsx');
    }


    /**
     * Show the form for editing the specified purchase.
     */
    public function edit($id)
    {
        $activeBranch = $this->getActiveBranchContext();
        $purchaseQuery = Purchase::with('items.product');
        $this->applyTenantScope($purchaseQuery, 'purchases');
        $this->applyBranchScope($purchaseQuery, 'purchases');
        $this->applyPurchaseOwnerPermissionScope($purchaseQuery);
        $purchase = $purchaseQuery->findOrFail($id);

        $vendorsQuery = Vendor::orderBy('name');
        $this->applyTenantScope($vendorsQuery, 'vendors');
        $vendors = $vendorsQuery->get();

        $suppliers = collect();
        if (Schema::hasTable('suppliers')) {
            $suppliersQuery = Supplier::orderBy('name');
            $this->applyTenantScope($suppliersQuery, 'suppliers');
            $this->applyBranchScope($suppliersQuery, 'suppliers');
            $suppliers = $suppliersQuery->get();
        }

        $productsQuery = Product::orderBy('name');
        $this->applyTenantScope($productsQuery, 'products');
        if (Schema::hasTable('units')) {
            $productsQuery->with(['unit', 'baseUnit', 'purchaseUnit']);
        }
        if (Schema::hasTable('product_units')) {
            $productsQuery->with('activeProductUnits');
        }
        $products = $this->preparePurchaseProducts($productsQuery->get());

        $taxOptions = collect();
        if (class_exists(TaxCode::class) && Schema::hasTable('tax_codes')) {
            $orderColumn = Schema::hasColumn('tax_codes', 'name')
                ? 'name'
                : (Schema::hasColumn('tax_codes', 'description') ? 'description' : 'code');
            $taxQuery = TaxCode::query();
            if (Schema::hasColumn('tax_codes', 'is_active')) {
                $taxQuery->where('is_active', true);
            }
            $taxOptions = $taxQuery->orderBy($orderColumn)->get();
        }

        $banksQuery = Bank::orderBy('name');
        $this->applyTenantScope($banksQuery, 'banks');
        $banks = $banksQuery->get();

        $purchaseId = $purchase->purchase_no ?? $purchase->id;
        $referenceNo = $purchase->reference_no ?? '';
        $invoiceSerialNo = $purchase->invoice_serial_no ?? '';

        return view('Purchases.add-purchases', compact(
            'purchase',
            'vendors',
            'suppliers',
            'products',
            'taxOptions',
            'banks',
            'purchaseId',
            'referenceNo',
            'invoiceSerialNo',
            'activeBranch'
        ));
    }

    /**
     * Update the specified purchase in storage.
     */
    public function update(Request $request, $id)
    {
        $activeBranch = $this->getActiveBranchContext();
        $request->merge([
            'round_off' => $request->boolean('round_off'),
        ]);
        $purchaseQuery = Purchase::query();
        $this->applyTenantScope($purchaseQuery, 'purchases');
        $this->applyBranchScope($purchaseQuery, 'purchases');
        $this->applyPurchaseOwnerPermissionScope($purchaseQuery);
        $purchase = $purchaseQuery->findOrFail($id);
        
        if ($purchase->is_purchase_order) {
            return back()->with('error', 'Use Purchase Orders to update this order.');
        }

        $validated = $request->validate([
            'vendor_id' => 'nullable|exists:vendors,id',
            'supplier_id' => 'nullable|integer',
            'purchase_date' => 'nullable|date',
            'due_date' => 'nullable|date|after_or_equal:purchase_date',
            'reference_no' => 'nullable|string|max:50',
            'invoice_serial_no' => 'nullable|string|max:50',
            'products' => 'required|array|min:1',
            'products.*.product_id' => 'required|exists:products,id',
            'products.*.quantity' => 'required|numeric|min:0.01',
            'products.*.rate' => 'required|numeric|min:0',
            'products.*.sales_price' => ReceivingSellingPrice::RULE,
            'products.*.unit' => 'nullable|string|max:80',
            'products.*.discount' => 'nullable|numeric|min:0',
            'products.*.tax_id' => 'nullable|exists:tax_codes,id',
            'discount_type' => 'in:percentage,fixed',
            'discount_value' => 'nullable|numeric|min:0',
            'tax_id' => 'nullable|exists:tax_codes,id',
            'bank_id' => 'nullable|exists:banks,id',
            'notes' => 'nullable|string|max:500',
            'terms_conditions' => 'nullable|string',
            'round_off' => 'boolean',
            'signature_name' => 'nullable|string|max:100',
            'signature_image' => 'nullable|image|max:2048',
        ]);

        ReceivingSellingPrice::authorize($validated['products'], $request->user());

        $totals = $this->calculateTotals($request);
        $hasPostedInventory = Transaction::query()
            ->where('related_id', $purchase->id)
            ->where('related_type', Purchase::class)
            ->where('transaction_type', LedgerTransaction::TYPE_PURCHASE)
            ->exists();
        $postedPurchaseAmountsChanged = abs((float) ($totals['total_amount'] ?? 0) - (float) ($purchase->total_amount ?? 0)) > 0.009
            || abs((float) ($totals['vat_amount'] ?? 0) - (float) ($purchase->tax_amount ?? 0)) > 0.009;
        if ($hasPostedInventory && ($postedPurchaseAmountsChanged
            || $this->purchaseInventoryLineSignatures($purchase->items()->get(), true)
                !== $this->purchaseInventoryLineSignatures($validated['products'], false))) {
            return back()->withInput()->withErrors([
                'products' => 'This bill already has inventory ledger postings. Its products, quantities, units, costs, discounts, and tax totals are locked. Record returned goods through Purchase Returns; use an audited accounting adjustment for a posted cost correction.',
            ]);
        }

        DB::beginTransaction();
        
        try {
            $signature = PurchaseSignature::resolve($request, $purchase);

            // Calculate totals
            // Update purchase
            $purchasePayload = [
                'branch_id' => $activeBranch['id'],
                'branch_name' => $activeBranch['name'],
                'total_amount' => $totals['total_amount'],
                'tax_amount' => $totals['vat_amount'],
            ];
            if (Schema::hasColumn('purchases', 'supplier_id')) {
                $purchasePayload['supplier_id'] = $validated['supplier_id'] ?? $validated['vendor_id'] ?? null;
            }
            if (Schema::hasColumn('purchases', 'vendor_id')) {
                $purchasePayload['vendor_id'] = $validated['vendor_id'] ?? null;
            }
            $purchase->update(array_merge($purchasePayload, $signature));

            $stockChanges = [];
            $previousCosts = [];
            foreach ($purchase->items()->get() as $previousItem) {
                $stockChanges[$previousItem->product_id] = ($stockChanges[$previousItem->product_id] ?? 0)
                    - $this->purchaseItemStockUnits($previousItem);
                $factor = max(1, (float) $previousItem->conversion_factor);
                $previousCosts[$previousItem->product_id][(string) $factor][(string) round((float) $previousItem->unit_price, 2)] = true;
            }

            // Delete old items and create new ones
            $purchase->items()->delete();
            
            foreach ($request->products as $item) {
                $unitDiscount = $this->purchaseUnitDiscount($item);
                $itemAmount = $item['quantity'] * ($item['rate'] - $unitDiscount);
                $product = Product::with(['unit', 'baseUnit', 'purchaseUnit'])->lockForUpdate()->findOrFail($item['product_id']);
                $quantity = (float) $item['quantity'];
                $lineUnit = $this->resolvePurchaseLineUnit($product, $item);
                $stockQuantity = $lineUnit['stock_units'];

                $itemPayload = [
                    'purchase_id' => $purchase->id,
                    'product_id' => $product->id,
                    'qty' => $quantity,
                    'unit_price' => (float) $item['rate'],
                    'unit_discount' => $unitDiscount,
                ];
                if (Schema::hasColumn('purchase_items', 'quantity')) {
                    $itemPayload['quantity'] = (float) $item['quantity'];
                }
                if (Schema::hasColumn('purchase_items', 'rate')) {
                    $itemPayload['rate'] = (float) $item['rate'];
                }
                if (Schema::hasColumn('purchase_items', 'discount')) {
                    $itemPayload['discount'] = (float) ($item['discount'] ?? 0);
                }
                if (Schema::hasColumn('purchase_items', 'tax_id')) {
                    $itemPayload['tax_id'] = $item['tax_id'] ?? null;
                }
                if (Schema::hasColumn('purchase_items', 'amount')) {
                    $itemPayload['amount'] = $itemAmount;
                }
                if (Schema::hasColumn('purchase_items', 'unit')) {
                    $itemPayload['unit'] = $lineUnit['unit'];
                }
                if (Schema::hasColumn('purchase_items', 'unit_type')) {
                    $itemPayload['unit_type'] = $lineUnit['unit'];
                }
                if (Schema::hasColumn('purchase_items', 'conversion_factor')) {
                    $itemPayload['conversion_factor'] = $lineUnit['conversion_factor'];
                }
                if (Schema::hasColumn('purchase_items', 'stock_units')) {
                    $itemPayload['stock_units'] = $stockQuantity;
                }
                if (Schema::hasColumn('purchase_items', 'line_total')) {
                    $itemPayload['line_total'] = $itemAmount;
                }
                if (Schema::hasColumn('purchase_items', 'company_id')) {
                    $itemPayload['company_id'] = $purchase->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id;
                }
                if (Schema::hasColumn('purchase_items', 'branch_id')) {
                    $itemPayload['branch_id'] = $purchase->branch_id ?? $activeBranch['id'];
                }
                if (Schema::hasColumn('purchase_items', 'branch_name')) {
                    $itemPayload['branch_name'] = $purchase->branch_name ?? $activeBranch['name'];
                }

                $rate = (float) $item['rate'];
                $factor = $lineUnit['conversion_factor'];
                // An unchanged rate on an older bill must not replace a newer catalogue cost.
                if (!isset($previousCosts[$product->id][(string) $factor][(string) round($rate, 2)])) {
                    ReceivingPurchaseCost::apply($product, $rate, $factor, $lineUnit['unit'], updateInventoryCost: false);
                }
                ReceivingSellingPrice::apply($product, $item['sales_price'] ?? null);
                PurchaseItem::create($itemPayload);
                $stockChanges[$product->id] = ($stockChanges[$product->id] ?? 0) + $stockQuantity;
            }

            ksort($stockChanges);
            foreach ($stockChanges as $productId => $delta) {
                $stockProduct = Product::query()->lockForUpdate()->findOrFail($productId);
                $this->applyPurchaseStockChange($stockProduct, round($delta, 6), $activeBranch);
            }

            LedgerService::postPurchase($purchase->fresh());

            DB::commit();
            
            return redirect()->route('purchases.show', $purchase->id)
                ->with('success', 'Purchase updated successfully!');

        } catch (\Exception $e) {
            DB::rollBack();
            
            return back()->withInput()
                ->with('error', 'Failed to update purchase: ' . $e->getMessage());
        }
    }

    public function markPaid(Request $request, $id)
    {
        $purchaseQuery = Purchase::query();
        $this->applyTenantScope($purchaseQuery, 'purchases');
        $this->applyBranchScope($purchaseQuery, 'purchases');
        $this->applyPurchaseOwnerPermissionScope($purchaseQuery);
        $purchase = $purchaseQuery->find($id);
        if (!$purchase) {
            return redirect()->route('purchases.index')->with('error', 'Purchase not found for the active branch.');
        }

        if ($purchase->is_purchase_order) {
            return back()->with('error', 'Record a supplier payment against the received goods for this purchase order.');
        }

        $purchase->status = 'paid';
        if (Schema::hasColumn('purchases', 'paid_amount')) {
            $purchase->paid_amount = abs((float) ($purchase->total_amount ?? 0));
        }
        if (Schema::hasColumn('purchases', 'paid_at')) {
            $purchase->paid_at = now();
        }
        $purchase->save();

        return redirect()->route('purchases.index')->with('success', 'Purchase marked as paid.');
    }

    public function recordPayment(Request $request, $id)
    {
        $purchaseQuery = Purchase::query();
        $this->applyTenantScope($purchaseQuery, 'purchases');
        $this->applyBranchScope($purchaseQuery, 'purchases');
        $this->applyPurchaseOwnerPermissionScope($purchaseQuery);
        $purchase = $purchaseQuery->find($id);
        if (!$purchase) {
            return redirect()->route('purchases.index')->with('error', 'Purchase not found for the active branch.');
        }

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'payment_account_id' => 'nullable|exists:banks,id',
            'reference' => 'nullable|string|max:191',
            'notes' => 'nullable|string|max:500',
        ]);

        return DB::transaction(function () use ($request, $purchaseQuery, $purchase, $validated) {
            $purchase = $purchaseQuery->lockForUpdate()->findOrFail($purchase->id);
            $total = $purchase->payableAmount();
            $currentPaid = $this->resolvePurchasePaidAmount($purchase);
            $amount = (float) $validated['amount'];
            $remaining = max(0, $total - $currentPaid);
            if ($amount > $remaining) {
                $amount = $remaining;
            }
            if ($amount <= 0) {
                return back()->withInput()->with('error', 'Payment amount exceeds the outstanding balance.');
            }

            $bank = null;
            if (!empty($validated['payment_account_id'])) {
                $bank = Bank::find((int) $validated['payment_account_id']);
            }

            if (Schema::hasColumn('purchases', 'bank_id') && $bank) {
                $purchase->bank_id = $bank->id;
            }

            if (Schema::hasColumn('purchases', 'paid_amount')) {
                $purchase->paid_amount = round($currentPaid + $amount, 2);
            }
            if (Schema::hasColumn('purchases', 'paid_at')) {
                $purchase->paid_at = $request->input('payment_date', now());
            }
            $newBalance = max(0, $total - ($purchase->paid_amount ?? ($currentPaid + $amount)));
            $purchase->status = $newBalance <= 0 ? 'paid' : 'partial';
            $purchase->save();

            $reference = $validated['reference'] ?: ($purchase->purchase_no ?: ('PUR-' . $purchase->id)) . '-PAY';
            if (Schema::hasTable('supplier_payments') && !empty($purchase->supplier_id)) {
                $activeBranch = $this->getActiveBranchContext();
                SupplierPayment::create([
                    'supplier_id' => $purchase->supplier_id,
                    'purchase_id' => $purchase->id,
                    'company_id' => session('current_tenant_id') ?? auth()->user()?->company_id,
                    'user_id' => auth()->id(),
                    'branch_id' => $purchase->branch_id ?? $activeBranch['id'],
                    'branch_name' => $purchase->branch_name ?? $activeBranch['name'],
                    'bank_id' => $bank?->id,
                    'payment_group' => $reference,
                    'reference' => $reference,
                    'amount' => $amount,
                    'method' => $bank ? 'Bank Transfer' : 'Manual Payment',
                    'note' => $validated['notes'] ?? null,
                    'payment_date' => $request->input('payment_date', now()->toDateString()),
                    'created_by' => auth()->id(),
                ]);
            }
            LedgerService::postPurchasePayment($purchase, $amount, $bank?->name, $reference);

            return redirect()
                ->route('purchases.show', $purchase->id)
                ->with('success', 'Purchase payment recorded.');
        }, 3);
    }

    public function destroyPayment($purchaseId, $paymentId)
    {
        $purchase = $this->findScopedPurchase($purchaseId);

        if (!$purchase) {
            return redirect()->route('purchases.index')->with('error', 'Purchase record not found.');
        }

        $paymentQuery = SupplierPayment::query()->where('purchase_id', $purchase->id);
        if (Schema::hasColumn('supplier_payments', 'company_id')) {
            $paymentQuery->where('company_id', session('current_tenant_id') ?? auth()->user()?->company_id);
        }
        $payment = $paymentQuery->find($paymentId);

        if (!$payment) {
            return redirect()->route('purchases.show', $purchase->id)->with('error', 'Payment record not found.');
        }

        DB::transaction(function () use ($purchase, $payment) {
            LedgerTransaction::query()
                ->where('related_id', $purchase->id)
                ->where('related_type', Purchase::class)
                ->where('transaction_type', LedgerTransaction::TYPE_PAYMENT)
                ->where('reference', $payment->reference)
                ->delete();

            $payment->delete();

            $updatedPaid = $this->resolvePurchasePaidAmount($purchase->fresh());
            if (Schema::hasColumn('purchases', 'paid_amount')) {
                $purchase->paid_amount = $updatedPaid;
            }
            $purchase->status = $this->resolvePurchaseStatus($purchase, $updatedPaid);
            $purchase->save();
        });

        return redirect()->route('purchases.show', $purchase->id)->with('success', 'Purchase payment deleted successfully.');
    }

    private function resolvePurchasePaidAmount(Purchase $purchase): float
    {
        $schema = app(\App\Support\SchemaColumnCache::class);
        $paidFromColumn = $schema->hasColumn('purchases', 'paid_amount')
            ? (float) ($purchase->paid_amount ?? 0)
            : 0.0;

        $paidFromPayments = 0.0;
        if ($schema->hasTable('supplier_payments')) {
            if ($purchase->relationLoaded('supplierPayments')) {
                $paidFromPayments = (float) $purchase->supplierPayments->sum('amount');
            } else {
                $paidFromPayments = (float) SupplierPayment::query()
                    ->where('purchase_id', $purchase->id)
                    ->sum('amount');
            }
        }

        return round(max($paidFromColumn, $paidFromPayments), 2);
    }

    private function resolvePurchaseStatus(Purchase $purchase, ?float $paidAmount = null): string
    {
        $paidAmount = $paidAmount ?? $this->resolvePurchasePaidAmount($purchase);
        $totalAmount = abs((float) ($purchase->total_amount ?? 0));

        if ($paidAmount <= 0) {
            return $purchase->status ?: 'pending';
        }

        return $paidAmount >= $totalAmount ? 'paid' : 'partial';
    }

    /**
     * Remove the specified purchase from storage.
     */
    public function destroy($id)
    {
        $purchaseQuery = Purchase::query();
        $this->applyTenantScope($purchaseQuery, 'purchases');
        $this->applyBranchScope($purchaseQuery, 'purchases');
        $this->applyPurchaseOwnerPermissionScope($purchaseQuery);
        $purchase = $purchaseQuery->findOrFail($id);

        DB::beginTransaction();
        
        try {
            $purchase = $purchaseQuery->lockForUpdate()->findOrFail($id);
            if ($purchase->is_purchase_order || $this->hasLinkedGoodsReceipts($purchase)) {
                DB::rollBack();

                return back()->with('error', 'Use Purchase Orders to delete this order. Reverse any linked Goods Received Notes first.');
            }
            if (Schema::hasTable('purchase_returns') && $purchase->returns()->exists()) {
                DB::rollBack();
                return back()->with('error', 'This bill has purchase returns. Reverse those returns before deleting the bill.');
            }
            // Signature files can also belong to the business default or other purchases.

            $activeBranch = $this->getActiveBranchContext();
            foreach ($purchase->items as $item) {
                $product = Product::query()->lockForUpdate()->find($item->product_id);
                if (!$product) {
                    continue;
                }

                $quantity = $this->purchaseItemStockUnits($item);
                if ($quantity <= 0) {
                    continue;
                }

                $this->applyPurchaseStockChange($product, -$quantity, [
                    'id' => $purchase->branch_id ?? $activeBranch['id'],
                    'name' => $purchase->branch_name ?? $activeBranch['name'],
                ]);
            }
            
            // Delete purchase items
            $purchase->items()->delete();

            if (Schema::hasTable('supplier_payments')) {
                $payments = SupplierPayment::query()->where('purchase_id', $purchase->id)->get();
                foreach ($payments as $payment) {
                    LedgerTransaction::query()
                        ->where('related_id', $purchase->id)
                        ->where('related_type', Purchase::class)
                        ->where('transaction_type', LedgerTransaction::TYPE_PAYMENT)
                        ->where('reference', $payment->reference)
                        ->delete();
                    $payment->delete();
                }
            }

            Transaction::query()
                ->where('related_id', $purchase->id)
                ->where('related_type', Purchase::class)
                ->delete();
            
            // Delete purchase
            $purchase->delete();
            
            DB::commit();
            
            return redirect()->route('purchases.index')
                ->with('success', 'Purchase deleted successfully!');

        } catch (\Exception $e) {
            DB::rollBack();
            
            return back()->with('error', 'Failed to delete purchase: ' . $e->getMessage());
        }
    }

    private function purchaseUnitDiscount(array $item): float
    {
        return min((float) ($item['discount'] ?? 0), (float) $item['rate']);
    }

    /**
     * Calculate purchase totals.
     */
    private function calculateTotals(Request $request)
    {
        $taxableAmount = 0;
        $itemDiscounts = 0;
        
        // Calculate item totals
        foreach ($request->products as $item) {
            $quantity = $item['quantity'];
            $rate = $item['rate'];
            
            $taxableAmount += $quantity * $rate;
            $itemDiscounts += $quantity * $this->purchaseUnitDiscount($item);
        }
        
        // Apply global discount
        $globalDiscount = 0;
        if ($request->discount_type === 'percentage') {
            $globalDiscount = ($taxableAmount * ($request->discount_value ?? 0)) / 100;
        } else {
            $globalDiscount = $request->discount_value ?? 0;
        }
        
        $totalDiscount = min($taxableAmount, $itemDiscounts + $globalDiscount);
        
        // Calculate tax
        $vatAmount = 0;
        if ($request->tax_id) {
            if (class_exists(TaxCode::class) && Schema::hasTable('tax_codes')) {
                $tax = TaxCode::find($request->tax_id);
                if ($tax && isset($tax->rate)) {
                    $vatAmount = (($taxableAmount - $totalDiscount) * $tax->rate) / 100;
                }
            }
        }
        
        // Calculate final total
        $subtotal = $taxableAmount - $totalDiscount;
        $totalAmount = $subtotal + $vatAmount;
        $roundOffAmount = 0;
        
        // Apply round off
        if ($request->boolean('round_off')) {
            $roundedTotal = round($totalAmount);
            $roundOffAmount = $roundedTotal - $totalAmount;
            $totalAmount = $roundedTotal;
        }
        
        return [
            'taxable_amount' => round($taxableAmount, 2),
            'total_discount' => round($totalDiscount, 2),
            'vat_amount' => round($vatAmount, 2),
            'round_off_amount' => round($roundOffAmount, 2),
            'total_amount' => round($totalAmount, 2),
        ];
    }

    // ========== CUSTOM ROUTE ALIASES ==========

    /**
     * Alias for create() - for your custom route
     */
    public function addPurchases()
    {
        return $this->create();
    }

    /**
     * Alias for edit() - for your custom route
     */
    public function editPurchases($id)
    {
        return $this->edit($id);
    }

    /**
     * Show purchase details (alias for show)
     */
    public function purchaseDetails($id)
    {
        return $this->show($id);
    }

      // File: app/Http/Controllers/PurchaseController.php


    // ========== PURCHASE RETURNS / DEBIT NOTES ==========

    /**
     * Show form to create purchase return
     */
    public function createReturn()
    {
        $purchasesQuery = Purchase::with('supplier');
        $this->applyTenantScope($purchasesQuery, 'purchases');
        $this->applyPurchaseOwnerPermissionScope($purchasesQuery);
        $purchases = $purchasesQuery->orderBy('created_at', 'desc')->get();
        return view('Reports.Reports.create-purchase-return', compact('purchases'));
    }

    /**
     * Get purchase items for a specific purchase (AJAX)
     */
    public function getPurchaseItems($id)
    {
        $purchase = $this->findScopedPurchase($id);
        abort_if(!$purchase, 404);

        $items = DB::table('purchase_items')
            ->join('products', 'purchase_items.product_id', '=', 'products.id')
            ->where('purchase_items.purchase_id', $id)
            ->select(
                'products.id as product_id', 
                'products.name', 
                'products.base_unit_name',
                'purchase_items.qty',
                'purchase_items.unit_price'
            )
            ->get();

        return response()->json($items);
    }

    /**
     * Store purchase return
     */
    public function storeReturn(Request $request)
    {
        // Validate
        $request->validate([
            'purchase_id' => 'required|exists:purchases,id',
            'return_date' => 'nullable|date',
            'items' => 'required|array',
            'items.*.qty' => 'nullable|numeric|min:0',
            'items.*.unit_price' => 'required|numeric|min:0',
        ]);

        // Resolve the parent through the tenant scope before reading its lines.
        $purchase = $this->findScopedPurchase($request->purchase_id);
        abort_if(!$purchase, 404);
        $sourceItems = DB::table('purchase_items')
            ->where('purchase_id', $purchase->id)
            ->get()
            ->groupBy(fn ($item) => (string) $item->product_id);

        $totalAmount = 0;
        foreach ($request->items as $productId => $item) {
            $quantity = (float) ($item['qty'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }

            $sourceLines = $sourceItems->get((string) $productId, collect());
            $purchasedQuantity = (float) $sourceLines->sum('qty');
            $sourceLine = $sourceLines->first();
            if (! $sourceLine || $quantity > $purchasedQuantity) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "items.{$productId}.qty" => 'Return quantity cannot exceed the quantity on the selected purchase.',
                ]);
            }

            $totalAmount += $quantity * (float) $sourceLine->unit_price;
        }

        if ($totalAmount <= 0) {
            return back()->with('error', 'Please enter a quantity for at least one item.');
        }

        // Create the Purchase Return (Debit Note)
        $purchaseReturn = PurchaseReturn::create([
            'purchase_id' => $purchase->id,
            'vendor_id' => null,
            'return_no' => 'RTN-' . strtoupper(Str::random(8)),
            'amount' => $totalAmount,
            'reason' => $request->reason ?? 'Item Return',
            'created_at' => $request->return_date ?? now(),
        ]);

        LedgerService::postPurchaseReturn(
            relatedId: $purchaseReturn->id,
            amount: (float) $totalAmount,
            reference: $purchaseReturn->return_no,
            date: $request->return_date,
            userId: auth()->id(),
            relatedType: PurchaseReturn::class
        );

        return redirect()->route('debit-notes')->with('success', 'Return processed successfully!');
    }

    /**
     * Edit purchase return
     */
    public function editReturn($id)
    {
        $return = PurchaseReturn::with(['purchase', 'vendor'])->findOrFail($id);
        $purchases = Purchase::with('supplier')->orderBy('created_at', 'desc')->get();
        
        return view('Purchases.edit-purchase-return', compact('return', 'purchases'));
    }

    /**
     * List all debit notes (purchase returns)
     */
    public function debitNotes(Request $request)
    {
        $query = PurchaseReturn::with(['purchase', 'vendor']);
        if (auth()->user()?->hasPermissionTo('purchases.purchases.view_own')
            && !auth()->user()?->hasPermissionTo('purchases.purchases.view_all')
            && !auth()->user()?->hasPermissionTo('purchases.purchases.view')) {
            $query->whereHas('purchase', fn ($purchaseQuery) => $purchaseQuery->where('user_id', auth()->id()));
        }

        // Filter by Return Number
        if ($request->filled('return_no')) {
            $query->where('return_no', 'like', '%' . $request->return_no . '%');
        }

        // Filter by Vendor
        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', $request->vendor_id);
        }

        // Filter by Date Range
        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }

        $debit_notes = $query->orderBy('created_at', 'desc')->paginate(\App\Support\PageSize::resolve())->withQueryString();
        $vendors = Vendor::orderBy('name', 'asc')->get();

        return view('Purchases.debit-notes', compact('debit_notes', 'vendors'));
    }

    // ========== PURCHASE ORDERS ==========

    /**
     * List purchase orders
     */
    public function purchaseOrders()
    {
        $ordersQuery = Purchase::with(['vendor', 'supplier', 'bank']);
        $this->applyTenantScope($ordersQuery, 'purchases');
        $this->applyBranchScope($ordersQuery, 'purchases', $this->getActiveBranchContext(forBrowsing: true));
        $this->excludeSyntheticStockReceipts($ordersQuery);

        $orders = $ordersQuery
            ->orderByDesc('created_at')
            ->paginate(\App\Support\PageSize::resolve())->withQueryString();

        $purchase_orders = $orders->getCollection()->map(function ($row) {
            $id = (int) ($row->id ?? 0);
            $vendorName = $row->supplier?->name
                ?? $row->vendor?->name
                ?? $row->supplier_name
                ?? $row->vendor_name
                ?? 'Unassigned Supplier';
            $vendorPhone = $row->supplier?->phone
                ?? $row->vendor?->phone
                ?? $row->supplier_phone
                ?? $row->vendor_phone
                ?? '';
            $amount = abs((float) ($row->resolved_total_amount ?? $row->total_amount ?? $row->total ?? 0));
            $paidAmount = $this->resolvePurchasePaidAmount($row);
            $status = $this->resolvePurchaseStatus($row, $paidAmount);

            $statusClass = match (strtolower($status)) {
                'paid', 'received', 'completed' => 'badge bg-success-light text-success',
                'partial' => 'badge bg-info-light text-info',
                'pending', 'draft' => 'badge bg-warning-light text-warning',
                default => 'badge bg-secondary-light text-secondary',
            };

            $paymentMode = $row->payment_mode
                ?? $row->payment_method
                ?? ($row->bank?->name ? 'Bank: ' . $row->bank->name : null)
                ?? ($paidAmount > 0 ? 'Manual Payment' : 'Not set');

            $rowDate = $row->purchase_date
                ?? $row->date
                ?? $row->created_at;

            return [
                'Id' => $id,
                'PurchaseID' => $row->purchase_no ?? $row->purchase_id ?? ('PO-' . $id),
                'Vendor' => $vendorName,
                'Phone' => $vendorPhone,
                'Amount' => \App\Support\CompactNumber::format($amount, 2),
                'PaymentMode' => $paymentMode,
                'Date' => $rowDate ? \Carbon\Carbon::parse($rowDate)->format('d M Y') : 'N/A',
                'Status' => ucfirst($status),
                'Class' => $statusClass,
            ];
        });

        return view('Purchases.purchase-orders', [
            'purchase_orders' => $purchase_orders,
            'orders' => $orders,
        ]);
    }

    private function hasLinkedGoodsReceipts(Purchase $order): bool
    {
        return Schema::hasTable('goods_received_notes')
            && $order->goodsReceivedNotes()->withoutGlobalScope('tenant')->where('company_id', $order->company_id)
                ->lockForUpdate()->first(['id']) !== null;
    }

    public function destroyOrder(int $id)
    {
        return DB::transaction(function () use ($id) {
            $order = $this->findScopedPurchase($id);
            abort_if(!$order, 404);
            $order = Purchase::withoutGlobalScope('tenant')->where('company_id', $order->company_id)
                ->lockForUpdate()->findOrFail($id);

            if ($order->is_purchase_order !== null && !$order->is_purchase_order) {
                return back()->with('error', 'Use Bills to reverse this purchase and its stock and ledger postings.');
            }

            $purchaseNo = (string) ($order->purchase_no ?? '');
            if (str_starts_with($purchaseNo, 'AUTO-STK-') || str_starts_with($purchaseNo, 'HIST-INV-')) {
                return back()->with('error', 'Inventory stock receipts cannot be deleted as purchase orders.');
            }

            $hasReceivedItems = Schema::hasColumn('purchase_items', 'received_qty')
                && $order->items->contains(fn ($item) => (float) ($item->received_qty ?? 0) > 0);
            if ($this->hasLinkedGoodsReceipts($order)) {
                return back()->with('error', 'Reverse the linked Goods Received Note before deleting this purchase order.');
            }
            $hasSupplierPayments = Schema::hasTable('supplier_payments')
                && $order->supplierPayments()->exists();

            if ($hasReceivedItems || $hasSupplierPayments) {
                return back()->with('error', 'This purchase order cannot be deleted after goods have been received or payments recorded.');
            }

            $order->items()->delete();
            $order->delete();

            return redirect()->route('purchase-orders')->with('success', 'Purchase order deleted successfully.');
        }, 3);
    }

    /**
     * Create purchase order
     */
    public function createOrder()
    {
        $suppliersQuery = Supplier::query();
        $this->applyTenantScope($suppliersQuery, 'suppliers');
        $this->applyBranchScope($suppliersQuery, 'suppliers');
        $supplierNameColumn = collect(['name', 'supplier_name', 'company_name'])
            ->first(fn ($column) => Schema::hasColumn('suppliers', $column));
        $suppliers = $supplierNameColumn
            ? $suppliersQuery->orderBy($supplierNameColumn)->get()
            : collect();

        $vendorsQuery = Vendor::query();
        $this->applyTenantScope($vendorsQuery, 'vendors');
        $vendors = Schema::hasColumn('vendors', 'name')
            ? $vendorsQuery->orderBy('name')->get()
            : collect();

        $productsQuery = Product::query();
        $this->applyTenantScope($productsQuery, 'products');
        $this->applyBranchScope($productsQuery, 'products');
        if (Schema::hasTable('product_units')) {
            $productsQuery->with('activeProductUnits');
        }
        $products = $this->preparePurchaseProducts($productsQuery->orderBy('name')->get());

        return view('Purchases.add-purchases-order', compact('suppliers', 'vendors', 'products'));
    }

    public function storeOrder(Request $request)
    {
        $validated = $request->validate([
            'purchase_id' => 'nullable|string|max:100|unique:purchases,purchase_no',
            'vendor_id' => 'nullable|integer|exists:vendors,id',
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'purchase_date' => 'required|date',
            'reference_no' => 'nullable|string|max:100',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.rate' => 'required|numeric|min:0',
            'items.*.description' => 'nullable|string|max:1000',
            'notes' => 'nullable|string|max:1000',
        ]);

        $supplierQuery = Supplier::query();
        $this->applyTenantScope($supplierQuery, 'suppliers');
        $this->applyBranchScope($supplierQuery, 'suppliers');
        if (!$supplierQuery->whereKey($validated['supplier_id'])->exists()) {
            return back()->withErrors([
                'supplier_id' => 'The selected supplier does not belong to this workspace or branch.',
            ])->withInput();
        }

        $vendorQuery = Vendor::query();
        $this->applyTenantScope($vendorQuery, 'vendors');
        if (!empty($validated['vendor_id']) && !$vendorQuery->whereKey($validated['vendor_id'])->exists()) {
            return back()->withErrors([
                'vendor_id' => 'The selected vendor does not belong to this workspace.',
            ])->withInput();
        }

        $productsQuery = Product::query();
        $this->applyTenantScope($productsQuery, 'products');
        $this->applyBranchScope($productsQuery, 'products');
        $requestedProductIds = collect($validated['items'])->pluck('product_id')->unique();
        $availableProductIds = $productsQuery->whereIn('id', $requestedProductIds)->pluck('id')->all();
        if (count($availableProductIds) !== $requestedProductIds->count()) {
            return back()->withErrors([
                'items' => 'One or more selected products do not belong to this workspace or branch.',
            ])->withInput();
        }

        $purchaseNo = $validated['purchase_id'] ?? ('PO-' . date('Ymd') . '-' . strtoupper(Str::random(5)));
        $total = round(collect($validated['items'])->sum(
            fn ($item) => (float) $item['quantity'] * (float) $item['rate']
        ), 2);

        try {
            DB::beginTransaction();
            $purchase = new Purchase();
            $purchase->purchase_no = $purchaseNo;
            $purchase->is_purchase_order = true;
            if (Schema::hasColumn('purchases', 'vendor_id')) {
                $purchase->vendor_id = $validated['vendor_id'] ?? null;
            }
            if (Schema::hasColumn('purchases', 'supplier_id')) {
                $purchase->supplier_id = $validated['supplier_id'];
            }
            if (Schema::hasColumn('purchases', 'purchase_date')) {
                $purchase->purchase_date = $validated['purchase_date'];
            }
            if (Schema::hasColumn('purchases', 'reference_no')) {
                $purchase->reference_no = $validated['reference_no'] ?? null;
            }
            if (Schema::hasColumn('purchases', 'notes')) {
                $purchase->notes = $validated['notes'] ?? null;
            }
            if (Schema::hasColumn('purchases', 'company_id')) {
                $purchase->company_id = session('current_tenant_id') ?? auth()->user()?->company_id;
            }
            if (Schema::hasColumn('purchases', 'user_id')) {
                $purchase->user_id = auth()->id();
            }
            $activeBranch = $this->getActiveBranchContext();
            if (Schema::hasColumn('purchases', 'branch_id')) {
                $purchase->branch_id = $activeBranch['id'] ?? null;
            }
            if (Schema::hasColumn('purchases', 'branch_name')) {
                $purchase->branch_name = $activeBranch['name'] ?? null;
            }
            $purchase->total_amount = $total;
            $purchase->status = 'pending';
            $purchase->save();

            foreach ($validated['items'] as $item) {
                $itemPayload = [
                    'purchase_id' => $purchase->id,
                    'product_id' => $item['product_id'],
                    'qty' => $item['quantity'],
                    'unit_price' => $item['rate'],
                ];
                if (Schema::hasColumn('purchase_items', 'company_id')) {
                    $itemPayload['company_id'] = $purchase->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id;
                }
                if (Schema::hasColumn('purchase_items', 'branch_id')) {
                    $itemPayload['branch_id'] = $purchase->branch_id ?? $activeBranch['id'];
                }
                if (Schema::hasColumn('purchase_items', 'branch_name')) {
                    $itemPayload['branch_name'] = $purchase->branch_name ?? $activeBranch['name'];
                }
                if (Schema::hasColumn('purchase_items', 'description')) {
                    $itemPayload['description'] = $item['description'] ?? null;
                }
                if (Schema::hasColumn('purchase_items', 'line_total')) {
                    $itemPayload['line_total'] = round((float) $item['quantity'] * (float) $item['rate'], 2);
                }
                PurchaseItem::create($itemPayload);
            }

            DB::commit();
            return redirect()->route('purchase-orders')->with('success', 'Purchase order created successfully.');
        } catch (\Throwable $e) {
            DB::rollBack();
            report($e);
            return back()->with('error', 'Failed to create purchase order. Please try again.')->withInput();
        }
    }

    /**
     * Edit purchase order
     */
    public function editOrder($id)
    {
        $order = $this->findScopedPurchase($id, ['vendor', 'supplier', 'items']);
        abort_if(!$order, 404);

        $suppliersQuery = Supplier::query();
        $this->applyTenantScope($suppliersQuery, 'suppliers');
        $this->applyBranchScope($suppliersQuery, 'suppliers');
        $supplierNameColumn = collect(['name', 'supplier_name', 'company_name'])
            ->first(fn ($column) => Schema::hasColumn('suppliers', $column));
        $suppliers = $supplierNameColumn
            ? $suppliersQuery->orderBy($supplierNameColumn)->get()
            : collect();

        $vendorsQuery = Vendor::query();
        $this->applyTenantScope($vendorsQuery, 'vendors');
        $vendors = Schema::hasColumn('vendors', 'name')
            ? $vendorsQuery->orderBy('name')->get()
            : collect();

        $productsQuery = Product::query();
        $this->applyTenantScope($productsQuery, 'products');
        $this->applyBranchScope($productsQuery, 'products');
        if (Schema::hasTable('product_units')) {
            $productsQuery->with('activeProductUnits');
        }
        $products = $this->preparePurchaseProducts($productsQuery->orderBy('name')->get());

        return view('Purchases.add-purchases-order', compact('order', 'suppliers', 'vendors', 'products'));
    }

    public function updateOrder(Request $request, int $id)
    {
        $order = $this->findScopedPurchase($id, ['items']);
        abort_if(!$order, 404);

        $validated = $request->validate([
            'purchase_id' => 'required|string|max:100|unique:purchases,purchase_no,' . $order->id,
            'vendor_id' => 'nullable|integer|exists:vendors,id',
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'purchase_date' => 'required|date',
            'reference_no' => 'nullable|string|max:100',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.rate' => 'required|numeric|min:0',
            'items.*.description' => 'nullable|string|max:1000',
            'notes' => 'nullable|string|max:1000',
        ]);

        if (Schema::hasColumn('purchase_items', 'received_qty')
            && $order->items->contains(fn ($item) => (float) ($item->received_qty ?? 0) > 0)) {
            return back()->withErrors([
                'items' => 'This purchase order cannot be changed after goods have been received.',
            ])->withInput();
        }

        $supplierQuery = Supplier::query();
        $this->applyTenantScope($supplierQuery, 'suppliers');
        $this->applyBranchScope($supplierQuery, 'suppliers');
        if (!$supplierQuery->whereKey($validated['supplier_id'])->exists()) {
            return back()->withErrors([
                'supplier_id' => 'The selected supplier does not belong to this workspace or branch.',
            ])->withInput();
        }

        $vendorQuery = Vendor::query();
        $this->applyTenantScope($vendorQuery, 'vendors');
        if (!empty($validated['vendor_id']) && !$vendorQuery->whereKey($validated['vendor_id'])->exists()) {
            return back()->withErrors([
                'vendor_id' => 'The selected vendor does not belong to this workspace.',
            ])->withInput();
        }

        $productsQuery = Product::query();
        $this->applyTenantScope($productsQuery, 'products');
        $this->applyBranchScope($productsQuery, 'products');
        $requestedProductIds = collect($validated['items'])->pluck('product_id')->unique();
        $availableProductIds = $productsQuery->whereIn('id', $requestedProductIds)->pluck('id')->all();
        if (count($availableProductIds) !== $requestedProductIds->count()) {
            return back()->withErrors([
                'items' => 'One or more selected products do not belong to this workspace or branch.',
            ])->withInput();
        }

        $total = round(collect($validated['items'])->sum(
            fn ($item) => (float) $item['quantity'] * (float) $item['rate']
        ), 2);

        try {
            DB::transaction(function () use ($validated, $order, $total) {
                $order = Purchase::withoutGlobalScope('tenant')->where('company_id', $order->company_id)
                    ->lockForUpdate()->findOrFail($order->id);
                if ($this->hasLinkedGoodsReceipts($order)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => 'Reverse the linked Goods Received Notes before changing this purchase order.',
                    ]);
                }

                if (Schema::hasColumn('purchases', 'purchase_no')) {
                    $order->purchase_no = $validated['purchase_id'];
                }
                if (Schema::hasColumn('purchases', 'supplier_id')) {
                    $order->supplier_id = $validated['supplier_id'];
                }
                if (Schema::hasColumn('purchases', 'vendor_id')) {
                    $order->vendor_id = $validated['vendor_id'] ?? null;
                }
                if (Schema::hasColumn('purchases', 'purchase_date')) {
                    $order->purchase_date = $validated['purchase_date'];
                }
                if (Schema::hasColumn('purchases', 'reference_no')) {
                    $order->reference_no = $validated['reference_no'] ?? null;
                }
                if (Schema::hasColumn('purchases', 'notes')) {
                    $order->notes = $validated['notes'] ?? null;
                }
                $order->total_amount = $total;
                $order->save();

                $order->items()->delete();
                $activeBranch = $this->getActiveBranchContext();
                foreach ($validated['items'] as $item) {
                    $itemPayload = [
                        'purchase_id' => $order->id,
                        'product_id' => $item['product_id'],
                        'qty' => $item['quantity'],
                        'unit_price' => $item['rate'],
                    ];
                    if (Schema::hasColumn('purchase_items', 'company_id')) {
                        $itemPayload['company_id'] = $order->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id;
                    }
                    if (Schema::hasColumn('purchase_items', 'branch_id')) {
                        $itemPayload['branch_id'] = $order->branch_id ?? $activeBranch['id'];
                    }
                    if (Schema::hasColumn('purchase_items', 'branch_name')) {
                        $itemPayload['branch_name'] = $order->branch_name ?? $activeBranch['name'];
                    }
                    if (Schema::hasColumn('purchase_items', 'description')) {
                        $itemPayload['description'] = $item['description'] ?? null;
                    }
                    if (Schema::hasColumn('purchase_items', 'line_total')) {
                        $itemPayload['line_total'] = round((float) $item['quantity'] * (float) $item['rate'], 2);
                    }
                    PurchaseItem::create($itemPayload);
                }
            });

            return redirect()->route('purchase-orders')->with('success', 'Purchase order updated successfully.');
        } catch (\Throwable $e) {
            report($e);
            return back()->with('error', 'Failed to update purchase order. Please try again.')->withInput();
        }
    }

    // ========== PURCHASE TRANSACTIONS (SUPER ADMIN) ==========

    /**
     * Show purchase transactions for super admin
     */
    public function purchase_transaction(Request $request)
    {
        $activeBranch = $this->getActiveBranchContext();
        $query = Purchase::with('vendor');
        $this->applyTenantScope($query, 'purchases');
        $this->applyPurchaseOwnerPermissionScope($query);

        $this->applyBranchScope($query, 'purchases');

        // Search by purchase number
        if ($request->filled('search')) {
            $search = '%' . $request->search . '%';
            $query->where(function ($searchQuery) use ($search) {
                $searchQuery->where('purchase_no', 'like', $search)
                    ->orWhere('purchase_id', 'like', $search);
            });
        }

        // Filter by date range
        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }

        // Filter by vendor
        if ($request->filled('vendor_id') && Schema::hasColumn('purchases', 'vendor_id')) {
            $query->where('vendor_id', $request->vendor_id);
        } elseif ($request->filled('vendor_id') && Schema::hasColumn('purchases', 'supplier_id')) {
            $query->where('supplier_id', $request->vendor_id);
        }

        $hasPurchaseRows = (clone $query)->exists();

        if ($hasPurchaseRows) {
            $purchasereports = $query->orderBy('created_at', 'desc')->paginate(\App\Support\PageSize::resolve())->withQueryString();
        } elseif (Schema::hasTable('inventory_history') && Schema::hasTable('products')) {
            $historyQuery = DB::table('inventory_history')
                ->join('products', 'inventory_history.product_id', '=', 'products.id')
                ->select([
                    'inventory_history.id as id',
                    DB::raw("CONCAT('HIST-IN-', inventory_history.id) as purchase_no"),
                    'inventory_history.created_at as created_at',
                    'inventory_history.branch_name as branch_name',
                    DB::raw('COALESCE(inventory_history.quantity, 0) * COALESCE(products.purchase_price, products.price, 0) as total_amount'),
                    DB::raw("'received' as status"),
                    DB::raw("'inventory_history' as source_type"),
                ])
                ->whereRaw("LOWER(COALESCE(inventory_history.type, '')) = 'in'");

            if (Schema::hasColumn('products', 'company_id') && (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0) > 0) {
                $historyQuery->where('products.company_id', (int) (session('current_tenant_id') ?? auth()->user()?->company_id));
            } elseif (Schema::hasColumn('products', 'user_id') && auth()->id()) {
                $historyQuery->where('products.user_id', auth()->id());
            }

            if (!empty($activeBranch['id']) || !empty($activeBranch['name'])) {
                $historyQuery->where(function ($sub) use ($activeBranch) {
                    if (!empty($activeBranch['id']) && Schema::hasColumn('inventory_history', 'branch_id')) {
                        $sub->where('inventory_history.branch_id', $activeBranch['id']);
                    }
                    if (!empty($activeBranch['name']) && Schema::hasColumn('inventory_history', 'branch_name')) {
                        $sub->orWhere('inventory_history.branch_name', $activeBranch['name']);
                    }
                });
            }

            if ($request->filled('search')) {
                $search = trim((string) $request->search);
                $historyQuery->where(function ($q) use ($search) {
                    $q->where('products.name', 'like', '%' . $search . '%')
                        ->orWhere('products.sku', 'like', '%' . $search . '%')
                        ->orWhere('inventory_history.id', 'like', '%' . $search . '%');
                });
            }

            if ($request->filled('start_date')) {
                $historyQuery->whereDate('inventory_history.created_at', '>=', $request->start_date);
            }

            if ($request->filled('end_date')) {
                $historyQuery->whereDate('inventory_history.created_at', '<=', $request->end_date);
            }

            $purchasereports = $historyQuery->orderByDesc('inventory_history.created_at')->paginate(\App\Support\PageSize::resolve())->withQueryString();
        } else {
            $purchasereports = $query->orderBy('created_at', 'desc')->paginate(\App\Support\PageSize::resolve())->withQueryString();
        }
        $vendors = Vendor::orderBy('name')->get();

        return view('SuperAdmin.purchase-transaction', compact('purchasereports', 'vendors', 'activeBranch'));
    }

}
