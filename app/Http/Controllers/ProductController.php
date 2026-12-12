<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Category;
use App\Models\PriceList;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Setting;
use App\Models\StockTransfer;
use App\Models\StockTransferAudit;
use App\Models\Sale;
use App\Models\Subscription;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Support\ActiveBranchResolver;
use App\Support\BranchInventoryService;
use App\Support\InventoryQuantity;
use App\Support\PriceListUsage;
use App\Support\SchemaColumnCache;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Style\Style;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Barryvdh\DomPDF\Facade\Pdf;

class ProductController extends Controller
{
    public function __construct(private readonly BranchInventoryService $branchInventory)
    {
        $this->middleware('permission:inventory.products.view')->only([
            'index',
            'inventory',
            'show',
            'exportStock',
            'inventory_history',
            'transferAudit',
            'showTransferDocument',
            'exportTransferDocuments',
        ]);
        $this->middleware('permission:inventory.products.create')->only(['create', 'store', 'import', 'updateFashionSettings']);
        $this->middleware('permission:inventory.products.edit')->only(['edit', 'update', 'bulkUpdate']);
        $this->middleware('permission:inventory.products.delete')->only(['destroy', 'bulkDestroy', 'removeFromBranch', 'undoLastImport']);
        $this->middleware('permission:inventory.stock.edit')->only([
            'adjust_stock',
            'destroyUntouchedOpeningStock',
            'update_history',
            'delete_history',
            'storeDamageStock',
            'transferStock',
            'searchTransferProducts',
            'createTransferDocument',
            'storeTransferDocument',
            'deleteTransferAudit',
            'deleteTransferDocument',
            'returnTransferItem',
        ]);
        $this->middleware(function ($request, $next) {
            $hasStock = collect(['stock', 'stock_quantity', 'stock_cartons', 'stock_rolls', 'stock_units'])
                ->contains(fn ($field) => (float) $request->input($field, 0) > 0);
            $hasVariantStock = collect($request->input('variants', []))
                ->contains(fn ($variant) => is_array($variant) && (float) ($variant['stock'] ?? 0) > 0);
            if ($hasStock || $hasVariantStock) {
                $this->authorizeStockPermission('inventory.products.add_opening_stock');
            }
            return $next($request);
        })->only('store');
        $this->middleware('permission:inventory.products.add_opening_stock')->only('import');
    }

    private function authorizeStockPermission(string $permission): void
    {
        $user = auth()->user();
        abort_unless($user && ($user->isSuperAdmin()
            || ($user->permissions_override === null && $user->hasRole('administrator'))
            || $user->hasPermissionTo($permission)), 403, 'You do not have permission to change stock.');
    }

    private function hasDatabaseConnection(): bool
    {
        try {
            DB::connection()->getPdo();

            return true;
        } catch (\Throwable $e) {
            Log::error('ProductController database connection failure', [
                'message' => $e->getMessage(),
                'user_id' => auth()->id(),
            ]);

            return false;
        }
    }

    private function renderProductIndexFallback(Request $request, string $message)
    {
        session()->flash('error', $message);

        $availableBranches = [];
        $stockTransferEnabled = false;

        try {
            $availableBranches = $this->getAvailableBranches();
            $stockTransferEnabled = $this->planSupportsStockTransfer();
        } catch (\Throwable $e) {
            Log::warning('Product index fallback metadata failed', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id(),
            ]);
        }

        return view('Inventory.Products.index', [
            'products' => collect(),
            'productRows' => collect(),
            'transferProductsSearchUrl' => route('inventory.transfer-products.search'),
            'categories' => collect(),
            'units' => collect(),
            'availableBranches' => $availableBranches,
            'stockTransferEnabled' => $stockTransferEnabled,
            'search' => trim((string) $request->input('search', '')),
            'activeBranch' => [
                'id' => session('active_branch_id'),
                'name' => session('active_branch_name'),
            ],
            'session_domain' => env('SESSION_DOMAIN', null),
        ]);
    }

    private function getActiveBranchContext(): array
    {
        if (session('active_branch_scope') === 'all') {
            return [
                'id' => null,
                'name' => 'All Branches',
                'scope' => 'all',
            ];
        }

        $branchId = session('active_branch_id') ? (string) session('active_branch_id') : null;
        $branchName = session('active_branch_name') ? (string) session('active_branch_name') : null;

        if (!$branchId && !$branchName && Schema::hasTable('settings')) {
            $companyId = $this->tenantCompanyId();
            if ($companyId > 0) {
                $key = 'branches_json_company_' . $companyId;
                $raw = (string) (DB::table('settings')->where('key', $key)->value('value') ?? '');
                $branches = json_decode($raw, true) ?: [];
                $first = collect($branches)->first();
                if ($first) {
                    $branchId = $branchId ?: ($first['id'] ?? null);
                    $branchName = $branchName ?: ($first['name'] ?? null);
                }
            }
        }

        return [
            'id' => $branchId,
            'name' => $branchName,
            'scope' => 'branch',
        ];
    }

    private function companyScopedSettingKey(string $baseKey): string
    {
        $companyId = $this->tenantCompanyId();

        return $companyId > 0 ? "{$baseKey}_company_{$companyId}" : $baseKey;
    }

    private function tenantCompanyId(): int
    {
        return (int) (auth()->user()?->company_id
            ?? session('current_tenant_id')
            ?? optional(auth()->user()?->company)->id
            ?? 0);
    }

    private function applyTenantScope($query, string $table)
    {
        $companyId = $this->tenantCompanyId();
        $userId = (int) (auth()->id() ?? 0);
        $schema = app(SchemaColumnCache::class);

        if ($companyId > 0 && $schema->hasColumn($table, 'company_id')) {
            return $query->where(function ($sub) use ($table, $companyId, $userId, $schema) {
                $sub->where("{$table}.company_id", $companyId);

                if ($userId > 0 && $schema->hasColumn($table, 'user_id')) {
                    $sub->orWhere(function ($fallback) use ($table, $userId) {
                        $fallback->whereNull("{$table}.company_id")
                            ->where("{$table}.user_id", $userId);
                    });
                }
            });
        }

        if ($userId > 0 && $schema->hasColumn($table, 'user_id')) {
            return $query->where("{$table}.user_id", $userId);
        }

        return $query;
    }

    private function applyBranchScope($query, string $table, ?array $activeBranch = null)
    {
        $activeBranch = $activeBranch ?: $this->getActiveBranchContext();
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

    private function fallbackUnits()
    {
        return collect([
            (object) ['id' => 1, 'name' => 'Piece', 'symbol' => 'pcs', 'status' => 'active'],
            (object) ['id' => 2, 'name' => 'Kilogram', 'symbol' => 'kg', 'status' => 'active'],
            (object) ['id' => 3, 'name' => 'Litre', 'symbol' => 'litre', 'status' => 'active'],
            (object) ['id' => 4, 'name' => 'Pack', 'symbol' => 'pack', 'status' => 'active'],
        ]);
    }

    private function canonicalUnitDefinition(string $name, string $symbol): ?array
    {
        $nameKey = Str::lower(trim($name));
        $symbolKey = Str::lower(trim($symbol));
        $aliases = [
            'piece' => ['name' => 'Piece', 'symbol' => 'pcs', 'keys' => ['piece', 'pieces', 'pc', 'pcs']],
            'kilogram' => ['name' => 'Kilogram', 'symbol' => 'kg', 'keys' => ['kilogram', 'kilograms', 'kg', 'kilo']],
            'litre' => ['name' => 'Litre', 'symbol' => 'litre', 'keys' => ['litre', 'liter', 'litres', 'liters', 'l']],
            'pack' => ['name' => 'Pack', 'symbol' => 'pack', 'keys' => ['pack', 'packs', 'packet']],
            'bag' => ['name' => 'Bag', 'symbol' => 'bag', 'keys' => ['bag', 'bags']],
            'bottle' => ['name' => 'Bottle', 'symbol' => 'bottle', 'keys' => ['bottle', 'bottles']],
            'carton' => ['name' => 'Carton', 'symbol' => 'ctn', 'keys' => ['carton', 'cartons', 'ctn']],
            'dozen' => ['name' => 'Dozen', 'symbol' => 'doz', 'keys' => ['dozen', 'dozens', 'doz']],
            'gram' => ['name' => 'Gram', 'symbol' => 'g', 'keys' => ['gram', 'grams', 'g']],
        ];

        foreach ($aliases as $key => $definition) {
            if (in_array($nameKey, $definition['keys'], true) || in_array($symbolKey, $definition['keys'], true)) {
                return ['key' => $key, 'name' => $definition['name'], 'symbol' => $definition['symbol']];
            }
        }

        return null;
    }

    private function unitDuplicateKey(string $name, string $symbol): string
    {
        $definition = $this->canonicalUnitDefinition($name, $symbol);

        return $definition['key'] ?? Str::lower(trim($name) . '|' . trim($symbol));
    }
    private function normalizeUnitRows($units)
    {
        return collect($units)
            ->map(function ($unit) {
                $definition = $this->canonicalUnitDefinition($unit->name ?? '', $unit->symbol ?? '');
                $unit->name = $definition['name'] ?? trim((string) ($unit->name ?? ''));
                $unit->symbol = $definition['symbol'] ?? trim((string) ($unit->symbol ?? ''));
                $unit->status = $unit->status ?? 'active';
                $unit->sort_key = $definition['key'] ?? Str::lower($unit->name . '|' . $unit->symbol);

                return $unit;
            })
            ->filter(fn ($unit) => $unit->name !== '' && $unit->symbol !== '')
            ->sortBy([
                fn ($a, $b) => strcmp($a->sort_key, $b->sort_key),
                fn ($a, $b) => ((int) ($a->company_id ?? 0) <=> (int) ($b->company_id ?? 0)) * -1,
                fn ($a, $b) => ((int) ($a->user_id ?? 0) <=> (int) ($b->user_id ?? 0)) * -1,
                fn ($a, $b) => (int) $a->id <=> (int) $b->id,
            ])
            ->unique('sort_key')
            ->sortBy('name')
            ->values()
            ->map(function ($unit) {
                unset($unit->sort_key);

                return $unit;
            });
    }

    private function unitRows(bool $activeOnly = true)
    {
        if (!app(SchemaColumnCache::class)->hasTable('units')) {
            return $this->normalizeUnitRows($this->fallbackUnits());
        }

        $companyId = $this->tenantCompanyId();
        $userId = (int) (auth()->id() ?? 0);

        $units = DB::table('units')
            ->select('id', 'name', 'symbol', 'status', 'company_id', 'user_id')
            ->where(function ($query) use ($companyId, $userId) {
                $query->whereNull('company_id');

                if ($companyId > 0) {
                    $query->orWhere('company_id', $companyId);
                }

                if ($userId > 0) {
                    $query->orWhere(function ($userUnits) use ($userId) {
                        $userUnits->whereNull('company_id')
                            ->where('user_id', $userId);
                    });
                }
            })
            ->when($activeOnly, fn ($query) => $query->where('status', 'active'))
            ->get();

        return $this->normalizeUnitRows($units);
    }

    private function normalizeImportUnitType(string $value): string
    {
        $value = Str::lower(trim($value));
        $aliases = [
            'unit' => 'unit',
            'single' => 'unit',
            'loose' => 'unit',
            'each' => 'unit',
            'sachet' => 'sachet',
            'satchet' => 'sachet',
            'roll' => 'roll',
            'carton' => 'carton',
            'ctn' => 'carton',
            'box' => 'carton',
            'case' => 'carton',
            'kg' => 'unit',
            'kgs' => 'unit',
            'kilogram' => 'unit',
            'kilograms' => 'unit',
            'litre' => 'unit',
            'liter' => 'unit',
            'litres' => 'unit',
            'liters' => 'unit',
            'l' => 'unit',
        ];

        return $aliases[$value] ?? 'unit';
    }

    private function isPackagingUnitType(string $value): bool
    {
        $value = Str::lower(trim($value));

        return in_array($value, ['unit', 'single', 'loose', 'each', 'sachet', 'satchet', 'roll', 'carton', 'ctn', 'box', 'case'], true);
    }

    private function resolveImportUnit(string $baseUnitName, string $unitTypeValue = '', bool $allowPackagingUnit = false): array
    {
        $source = trim($baseUnitName);
        if ($source === '' || Str::lower($source) === 'unit') {
            $source = trim($unitTypeValue);
        }
        if ($source === '' || (!$allowPackagingUnit && $this->isPackagingUnitType($source))) {
            $source = 'pcs';
        }

        $definition = $this->canonicalUnitDefinition($source, $source);
        $name = $definition['name'] ?? Str::title($source);
        $symbol = $definition['symbol'] ?? Str::lower($source);
        $duplicateKey = $this->unitDuplicateKey($name, $symbol);
        $existing = $this->unitRows(false)
            ->first(fn ($unit) => $this->unitDuplicateKey($unit->name, $unit->symbol) === $duplicateKey);

        if ($existing) {
            return ['id' => (int) $existing->id, 'name' => $existing->name, 'symbol' => $existing->symbol];
        }

        $id = null;
        if (Schema::hasTable('units')) {
            $payload = [
                'name' => $name,
                'symbol' => $symbol,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if (Schema::hasColumn('units', 'company_id')) {
                $payload['company_id'] = $this->tenantCompanyId() ?: null;
            }
            if (Schema::hasColumn('units', 'user_id')) {
                $payload['user_id'] = auth()->id();
            }

            try {
                $id = (int) DB::table('units')->insertGetId($payload);
            } catch (\Throwable $e) {
                $id = optional($this->unitRows(false)
                    ->first(fn ($unit) => $this->unitDuplicateKey($unit->name, $unit->symbol) === $duplicateKey))->id;
            }
        }

        return ['id' => $id ? (int) $id : null, 'name' => $name, 'symbol' => $symbol];
    }
    private function visibleUnitQuery(int $id)
    {
        $companyId = $this->tenantCompanyId();
        $userId = (int) (auth()->id() ?? 0);

        return DB::table('units')
            ->where('id', $id)
            ->where(function ($query) use ($companyId, $userId) {
                $query->whereNull('company_id');

                if ($companyId > 0) {
                    $query->orWhere('company_id', $companyId);
                }

                if ($userId > 0) {
                    $query->orWhere(function ($userUnits) use ($userId) {
                        $userUnits->whereNull('company_id')
                            ->where('user_id', $userId);
                    });
                }
            });
    }
    private function applyProductUnitFields(array $validated): array
    {
        $unitId = !empty($validated['unit_id']) ? (int) $validated['unit_id'] : null;
        $baseUnitId = !empty($validated['base_unit_id']) ? (int) $validated['base_unit_id'] : $unitId;
        $purchaseUnitId = !empty($validated['purchase_unit_id']) ? (int) $validated['purchase_unit_id'] : null;
        $conversionRate = isset($validated['conversion_rate']) && $validated['conversion_rate'] !== ''
            ? (float) $validated['conversion_rate']
            : null;

        if (!$purchaseUnitId) {
            $conversionRate = null;
        }

        foreach (['unit_id', 'base_unit_id', 'purchase_unit_id', 'conversion_rate'] as $column) {
            unset($validated[$column]);
        }

        if (Schema::hasColumn('products', 'unit_id')) {
            $validated['unit_id'] = $unitId;
        }
        if (Schema::hasColumn('products', 'base_unit_id')) {
            $validated['base_unit_id'] = $baseUnitId;
        }
        if (Schema::hasColumn('products', 'purchase_unit_id')) {
            $validated['purchase_unit_id'] = $purchaseUnitId;
        }
        if (Schema::hasColumn('products', 'conversion_rate')) {
            $validated['conversion_rate'] = $conversionRate;
        }

        return $validated;
    }

    private function unitDescriptor(?int $unitId, ?string $fallback = null): array
    {
        $fallback = trim((string) $fallback);
        $descriptor = ['id' => $unitId, 'name' => $fallback ?: 'Piece', 'symbol' => $fallback ?: 'pcs'];

        if ($unitId && app(SchemaColumnCache::class)->hasTable('units')) {
            $unit = DB::table('units')->where('id', $unitId)->first();
            if ($unit) {
                $descriptor['name'] = trim((string) ($unit->name ?? $descriptor['name'])) ?: $descriptor['name'];
                $descriptor['symbol'] = trim((string) ($unit->symbol ?? $descriptor['symbol'])) ?: $descriptor['symbol'];
            }
        }

        $definition = $this->canonicalUnitDefinition($descriptor['name'], $descriptor['symbol']);
        if ($definition) {
            $descriptor['name'] = $definition['name'];
            $descriptor['symbol'] = $definition['symbol'];
        }

        return $descriptor;
    }

    private function syncProductUnitRows(Product $product, ?array $salesUnitNames = null): void
    {
        if (!app(SchemaColumnCache::class)->hasTable('product_units')) {
            return;
        }

        $companyId = $product->company_id ?? ($this->tenantCompanyId() ?: null);
        $baseUnit = $this->unitDescriptor(
            $product->base_unit_id ?: $product->unit_id,
            $product->base_unit_name ?: $product->unit_type ?: 'pcs'
        );
        $purchaseUnit = $this->unitDescriptor($product->purchase_unit_id, $baseUnit['symbol']);
        $price = (float) ($product->price ?? $product->retail_price ?? 0);
        $purchasePrice = (float) ($product->purchase_price ?? 0);

        $basePayload = [
            'company_id' => $companyId,
            'user_id' => $product->user_id ?? auth()->id(),
            'unit_id' => $baseUnit['id'],
            'unit_symbol' => $baseUnit['symbol'],
            'conversion_factor' => 1,
            'is_base_unit' => true,
            'is_purchase_unit' => empty($product->purchase_unit_id),
            'is_default_sales_unit' => true,
            'purchase_price' => $purchasePrice,
            'selling_price' => $price,
            'wholesale_price' => $product->wholesale_price,
            'barcode' => $product->barcode,
            'status' => 'active',
        ];
        $basePayload = $this->applySalesUnitSelection($basePayload, $salesUnitNames, $baseUnit['symbol']);

        ProductUnit::updateOrCreate(
            ['product_id' => $product->id, 'unit_name' => $baseUnit['symbol']],
            $basePayload + ['unit_name' => $baseUnit['symbol']]
        );

        if (
            !empty($product->purchase_unit_id)
            && (float) ($product->conversion_rate ?? 0) > 0
            && Str::lower($purchaseUnit['symbol']) !== Str::lower($baseUnit['symbol'])
        ) {
            ProductUnit::updateOrCreate(
                ['product_id' => $product->id, 'unit_name' => $purchaseUnit['symbol']],
                $this->applySalesUnitSelection([
                    'company_id' => $companyId,
                    'user_id' => $product->user_id ?? auth()->id(),
                    'unit_id' => $purchaseUnit['id'],
                    'unit_symbol' => $purchaseUnit['symbol'],
                    'conversion_factor' => (float) $product->conversion_rate,
                    'is_base_unit' => false,
                    'is_purchase_unit' => true,
                    'is_default_sales_unit' => false,
                    'purchase_price' => $purchasePrice,
                    'selling_price' => null,
                    'wholesale_price' => null,
                    'barcode' => null,
                    'status' => 'active',
                ], $salesUnitNames, $purchaseUnit['symbol'])
            );
        }

        $legacyUnits = [
            'roll' => (float) $product->unitsPerRoll(),
            'carton' => (float) $product->unitsPerCarton(),
        ];

        foreach ($legacyUnits as $unitName => $factor) {
            if ($factor <= 1) {
                continue;
            }

            ProductUnit::updateOrCreate(
                ['product_id' => $product->id, 'unit_name' => $unitName],
                $this->applySalesUnitSelection([
                    'company_id' => $companyId,
                    'user_id' => $product->user_id ?? auth()->id(),
                    'unit_id' => null,
                    'unit_symbol' => $unitName === 'carton' ? 'ctn' : $unitName,
                    'conversion_factor' => $factor,
                    'is_base_unit' => false,
                    'is_purchase_unit' => $product->unit_type === $unitName && empty($product->purchase_unit_id),
                    'is_default_sales_unit' => $product->unit_type === $unitName,
                    'purchase_price' => $purchasePrice > 0 ? round($purchasePrice * $factor, 2) : null,
                    'selling_price' => $price > 0 ? round($price * $factor, 2) : null,
                    'wholesale_price' => $product->wholesale_price ? round((float) $product->wholesale_price * $factor, 2) : null,
                    'barcode' => null,
                    'status' => 'active',
                ], $salesUnitNames, $unitName)
            );
        }
    }

    private function applySalesUnitSelection(array $payload, ?array $salesUnitNames, string $unitName): array
    {
        if ($salesUnitNames !== null && Schema::hasColumn('product_units', 'is_sales_unit')) {
            $payload['is_sales_unit'] = in_array(Str::lower(trim($unitName)), $salesUnitNames, true);
        }

        return $payload;
    }
    private function clearDashboardMetricsCache(?string $branchId = null): void
    {
        $companyId = $this->tenantCompanyId();
        if ($companyId <= 0) {
            return;
        }

        Cache::forget('metrics_co_' . $companyId);
        Cache::forget('metrics_co_' . $companyId . '_global');

        $resolvedBranchId = $branchId ?: ($this->getActiveBranchContext()['id'] ?? null);
        if ($resolvedBranchId) {
            Cache::forget('metrics_co_' . $companyId . '_branch_' . $resolvedBranchId);
        }
    }

    public function undoLastImport(Request $request): RedirectResponse
    {
        $cacheKey = 'product_import_last_' . auth()->id();
        $payload = Cache::get($cacheKey);
        if (empty($payload['ids'])) {
            return redirect()->route('product-list')->with('warning', 'No recent import found to undo.');
        }

        $deleted = 0;
        $failed = 0;
        $skipped = 0;
        $ids = array_unique((array) $payload['ids']);

        foreach ($ids as $id) {
            $product = Product::query()
                ->tap(fn ($query) => $this->applyTenantScope($query, 'products'))
                ->where('id', $id)
                ->first();

            if (!$product) {
                $skipped++;
                continue;
            }

            try {
                if (Schema::hasTable('inventory_history')) {
                    DB::table('inventory_history')->where('product_id', $product->id)->delete();
                }
                $product->delete();
                $deleted++;
            } catch (\Throwable $e) {
                $failed++;
            }
        }

        Cache::forget($cacheKey);

        return redirect()->route('product-list')->with(
            'success',
            "Undo completed. Deleted: {$deleted}, Skipped: {$skipped}, Failed: {$failed}."
        );
    }

    private function sanitizeForProductColumns(array $data): array
    {
        $allowed = array_flip(app(SchemaColumnCache::class)->columns('products') ?? []);

        return array_intersect_key($data, $allowed);
    }

    private function firstOrCreateImportCategory(string $categoryName): Category
    {
        $existing = Category::query()->where('name', $categoryName)->first();
        if ($existing) {
            return $existing;
        }

        $payload = ['name' => $categoryName];

        if (Schema::hasColumn('categories', 'description')) {
            $payload['description'] = 'Auto-created during product import';
        }

        if (Schema::hasColumn('categories', 'status')) {
            $payload['status'] = 1;
        }

        return Category::query()->create($payload);
    }

    private function getAvailableBranches(): array
    {
        try {
            if (!Schema::hasTable('settings')) {
                return [];
            }

            $raw = Setting::where('key', $this->companyScopedSettingKey('branches_json'))->value('value');
            $decoded = json_decode((string) $raw, true);
        } catch (\Throwable $e) {
            Log::warning('Product branch options failed to load', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id(),
            ]);

            return [];
        }

        return collect(is_array($decoded) ? $decoded : [])
            ->filter(fn ($branch) => !empty($branch['id']) && !empty($branch['name']))
            ->values()
            ->all();
    }

    private function resolveBranchContext(?string $branchId = null): array
    {
        $branches = collect($this->getAvailableBranches());

        if ($branchId) {
            $branch = $branches->firstWhere('id', $branchId);
            if ($branch) {
                return [
                    'id' => (string) $branch['id'],
                    'name' => (string) ($branch['name'] ?? ''),
                ];
            }
        }

        $activeBranch = $this->getActiveBranchContext();
        if (!empty($activeBranch['id'])) {
            return $activeBranch;
        }

        $resolver = app(ActiveBranchResolver::class);
        return $resolver->resolvePostingBranch($this->tenantCompanyId())
            ?? $resolver->resolveDefaultBranch(auth()->user())
            ?? $activeBranch;
    }

    private function currentPlanName(): string
    {
        $currentPlan = strtolower((string) session('user_plan'));

        try {
            if ($currentPlan === '' && auth()->check() && Schema::hasTable('subscriptions')) {
                $subscription = Subscription::resolveCurrentForUser(auth()->user())
                    ?? Subscription::where('user_id', auth()->id())->latest()->first();

                $currentPlan = strtolower((string) ($subscription?->plan ?? $subscription?->plan_name ?? ''));
            }
        } catch (\Throwable $e) {
            Log::warning('Product plan lookup failed', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id(),
            ]);
        }

        return $currentPlan;
    }

    private function planSupportsStockTransfer(): bool
    {
        $plan = $this->currentPlanName();

        return $plan === '' || !str_contains($plan, 'basic');
    }

    private function calculateStockFromPackaging(array $validated): float
    {
        $unitsPerCarton = max((float) ($validated['units_per_carton'] ?? 0), 0);
        $unitsPerRoll = max((float) ($validated['units_per_roll'] ?? 0), 0);
        $stockCartons = (float) ($validated['stock_cartons'] ?? 0);
        $stockRolls = (float) ($validated['stock_rolls'] ?? 0);
        $stockUnits = (float) ($validated['stock_units'] ?? 0);

        $cartonFactor = $unitsPerCarton > 0
            ? $unitsPerCarton
            : (Product::isStandaloneCartonConfiguration(
                $validated['unit_type'] ?? null,
                $validated['base_unit_name'] ?? null,
                $unitsPerCarton,
                $validated['measurement_mode'] ?? null
            ) ? 1 : 0);
        $cartonUnits = $stockCartons * $cartonFactor;

        $rollUnits = $unitsPerRoll > 0
            ? ($stockRolls * $unitsPerRoll)
            : $stockRolls;

        return round($cartonUnits + $rollUnits + $stockUnits, 6);
    }

    private function applyMeasurementPreset(Request $request): void
    {
        $mode = $request->input('measurement_mode');
        if (!in_array($mode, ['pieces', 'pieces_carton', 'kg_carton'], true)) {
            return;
        }

        $isKg = $mode === 'kg_carton';
        $symbol = $isKg ? 'kg' : 'pcs';
        $unit = $this->unitRows()->first(function ($unit) use ($isKg) {
            $definition = $this->canonicalUnitDefinition($unit->name ?? '', $unit->symbol ?? '');
            return ($definition['symbol'] ?? null) === ($isKg ? 'kg' : 'pcs');
        });

        if (!$unit) {
            throw ValidationException::withMessages([
                'measurement_mode' => 'The '.($isKg ? 'Kilogram (kg)' : 'Piece (pcs)').' unit is unavailable. Add it under Units and try again.',
            ]);
        }

        // The explicit setup choice is authoritative, even if old hidden fields
        // still contain another measurement. Never infer units from product names.
        $preset = [
            'base_unit_name' => $symbol,
            'unit_id' => $unit->id,
            'base_unit_id' => $unit->id,
            'purchase_unit_id' => null,
            'conversion_rate' => null,
            'units_per_carton' => $mode === 'pieces' ? 0 : ($isKg
                ? $request->input('kg_per_carton', 0)
                : $request->input('units_per_carton', 0)),
            'units_per_roll' => $mode === 'pieces_carton' ? $request->input('units_per_roll', 0) : 0,
            'stock_rolls' => $mode === 'pieces_carton' ? $request->input('stock_rolls', 0) : 0,
            'unit_type' => $mode === 'pieces' ? 'unit' : 'carton',
        ];

        if ($mode === 'pieces') {
            $preset['stock_cartons'] = 0;
        }
        if ($request->has('stock_cartons') || $request->has('stock_units')) {
            $preset['stock'] = null;
        }

        $request->merge($preset);
    }

    private function applyCartonSellingPrice(Product $product, mixed $cartonSellingPrice): void
    {
        if (!Schema::hasTable('product_units') || $cartonSellingPrice === null || $cartonSellingPrice === '') {
            return;
        }

        $product->productUnits()
            ->where(function ($query) {
                $query->whereRaw('LOWER(unit_name) = ?', ['carton'])
                    ->orWhereRaw('LOWER(unit_symbol) = ?', ['ctn']);
            })
            ->update(['selling_price' => (float) $cartonSellingPrice]);
    }

    private function importNumericValue($value): float
    {
        $value = trim(str_replace(',', '', (string) $value));

        return is_numeric($value) ? (float) $value : 0.0;
    }

    private function importPriceValue($value): float
    {
        return max(0.0, $this->importNumericValue($value));
    }

    private function isMeasuredImportUnit(string $unitValue, string $unitTypeValue = ''): bool
    {
        $value = Str::lower(trim($unitValue));
        $unitType = Str::lower(trim($unitTypeValue));
        $measured = ['kg', 'kgs', 'kilogram', 'kilograms', 'litre', 'liter', 'litres', 'liters', 'l'];

        return in_array($value, $measured, true) || in_array($unitType, $measured, true);
    }

    private function spreadsheetRowIterator(UploadedFile $file): \Generator
    {
        $extension = strtolower((string) $file->getClientOriginalExtension());

        if (in_array($extension, ['csv', 'txt'], true)) {
            $handle = fopen($file->getRealPath(), 'r');
            if ($handle === false) {
                return;
            }

            try {
                $delimiter = $this->detectCsvDelimiter($handle);
                while (($line = fgets($handle)) !== false) {
                    $line = $this->normalizeCsvLine($line);
                    if ($line === '') {
                        continue;
                    }

                    $row = str_getcsv($line, $delimiter);
                    $row = $this->expandEmbeddedDelimitedRow($row);
                    if ($row === [null] || $row === false) {
                        continue;
                    }

                    yield $row;
                }
            } finally {
                fclose($handle);
            }

            return;
        }

        $reader = IOFactory::createReaderForFile($file->getRealPath());
        if (method_exists($reader, 'setReadDataOnly')) {
            $reader->setReadDataOnly(true);
        }
        if (method_exists($reader, 'setReadEmptyCells')) {
            $reader->setReadEmptyCells(false);
        }

        $spreadsheet = $reader->load($file->getRealPath());

        try {
            $sheet = $spreadsheet->getSheetByName('Products') && $spreadsheet->getSheetByName('How to use')
                ? $spreadsheet->getSheetByName('Products')
                : $spreadsheet->getActiveSheet();
            foreach ($sheet->getRowIterator() as $row) {
                $cells = [];
                $cellIterator = $row->getCellIterator();
                $cellIterator->setIterateOnlyExistingCells(false);

                foreach ($cellIterator as $cell) {
                    $cells[] = $cell?->getFormattedValue();
                }

                yield $cells;
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
        }
    }

    private function detectCsvDelimiter($handle): string
    {
        $firstLine = fgets($handle);
        if ($firstLine === false) {
            rewind($handle);
            return ',';
        }

        $firstLine = $this->normalizeCsvLine($firstLine);

        $candidates = [',', ';', "\t", '|'];
        $bestDelimiter = ',';
        $bestScore = -1;

        foreach ($candidates as $candidate) {
            $score = substr_count($firstLine, $candidate);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestDelimiter = $candidate;
            }
        }

        rewind($handle);

        return $bestDelimiter;
    }

    private function normalizeCsvLine(string $line): string
    {
        if (str_starts_with($line, "\xFF\xFE")) {
            $line = mb_convert_encoding(substr($line, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($line, "\xFE\xFF")) {
            $line = mb_convert_encoding(substr($line, 2), 'UTF-8', 'UTF-16BE');
        } elseif (str_contains($line, "\x00")) {
            $line = mb_convert_encoding($line, 'UTF-8', 'UTF-16LE');
        }

        $line = preg_replace('/^\x{FEFF}/u', '', $line) ?? $line;

        return trim($line);
    }

    private function expandEmbeddedDelimitedRow(array $row): array
    {
        if (count($row) !== 1) {
            return $row;
        }

        $cell = trim((string) ($row[0] ?? ''));
        if ($cell === '') {
            return $row;
        }

        $delimiters = [',', ';', "\t", '|'];
        $bestDelimiter = null;
        $bestScore = 0;

        foreach ($delimiters as $delimiter) {
            $score = substr_count($cell, $delimiter);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestDelimiter = $delimiter;
            }
        }

        if ($bestDelimiter === null || $bestScore === 0) {
            return $row;
        }

        $trimmedCell = preg_replace('/^"(.*)"$/s', '$1', $cell) ?? $cell;
        $expanded = str_getcsv($trimmedCell, $bestDelimiter);

        return is_array($expanded) && count($expanded) > 1 ? $expanded : $row;
    }

    private function normalizeImportHeaderCell($value): string
    {
        $header = strtolower(trim((string) $value));
        $header = preg_replace('/^\x{FEFF}/u', '', $header) ?? $header;
        $header = preg_replace('/\s+/', ' ', $header) ?? $header;
        $key = str_replace([' ', '-', '/', '.', '(', ')'], '_', $header);
        $key = preg_replace('/_+/', '_', $key) ?? $key;
        $key = trim($key, '_');

        $aliases = [
            'product' => 'name',
            'product_name' => 'name',
            'item' => 'name',
            'item_name' => 'name',
            'stock_item' => 'name',
            'description_name' => 'name',
            'product_code' => 'sku',
            'item_code' => 'sku',
            'code' => 'sku',
            'bar_code' => 'barcode',
            'category_name' => 'category',
            'unit_of_measure' => 'unit',
            'uom' => 'unit',
            'measurement_unit' => 'unit',
            'base_unit' => 'unit',
            'base_unit_name' => 'unit',
            'unit_measure' => 'unit',
            'stock_unit' => 'unit',
            'buying_unit' => 'purchase_unit',
            'purchase_uom' => 'purchase_unit',
            'stock_units_per_purchase_unit' => 'purchase_conversion',
            'purchase_conversion_rate' => 'purchase_conversion',
            'conversion_rate' => 'purchase_conversion',
            'packaging' => 'unit_type',
            'packaging_type' => 'unit_type',
            'type' => 'unit_type',
            'selling_price' => 'retail_price',
            'sales_price' => 'retail_price',
            'sale_price' => 'retail_price',
            's_price' => 'retail_price',
            'cost_price' => 'purchase_price',
            'buying_price' => 'purchase_price',
            'p_price' => 'purchase_price',
            'opening_stock' => 'stock',
            'quantity' => 'stock',
            'qty' => 'stock',
            'stock_qty' => 'stock',
            'opening_qty' => 'stock',
            'cartons' => 'stock_cartons',
            'opening_cartons' => 'stock_cartons',
            'cartons_in_stock' => 'stock_cartons',
            'number_of_cartons' => 'stock_cartons',
            'rolls' => 'stock_rolls',
            'opening_rolls' => 'stock_rolls',
            'extra_rolls' => 'stock_rolls',
            'pieces' => 'stock_units',
            'loose_units' => 'stock_units',
            'opening_units' => 'stock_units',
            'extra_pieces_stock_units' => 'loose_stock',
            'units_per_ctn' => 'units_per_carton',
            'units_per_carton_no_rolls' => 'units_per_carton',
            'pieces_per_carton' => 'units_per_carton',
            'pcs_per_carton' => 'units_per_carton',
            'pcs_per_ctn' => 'units_per_carton',
            'units_per_packet' => 'units_per_roll',
            'pieces_per_roll' => 'units_per_roll',
            'pcs_per_roll' => 'units_per_roll',
            'pcs_units_per_roll' => 'units_per_roll',
        ];

        return $aliases[$key] ?? $key;
    }

    private function isImportHeaderRow(array $header): bool
    {
        $header = array_values(array_filter($header, fn ($column) => $column !== ''));
        if (empty($header)) {
            return false;
        }

        $hasName = in_array('name', $header, true);

        return $hasName;
    }

    public function serveImage(Request $request, string $path)
    {
        $normalized = str_replace('\\', '/', urldecode($path));
        $normalized = ltrim(preg_replace('#\.\./#', '', $normalized) ?? '', '/');
        $normalized = preg_replace('#^public/#', '', $normalized) ?? $normalized;
        $normalized = preg_replace('#^storage/#', '', $normalized) ?? $normalized;

        if ($normalized === '') {
            abort(404);
        }

        if (Storage::disk('public')->exists($normalized)) {
            return $this->cachedPublicMediaResponse($request, Storage::disk('public')->path($normalized));
        }

        $publicCandidates = [
            public_path($normalized),
            public_path('storage/' . $normalized),
            public_path('uploads/' . $normalized),
        ];

        foreach ($publicCandidates as $candidate) {
            if (is_file($candidate)) {
                return $this->cachedPublicMediaResponse($request, $candidate);
            }
        }

        abort(404);
    }

    private function cachedPublicMediaResponse(Request $request, string $path)
    {
        $response = response()->file($path);
        $response->setPublic();
        $response->setMaxAge(3600);
        $response->setLastModified(\Carbon\Carbon::createFromTimestamp(filemtime($path)));
        $response->isNotModified($request);

        return $response;
    }

    /**
     * Product List View with Search and Database Falling Check
     */
    public function index(Request $request)
    {
        if (!$this->hasDatabaseConnection()) {
            return $this->renderProductIndexFallback(
                $request,
                'Product list is temporarily unavailable because the database connection failed.'
            );
        }

        if (!Schema::hasTable('products')) {
            $productRows = collect();
            return view('Inventory.Products.index', [
                'products' => collect(),
                'productRows' => $productRows,
                'categories' => collect(),
                'units' => collect(),
                'availableBranches' => $this->getAvailableBranches(),
                'search' => trim((string) $request->input('search', '')),
                'session_domain' => env('SESSION_DOMAIN', null)
            ]);
        }

        try {
            $search = $request->input('search');
            $activeBranch = $this->getActiveBranchContext();
            $hasCategories = Schema::hasTable('categories') && Schema::hasColumn('products', 'category_id');
            $hasBranchStocksTable = Schema::hasTable('product_branch_stocks');
            $hasBranchStocksBranchId = $hasBranchStocksTable && Schema::hasColumn('product_branch_stocks', 'branch_id');
            $hasBranchStockAvailability = $hasBranchStocksTable && Schema::hasColumn('product_branch_stocks', 'is_available');
            $hasProductBranchName = Schema::hasColumn('products', 'branch_name');
            $hasProductBranchId = Schema::hasColumn('products', 'branch_id');
            $query = Product::query()->withoutGlobalScope('company_id');
            $this->applyTenantScope($query, 'products');

            if ($hasCategories) {
                $query->with('category');
            }

            if (($activeBranch['scope'] ?? 'branch') !== 'all' && !empty($activeBranch['id']) && $hasBranchStocksBranchId) {
                $companyId = $this->tenantCompanyId();
                $branchId = (string) $activeBranch['id'];
                $query->where(function ($branchScoped) use ($companyId, $branchId, $hasBranchStockAvailability) {
                    $branchScoped->whereExists(function ($branchStocks) use ($companyId, $branchId, $hasBranchStockAvailability) {
                        $branchStocks->selectRaw('1')
                            ->from('product_branch_stocks as branch_membership')
                            ->whereColumn('branch_membership.product_id', 'products.id')
                            ->where('branch_membership.branch_id', $branchId)
                            ->where(function ($tenant) use ($companyId) {
                                $tenant->where('branch_membership.company_id', $companyId)
                                    ->orWhereNull('branch_membership.company_id');
                            });
                        if ($hasBranchStockAvailability) {
                            $branchStocks->where('branch_membership.is_available', true);
                        }
                    })->orWhereNotExists(function ($branchStocks) use ($companyId) {
                        $branchStocks->selectRaw('1')
                            ->from('product_branch_stocks as branch_membership')
                            ->whereColumn('branch_membership.product_id', 'products.id')
                            ->where(function ($tenant) use ($companyId) {
                                $tenant->where('branch_membership.company_id', $companyId)
                                    ->orWhereNull('branch_membership.company_id');
                            });
                    });
                });
            } elseif (($activeBranch['scope'] ?? 'branch') !== 'all' && !empty($activeBranch['name']) && $hasProductBranchName) {
                $query->where('products.branch_name', $activeBranch['name']);
            } elseif (($activeBranch['scope'] ?? 'branch') !== 'all' && !empty($activeBranch['id']) && $hasProductBranchId) {
                $query->where('products.branch_id', $activeBranch['id']);
            }

            if (($activeBranch['scope'] ?? 'branch') !== 'all' && $hasBranchStocksBranchId && !empty($activeBranch['id'])) {
                $query->with(['branchStocks' => function ($branchQuery) use ($activeBranch) {
                    $branchQuery->where('branch_id', $activeBranch['id']);
                }]);
            }

            $orderColumn = Schema::hasColumn('products', 'created_at')
                ? 'created_at'
                : (Schema::hasColumn('products', 'id') ? 'id' : null);
            if ($orderColumn) {
                $query->orderByDesc($orderColumn);
            }

            if ($search) {
                $hasNameColumn = Schema::hasColumn('products', 'name');
                $hasSkuColumn = Schema::hasColumn('products', 'sku');
                $hasFashionColumns = Schema::hasColumn('products', 'fashion_size')
                    && Schema::hasColumn('products', 'fashion_color')
                    && Schema::hasColumn('products', 'brand');

                if ($hasNameColumn || $hasSkuColumn || $hasFashionColumns) {
                    $query->where(function ($q) use ($search, $hasNameColumn, $hasSkuColumn, $hasFashionColumns) {
                        if ($hasNameColumn) {
                            $q->where('name', 'like', "%{$search}%");
                        }

                        if ($hasSkuColumn) {
                            $method = $hasNameColumn ? 'orWhere' : 'where';
                            $q->{$method}('sku', 'like', "%{$search}%");
                        }
                        if ($hasFashionColumns) {
                            $q->orWhere('brand', 'like', "%{$search}%")
                                ->orWhere('fashion_size', 'like', "%{$search}%")
                                ->orWhere('fashion_color', 'like', "%{$search}%");
                        }
                    });
                }
            }

            $products = $query->paginate(\App\Support\PageSize::resolve())->withQueryString();
            $products->getCollection()->transform(function ($product) use ($activeBranch, $hasCategories) {
                $product->setAttribute('active_branch_stock', $this->branchInventory->getAvailableStock($product, $activeBranch));
                $product->setAttribute('category_name', $hasCategories ? ($product->category->name ?? null) : null);

                return $product;
            });
            $productRows = $products instanceof \Illuminate\Pagination\AbstractPaginator
                ? $products->getCollection()
                : $products;
            $categories = Schema::hasTable('categories')
                ? Category::orderBy(Schema::hasColumn('categories', 'name') ? 'name' : 'id')->get()
                : collect();
            $units = $this->unitRows();

            return view('Inventory.Products.index', [
                'products' => $products,
                'productRows' => $productRows,
                'transferProductsSearchUrl' => route('inventory.transfer-products.search'),
                'categories' => $categories,
                'units' => $units,
                'availableBranches' => $this->getAvailableBranches(),
                'stockTransferEnabled' => $this->planSupportsStockTransfer(),
                'search' => $search,
                'activeBranch' => $activeBranch,
                'session_domain' => env('SESSION_DOMAIN', null)
            ]);
        } catch (\Throwable $e) {
            Log::error('Product list failed', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id(),
            ]);

            return $this->renderProductIndexFallback(
                $request,
                'Product list failed to load cleanly. The page has been recovered with a safe fallback.'
            );
        }
    }

    /**
     * Unit Definition Logic
     */
    public function units()
    {
        $units = $this->unitRows(false);
        $products = collect();

        return view('Inventory.Products.units', compact('products', 'units'));
    }

    public function storeUnit(Request $request)
    {
        if (!Schema::hasTable('units')) {
            return back()->with('error', 'Units table is not available yet. Please run migrations first.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:120',
            'symbol' => 'required|string|max:30',
            'status' => 'required|in:active,inactive',
        ]);

        $symbol = trim($validated['symbol']);
        $duplicateKey = $this->unitDuplicateKey($validated['name'], $symbol);
        $duplicate = $this->unitRows(false)
            ->contains(fn ($unit) => $this->unitDuplicateKey($unit->name, $unit->symbol) === $duplicateKey);

        if ($duplicate) {
            return back()->withErrors(['symbol' => 'This unit symbol already exists.'])->withInput();
        }

        DB::table('units')->insert([
            'company_id' => $this->tenantCompanyId() ?: null,
            'user_id' => auth()->id(),
            'name' => trim($validated['name']),
            'symbol' => $symbol,
            'status' => $validated['status'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return back()->with('success', 'Unit added successfully.');
    }

    public function updateUnit(Request $request, int $id)
    {
        if (!Schema::hasTable('units') || !$this->visibleUnitQuery($id)->exists()) {
            abort(404);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:120',
            'symbol' => 'required|string|max:30',
            'status' => 'required|in:active,inactive',
        ]);

        $symbol = trim($validated['symbol']);
        $duplicateKey = $this->unitDuplicateKey($validated['name'], $symbol);
        $duplicate = $this->unitRows(false)
            ->filter(fn ($unit) => (int) $unit->id !== (int) $id)
            ->contains(fn ($unit) => $this->unitDuplicateKey($unit->name, $unit->symbol) === $duplicateKey);

        if ($duplicate) {
            return back()->withErrors(['symbol' => 'This unit symbol already exists.'])->withInput();
        }

        $this->visibleUnitQuery($id)->update([
            'name' => trim($validated['name']),
            'symbol' => $symbol,
            'status' => $validated['status'],
            'updated_at' => now(),
        ]);

        return back()->with('success', 'Unit updated successfully.');
    }

    public function toggleUnit(int $id)
    {
        if (!Schema::hasTable('units')) {
            abort(404);
        }

        $unit = $this->visibleUnitQuery($id)->first();
        if (!$unit) {
            abort(404);
        }

        $this->visibleUnitQuery($id)->update([
            'status' => $unit->status === 'active' ? 'inactive' : 'active',
            'updated_at' => now(),
        ]);

        return back()->with('success', 'Unit status updated.');
    }

    public function destroyUnit(int $id)
    {
        if (!Schema::hasTable('units')) {
            abort(404);
        }

        $unit = $this->visibleUnitQuery($id)->first();
        if (!$unit) {
            abort(404);
        }

        $unitColumns = collect(['unit_id', 'base_unit_id', 'purchase_unit_id'])
            ->filter(fn ($column) => Schema::hasColumn('products', $column))
            ->values();

        $isUsed = Schema::hasTable('products') && $unitColumns->isNotEmpty() && DB::table('products')
            ->where(function ($query) use ($id, $unitColumns) {
                foreach ($unitColumns as $column) {
                    $query->orWhere($column, $id);
                }
            })
            ->exists();

        if ($isUsed) {
            $this->visibleUnitQuery($id)->update(['status' => 'inactive', 'updated_at' => now()]);

            return back()->with('success', 'Unit is already used by products, so it was deactivated instead of deleted.');
        }

        $this->visibleUnitQuery($id)->delete();

        return back()->with('success', 'Unit deleted successfully.');
    }
    /**
     * Create Product View
     */
    public function create()
    {
        $categories = Schema::hasTable('categories')
            ? Category::orderBy('name')->get()
            : collect();
        $availableBranches = $this->getAvailableBranches();
        $units = $this->unitRows();
        $priceLists = app(PriceListUsage::class)->activeForCurrentContext($this->tenantCompanyId());
        $fashionCatalogEnabled = Schema::hasColumn('companies', 'fashion_catalog_enabled')
            && (bool) DB::table('companies')->where('id', $this->tenantCompanyId())->value('fashion_catalog_enabled');

        return view('Inventory.Products.add-products', compact('categories', 'availableBranches', 'units', 'priceLists', 'fashionCatalogEnabled'));
    }

    public function updateFashionSettings(Request $request)
    {
        $validated = $request->validate([
            'fashion_catalog_enabled' => 'required|boolean',
        ]);
        $companyId = $this->tenantCompanyId();
        abort_if($companyId < 1 || !Schema::hasColumn('companies', 'fashion_catalog_enabled'), 403);

        DB::table('companies')->where('id', $companyId)->update([
            'fashion_catalog_enabled' => (bool) $validated['fashion_catalog_enabled'],
            'updated_at' => now(),
        ]);

        return back()->with('success', 'Fashion product options updated.');
    }

    private function syncProductPriceListItems(Product $product, array $priceListPrices): void
    {
        if (!Schema::hasTable('price_list_items')) {
            return;
        }

        $activePriceListIds = app(PriceListUsage::class)
            ->activeForCurrentContext((int) ($product->company_id ?? $this->tenantCompanyId()))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($priceListPrices as $priceListId => $price) {
            if (!in_array((int) $priceListId, $activePriceListIds, true)) {
                continue;
            }

            $keys = [
                'price_list_id' => (int) $priceListId,
                'product_id' => $product->id,
                'min_quantity' => 1,
            ];
            $existingItem = DB::table('price_list_items')->where($keys)->first();
            if ($price === null || $price === '') {
                if ($existingItem) {
                    if (Schema::hasColumn('price_list_items', 'deleted_at')) {
                        DB::table('price_list_items')->where('id', $existingItem->id)->update([
                            'deleted_at' => now(),
                            'updated_at' => now(),
                        ]);
                    } else {
                        DB::table('price_list_items')->where('id', $existingItem->id)->delete();
                    }
                }
                continue;
            }

            $payload = [
                'updated_at' => now(),
            ];

            if (Schema::hasColumn('price_list_items', 'price')) {
                $payload['price'] = (float) $price;
            }
            if (Schema::hasColumn('price_list_items', 'unit_price')) {
                $payload['unit_price'] = (float) $price;
            }
            if (Schema::hasColumn('price_list_items', 'currency')) {
                $payload['currency'] = PriceList::whereKey((int) $priceListId)->value('currency') ?: 'NGN';
            }
            if (Schema::hasColumn('price_list_items', 'deleted_at')) {
                $payload['deleted_at'] = null;
            }

            if ($existingItem) {
                DB::table('price_list_items')->where('id', $existingItem->id)->update($payload);
            } else {
                DB::table('price_list_items')->insert(array_merge($keys, $payload, ['created_at' => now()]));
            }
        }
    }

    /**
     * Store New Product
     */
    public function store(Request $request)
    {
        try {
            $this->applyMeasurementPreset($request);

            $cartonPriceRequired = $request->input('measurement_mode') === 'kg_carton'
                && (
                    !$request->boolean('sales_unit_selection_enabled')
                    || in_array('carton', (array) $request->input('sales_units', []), true)
                );
            $cartonSellingPriceRule = $cartonPriceRequired
                    ? 'required|numeric|min:0'
                    : 'nullable|numeric|min:0';
            $rules = [
                'name'             => 'required|string|max:191',
                'sku'              => 'nullable|string|max:191|unique:products,sku',
                'price'            => 'nullable|numeric|min:0',
                'retail_price'     => 'nullable|numeric|min:0',
                'wholesale_price'  => 'nullable|numeric|min:0',
                'special_price'    => 'nullable|numeric|min:0',
                'purchase_price'   => 'nullable|numeric|min:0',
                'stock'            => 'nullable|numeric|min:0',
                'stock_cartons'    => 'nullable|numeric|min:0',
                'stock_rolls'      => 'nullable|numeric|min:0',
                'stock_units'      => 'nullable|numeric|min:0',
                'units_per_carton' => 'nullable|numeric|min:0',
                'units_per_roll'   => 'nullable|numeric|min:0',
                'measurement_mode' => 'nullable|in:custom,pieces,pieces_carton,kg_carton',
                'kg_per_carton'    => 'exclude_unless:measurement_mode,kg_carton|required|numeric|gt:0',
                'carton_selling_price' => $cartonSellingPriceRule,
                'sales_unit_selection_enabled' => 'nullable|boolean',
                'sales_units' => 'required_if:sales_unit_selection_enabled,1|array|min:1|max:2',
                'sales_units.*' => 'required|string|in:kg,carton',
                'base_unit_name'   => 'required|string|max:100',
                'category_id'      => 'nullable|exists:categories,id',
                'unit_id'          => 'required|integer' . (Schema::hasTable('units') ? '|exists:units,id' : ''),
                'base_unit_id'     => 'nullable|integer' . (Schema::hasTable('units') ? '|exists:units,id' : ''),
                'purchase_unit_id' => 'nullable|integer' . (Schema::hasTable('units') ? '|exists:units,id' : ''),
                'conversion_rate'  => 'nullable|numeric|min:0',
                'unit_type'        => 'required|in:unit,sachet,roll,carton',
                'branch_id'        => 'nullable|string',
                'reorder_level'    => 'nullable|integer|min:0',
                'reorder_quantity' => 'nullable|integer|min:0',
                'description'      => 'nullable|string',
                'barcode'          => 'nullable|string|max:191',
                'price_list_prices' => 'nullable|array',
                'price_list_prices.*' => 'nullable|numeric|min:0',
            ];
            $fashionCatalogEnabled = Schema::hasColumn('companies', 'fashion_catalog_enabled')
                && (bool) DB::table('companies')->where('id', $this->tenantCompanyId())->value('fashion_catalog_enabled');
            $rules['use_variants'] = $fashionCatalogEnabled ? 'nullable|boolean' : 'prohibited';
            $rules['variant_prices_enabled'] = $fashionCatalogEnabled ? 'nullable|boolean' : 'prohibited';
            $rules['brand'] = $fashionCatalogEnabled ? 'nullable|string|max:191' : 'prohibited';
            $rules['variants'] = $fashionCatalogEnabled
                ? 'required_if:use_variants,1|array|min:1|max:100'
                : 'prohibited';
            $rules['variants.*.size'] = $fashionCatalogEnabled ? 'nullable|string|max:80' : 'prohibited';
            $rules['variants.*.color'] = $fashionCatalogEnabled ? 'nullable|string|max:80' : 'prohibited';
            $rules['variants.*.sku'] = $fashionCatalogEnabled ? 'nullable|string|max:191|unique:products,sku' : 'prohibited';
            $rules['variants.*.stock'] = $fashionCatalogEnabled ? 'required_with:variants|numeric|min:0' : 'prohibited';
            $rules['variants.*.price'] = $fashionCatalogEnabled
                && $request->boolean('use_variants')
                && $request->boolean('variant_prices_enabled')
                    ? 'nullable|numeric|min:0'
                    : 'prohibited';

            $validator = Validator::make($request->except('image'), $rules);
            $validator->after(function ($v) use ($request, $fashionCatalogEnabled) {
                if ($request->boolean('variant_prices_enabled') && !$request->boolean('use_variants')) {
                    $v->errors()->add('variant_prices_enabled', 'Enable size/colour variants before setting prices per variant.');
                }
                $price = trim((string) $request->input('price', ''));
                $purchase = trim((string) $request->input('purchase_price', ''));
                if ($price === '' && $purchase === '') {
                    $v->errors()->add('price', 'Enter a selling price or a purchase price before saving this product.');
                    $v->errors()->add('purchase_price', 'Enter a selling price or a purchase price before saving this product.');
                }
                if ($request->boolean('sales_unit_selection_enabled')) {
                    if ($request->input('measurement_mode') !== 'kg_carton') {
                        $v->errors()->add('sales_unit_selection_enabled', 'Choose the Kg + Carton measurement setup to configure these sales units.');
                    }

                    $selectedSalesUnits = collect($request->input('sales_units', []))
                        ->map(fn ($unit) => Str::lower(trim((string) $unit)));
                    if ($selectedSalesUnits->contains('kg') && $price === '') {
                        $v->errors()->add('price', 'Enter the selling price per kg because kg is selected for sale.');
                    }
                    if ($selectedSalesUnits->contains('carton') && trim((string) $request->input('carton_selling_price', '')) === '') {
                        $v->errors()->add('carton_selling_price', 'Enter a separate selling price for one carton.');
                    }
                }
                if ($fashionCatalogEnabled && $request->boolean('use_variants')) {
                    $combinations = [];
                    $variantSkus = [];
                    foreach ((array) $request->input('variants', []) as $index => $variant) {
                        $size = mb_strtolower(trim((string) ($variant['size'] ?? '')));
                        $color = mb_strtolower(trim((string) ($variant['color'] ?? '')));
                        if ($size === '' && $color === '') {
                            $v->errors()->add("variants.{$index}.size", 'Enter a size or colour for each variant.');
                        }
                        $combination = json_encode([$size, $color]);
                        if (in_array($combination, $combinations, true)) {
                            $v->errors()->add("variants.{$index}.size", 'Each size and colour combination must be unique.');
                        }
                        $combinations[] = $combination;
                        $sku = strtoupper(trim((string) ($variant['sku'] ?? '')));
                        if ($sku !== '' && in_array($sku, $variantSkus, true)) {
                            $v->errors()->add("variants.{$index}.sku", 'Each variant SKU must be unique.');
                        }
                        if ($sku !== '') {
                            $variantSkus[] = $sku;
                        }
                    }
                }
            });
            $validated = $validator->validate();
            $cartonSellingPrice = $validated['carton_selling_price'] ?? null;
            $salesUnitNames = !empty($validated['sales_unit_selection_enabled'])
                ? collect($validated['sales_units'])->map(fn ($unit) => Str::lower(trim((string) $unit)))->all()
                : null;
            $priceListPrices = $validated['price_list_prices'] ?? [];
            $useVariants = $fashionCatalogEnabled && (bool) ($validated['use_variants'] ?? false);
            $variantPricesEnabled = $useVariants && (bool) ($validated['variant_prices_enabled'] ?? false);
            $brand = $fashionCatalogEnabled ? trim((string) ($validated['brand'] ?? '')) : '';
            $variantRows = $useVariants ? $validated['variants'] : [];
            unset(
                $validated['price_list_prices'],
                $validated['measurement_mode'],
                $validated['kg_per_carton'],
                $validated['carton_selling_price'],
                $validated['sales_unit_selection_enabled'],
                $validated['sales_units'],
                $validated['use_variants'],
                $validated['variant_prices_enabled'],
                $validated['variants'],
                $validated['brand']
            );

            $uploadedImage = $request->file('image');

            $validated['units_per_carton'] = (float) ($validated['units_per_carton'] ?? 0);
            $validated['units_per_roll'] = (float) ($validated['units_per_roll'] ?? 0);
            $validated['stock_cartons'] = (float) ($validated['stock_cartons'] ?? 0);
            $validated['stock_rolls'] = (float) ($validated['stock_rolls'] ?? 0);
            $validated['stock_units'] = (float) ($validated['stock_units'] ?? 0);
            $validated['reorder_level'] = max(0, (int) ($validated['reorder_level'] ?? 0));
            $validated['reorder_quantity'] = max(0, (int) ($validated['reorder_quantity'] ?? 0));
            $retailPrice = (float) ($validated['retail_price'] ?? $validated['price']);
            $validated['price'] = $retailPrice;
            if (Schema::hasColumn('products', 'retail_price')) {
                $validated['retail_price'] = $retailPrice;
            } else {
                unset($validated['retail_price']);
            }
            if (Schema::hasColumn('products', 'wholesale_price')) {
                $validated['wholesale_price'] = isset($validated['wholesale_price']) && $validated['wholesale_price'] !== null && $validated['wholesale_price'] !== ''
                    ? (float) $validated['wholesale_price']
                    : null;
            } else {
                unset($validated['wholesale_price']);
            }
            if (Schema::hasColumn('products', 'special_price')) {
                $validated['special_price'] = isset($validated['special_price']) && $validated['special_price'] !== null && $validated['special_price'] !== ''
                    ? (float) $validated['special_price']
                    : null;
            } else {
                unset($validated['special_price']);
            }
            $validated = $this->applyProductUnitFields($validated);
            if ($request->input('measurement_mode') === 'custom') {
                if ($validated['stock_cartons'] > 0 && $validated['units_per_carton'] <= 0
                    && !Product::isStandaloneCartonConfiguration($validated['unit_type'], $validated['base_unit_name'] ?? null, 0, 'custom')) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'stock_cartons' => 'Enter opening stock in the selected base unit, or set the number of base units in each carton.',
                    ]);
                }
                if ($validated['stock_rolls'] > 0 && $validated['units_per_roll'] <= 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'stock_rolls' => 'Enter opening stock in the selected base unit, or set the number of base units in each roll.',
                    ]);
                }
            }
            $validated['sku'] = $this->generateUniqueSku($validated['sku'] ?? null, $validated['name']);

            $hasPackagingQuantities = $request->has('stock_cartons')
                || $request->has('stock_rolls')
                || $request->has('stock_units');
            $calculatedStock = $validated['stock'] ?? null;

            if ($hasPackagingQuantities || $calculatedStock === null) {
                $calculatedStock = $this->calculateStockFromPackaging(array_merge($validated, [
                    'measurement_mode' => $request->input('measurement_mode'),
                ]));
            }
            $validated['stock'] = (float) ($calculatedStock ?? 0);

            if ($validated['unit_type'] === 'carton'
                && $validated['units_per_carton'] < 1
                && !Product::isStandaloneCartonConfiguration(
                    $validated['unit_type'],
                    $validated['base_unit_name'] ?? null,
                    $validated['units_per_carton'],
                    $request->input('measurement_mode')
                )) {
                return back()->withErrors([
                    'units_per_carton' => 'Enter the number of rolls per carton or the number of loose pieces per carton before saving this carton product.'
                ])->withInput();
            }
            if ($validated['unit_type'] === 'roll' && $validated['units_per_roll'] < 1) {
                return back()->withErrors([
                    'units_per_roll' => 'Enter the number of sachets or loose pieces inside one roll before saving this roll product.'
                ])->withInput();
            }
            if ($validated['unit_type'] === 'sachet' && $validated['stock_units'] < 1 && $validated['stock_rolls'] < 1 && $validated['stock_cartons'] < 1) {
                return back()->withErrors([
                    'stock_units' => 'Enter opening stock for sachets, rolls, or cartons before saving this sachet product.'
                ])->withInput();
            }

            if ($uploadedImage instanceof UploadedFile && $uploadedImage->isValid()) {
                $validated['image'] = $uploadedImage->store('products', 'public');
            }

            $resolvedCompanyId = session('current_tenant_id') ?? auth()->user()?->company_id;
            $selectedBranch = $this->resolveBranchContext($validated['branch_id'] ?? null);

            $validated['status'] = 'active';
            $validated['stock_quantity'] = $validated['stock'];
            $validated['user_id'] = auth()->id();
            if (Schema::hasColumn('products', 'company_id')) {
                $validated['company_id'] = $resolvedCompanyId ?: null;
            } else {
                unset($validated['company_id']);
            }
            if (Schema::hasColumn('products', 'branch_id')) {
                $validated['branch_id'] = $selectedBranch['id'] ?? null;
            } else {
                unset($validated['branch_id']);
            }
            if (Schema::hasColumn('products', 'branch_name')) {
                $validated['branch_name'] = $selectedBranch['name'] ?? null;
            } else {
                unset($validated['branch_name']);
            }
            if (!Schema::hasColumn('products', 'reorder_level')) {
                unset($validated['reorder_level']);
            }
            if (!Schema::hasColumn('products', 'reorder_quantity')) {
                unset($validated['reorder_quantity']);
            }
            $groupId = $useVariants ? (string) Str::uuid() : null;
            $definitions = $useVariants ? $variantRows : [[
                'size' => null,
                'color' => null,
                'sku' => $validated['sku'],
                'stock' => $validated['stock'],
            ]];
            $products = DB::transaction(function () use (
                $definitions,
                $validated,
                $brand,
                $groupId,
                $useVariants,
                $variantPricesEnabled,
                $priceListPrices,
                $cartonSellingPrice,
                $salesUnitNames,
                $selectedBranch,
                $resolvedCompanyId
            ) {
                $created = [];
                foreach ($definitions as $definition) {
                    $variantStock = $useVariants ? (float) $definition['stock'] : (float) $validated['stock'];
                    $label = collect([$brand, $definition['size'] ?? null, $definition['color'] ?? null])
                        ->filter(fn ($value) => filled($value))
                        ->implode(' ');
                    $payload = $validated;
                    $payload['sku'] = $this->generateUniqueSku(
                        $definition['sku'] ?? null,
                        trim($validated['name'] . ' ' . $label)
                    );
                    $payload['stock'] = $variantStock;
                    $payload['stock_quantity'] = $variantStock;
                    if ($variantPricesEnabled && filled($definition['price'] ?? null)) {
                        $payload['price'] = (float) $definition['price'];
                        if (Schema::hasColumn('products', 'retail_price')) {
                            $payload['retail_price'] = (float) $definition['price'];
                        }
                    }
                    $payload['brand'] = $brand !== '' ? $brand : null;
                    $payload['fashion_size'] = filled($definition['size'] ?? null) ? trim((string) $definition['size']) : null;
                    $payload['fashion_color'] = filled($definition['color'] ?? null) ? trim((string) $definition['color']) : null;
                    $payload['variant_group_id'] = $groupId;
                    $product = Product::create($payload);
                    $this->syncProductPriceListItems($product, $priceListPrices);

                    if (Schema::hasTable('product_branch_stocks')) {
                        $branchId = $selectedBranch['id'] ?? null;
                        if (!empty($branchId)) {
                            DB::table('product_branch_stocks')->insert([
                                'product_id' => $product->id,
                                'branch_id' => $branchId,
                                'branch_name' => $selectedBranch['name'] ?? null,
                                'quantity' => $variantStock,
                                'company_id' => $product->company_id ?? ($resolvedCompanyId ?: null),
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }

                    $this->branchInventory->seedOpeningStock(
                        $product,
                        $variantStock,
                        $selectedBranch,
                        $product->company_id ?: ($resolvedCompanyId ?: null)
                    );
                    $this->syncProductUnitRows($product->fresh(['unit', 'baseUnit', 'purchaseUnit']), $salesUnitNames);
                    $this->applyCartonSellingPrice($product, $cartonSellingPrice);
                    $created[] = $product;
                }

                return $created;
            });
            $this->clearDashboardMetricsCache($selectedBranch['id'] ?? null);

            return redirect()->route('product-list')
                ->with('success', count($products) > 1 ? count($products) . ' product variants added successfully.' : 'Product added successfully.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Log::error('Product store failed', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id(),
                'payload' => $request->except(['image']),
            ]);

            $message = 'Product could not be added.';
            $showDetail = config('app.debug') || auth()->user()?->isSuperAdmin();
            if ($showDetail) {
                $message .= ' ' . $e->getMessage();
            } else {
                $message .= ' Please check the highlighted fields and try again.';
            }

            return back()
                ->withInput()
                ->with('error', $message);
        }
    }

    /**
     * THE FIX: Added Missing Edit Method
     */
    public function edit($id)
    {
        $product = Product::with('activeProductUnits')->findOrFail($id);
        $stockEntryLocked = $this->productHasPostedStockMovement($product);
        $activeBranch = $this->getActiveBranchContext();
        $availableBranches = $this->getAvailableBranches();
        if (($activeBranch['scope'] ?? '') === 'all' && $availableBranches !== []) {
            $activeBranch = $this->resolveBranchContext((string) $availableBranches[0]['id']);
        }
        $product->setAttribute('active_branch_stock', $this->branchInventory->getAvailableStock($product, $activeBranch));
        $categories = Category::orderBy('name')->get();
        $units = $this->unitRows();
        $priceLists = app(PriceListUsage::class)->activeForCurrentContext((int) ($product->company_id ?? $this->tenantCompanyId()));
        $priceListPrices = [];
        if (Schema::hasTable('price_list_items') && $priceLists->isNotEmpty()) {
            $priceColumn = Schema::hasColumn('price_list_items', 'price') ? 'price' : 'unit_price';
            $priceListPrices = DB::table('price_list_items')
                ->where('product_id', $product->id)
                ->where('min_quantity', 1)
                ->whereIn('price_list_id', $priceLists->pluck('id'))
                ->when(Schema::hasColumn('price_list_items', 'deleted_at'), fn ($query) => $query->whereNull('deleted_at'))
                ->pluck($priceColumn, 'price_list_id')
                ->all();
        }
        $fashionCatalogEnabled = Schema::hasColumn('companies', 'fashion_catalog_enabled')
            && (bool) DB::table('companies')->where('id', $this->tenantCompanyId())->value('fashion_catalog_enabled');
        $variantProducts = collect();
        if (
            $fashionCatalogEnabled
            && Schema::hasColumn('products', 'variant_group_id')
            && !empty($product->variant_group_id)
        ) {
            $variantQuery = Product::query()->where('variant_group_id', $product->variant_group_id);
            if (Schema::hasColumn('products', 'company_id')) {
                $variantQuery->where('company_id', $product->company_id ?: $this->tenantCompanyId());
            } elseif (Schema::hasColumn('products', 'user_id')) {
                $variantQuery->where('user_id', $product->user_id ?: auth()->id());
            }
            $variantProducts = $variantQuery->get()->map(function ($variant) use ($activeBranch) {
                $variant->setAttribute(
                    'active_branch_stock',
                    $this->branchInventory->getAvailableStock($variant, $activeBranch)
                );

                return $variant;
            });
        }
        
        return view('Inventory.Products.edit', compact(
            'product',
            'categories',
            'units',
            'activeBranch',
            'availableBranches',
            'priceLists',
            'priceListPrices',
            'fashionCatalogEnabled',
            'variantProducts',
            'stockEntryLocked'
        ));
    }

public function inventory(Request $request)
{
    if (!$request->boolean('adjust') && !$request->boolean('report')) {
        return view('Inventory.stock-actions', [
            'activeBranch' => $this->getActiveBranchContext(),
            'adjustmentUrl' => route('inventory.Products', ['adjust' => 1]),
            'movementsUrl' => route('reports.stock-movements'),
            'reportUrl' => route('inventory.Products', ['report' => 1]),
        ]);
    }

    $fromDate = $request->input('from_date');
    $toDate = $request->input('to_date');
    $productId = $request->input('product_id');
    $fromStart = $fromDate ? \Carbon\Carbon::parse($fromDate)->startOfDay()->toDateTimeString() : null;
    $toEnd = $toDate ? \Carbon\Carbon::parse($toDate)->endOfDay()->toDateTimeString() : null;

    $user = auth()->user();
    $companyId = (int) ($user?->company_id ?? 0);
    $applyTenantScope = function ($query, string $table) use ($companyId, $user) {
        if ($companyId > 0 && Schema::hasColumn($table, 'company_id')) {
            $query->where(function ($sub) use ($table, $companyId, $user) {
                $sub->where("{$table}.company_id", $companyId);

                if ($user && Schema::hasColumn($table, 'user_id')) {
                    $sub->orWhere(function ($fallback) use ($table, $user) {
                        $fallback->whereNull("{$table}.company_id")
                            ->where("{$table}.user_id", $user->id);
                    });
                }
            });
        } elseif ($user && Schema::hasColumn($table, 'user_id')) {
            $query->where("{$table}.user_id", $user->id);
        }

        return $query;
    };

    $activeBranch = $this->getActiveBranchContext();
    $adjustmentBranches = $this->getAvailableBranches();
    if ($adjustmentBranches === [] && !empty($activeBranch['id'])) {
        $adjustmentBranches = [[
            'id' => (string) $activeBranch['id'],
            'name' => (string) ($activeBranch['name'] ?? 'Active Branch'),
        ]];
    }
    $productsQuery = Product::query()
        ->orderBy('name', 'asc')
        ->tap(fn ($q) => $applyTenantScope($q, 'products'));

    if (!empty($activeBranch['id']) && Schema::hasTable('product_branch_stocks')) {
        $productsQuery->whereHas('branchStocks', fn ($q) => $q->where('branch_id', $activeBranch['id']));
    } elseif (!empty($activeBranch['id']) && Schema::hasColumn('products', 'branch_id')) {
        $productsQuery->where('products.branch_id', $activeBranch['id']);
    } elseif (!empty($activeBranch['name']) && Schema::hasColumn('products', 'branch_name')) {
        $productsQuery->where('products.branch_name', $activeBranch['name']);
    }

    $products = $productsQuery->get(['id', 'name']);
    $adjustmentProductsQuery = Product::query()
        ->orderBy('name')
        ->tap(fn ($q) => $applyTenantScope($q, 'products'));
    $adjustmentProductColumns = array_values(array_filter(
        ['id', 'name', 'sku'],
        fn ($column) => Schema::hasColumn('products', $column)
    ));
    $adjustmentProducts = $adjustmentProductsQuery->get($adjustmentProductColumns);

    $purchaseDateColumn = Schema::hasColumn('purchases', 'purchase_date')
        ? 'purchase_date'
        : (Schema::hasColumn('purchases', 'date') ? 'date' : 'created_at');

    $saleDateColumn = Schema::hasColumn('sales', 'order_date')
        ? 'order_date'
        : (Schema::hasColumn('sales', 'date') ? 'date' : 'created_at');

    if (!$fromDate || !$toDate) {
        $latestActivity = null;

        if (Schema::hasTable('inventory_history')) {
            $historyLatest = DB::table('inventory_history')
                ->when(
                    $companyId > 0 && Schema::hasColumn('products', 'company_id'),
                    function ($q) use ($companyId) {
                        $q->join('products', 'inventory_history.product_id', '=', 'products.id')
                          ->where('products.company_id', $companyId);
                    }
                )
                ->tap(fn ($q) => $this->applyBranchScope($q, 'inventory_history', $activeBranch))
                ->when(
                    $companyId === 0 && $user && Schema::hasColumn('inventory_history', 'user_id'),
                    fn ($q) => $q->where('inventory_history.user_id', $user->id)
                )
                ->max('inventory_history.created_at');
            $latestActivity = $historyLatest ?: $latestActivity;
        }

        if (Schema::hasTable('purchases')) {
            $purchaseLatest = DB::table('purchases')
                ->tap(fn ($q) => $applyTenantScope($q, 'purchases'))
                ->tap(fn ($q) => $this->applyBranchScope($q, 'purchases', $activeBranch))
                ->max('purchases.' . $purchaseDateColumn);
            if ($purchaseLatest && (!$latestActivity || $purchaseLatest > $latestActivity)) {
                $latestActivity = $purchaseLatest;
            }
        }

        if (Schema::hasTable('sales')) {
            $saleLatest = DB::table('sales')
                ->tap(fn ($q) => $applyTenantScope($q, 'sales'))
                ->tap(fn ($q) => $this->applyBranchScope($q, 'sales', $activeBranch))
                ->max('sales.' . $saleDateColumn);
            if ($saleLatest && (!$latestActivity || $saleLatest > $latestActivity)) {
                $latestActivity = $saleLatest;
            }
        }

        $effectiveEnd = $latestActivity
            ? \Carbon\Carbon::parse($latestActivity)->endOfDay()
            : now()->endOfDay();

        $toDate = $toDate ?: $effectiveEnd->toDateString();
        $fromDate = $fromDate ?: $effectiveEnd->copy()->startOfMonth()->toDateString();
        $fromStart = \Carbon\Carbon::parse($fromDate)->startOfDay()->toDateTimeString();
        $toEnd = \Carbon\Carbon::parse($toDate)->endOfDay()->toDateTimeString();
    }

    $hasPurchaseQty = Schema::hasColumn('purchase_items', 'qty');
    $hasPurchaseQuantity = Schema::hasColumn('purchase_items', 'quantity');
    $hasPurchaseUnitPrice = Schema::hasColumn('purchase_items', 'unit_price');
    $hasPurchaseRate = Schema::hasColumn('purchase_items', 'rate');
    $hasSaleQty = Schema::hasColumn('sale_items', 'qty');
    $hasSaleQuantity = Schema::hasColumn('sale_items', 'quantity');
    $hasSaleUnitPrice = Schema::hasColumn('sale_items', 'unit_price');
    $hasSaleRate = Schema::hasColumn('sale_items', 'rate');
    $saleTotalColumn = Schema::hasColumn('sale_items', 'total_price')
        ? 'total_price'
        : (Schema::hasColumn('sale_items', 'subtotal') ? 'subtotal' : null);

    $purchaseQtyExpr = match (true) {
        $hasPurchaseQty && $hasPurchaseQuantity =>
            'COALESCE(NULLIF(purchase_items.qty, 0), purchase_items.quantity, 0)',
        $hasPurchaseQty => 'COALESCE(purchase_items.qty, 0)',
        $hasPurchaseQuantity => 'COALESCE(purchase_items.quantity, 0)',
        default => '0',
    };
    $purchasePriceExpr = match (true) {
        $hasPurchaseUnitPrice && $hasPurchaseRate =>
            'COALESCE(NULLIF(purchase_items.unit_price, 0), purchase_items.rate, 0)',
        $hasPurchaseUnitPrice => 'COALESCE(purchase_items.unit_price, 0)',
        $hasPurchaseRate => 'COALESCE(purchase_items.rate, 0)',
        default => '0',
    };
    $saleQtyExpr = match (true) {
        $hasSaleQty && $hasSaleQuantity =>
            'COALESCE(NULLIF(sale_items.qty, 0), sale_items.quantity, 0)',
        $hasSaleQty => 'COALESCE(sale_items.qty, 0)',
        $hasSaleQuantity => 'COALESCE(sale_items.quantity, 0)',
        default => '0',
    };
    $saleUnitPriceExpr = match (true) {
        $hasSaleUnitPrice && $hasSaleRate =>
            'COALESCE(NULLIF(sale_items.unit_price, 0), sale_items.rate, 0)',
        $hasSaleUnitPrice => 'COALESCE(sale_items.unit_price, 0)',
        $hasSaleRate => 'COALESCE(sale_items.rate, 0)',
        default => '0',
    };
    $saleTotalExpr = $saleTotalColumn
        ? "COALESCE(sale_items.{$saleTotalColumn}, ({$saleQtyExpr} * {$saleUnitPriceExpr}))"
        : "({$saleQtyExpr} * {$saleUnitPriceExpr})";

    $stockIn = DB::table('purchase_items')
        ->join('purchases', 'purchase_items.purchase_id', '=', 'purchases.id')
        ->select([
            DB::raw('DATE(purchases.' . $purchaseDateColumn . ') as log_date'),
            DB::raw("SUM({$purchaseQtyExpr}) as qty_in"),
            DB::raw('0 as qty_out'),
            DB::raw("SUM({$purchaseQtyExpr} * {$purchasePriceExpr}) as val_in"),
            DB::raw('0 as val_out'),
        ])
        ->whereBetween('purchases.' . $purchaseDateColumn, [$fromStart, $toEnd])
        ->when(!empty($productId), fn ($q) => $q->where('purchase_items.product_id', $productId))
        ->tap(fn ($q) => $applyTenantScope($q, 'purchases'))
        ->tap(fn ($q) => $this->applyBranchScope($q, 'purchases', $activeBranch))
        ->groupBy('log_date');

    if (!(clone $stockIn)->exists()) {
        if (Schema::hasTable('inventory_history') && Schema::hasTable('products')) {
            $historyStockIn = DB::table('inventory_history')
                ->join('products', 'inventory_history.product_id', '=', 'products.id')
                ->select([
                    DB::raw('DATE(inventory_history.created_at) as log_date'),
                    DB::raw('SUM(COALESCE(inventory_history.quantity, 0)) as qty_in'),
                    DB::raw('0 as qty_out'),
                    DB::raw('SUM(COALESCE(inventory_history.quantity, 0) * COALESCE(products.purchase_price, products.price, 0)) as val_in'),
                    DB::raw('0 as val_out'),
                ])
                ->whereRaw("LOWER(COALESCE(inventory_history.type, '')) = 'in'")
                ->whereBetween('inventory_history.created_at', [$fromStart, $toEnd])
                ->when(!empty($productId), fn ($q) => $q->where('inventory_history.product_id', $productId))
                ->when(
                    $companyId > 0 && Schema::hasColumn('products', 'company_id'),
                    fn ($q) => $q->where('products.company_id', $companyId)
                )
                ->tap(fn ($q) => $this->applyBranchScope($q, 'inventory_history', $activeBranch))
                ->groupBy('log_date');

            $stockIn = DB::query()->fromSub($historyStockIn, 'stk_in');
        } elseif (Schema::hasTable('purchases')) {
            $headerStockIn = DB::table('purchases')
                ->select([
                    DB::raw('DATE(purchases.' . $purchaseDateColumn . ') as log_date'),
                    DB::raw('COUNT(*) as qty_in'),
                    DB::raw('0 as qty_out'),
                    DB::raw('SUM(COALESCE(purchases.total_amount, 0)) as val_in'),
                    DB::raw('0 as val_out'),
                ])
                ->whereBetween('purchases.' . $purchaseDateColumn, [$fromStart, $toEnd])
                ->tap(fn ($q) => $applyTenantScope($q, 'purchases'))
                ->tap(fn ($q) => $this->applyBranchScope($q, 'purchases', $activeBranch))
                ->groupBy('log_date');

            $stockIn = DB::query()->fromSub($headerStockIn, 'stk_in');
        }
    }

    $stockOut = DB::table('sale_items')
        ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
        ->select([
            DB::raw('DATE(sales.' . $saleDateColumn . ') as log_date'),
            DB::raw('0 as qty_in'),
            DB::raw("SUM({$saleQtyExpr}) as qty_out"),
            DB::raw('0 as val_in'),
            DB::raw("SUM({$saleTotalExpr}) as val_out"),
        ])
        ->whereBetween('sales.' . $saleDateColumn, [$fromStart, $toEnd])
        ->when(!empty($productId), fn ($q) => $q->where('sale_items.product_id', $productId))
        ->tap(fn ($q) => $applyTenantScope($q, 'sales'))
        ->tap(fn ($q) => $this->applyBranchScope($q, 'sales', $activeBranch))
        ->groupBy('log_date');

    if (!(clone $stockOut)->exists()) {
        if (Schema::hasTable('inventory_history') && Schema::hasTable('products')) {
            $historyStockOut = DB::table('inventory_history')
                ->join('products', 'inventory_history.product_id', '=', 'products.id')
                ->select([
                    DB::raw('DATE(inventory_history.created_at) as log_date'),
                    DB::raw('0 as qty_in'),
                    DB::raw('SUM(COALESCE(inventory_history.quantity, 0)) as qty_out'),
                    DB::raw('0 as val_in'),
                    DB::raw('SUM(COALESCE(inventory_history.quantity, 0) * COALESCE(products.price, products.purchase_price, 0)) as val_out'),
                ])
                ->whereRaw("LOWER(COALESCE(inventory_history.type, '')) IN ('out', 'stock out', 'damage', 'damaged', 'waste', 'spoilage', 'write_off')")
                ->whereBetween('inventory_history.created_at', [$fromStart, $toEnd])
                ->when(!empty($productId), fn ($q) => $q->where('inventory_history.product_id', $productId))
                ->when(
                    $companyId > 0 && Schema::hasColumn('products', 'company_id'),
                    fn ($q) => $q->where('products.company_id', $companyId)
                )
                ->tap(fn ($q) => $this->applyBranchScope($q, 'inventory_history', $activeBranch))
                ->groupBy('log_date');

            $stockOut = DB::query()->fromSub($historyStockOut, 'stk_out');
        } elseif (Schema::hasTable('sales')) {
            $headerStockOut = DB::table('sales')
                ->select([
                    DB::raw('DATE(sales.' . $saleDateColumn . ') as log_date'),
                    DB::raw('0 as qty_in'),
                    DB::raw('COUNT(*) as qty_out'),
                    DB::raw('0 as val_in'),
                    DB::raw('SUM(COALESCE(sales.total, 0)) as val_out'),
                ])
                ->whereBetween('sales.' . $saleDateColumn, [$fromStart, $toEnd])
                ->tap(fn ($q) => $applyTenantScope($q, 'sales'))
                ->tap(fn ($q) => $this->applyBranchScope($q, 'sales', $activeBranch))
                ->groupBy('log_date');

            $stockOut = DB::query()->fromSub($headerStockOut, 'stk_out');
        }
    }

    $rows = DB::table(DB::query()->fromSub($stockIn->unionAll($stockOut), 'stk'))
        ->select([
            'log_date',
            DB::raw('SUM(qty_in) as total_qty_in'),
            DB::raw('SUM(qty_out) as total_qty_out'),
            DB::raw('SUM(val_in) as total_val_in'),
            DB::raw('SUM(val_out) as total_val_out'),
        ])
        ->groupBy('log_date')
        ->orderBy('log_date', 'desc')
        ->get();

    $stockreports = $rows->map(fn($item) => [
        'Date' => \Carbon\Carbon::parse($item->log_date)->format('d M y'),
        'QtyIn' => (float) $item->total_qty_in,
        'QtyOut' => (float) $item->total_qty_out,
        'ValIn' => (float) $item->total_val_in,
        'ValOut' => (float) $item->total_val_out,
        'NetValue' => (float) $item->total_val_in - (float) $item->total_val_out,
    ]);

    return view('Reports.Reports.stock-report', compact('products', 'adjustmentProducts', 'adjustmentBranches', 'activeBranch', 'stockreports', 'fromDate', 'toDate', 'productId'));
}
    /**
     * Update Product
     */
    public function update(Request $request, $id)
    {
        $product = Product::findOrFail($id);
        $this->applyMeasurementPreset($request);
        if ($request->input('stock_entry_mode') === 'packaging') {
            $stockPackaging = array_merge([
                'base_unit_name' => $product->base_unit_name,
                'unit_type' => $product->unit_type,
                'units_per_carton' => $product->units_per_carton,
                'units_per_roll' => $product->units_per_roll,
            ], $request->all());
            $request->merge(['stock' => $this->calculateStockFromPackaging($stockPackaging)]);
        }
        if ($request->boolean('sales_unit_selection_enabled')) {
            $selectedSalesUnits = array_map(
                fn ($unit) => Str::lower(trim((string) $unit)),
                (array) $request->input('sales_units', [])
            );
            $salesUnitErrors = [];
            if ($request->input('measurement_mode') !== 'kg_carton') {
                $salesUnitErrors['sales_unit_selection_enabled'] = 'Choose the Kg + Carton measurement setup to configure these sales units.';
            }
            if (in_array('kg', $selectedSalesUnits, true) && trim((string) $request->input('price', '')) === '') {
                $salesUnitErrors['price'] = 'Enter the selling price per kg because kg is selected for sale.';
            }
            if (in_array('carton', $selectedSalesUnits, true) && trim((string) $request->input('carton_selling_price', '')) === '') {
                $salesUnitErrors['carton_selling_price'] = 'Enter a separate selling price for one carton.';
            }
            if ($salesUnitErrors !== []) {
                return back()->withErrors($salesUnitErrors)->withInput();
            }
        }

        $fashionCatalogEnabled = Schema::hasColumn('companies', 'fashion_catalog_enabled')
            && (bool) DB::table('companies')->where('id', $this->tenantCompanyId())->value('fashion_catalog_enabled');
        $cartonPriceRequired = $request->input('measurement_mode') === 'kg_carton'
            && (
                !$request->boolean('sales_unit_selection_enabled')
                || in_array('carton', (array) $request->input('sales_units', []), true)
            );
        $cartonSellingPriceRule = $cartonPriceRequired
                ? 'required|numeric|min:0'
                : 'nullable|numeric|min:0';
        $priceRule = 'required|numeric|min:0';
        if (
            $request->boolean('sales_unit_selection_enabled')
            && !in_array('kg', (array) $request->input('sales_units', []), true)
        ) {
            $priceRule = 'nullable|numeric|min:0';
        }
        $validated = $request->validate([
            'name'             => 'required|string|max:191',
            'sku'              => 'nullable|string|max:191|unique:products,sku,' . $id,
            'price'            => $priceRule,
            'retail_price'     => 'nullable|numeric|min:0',
            'wholesale_price'  => 'nullable|numeric|min:0',
            'special_price'    => 'nullable|numeric|min:0',
            'purchase_price'   => 'required|numeric|min:0',
            'stock'            => 'required|numeric|min:0',
            'stock_cartons'    => 'nullable|numeric|min:0',
            'stock_rolls'      => 'nullable|numeric|min:0',
            'stock_units'      => 'nullable|numeric|min:0',
            'stock_entry_mode' => 'nullable|in:total,packaging',
            'units_per_carton' => 'nullable|numeric|min:0',
            'units_per_roll'   => 'nullable|numeric|min:0',
            'measurement_mode' => 'nullable|in:custom,pieces,pieces_carton,kg_carton',
            'kg_per_carton'    => 'exclude_unless:measurement_mode,kg_carton|required|numeric|gt:0',
            'carton_selling_price' => $cartonSellingPriceRule,
            'sales_unit_selection_enabled' => 'nullable|boolean',
            'sales_units' => 'required_if:sales_unit_selection_enabled,1|array|min:1|max:2',
            'sales_units.*' => 'required|string|in:kg,carton',
            'base_unit_name'   => 'nullable|string|max:100',
            'category_id'      => 'nullable|exists:categories,id',
            'unit_id'          => 'nullable|integer' . (Schema::hasTable('units') ? '|exists:units,id' : ''),
            'base_unit_id'     => 'nullable|integer' . (Schema::hasTable('units') ? '|exists:units,id' : ''),
            'purchase_unit_id' => 'nullable|integer' . (Schema::hasTable('units') ? '|exists:units,id' : ''),
            'conversion_rate'  => 'nullable|numeric|min:0',
            'unit_type'        => 'required|in:unit,sachet,roll,carton',
            'status'           => 'required|in:active,inactive',
            'description'      => 'nullable|string',
            'barcode'          => 'nullable|string|max:191',
            'branch_id'        => 'nullable|string|max:191',
            'price_list_prices' => 'nullable|array',
            'price_list_prices.*' => 'nullable|numeric|min:0',
            'expiry_date'      => 'nullable|date',
            'reorder_level'    => 'nullable|integer|min:0',
            'reorder_quantity' => 'nullable|integer|min:0',
            'brand'            => $fashionCatalogEnabled ? 'nullable|string|max:191' : 'prohibited',
            'fashion_size'     => $fashionCatalogEnabled ? 'nullable|string|max:80' : 'prohibited',
            'fashion_color'    => $fashionCatalogEnabled ? 'nullable|string|max:80' : 'prohibited',
        ]);

        $cartonSellingPrice = $validated['carton_selling_price'] ?? null;
        $priceListPrices = $validated['price_list_prices'] ?? [];
        $requestedBranchId = trim((string) ($validated['branch_id'] ?? ''));
        $salesUnitNames = !empty($validated['sales_unit_selection_enabled'])
            ? collect($validated['sales_units'])->map(fn ($unit) => Str::lower(trim((string) $unit)))->all()
            : null;
        unset(
            $validated['measurement_mode'],
            $validated['kg_per_carton'],
            $validated['carton_selling_price'],
            $validated['sales_unit_selection_enabled'],
            $validated['sales_units'],
            $validated['stock_entry_mode'],
            $validated['branch_id'],
            $validated['price_list_prices']
        );
        $availableBranches = collect($this->getAvailableBranches());
        if ($requestedBranchId !== '' && !$availableBranches->contains(fn ($branch) => (string) ($branch['id'] ?? '') === $requestedBranchId)) {
            return back()->withErrors(['branch_id' => 'Select a valid stock branch.'])->withInput();
        }
        $stockBranch = $this->resolveBranchContext($requestedBranchId ?: null);
        $validated['base_unit_name'] = trim((string) ($validated['base_unit_name'] ?? ''))
            ?: ($product->base_unit_name ?: 'pcs');
        $validated['unit_id'] = $validated['unit_id'] ?? $product->unit_id;
        $validated['units_per_carton'] = (float) ($validated['units_per_carton'] ?? $product->units_per_carton ?? 0);
        $validated['units_per_roll'] = (float) ($validated['units_per_roll'] ?? $product->units_per_roll ?? 0);
        $validated['stock_cartons'] = (float) ($validated['stock_cartons'] ?? $product->stock_cartons ?? 0);
        $validated['stock_rolls'] = (float) ($validated['stock_rolls'] ?? $product->stock_rolls ?? 0);
        $validated['stock_units'] = (float) ($validated['stock_units'] ?? $product->stock_units ?? 0);
        if ($request->input('stock_entry_mode') === 'packaging') {
            if ($validated['stock_cartons'] > 0
                && $validated['units_per_carton'] <= 0
                && !Product::isStandaloneCartonConfiguration(
                    $validated['unit_type'],
                    $validated['base_unit_name'],
                    $validated['units_per_carton'],
                    $validated['measurement_mode'] ?? null
                )) {
                return back()->withErrors([
                    'units_per_carton' => 'Set the base-unit quantity per carton before entering carton stock.',
                ])->withInput();
            }
            if ($validated['stock_rolls'] > 0 && $validated['units_per_roll'] <= 0) {
                return back()->withErrors([
                    'units_per_roll' => 'Set the base-unit quantity per roll before entering roll stock.',
                ])->withInput();
            }
        }
        $validated['reorder_level'] = max(0, (int) ($validated['reorder_level'] ?? 0));
        $validated['reorder_quantity'] = max(0, (int) ($validated['reorder_quantity'] ?? 0));
        $retailPrice = (float) ($validated['retail_price'] ?? $validated['price']);
        $validated['price'] = $retailPrice;
        if (Schema::hasColumn('products', 'retail_price')) {
            $validated['retail_price'] = $retailPrice;
        } else {
            unset($validated['retail_price']);
        }
        if (Schema::hasColumn('products', 'wholesale_price')) {
            $validated['wholesale_price'] = isset($validated['wholesale_price']) && $validated['wholesale_price'] !== null && $validated['wholesale_price'] !== ''
                ? (float) $validated['wholesale_price']
                : null;
        } else {
            unset($validated['wholesale_price']);
        }
        if (Schema::hasColumn('products', 'special_price')) {
            $validated['special_price'] = isset($validated['special_price']) && $validated['special_price'] !== null && $validated['special_price'] !== ''
                ? (float) $validated['special_price']
                : null;
        } else {
            unset($validated['special_price']);
        }
        $validated = $this->applyProductUnitFields($validated);
        $validated['sku'] = $this->generateUniqueSku($validated['sku'] ?? null, $validated['name'], $product->id);

        $calculatedStock = $validated['stock'] ?? null;
        if ($calculatedStock === null) {
            $calculatedStock = $this->calculateStockFromPackaging($validated);
        }
        $validated['stock'] = (float) ($calculatedStock ?? (float) $product->stock);
        $existingBranchStock = $this->branchInventory->getAvailableStock($product, $stockBranch);
        $stockEntryLocked = $this->productHasPostedStockMovement($product);
        if ($stockEntryLocked && abs($validated['stock'] - $existingBranchStock) > 0.00001) {
            return back()->withErrors([
                'stock' => 'This product already has stock history. Receive new stock through Purchases → Bills, or correct a count through Inventory → Stock Adjustment.',
            ])->withInput();
        }
        if (abs($validated['stock'] - $existingBranchStock) > 0.00001) {
            $this->authorizeStockPermission('inventory.stock.edit');
            if ($validated['stock'] > $existingBranchStock) {
                $this->authorizeStockPermission('inventory.products.add_opening_stock');
            }
        }

        $unitTypeChanged = $validated['unit_type'] !== (string) $product->unit_type;
        if ($unitTypeChanged
            && $validated['unit_type'] === 'carton'
            && $validated['units_per_carton'] < 1
            && !Product::isStandaloneCartonConfiguration(
                $validated['unit_type'],
                $validated['base_unit_name'] ?? null,
                $validated['units_per_carton'],
                $validated['measurement_mode'] ?? null
            )) {
            return back()->withErrors([
                'units_per_carton' => 'Enter the number of rolls per carton or the number of loose pieces per carton before saving this carton product.'
            ])->withInput();
        }
        if ($unitTypeChanged && $validated['unit_type'] === 'roll' && $validated['units_per_roll'] < 1) {
            return back()->withErrors([
                'units_per_roll' => 'Enter the number of sachets or loose pieces inside one roll before saving this roll product.'
            ])->withInput();
        }
        if (!$stockEntryLocked && $unitTypeChanged && $validated['unit_type'] === 'sachet' && $validated['stock_units'] < 1 && $validated['stock_rolls'] < 1 && $validated['stock_cartons'] < 1) {
            return back()->withErrors([
                'stock_units' => 'Enter opening stock for sachets, rolls, or cartons before saving this sachet product.'
            ])->withInput();
        }

        if (!Schema::hasColumn('products', 'reorder_level')) {
            unset($validated['reorder_level']);
        }
        if (!Schema::hasColumn('products', 'reorder_quantity')) {
            unset($validated['reorder_quantity']);
        }

        if (!$stockEntryLocked && Schema::hasColumn('products', 'stock_quantity')) {
            $validated['stock_quantity'] = $validated['stock'];
        }
        if ($stockEntryLocked) {
            unset($validated['stock'], $validated['stock_quantity'], $validated['stock_cartons'], $validated['stock_rolls'], $validated['stock_units']);
        }

        $newImagePath = null;
        $oldImagePath = $product->image;
        try {
            if ($request->hasFile('image') && $request->file('image') instanceof UploadedFile && $request->file('image')->isValid()) {
                $newImagePath = $request->file('image')->store('products', 'public');
                $validated['image'] = $newImagePath;
            }

            DB::transaction(function () use ($product, $validated, $cartonSellingPrice, $salesUnitNames, $priceListPrices, $stockBranch, $existingBranchStock, $stockEntryLocked) {
                $product->inventoryMovementBranch = $stockBranch;
                $product->skipInventoryHistory = true;
                try {
                    $product->update($validated);
                } finally {
                    $product->inventoryMovementBranch = null;
                    $product->skipInventoryHistory = false;
                }
                if (!$stockEntryLocked) {
                    $this->branchInventory->setBranchStock($product, (float) $validated['stock'], $stockBranch);
                    app(\App\Observers\ProductObserver::class)->recordManualStockEdit(
                        $product,
                        (float) $validated['stock'] - $existingBranchStock,
                        $stockBranch,
                        (float) $existingBranchStock
                    );
                }
                $this->syncProductUnitRows($product->fresh(['unit', 'baseUnit', 'purchaseUnit']), $salesUnitNames);
                $this->applyCartonSellingPrice($product, $cartonSellingPrice);
                $this->syncProductPriceListItems($product, $priceListPrices);
            });
        } catch (\Throwable $e) {
            if ($newImagePath) {
                Storage::disk('public')->delete($newImagePath);
            }
            Log::error('Product edit failed', ['product_id' => $id, 'user_id' => auth()->id(), 'exception' => $e]);

            return back()->withInput()->withErrors(['save' => 'Stock details could not be saved. Please try again or contact support.']);
        }

        if ($newImagePath && $oldImagePath) {
            Storage::disk('public')->delete($oldImagePath);
        }
        $this->clearDashboardMetricsCache($stockBranch['id'] ?? null);

        return redirect()->route('product-list')->with('success', 'Product and stock details updated successfully.');
    }

    private function productHasPostedStockMovement(Product $product): bool
    {
        if (!Schema::hasTable('inventory_history')
            || !Schema::hasColumn('inventory_history', 'product_id')
            || !Schema::hasColumn('inventory_history', 'quantity')) {
            return true;
        }

        $history = DB::table('inventory_history')
            ->where('product_id', $product->id)
            ->where('quantity', '>', 0);
        if ($product->company_id && Schema::hasColumn('inventory_history', 'company_id')) {
            $history->where('company_id', $product->company_id);
        }
        if ($history->exists()) {
            return true;
        }

        if (Schema::hasTable('transactions')
            && Schema::hasColumn('transactions', 'related_type')
            && Schema::hasColumn('transactions', 'related_id')
            && DB::table('transactions')->where('related_type', Product::class)->where('related_id', $product->id)->exists()) {
            return true;
        }

        foreach (['sale_items', 'purchase_items'] as $table) {
            if (Schema::hasTable($table)
                && Schema::hasColumn($table, 'product_id')
                && DB::table($table)->where('product_id', $product->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Atomic Stock Adjustment (Fixed reference column error)
     */
    public function adjust_stock(Request $request)
    {
        $submittedItems = $request->input('items');
        if (!is_array($submittedItems)) {
            $submittedItems = [[
                'product_id' => $request->input('product_id'),
                'quantity' => $request->input('quantity'),
            ]];
            $request->merge(['items' => $submittedItems]);
        }

        $request->validate([
            'items'      => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|distinct|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0',
            'type'       => 'required|in:in,out,count',
            'branch_id'  => 'nullable|string|max:100',
            'reason'     => 'required|string|max:120',
            'remarks'    => 'nullable|string|max:1000',
        ]);
        if ($request->input('type') !== 'count') {
            foreach ($submittedItems as $index => $item) {
                if ((float) ($item['quantity'] ?? 0) <= 0) {
                    throw ValidationException::withMessages(["items.{$index}.quantity" => 'Enter a quantity greater than zero for stock in or stock out.']);
                }
            }
        }

        $adjustedCount = DB::transaction(function () use ($request) {
            $requestedBranchId = trim((string) $request->input('branch_id', ''));
            $branches = collect($this->getAvailableBranches());
            $currentBranch = $this->getActiveBranchContext();
            if ($branches->isEmpty() && !empty($currentBranch['id'])) {
                $branches->push(['id' => (string) $currentBranch['id'], 'name' => (string) ($currentBranch['name'] ?? 'Active Branch')]);
            }
            if ($requestedBranchId !== '' && !$branches->contains(fn ($branch) => (string) ($branch['id'] ?? '') === $requestedBranchId)) {
                throw ValidationException::withMessages(['branch_id' => 'Select a valid branch for this stock adjustment.']);
            }
            $activeBranch = $this->resolveBranchContext($requestedBranchId !== '' ? $requestedBranchId : null);
            if (blank($activeBranch['id'])) {
                throw ValidationException::withMessages(['quantity' => 'Select a branch before adjusting stock.']);
            }

            $adjusted = 0;
            foreach ($request->input('items', []) as $index => $item) {
                $product = Product::query()->lockForUpdate()->findOrFail((int) $item['product_id']);
                if (Schema::hasTable('product_branch_stocks') && filled($activeBranch['id'])) {
                    $product->load(['branchStocks' => fn ($stocks) => $stocks->withoutGlobalScope('tenant')
                        ->where(fn ($owner) => $owner->where('company_id', $product->company_id)->orWhereNull('company_id'))]);
                }
                $availableBranchStock = $this->branchInventory->getAvailableStock($product, $activeBranch);

                if ($product->relationLoaded('branchStocks') && !$product->branchStocks->contains('branch_id', $activeBranch['id'])
                    && ($product->branchStocks->isNotEmpty() || (filled($product->branch_id) && (string) $product->branch_id !== $activeBranch['id']))) {
                    $availableBranchStock = 0.0;
                }

                $quantity = (float) $item['quantity'];
                $delta = match ($request->type) {
                    'in' => $quantity,
                    'out' => -$quantity,
                    'count' => $quantity - $availableBranchStock,
                };
                if ($delta < 0 && $availableBranchStock < abs($delta)) {
                    throw ValidationException::withMessages([
                        "items.{$index}.quantity" => "The adjustment cannot remove more stock than {$product->name} has in ".($activeBranch['name'] ?? 'the selected branch').'.',
                    ]);
                }
                if (abs($delta) < 0.000001) continue;

                $updatedStock = (float) ($product->stock ?? $product->stock_quantity ?? 0) + $delta;
                if ($updatedStock < 0) {
                    throw ValidationException::withMessages(["items.{$index}.quantity" => "The adjustment would make total stock negative for {$product->name}."]);
                }
                $stockUpdate = ['updated_at' => now()];
                if (Schema::hasColumn('products', 'stock')) $stockUpdate['stock'] = $updatedStock;
                if (Schema::hasColumn('products', 'stock_quantity')) $stockUpdate['stock_quantity'] = $updatedStock;

                DB::table('products')->where('id', $product->id)->update($stockUpdate);
                $product->setAttribute('stock', $updatedStock);
                $product->setAttribute('stock_quantity', $updatedStock);
                $this->branchInventory->setBranchStock(
                    $product,
                    $availableBranchStock + $delta,
                    $activeBranch,
                    (int) ($product->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0)
                );

                app(\App\Observers\ProductObserver::class)->recordManualStockEdit(
                    $product,
                    $delta,
                    $activeBranch,
                    $availableBranchStock,
                    'Stock Adjustment - ' . trim((string) $request->input('reason')),
                    trim((string) $request->input('remarks')) ?: null
                );
                $adjusted++;
            }

            return $adjusted;
        });

        $this->clearDashboardMetricsCache();

        return redirect()->back()->with('success', $adjustedCount > 0
            ? "Stock adjustment saved for {$adjustedCount} item(s) and recorded in inventory history."
            : 'No stock changed; all entered counts already match the selected branch.');
    }

    public function destroyUntouchedOpeningStock(int $historyId)
    {
        abort_unless(Schema::hasTable('inventory_history'), 404);

        try {
            DB::transaction(function () use ($historyId) {
                $movementQuery = DB::table('inventory_history')->where('id', $historyId);
                $companyId = $this->tenantCompanyId();
                if ($companyId > 0 && Schema::hasColumn('inventory_history', 'company_id')) {
                    $movementQuery->where('company_id', $companyId);
                }
                $movement = $movementQuery->lockForUpdate()->first();
                abort_if(!$movement, 404);
                abort_unless(strtolower((string) ($movement->type ?? '')) === 'in'
                    && in_array(strtolower(trim((string) ($movement->reference ?? ''))), ['initial stock', 'opening stock', 'opening balance stock'], true), 403,
                    'Only an untouched initial opening-stock movement can be deleted.');

                $productQuery = Product::query()->tap(fn ($query) => $this->applyTenantScope($query, 'products'));
                $product = $productQuery->lockForUpdate()->findOrFail((int) $movement->product_id);
                $openingQuantity = (float) $movement->quantity;
                $branch = [
                    'id' => $movement->branch_id ?? null,
                    'name' => $movement->branch_name ?? null,
                ];
                $branchStock = $this->branchInventory->getAvailableStock($product, $branch);
                $otherMovements = DB::table('inventory_history')
                    ->where('product_id', $product->id)
                    ->where('id', '<>', $historyId)
                    ->where('quantity', '>', 0);
                if ($companyId > 0 && Schema::hasColumn('inventory_history', 'company_id')) {
                    $otherMovements->where('company_id', $companyId);
                }
                if ($otherMovements->exists() || abs((float) ($product->stock ?? 0) - $openingQuantity) > 0.00001
                    || abs($branchStock - $openingQuantity) > 0.00001) {
                    throw new \RuntimeException('This opening stock has later stock activity or has already been partly sold. Use Stock Adjustment to correct the current count.');
                }
                if (Schema::hasTable('sale_items') && DB::table('sale_items')->where('product_id', $product->id)->exists()) {
                    throw new \RuntimeException('This opening stock is linked to sales and cannot be deleted. Use Stock Adjustment to correct the current count.');
                }

                \App\Support\LedgerService::reverseProductOpeningStock($product, $historyId, $branch);

                $reversalPayload = app(SchemaColumnCache::class)->filterPayload('inventory_history', [
                    'product_id' => $product->id,
                    'quantity' => $openingQuantity,
                    'type' => 'out',
                    'reference' => 'Opening Stock Deletion Reversal',
                    'remarks' => 'opening_history_id:' . $historyId . '; Original opening stock retained for audit. Removed by user #' . (auth()->id() ?? 'system') . '.',
                    'user_id' => auth()->id(),
                    'company_id' => $companyId > 0 ? $companyId : null,
                    'branch_id' => $branch['id'] ?? null,
                    'branch_name' => $branch['name'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('inventory_history')->insert($reversalPayload);

                $stockPayload = ['updated_at' => now()];
                if (Schema::hasColumn('products', 'stock')) $stockPayload['stock'] = 0;
                if (Schema::hasColumn('products', 'stock_quantity')) $stockPayload['stock_quantity'] = 0;
                DB::table('products')->where('id', $product->id)->update($stockPayload);
                $product->setAttribute('stock', 0);
                $product->setAttribute('stock_quantity', 0);
                $this->branchInventory->setBranchStock($product, 0, $branch, $companyId);
            });
        } catch (\Throwable $exception) {
            return redirect()->back()->with('error', $exception->getMessage());
        }

        $this->clearDashboardMetricsCache();
        return redirect()->back()->with('success', 'Untouched opening stock was removed and inventory records were updated.');
    }

    public function createTransferDocument()
    {
        if (! $this->planSupportsStockTransfer()) {
            return redirect()->back()->with('error', 'Stock transfer is available on higher plans only.');
        }

        $branches = $this->getAvailableBranches();
        if (count($branches) < 2) {
            return redirect()->route('inventory.transfer-audit')
                ->with('error', 'Add at least two active branches before creating a stock transfer.');
        }

        $selectedProductIds = collect(old('items', []))->pluck('product_id')->filter()->map(fn ($id) => (int) $id);
        $selectedProductsQuery = Product::query()->withoutGlobalScope('company_id');
        $this->applyTenantScope($selectedProductsQuery, 'products');
        $selectedProducts = $selectedProductsQuery
            ->whereIn('products.id', $selectedProductIds)
            ->get(['products.id', 'products.name', 'products.sku'])
            ->keyBy('id');

        return view('Inventory.transfer-create', [
            'branches' => $branches,
            'transferProductsSearchUrl' => route('inventory.transfer-products.search'),
            'defaultTransferDate' => old('transfer_date', now()->format('Y-m-d\TH:i')),
            'sourceBranchId' => (string) old('from_branch_id', $this->getActiveBranchContext()['id'] ?? ''),
            'destinationBranchId' => (string) old('to_branch_id', ''),
            'selectedProducts' => $selectedProducts,
        ]);
    }

    public function storeTransferDocument(Request $request)
    {
        if (! $this->planSupportsStockTransfer()) {
            return redirect()->back()->with('error', 'Stock transfer is available on higher plans only.');
        }

        $validated = $request->validate([
            'from_branch_id' => 'required|string',
            'to_branch_id' => 'required|string|different:from_branch_id',
            'transfer_date' => 'required|date',
            'reference' => 'nullable|string|max:80',
            'notes' => 'nullable|string|max:2000',
            'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer|distinct',
            'items.*.quantity' => 'required|numeric|min:0.01',
        ], [
            'items.required' => 'Add at least one product to this transfer.',
            'items.min' => 'Add at least one product to this transfer.',
            'items.*.product_id.distinct' => 'A product can only appear once in a transfer.',
            'items.*.quantity.min' => 'Transfer quantities must be at least 0.01.',
        ]);

        $companyId = $this->tenantCompanyId();
        $branches = collect($this->getAvailableBranches());
        $fromBranch = $branches->firstWhere('id', $validated['from_branch_id']);
        $toBranch = $branches->firstWhere('id', $validated['to_branch_id']);
        if (! $fromBranch || ! $toBranch) {
            return redirect()->back()->withInput()->withErrors([
                'from_branch_id' => 'Select active source and destination branches.',
            ]);
        }

        $reference = trim((string) ($validated['reference'] ?? ''));
        if ($reference !== '' && DB::table('stock_transfers')
            ->where('company_id', $companyId)
            ->where('reference', $reference)
            ->exists()) {
            return redirect()->back()->withInput()->withErrors([
                'reference' => 'This transfer reference is already in use.',
            ]);
        }

        $sourceContext = ['id' => (string) $fromBranch['id'], 'name' => (string) $fromBranch['name']];
        $destinationContext = ['id' => (string) $toBranch['id'], 'name' => (string) $toBranch['name']];

        try {
            $transfer = DB::transaction(function () use (
                $validated,
                $companyId,
                $reference,
                $sourceContext,
                $destinationContext
            ) {
                $productIds = collect($validated['items'])
                    ->pluck('product_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $productQuery = Product::query()->withoutGlobalScope('company_id');
                $this->applyTenantScope($productQuery, 'products');
                $products = $productQuery
                    ->whereIn('products.id', $productIds)
                    ->orderBy('products.id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($products->count() !== count($productIds)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => 'One or more products are unavailable in this business.',
                    ]);
                }

                $transfer = $this->createStockTransferDocument(
                    $companyId,
                    $sourceContext,
                    $destinationContext,
                    $reference,
                    $validated['transfer_date'],
                    $validated['notes'] ?? null
                );

                foreach ($validated['items'] as $line) {
                    $product = $products->get((int) $line['product_id']);
                    $quantity = round((float) $line['quantity'], 2);
                    $sourceStock = $this->branchInventory->getAvailableStock($product, $sourceContext);
                    if ($sourceStock < $quantity) {
                        throw new \RuntimeException(
                            "Only " . \App\Support\CompactNumber::format($sourceStock, 2)
                            . " units of {$product->name} are available in {$sourceContext['name']}."
                        );
                    }

                    $sourceRowExists = DB::table('product_branch_stocks')
                        ->where('product_id', $product->id)
                        ->where('branch_id', $sourceContext['id'])
                        ->exists();
                    if (! $sourceRowExists) {
                        $this->branchInventory->setBranchStock(
                            $product,
                            $sourceStock,
                            $sourceContext,
                            (int) ($product->company_id ?? $companyId)
                        );
                    }

                    $productCompanyId = (int) ($product->company_id ?? $companyId);
                    $this->branchInventory->adjustBranchStock(
                        $product,
                        -$quantity,
                        $sourceContext,
                        $productCompanyId,
                        false
                    );
                    $this->branchInventory->adjustBranchStock(
                        $product,
                        $quantity,
                        $destinationContext,
                        $productCompanyId,
                        false
                    );

                    StockTransferAudit::query()->create([
                        'transfer_id' => $transfer->id,
                        'company_id' => $companyId,
                        'product_id' => $product->id,
                        'from_branch_id' => $sourceContext['id'],
                        'from_branch_name' => $sourceContext['name'],
                        'to_branch_id' => $destinationContext['id'],
                        'to_branch_name' => $destinationContext['name'],
                        'quantity' => $quantity,
                        'initiated_by' => auth()->id(),
                        'notes' => 'Included in transfer ' . $transfer->reference,
                    ]);

                    $this->recordBranchTransferHistory(
                        $product,
                        $quantity,
                        $sourceContext,
                        $destinationContext,
                        null,
                        $transfer->reference
                    );
                }

                return $transfer;
            });
        } catch (\RuntimeException $exception) {
            return redirect()->back()->withInput()->with('error', $exception->getMessage());
        }

        $this->clearDashboardMetricsCache($sourceContext['id']);
        $this->clearDashboardMetricsCache($destinationContext['id']);

        return redirect()
            ->route('inventory.transfer.show', $transfer->id)
            ->with('success', 'Transfer ' . $transfer->reference . ' was posted successfully.');
    }

    private function createStockTransferDocument(
        int $companyId,
        array $sourceContext,
        array $destinationContext,
        ?string $reference = null,
        ?string $transferDate = null,
        ?string $notes = null
    ): StockTransfer {
        $reference = trim((string) $reference);
        if ($reference === '') {
            do {
                $reference = 'TR-' . now()->format('ymd') . '-' . Str::upper(Str::random(6));
            } while (DB::table('stock_transfers')
                ->where('company_id', $companyId)
                ->where('reference', $reference)
                ->exists());
        } elseif (DB::table('stock_transfers')
            ->where('company_id', $companyId)
            ->where('reference', $reference)
            ->exists()) {
            throw new \RuntimeException('This transfer reference is already in use.');
        }

        return StockTransfer::query()->create([
            'company_id' => $companyId,
            'reference' => $reference,
            'transfer_date' => $transferDate ? \Carbon\Carbon::parse($transferDate) : now(),
            'from_branch_id' => $sourceContext['id'],
            'from_branch_name' => $sourceContext['name'],
            'to_branch_id' => $destinationContext['id'],
            'to_branch_name' => $destinationContext['name'],
            'status' => 'completed',
            'notes' => $notes,
            'initiated_by' => auth()->id(),
        ]);
    }

    public function transferStock(Request $request)
    {
        if (!$this->planSupportsStockTransfer()) {
            return redirect()->back()->with('error', 'Stock transfer is available on higher plans only.');
        }

        $isBulkCatalogAdd = $request->boolean('add_all_products');
        $isBulkStockTransfer = $request->boolean('transfer_all_stock');
        $rules = [
            'add_all_products' => 'nullable|boolean',
            'transfer_all_stock' => 'nullable|boolean',
            'from_branch_id' => 'required|string',
            'to_branch_id' => 'required|string|different:from_branch_id',
            'notes' => 'nullable|string|max:2000',
        ];
        if (! $isBulkCatalogAdd && ! $isBulkStockTransfer) {
            $rules['product_id'] = 'required|integer|min:1';
            $rules['quantity'] = 'required|numeric|min:0';
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), $rules, [
            'product_id.required' => 'Search for a product and select it from the results.',
            'product_id.integer' => 'Please select a product from the search results.',
            'product_id.min' => 'Please select a valid product.',
            'quantity.required' => 'Enter a quantity. Use 0 to add the product without moving stock.',
            'quantity.numeric' => 'Enter a valid numeric quantity (0 or more).',
            'quantity.min' => 'Quantity cannot be negative.',
            'to_branch_id.different' => 'Choose a destination branch different from the source branch.',
        ]);
        $validator->after(function ($validator) use ($request) {
            if ($request->boolean('add_all_products') && $request->boolean('transfer_all_stock')) {
                $validator->errors()->add('add_all_products', 'Choose either zero-stock catalog add or full-stock transfer, not both.');
            }
        });
        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput()
                ->with('stock_transfer_validation_failed', true);
        }
        $validated = $validator->validated();

        $branches = collect($this->getAvailableBranches());
        $fromBranch = $branches->firstWhere('id', $validated['from_branch_id']);
        $toBranch = $branches->firstWhere('id', $validated['to_branch_id']);

        if (!$fromBranch || !$toBranch) {
            return redirect()->back()->with('error', 'Select valid source and destination branches.');
        }

        try {
            if (!empty($validated['transfer_all_stock'])) {
                $companyId = $this->tenantCompanyId();
                $sourceContext = ['id' => (string) $fromBranch['id'], 'name' => (string) ($fromBranch['name'] ?? '')];
                $destinationContext = ['id' => (string) $toBranch['id'], 'name' => (string) ($toBranch['name'] ?? '')];
                $productColumns = ['id'];
                foreach (['company_id', 'stock', 'stock_quantity', 'name'] as $column) {
                    if (Schema::hasColumn('products', $column)) {
                        $productColumns[] = $column;
                    }
                }
                $products = Product::query()
                    ->withoutGlobalScope('company_id')
                    ->select($productColumns)
                    ->tap(fn ($query) => $this->applyTenantScope($query, 'products'))
                    ->orderBy('products.id')
                    ->lockForUpdate();
                $productCount = 0;
                $movedProductCount = 0;
                $movedQuantity = 0.0;
                $transferDocument = null;

                DB::transaction(function () use ($products, $companyId, $sourceContext, $destinationContext, &$productCount, &$movedProductCount, &$movedQuantity, &$transferDocument) {
                    $products->chunkById(100, function ($productChunk) use ($companyId, $sourceContext, $destinationContext, &$productCount, &$movedProductCount, &$movedQuantity, &$transferDocument) {
                        $now = now();
                        $auditRows = [];

                        foreach ($productChunk as $product) {
                            $transferDocument ??= $this->createStockTransferDocument(
                                $companyId,
                                $sourceContext,
                                $destinationContext,
                                null,
                                null,
                                'Full available stock transfer'
                            );
                            $quantity = round($this->branchInventory->getAvailableStock($product, $sourceContext), 2);
                            $sourceRowExists = DB::table('product_branch_stocks')
                                ->where('product_id', $product->id)
                                ->where('branch_id', $sourceContext['id'])
                                ->exists();
                            if (!$sourceRowExists && $quantity > 0) {
                                $this->branchInventory->setBranchStock($product, $quantity, $sourceContext, (int) ($product->company_id ?? $companyId));
                            }

                            if ($quantity > 0) {
                                $this->branchInventory->adjustBranchStock($product, -$quantity, $sourceContext, (int) ($product->company_id ?? $companyId), false);
                                $movedProductCount++;
                                $movedQuantity += $quantity;
                                $this->recordBranchTransferHistory(
                                    $product,
                                    $quantity,
                                    $sourceContext,
                                    $destinationContext,
                                    null,
                                    $transferDocument->reference
                                );
                            }

                            $this->branchInventory->adjustBranchStock($product, $quantity, $destinationContext, (int) ($product->company_id ?? $companyId), false);
                            $productCount++;

                            if (Schema::hasTable('stock_transfer_audits')) {
                                $auditRows[] = [
                                    'transfer_id' => $transferDocument->id,
                                    'company_id' => $companyId > 0 ? $companyId : null,
                                    'product_id' => $product->id,
                                    'from_branch_id' => $sourceContext['id'],
                                    'from_branch_name' => $sourceContext['name'],
                                    'to_branch_id' => $destinationContext['id'],
                                    'to_branch_name' => $destinationContext['name'],
                                    'quantity' => $quantity,
                                    'initiated_by' => auth()->id(),
                                    'notes' => $quantity > 0
                                        ? 'Full available stock transferred'
                                        : 'Product added to destination with zero source stock',
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ];
                            }
                        }

                        if ($auditRows !== []) {
                            foreach (array_chunk($auditRows, 50) as $auditChunk) {
                                DB::table('stock_transfer_audits')->insert($auditChunk);
                            }
                        }
                    });
                });

                $this->clearDashboardMetricsCache($sourceContext['id']);
                $this->clearDashboardMetricsCache($destinationContext['id']);

                return redirect()->back()->with(
                    'success',
                    "{$movedProductCount} product(s) transferred with " . \App\Support\CompactNumber::format($movedQuantity, 2)
                    . ' total stock moved. ' . max(0, $productCount - $movedProductCount)
                    . ' product(s) had no source stock and were added with zero stock.'
                );
            }

            if (!empty($validated['add_all_products'])) {
                $companyId = $this->tenantCompanyId();
                $destinationContext = ['id' => (string) $toBranch['id'], 'name' => (string) ($toBranch['name'] ?? '')];
                $sourceContext = ['id' => (string) $fromBranch['id'], 'name' => (string) ($fromBranch['name'] ?? '')];
                $products = Product::query()
                    ->withoutGlobalScope('company_id')
                    ->select('id')
                    ->tap(fn ($query) => $this->applyTenantScope($query, 'products'))
                    ->orderBy('products.id');
                $addedCount = 0;

                $products->chunkById(100, function ($productChunk) use ($companyId, $destinationContext, $sourceContext, &$addedCount) {
                    $ids = $productChunk->pluck('id')->all();
                    $existingIds = DB::table('product_branch_stocks')
                        ->where('branch_id', $destinationContext['id'])
                        ->whereIn('product_id', $ids)
                        ->when(Schema::hasColumn('product_branch_stocks', 'is_available'), fn ($query) => $query->where('is_available', true))
                        ->pluck('product_id')
                        ->all();
                    $newIds = array_values(array_diff($ids, $existingIds));

                    if ($newIds === []) {
                        return;
                    }

                    DB::transaction(function () use ($newIds, $companyId, $destinationContext, $sourceContext, &$addedCount) {
                        $transferDocument = $this->createStockTransferDocument(
                            $companyId,
                            $sourceContext,
                            $destinationContext,
                            null,
                            null,
                            'Products added to branch without stock movement'
                        );
                        $now = now();
                        $stockRows = array_map(fn ($productId) => [
                            'product_id' => $productId,
                            'company_id' => $companyId > 0 ? $companyId : null,
                            'branch_id' => $destinationContext['id'],
                            'branch_name' => $destinationContext['name'],
                            'quantity' => 0,
                            ... (Schema::hasColumn('product_branch_stocks', 'is_available') ? ['is_available' => true] : []),
                            'created_at' => $now,
                            'updated_at' => $now,
                        ], $newIds);
                        DB::table('product_branch_stocks')->insertOrIgnore($stockRows);
                        if (Schema::hasColumn('product_branch_stocks', 'is_available')) {
                            DB::table('product_branch_stocks')
                                ->where('branch_id', $destinationContext['id'])
                                ->whereIn('product_id', $newIds)
                                ->update(['is_available' => true, 'quantity' => 0, 'updated_at' => $now]);
                        }

                        if (Schema::hasTable('stock_transfer_audits')) {
                            $auditRows = array_map(fn ($productId) => [
                                'transfer_id' => $transferDocument->id,
                                'company_id' => $companyId > 0 ? $companyId : null,
                                'product_id' => $productId,
                                'from_branch_id' => $sourceContext['id'],
                                'from_branch_name' => $sourceContext['name'],
                                'to_branch_id' => $destinationContext['id'],
                                'to_branch_name' => $destinationContext['name'],
                                'quantity' => 0,
                                'initiated_by' => auth()->id(),
                                'notes' => 'Catalog product added to branch; no stock moved',
                                'created_at' => $now,
                                'updated_at' => $now,
                            ], $newIds);
                            foreach (array_chunk($auditRows, 50) as $auditChunk) {
                                DB::table('stock_transfer_audits')->insert($auditChunk);
                            }
                        }

                        $addedCount += count($newIds);
                    });
                });

                $this->clearDashboardMetricsCache($validated['from_branch_id']);
                $this->clearDashboardMetricsCache($validated['to_branch_id']);

                return redirect()->back()->with(
                    'success',
                    $addedCount . ' products added to the destination branch with zero stock; no quantities were moved.'
                );
            }

            $quantity = round((float) $validated['quantity'], 2);
            $reference = null;
            DB::transaction(function () use ($validated, $fromBranch, $toBranch, $quantity, &$reference) {
                $productQuery = Product::query()->withoutGlobalScope('company_id');
                $this->applyTenantScope($productQuery, 'products');
                $product = $productQuery->lockForUpdate()->findOrFail($validated['product_id']);
                $sourceContext = ['id' => (string) $fromBranch['id'], 'name' => (string) ($fromBranch['name'] ?? '')];
                $destinationContext = ['id' => (string) $toBranch['id'], 'name' => (string) ($toBranch['name'] ?? '')];
                $companyId = (int) ($product->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
                $transferDocument = $this->createStockTransferDocument(
                    $companyId,
                    $sourceContext,
                    $destinationContext,
                    null,
                    null,
                    $validated['notes'] ?? ($quantity === 0.0 ? 'Product added to branch without stock movement' : null)
                );
                $reference = $transferDocument->reference;

                if ($quantity > 0) {
                    $sourceStock = $this->branchInventory->getAvailableStock($product, $sourceContext);
                    if ($sourceStock < $quantity) {
                        throw new \RuntimeException("Insufficient stock in {$sourceContext['name']} for this transfer.");
                    }

                    $sourceRowExists = DB::table('product_branch_stocks')
                        ->where('product_id', $product->id)
                        ->where('branch_id', $sourceContext['id'])
                        ->exists();
                    if (!$sourceRowExists) {
                        $this->branchInventory->setBranchStock($product, $sourceStock, $sourceContext, (int) $product->company_id);
                    }
                    $this->branchInventory->adjustBranchStock($product, -1 * $quantity, $sourceContext, (int) $product->company_id, false);
                }

                $this->branchInventory->adjustBranchStock($product, $quantity, $destinationContext, $companyId, false);

                $this->recordBranchTransferHistory(
                    $product,
                    $quantity,
                    $sourceContext,
                    $destinationContext,
                    null,
                    $transferDocument->reference
                );

                if (Schema::hasTable('stock_transfer_audits')) {
                    StockTransferAudit::query()->create([
                        'transfer_id' => $transferDocument->id,
                        'company_id' => session('current_tenant_id') ?? auth()->user()?->company_id,
                        'product_id' => $product->id,
                        'from_branch_id' => $sourceContext['id'],
                        'from_branch_name' => $sourceContext['name'],
                        'to_branch_id' => $destinationContext['id'],
                        'to_branch_name' => $destinationContext['name'],
                        'quantity' => $quantity,
                        'initiated_by' => auth()->id(),
                        'notes' => $quantity === 0.0
                            ? 'Catalog product added to branch; no stock moved'
                            : 'Branch stock transfer',
                    ]);
                }
            });
        } catch (\Throwable $exception) {
            return redirect()->back()->withInput()->with('error', $exception->getMessage());
        }

        $this->clearDashboardMetricsCache($validated['from_branch_id'] ?? null);
        $this->clearDashboardMetricsCache($validated['to_branch_id'] ?? null);

        return redirect()->back()->with('success', $quantity === 0.0
            ? 'Product added to the destination branch with zero stock.'
            : 'Stock transferred successfully between branches. Reference: ' . $reference);
    }

    public function searchTransferProducts(Request $request)
    {
        $validated = $request->validate([
            'q' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
            'branch_id' => 'nullable|string|max:100',
        ]);
        $search = trim((string) ($validated['q'] ?? ''));

        $query = Product::query()
            ->withoutGlobalScope('company_id')
            ->select(['id', 'name', 'sku']);
        $this->applyTenantScope($query, 'products');
        if ($search !== '') {
            $query->where(function ($products) use ($search) {
                $products->where('name', 'like', '%' . $search . '%')
                    ->orWhere('sku', 'like', '%' . $search . '%');
            });
        }

        $products = $query->orderBy('name')->orderBy('id')->paginate(50);
        $branch = collect($this->getAvailableBranches())->firstWhere('id', $validated['branch_id'] ?? null);
        if (! empty($validated['branch_id']) && ! $branch) {
            return response()->json(['message' => 'Select an active source branch.'], 422);
        }
        if ($branch) {
            $branchContext = ['id' => (string) $branch['id'], 'name' => (string) $branch['name']];
            $products->getCollection()->transform(function ($product) use ($branchContext) {
                $product->setAttribute(
                    'available_stock',
                    \App\Support\CompactNumber::format($this->branchInventory->getAvailableStock($product, $branchContext), 2)
                );

                return $product;
            });
        }

        return response()->json($products);
    }

    public function deleteTransferAudit(Request $request, int $id)
    {
        $companyId = $this->tenantCompanyId();
        $audit = StockTransferAudit::query()
            ->where('company_id', $companyId)
            ->findOrFail($id);
        $returnedQuantity = (float) StockTransferAudit::query()
            ->where('reversal_of_audit_id', $audit->id)
            ->sum('quantity');
        $remainingQuantity = round((float) $audit->quantity - $returnedQuantity, 2);

        if ($remainingQuantity <= 0) {
            return redirect()->back()->with('error', 'This transfer line has already been fully returned.');
        }

        $request->merge(['quantity' => $remainingQuantity]);

        return $this->returnTransferItem($request, $id);
    }

    public function returnTransferItem(Request $request, int $id)
    {
        $validated = $request->validate([
            'quantity' => 'required|numeric|min:0.01',
        ]);
        $companyId = $this->tenantCompanyId();

        try {
            $returnTransfer = DB::transaction(function () use ($validated, $id, $companyId) {
                $originalItem = StockTransferAudit::query()
                    ->where('company_id', $companyId)
                    ->lockForUpdate()
                    ->findOrFail($id);
                $originalTransfer = StockTransfer::query()
                    ->where('company_id', $companyId)
                    ->lockForUpdate()
                    ->findOrFail($originalItem->transfer_id);
                if ($originalTransfer->status !== 'completed') {
                    throw new \RuntimeException('Only items from a completed transfer can be returned.');
                }

                $returnedQuantity = (float) StockTransferAudit::query()
                    ->where('reversal_of_audit_id', $originalItem->id)
                    ->sum('quantity');
                $remainingQuantity = round((float) $originalItem->quantity - $returnedQuantity, 2);
                $quantity = round((float) $validated['quantity'], 2);
                if ($quantity > $remainingQuantity) {
                    throw new \RuntimeException(
                        'Only ' . \App\Support\CompactNumber::format(max(0, $remainingQuantity), 2)
                        . ' units remain available to return from this transfer line.'
                    );
                }

                $productQuery = Product::query()->withoutGlobalScope('company_id');
                $this->applyTenantScope($productQuery, 'products');
                $product = $productQuery->lockForUpdate()->findOrFail($originalItem->product_id);
                $sourceContext = [
                    'id' => (string) $originalItem->to_branch_id,
                    'name' => (string) ($originalItem->to_branch_name ?? ''),
                ];
                $destinationContext = [
                    'id' => (string) $originalItem->from_branch_id,
                    'name' => (string) ($originalItem->from_branch_name ?? ''),
                ];
                if ($this->branchInventory->getAvailableStock($product, $sourceContext) < $quantity) {
                    throw new \RuntimeException('The destination branch does not have enough available stock to complete this return.');
                }

                $returnTransfer = $this->createStockTransferDocument(
                    $companyId,
                    $sourceContext,
                    $destinationContext,
                    null,
                    null,
                    'Partial return from ' . $originalTransfer->reference
                );
                $productCompanyId = (int) ($product->company_id ?? $companyId);
                $this->branchInventory->adjustBranchStock($product, -$quantity, $sourceContext, $productCompanyId, false);
                $this->branchInventory->adjustBranchStock($product, $quantity, $destinationContext, $productCompanyId, false);

                StockTransferAudit::query()->create([
                    'transfer_id' => $returnTransfer->id,
                    'reversal_of_audit_id' => $originalItem->id,
                    'company_id' => $companyId,
                    'product_id' => $product->id,
                    'from_branch_id' => $sourceContext['id'],
                    'from_branch_name' => $sourceContext['name'],
                    'to_branch_id' => $destinationContext['id'],
                    'to_branch_name' => $destinationContext['name'],
                    'quantity' => $quantity,
                    'initiated_by' => auth()->id(),
                    'notes' => 'Partial return from ' . $originalTransfer->reference,
                ]);
                $this->recordBranchTransferHistory(
                    $product,
                    $quantity,
                    $sourceContext,
                    $destinationContext,
                    (int) $originalItem->id,
                    $returnTransfer->reference
                );

                return $returnTransfer;
            });
        } catch (\RuntimeException $exception) {
            return redirect()->back()->withInput()->with('error', $exception->getMessage());
        }

        $this->clearDashboardMetricsCache();

        return redirect()
            ->route('inventory.transfer.show', $returnTransfer->id)
            ->with('success', 'Items returned successfully. Return reference: ' . $returnTransfer->reference);
    }

    private function recordBranchTransferHistory(
        Product $product,
        float $quantity,
        array $sourceContext,
        array $destinationContext,
        ?int $reversalOfTransferId = null,
        ?string $transferReference = null
    ): void
    {
        if ($quantity <= 0 || !Schema::hasTable('inventory_history')) {
            return;
        }

        $basePayload = [
            'product_id' => $product->id,
            'quantity' => $quantity,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('inventory_history', 'user_id')) {
            $basePayload['user_id'] = auth()->id() ?? (int) DB::table('users')->min('id');
        }
        if (Schema::hasColumn('inventory_history', 'company_id')) {
            $basePayload['company_id'] = $product->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id;
        }

        $sourcePayload = $basePayload + ['type' => 'out'];
        $destinationPayload = $basePayload + ['type' => 'in'];

        if (Schema::hasColumn('inventory_history', 'branch_id')) {
            $sourcePayload['branch_id'] = $sourceContext['id'];
            $destinationPayload['branch_id'] = $destinationContext['id'];
        }
        if (Schema::hasColumn('inventory_history', 'branch_name')) {
            $sourcePayload['branch_name'] = $sourceContext['name'];
            $destinationPayload['branch_name'] = $destinationContext['name'];
        }
        if (Schema::hasColumn('inventory_history', 'reference')) {
            $referencePrefix = $reversalOfTransferId === null
                ? 'Branch Transfer'
                : 'Branch Transfer Reversal #' . $reversalOfTransferId;
            if ($transferReference !== null) {
                $referencePrefix .= ' ' . $transferReference;
            }
            $sourcePayload['reference'] = $referencePrefix . ' to ' . $destinationContext['name'];
            $destinationPayload['reference'] = $referencePrefix . ' from ' . $sourceContext['name'];
        }

        DB::table('inventory_history')->insert($sourcePayload);
        DB::table('inventory_history')->insert($destinationPayload);
    }

    public function transferAudit(Request $request)
    {
        $validated = $request->validate([
            'q' => 'nullable|string|max:120',
            'month' => 'nullable|date_format:Y-m',
            'from_date' => 'nullable|date_format:Y-m-d',
            'to_date' => 'nullable|date_format:Y-m-d|after_or_equal:from_date',
            'from_branch_id' => 'nullable|string|max:100',
            'to_branch_id' => 'nullable|string|max:100',
            'status' => 'nullable|in:completed,reversed',
        ]);
        $search = trim((string) ($validated['q'] ?? ''));
        $month = trim((string) ($validated['month'] ?? ''));
        $fromDate = trim((string) ($validated['from_date'] ?? ''));
        $toDate = trim((string) ($validated['to_date'] ?? ''));

        $transfersQuery = $this->filteredStockTransfers($validated);
        $summary = (clone $transfersQuery)
            ->reorder()
            ->selectRaw('COUNT(*) AS transfer_count')
            ->selectSub(function ($query) use ($transfersQuery) {
                $query->from('stock_transfer_audits')
                    ->selectRaw('COUNT(DISTINCT stock_transfer_audits.product_id)')
                    ->whereIn('stock_transfer_audits.transfer_id', (clone $transfersQuery)->select('stock_transfers.id'));
            }, 'product_count')
            ->selectSub(function ($query) use ($transfersQuery) {
                $query->from('stock_transfer_audits')
                    ->selectRaw('COALESCE(SUM(stock_transfer_audits.quantity), 0)')
                    ->whereIn('stock_transfer_audits.transfer_id', (clone $transfersQuery)->select('stock_transfers.id'));
            }, 'quantity_total')
            ->first();
        $transfers = $transfersQuery
            ->with(['initiator'])
            ->withCount('items')
            ->withSum('items', 'quantity')
            ->orderByDesc('transfer_date')
            ->orderByDesc('id')
            ->paginate(\App\Support\PageSize::resolve())
            ->withQueryString();
        $branches = $this->getAvailableBranches();

        return view('Inventory.transfer-audit', compact(
            'transfers',
            'summary',
            'search',
            'month',
            'fromDate',
            'toDate',
            'validated',
            'branches'
        ));
    }

    private function filteredStockTransfers(array $filters)
    {
        $query = StockTransfer::query();
        if (($filters['q'] ?? '') !== '') {
            $search = trim((string) $filters['q']);
            $query->where(function ($subQuery) use ($search) {
                $subQuery->where('reference', 'like', '%' . $search . '%')
                    ->orWhere('from_branch_name', 'like', '%' . $search . '%')
                    ->orWhere('to_branch_name', 'like', '%' . $search . '%')
                    ->orWhere('notes', 'like', '%' . $search . '%')
                    ->orWhereHas('initiator', fn ($userQuery) => $userQuery->where('name', 'like', '%' . $search . '%'))
                    ->orWhereHas('items.product', function ($productQuery) use ($search) {
                        $productQuery->withoutGlobalScope('company_id');
                        $this->applyTenantScope($productQuery, 'products');
                        $productQuery->where('name', 'like', '%' . $search . '%')
                            ->orWhere('sku', 'like', '%' . $search . '%');
                    });
            });
        }
        if (($filters['month'] ?? '') !== '') {
            $monthStart = \Carbon\Carbon::createFromFormat('Y-m-d', $filters['month'] . '-01')->startOfMonth();
            $query->whereBetween('transfer_date', [$monthStart, $monthStart->copy()->endOfMonth()]);
        }
        if (($filters['from_date'] ?? '') !== '') {
            $query->where('transfer_date', '>=', \Carbon\Carbon::createFromFormat('Y-m-d', $filters['from_date'])->startOfDay());
        }
        if (($filters['to_date'] ?? '') !== '') {
            $query->where('transfer_date', '<=', \Carbon\Carbon::createFromFormat('Y-m-d', $filters['to_date'])->endOfDay());
        }
        if (($filters['from_branch_id'] ?? '') !== '') {
            $query->where('from_branch_id', $filters['from_branch_id']);
        }
        if (($filters['to_branch_id'] ?? '') !== '') {
            $query->where('to_branch_id', $filters['to_branch_id']);
        }
        if (($filters['status'] ?? '') !== '') {
            $query->where('status', $filters['status']);
        }

        return $query;
    }

    public function showTransferDocument(int $id)
    {
        $transfer = StockTransfer::query()
            ->with([
                'initiator',
                'items' => function ($query) {
                    $query->with([
                        'product' => function ($productQuery) {
                            $productQuery->withoutGlobalScope('company_id');
                            $this->applyTenantScope($productQuery, 'products');
                        },
                        'initiator',
                    ])->withSum('reversals', 'quantity')->orderBy('id');
                },
            ])
            ->findOrFail($id);

        return view('Inventory.transfer-show', compact('transfer'));
    }

    public function exportTransferDocuments(Request $request)
    {
        $validated = $request->validate([
            'q' => 'nullable|string|max:120',
            'month' => 'nullable|date_format:Y-m',
            'from_date' => 'nullable|date_format:Y-m-d',
            'to_date' => 'nullable|date_format:Y-m-d|after_or_equal:from_date',
            'from_branch_id' => 'nullable|string|max:100',
            'to_branch_id' => 'nullable|string|max:100',
            'status' => 'nullable|in:completed,reversed',
        ]);
        $transfers = $this->filteredStockTransfers($validated)
            ->withCount('items')
            ->withSum('items', 'quantity')
            ->orderBy('transfer_date')
            ->orderBy('id')
            ->get();

        return response()->streamDownload(function () use ($transfers) {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Reference', 'Date', 'Status', 'From branch', 'To branch', 'Products', 'Total quantity', 'Notes']);
            foreach ($transfers as $transfer) {
                fputcsv($output, [
                    $transfer->reference,
                    $transfer->transfer_date?->format('Y-m-d H:i'),
                    $transfer->status,
                    $transfer->from_branch_name,
                    $transfer->to_branch_name,
                    $transfer->items_count,
                    $transfer->items_sum_quantity ?? 0,
                    $transfer->notes,
                ]);
            }
            fclose($output);
        }, 'stock-transfers-' . now()->format('Ymd-His') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function deleteTransferDocument(int $id)
    {
        $companyId = $this->tenantCompanyId();
        try {
            $reversal = DB::transaction(function () use ($id, $companyId) {
                $transfer = StockTransfer::query()
                    ->where('company_id', $companyId)
                    ->lockForUpdate()
                    ->findOrFail($id);
                if ($transfer->status !== 'completed') {
                    throw new \RuntimeException('Only completed transfers can be reversed.');
                }

                $items = StockTransferAudit::query()
                    ->where('transfer_id', $transfer->id)
                    ->orderBy('product_id')
                    ->lockForUpdate()
                    ->get();
                $returnedByItem = StockTransferAudit::query()
                    ->whereIn('reversal_of_audit_id', $items->pluck('id'))
                    ->selectRaw('reversal_of_audit_id, COALESCE(SUM(quantity), 0) AS returned_quantity')
                    ->groupBy('reversal_of_audit_id')
                    ->pluck('returned_quantity', 'reversal_of_audit_id');
                $remainingByItem = $items->mapWithKeys(fn ($item) => [
                    $item->id => max(0, round((float) $item->quantity - (float) ($returnedByItem[$item->id] ?? 0), 2)),
                ]);
                $quantitiesByProduct = $items->groupBy('product_id')
                    ->map(fn ($productItems) => $productItems->sum(fn ($item) => $remainingByItem[$item->id]));
                $productQuery = Product::query()->withoutGlobalScope('company_id');
                $this->applyTenantScope($productQuery, 'products');
                $products = $productQuery
                    ->whereIn('products.id', $quantitiesByProduct->keys())
                    ->orderBy('products.id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($quantitiesByProduct as $productId => $quantity) {
                    if ($quantity <= 0) {
                        continue;
                    }
                    $product = $products->get($productId);
                    if (! $product) {
                        throw new \RuntimeException('A product in this transfer no longer exists; the document cannot be reversed safely.');
                    }
                    $destination = ['id' => (string) $transfer->to_branch_id, 'name' => (string) $transfer->to_branch_name];
                    if ($this->branchInventory->getAvailableStock($product, $destination) < $quantity) {
                        throw new \RuntimeException(
                            "There is not enough {$product->name} stock at {$destination['name']} to reverse the entire transfer."
                        );
                    }
                }

                $source = ['id' => (string) $transfer->to_branch_id, 'name' => (string) $transfer->to_branch_name];
                $destination = ['id' => (string) $transfer->from_branch_id, 'name' => (string) $transfer->from_branch_name];
                $reversal = $this->createStockTransferDocument(
                    $companyId,
                    $source,
                    $destination,
                    null,
                    null,
                    'Reversal of ' . $transfer->reference
                );

                foreach ($items as $item) {
                    $quantity = $remainingByItem[$item->id];
                    if ($quantity <= 0) {
                        continue;
                    }
                    $product = $products->get($item->product_id);
                    $productCompanyId = (int) ($product->company_id ?? $companyId);
                    $this->branchInventory->adjustBranchStock($product, -$quantity, $source, $productCompanyId, false);
                    $this->branchInventory->adjustBranchStock($product, $quantity, $destination, $productCompanyId, false);
                    StockTransferAudit::query()->create([
                        'transfer_id' => $reversal->id,
                        'reversal_of_audit_id' => $item->id,
                        'company_id' => $companyId,
                        'product_id' => $item->product_id,
                        'from_branch_id' => $source['id'],
                        'from_branch_name' => $source['name'],
                        'to_branch_id' => $destination['id'],
                        'to_branch_name' => $destination['name'],
                        'quantity' => $quantity,
                        'initiated_by' => auth()->id(),
                        'notes' => 'Reversal of ' . $transfer->reference,
                    ]);
                    $this->recordBranchTransferHistory(
                        $product,
                        $quantity,
                        $source,
                        $destination,
                        (int) $item->id,
                        $reversal->reference
                    );
                }

                $transfer->update(['status' => 'reversed']);

                return $reversal;
            });
        } catch (\RuntimeException $exception) {
            return redirect()->back()->with('error', $exception->getMessage());
        }

        $this->clearDashboardMetricsCache();

        return redirect()
            ->route('inventory.transfer.show', $id)
            ->with('success', 'Transfer reversed successfully. Reversal reference: ' . $reversal->reference);
    }
    public function damageReport(Request $request)
    {
        $search = trim((string) $request->string('q'));
        $fromDate = trim((string) $request->string('from_date'));
        $toDate = trim((string) $request->string('to_date'));
        $activeBranch = $this->getActiveBranchContext();

        if (!Schema::hasTable('inventory_history')) {
            $damages = new \Illuminate\Pagination\LengthAwarePaginator([], 0, \App\Support\PageSize::resolve(), 1, [
                'path' => $request->url(),
                'query' => $request->query(),
            ]);
            $totalDamagedQty = 0;
            $totalDamageValue = 0;

            return view('Inventory.damage-report', compact('damages', 'search', 'fromDate', 'toDate', 'activeBranch', 'totalDamagedQty', 'totalDamageValue'))
                ->with('warning', 'Inventory history table is not available yet.');
        }

        $damagesQuery = DB::table('inventory_history')
            ->join('products', 'inventory_history.product_id', '=', 'products.id')
            ->select(
                'inventory_history.id',
                'inventory_history.created_at',
                'inventory_history.quantity',
                'inventory_history.reference',
                'inventory_history.remarks',
                'inventory_history.branch_name',
                'products.name as product_name',
                'products.sku',
                'products.purchase_price'
            )
            ->whereRaw("LOWER(COALESCE(inventory_history.type, '')) IN ('damage', 'damaged', 'waste', 'spoilage', 'write_off')")
            ->tap(fn ($q) => $this->applyTenantScope($q, 'inventory_history'))
            ->tap(fn ($q) => $this->applyTenantScope($q, 'products'))
            ->tap(fn ($q) => $this->applyBranchScope($q, 'inventory_history', $activeBranch));

        if ($search !== '') {
            $damagesQuery->where(function ($query) use ($search) {
                $query->where('products.name', 'like', '%' . $search . '%')
                    ->orWhere('products.sku', 'like', '%' . $search . '%')
                    ->orWhere('inventory_history.reference', 'like', '%' . $search . '%')
                    ->orWhere('inventory_history.remarks', 'like', '%' . $search . '%');
            });
        }
        if ($fromDate !== '') {
            $damagesQuery->whereDate('inventory_history.created_at', '>=', $fromDate);
        }
        if ($toDate !== '') {
            $damagesQuery->whereDate('inventory_history.created_at', '<=', $toDate);
        }

        $summaryQuery = clone $damagesQuery;
        $totalDamagedQty = (float) (clone $summaryQuery)->sum('inventory_history.quantity');
        $totalDamageValue = (float) (clone $summaryQuery)->sum(DB::raw('COALESCE(inventory_history.quantity, 0) * COALESCE(products.purchase_price, products.price, 0)'));

        $damageProductSelect = ['id', 'name'];
        foreach (['sku', 'stock', 'stock_quantity', 'purchase_price', 'price', 'units_per_carton', 'units_per_roll', 'base_unit_name', 'unit_type'] as $column) {
            if (Schema::hasColumn('products', $column)) {
                $damageProductSelect[] = $column;
            }
        }

        $damageProductsQuery = Product::query()
            ->select($damageProductSelect)
            ->tap(fn ($q) => $this->applyTenantScope($q, 'products'))
            ->orderBy(Schema::hasColumn('products', 'name') ? 'name' : 'id');
        $damageProducts = $damageProductsQuery
            ->get()
            ->map(function ($product) use ($activeBranch) {
                $product->setAttribute('active_branch_stock', $this->branchInventory->getAvailableStock($product, $activeBranch));

                return $product;
            });

        $statusDamageQuery = DB::table('inventory_history')
            ->select('inventory_history.product_id', DB::raw('SUM(COALESCE(inventory_history.quantity, 0)) as damaged_qty'))
            ->whereRaw("LOWER(COALESCE(inventory_history.type, '')) IN ('damage', 'damaged', 'waste', 'spoilage', 'write_off')")
            ->tap(fn ($q) => $this->applyTenantScope($q, 'inventory_history'))
            ->tap(fn ($q) => $this->applyBranchScope($q, 'inventory_history', $activeBranch));
        if ($fromDate !== '') {
            $statusDamageQuery->whereDate('inventory_history.created_at', '>=', $fromDate);
        }
        if ($toDate !== '') {
            $statusDamageQuery->whereDate('inventory_history.created_at', '<=', $toDate);
        }
        $damagedByProduct = $statusDamageQuery
            ->groupBy('inventory_history.product_id')
            ->pluck('damaged_qty', 'inventory_history.product_id');
        $stockStatusRows = $damageProducts
            ->filter(function ($product) use ($search) {
                if ($search === '') {
                    return true;
                }

                return str_contains(strtolower((string) ($product->name ?? '')), strtolower($search))
                    || str_contains(strtolower((string) ($product->sku ?? '')), strtolower($search));
            })
            ->map(function ($product) use ($damagedByProduct) {
                $damagedQty = (float) ($damagedByProduct[$product->id] ?? 0);
                $currentStock = (float) ($product->active_branch_stock ?? $product->stock ?? $product->stock_quantity ?? 0);
                $unitCost = (float) ($product->purchase_price ?? $product->price ?? 0);

                return (object) [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'sku' => $product->sku ?? null,
                    'damaged_qty' => $damagedQty,
                    'current_stock' => $currentStock,
                    'stock_before_damage' => $currentStock + $damagedQty,
                    'damage_value' => $damagedQty * $unitCost,
                ];
            })
            ->sortBy(fn ($row) => strtolower((string) $row->product_name))
            ->values();

        $damages = $damagesQuery
            ->orderByDesc('inventory_history.created_at')
            ->paginate(\App\Support\PageSize::resolve())->withQueryString()
            ->appends($request->query());

        return view('Inventory.damage-report', compact(
            'damages',
            'search',
            'fromDate',
            'toDate',
            'activeBranch',
            'totalDamagedQty',
            'totalDamageValue',
            'damageProducts',
            'stockStatusRows'
        ));
    }

    public function exportDamageReport(Request $request, string $format)
    {
        abort_unless(in_array($format, ['pdf', 'xlsx'], true), 404);

        $search = trim((string) $request->string('q'));
        $fromDate = trim((string) $request->string('from_date'));
        $toDate = trim((string) $request->string('to_date'));
        $activeBranch = $this->getActiveBranchContext();

        $query = DB::table('inventory_history')
            ->join('products', 'inventory_history.product_id', '=', 'products.id')
            ->select(
                'inventory_history.created_at', 'inventory_history.quantity',
                'inventory_history.reference', 'inventory_history.remarks',
                'inventory_history.branch_name', 'products.name as product_name',
                'products.sku', 'products.purchase_price'
            )
            ->whereRaw("LOWER(COALESCE(inventory_history.type, '')) IN ('damage', 'damaged', 'waste', 'spoilage', 'write_off')")
            ->tap(fn ($q) => $this->applyTenantScope($q, 'inventory_history'))
            ->tap(fn ($q) => $this->applyTenantScope($q, 'products'))
            ->tap(fn ($q) => $this->applyBranchScope($q, 'inventory_history', $activeBranch));

        if ($search !== '') {
            $query->where(function ($subQuery) use ($search) {
                $subQuery->where('products.name', 'like', '%' . $search . '%')
                    ->orWhere('products.sku', 'like', '%' . $search . '%')
                    ->orWhere('inventory_history.reference', 'like', '%' . $search . '%')
                    ->orWhere('inventory_history.remarks', 'like', '%' . $search . '%');
            });
        }
        if ($fromDate !== '') {
            $query->whereDate('inventory_history.created_at', '>=', $fromDate);
        }
        if ($toDate !== '') {
            $query->whereDate('inventory_history.created_at', '<=', $toDate);
        }

        $damages = $query->orderByDesc('inventory_history.created_at')->get()->map(function ($damage) {
            $damage->reason = trim(str_replace('Damaged Stock -', '', (string) ($damage->reference ?? 'Damage'))) ?: 'Damage';
            $damage->line_value = (float) ($damage->quantity ?? 0) * (float) ($damage->purchase_price ?? 0);

            return $damage;
        });

        $damageProducts = Product::query()
            ->select(['id', 'name', 'sku', 'stock', 'stock_quantity', 'purchase_price', 'price'])
            ->tap(fn ($q) => $this->applyTenantScope($q, 'products'))
            ->orderBy('name')
            ->get()
            ->map(fn ($product) => tap($product, fn ($item) => $item->active_branch_stock = $this->branchInventory->getAvailableStock($item, $activeBranch)));

        $damagedByProduct = DB::table('inventory_history')
            ->select('product_id', DB::raw('SUM(COALESCE(quantity, 0)) as damaged_qty'))
            ->whereRaw("LOWER(COALESCE(type, '')) IN ('damage', 'damaged', 'waste', 'spoilage', 'write_off')")
            ->tap(fn ($q) => $this->applyTenantScope($q, 'inventory_history'))
            ->tap(fn ($q) => $this->applyBranchScope($q, 'inventory_history', $activeBranch))
            ->when($fromDate !== '', fn ($q) => $q->whereDate('created_at', '>=', $fromDate))
            ->when($toDate !== '', fn ($q) => $q->whereDate('created_at', '<=', $toDate))
            ->groupBy('product_id')
            ->pluck('damaged_qty', 'product_id');

        $stockStatusRows = $damageProducts->filter(function ($product) use ($search) {
            return $search === '' || str_contains(strtolower((string) $product->name), strtolower($search)) || str_contains(strtolower((string) $product->sku), strtolower($search));
        })->map(function ($product) use ($damagedByProduct) {
            $damagedQty = (float) ($damagedByProduct[$product->id] ?? 0);
            $currentStock = (float) ($product->active_branch_stock ?? $product->stock ?? $product->stock_quantity ?? 0);
            $unitCost = (float) ($product->purchase_price ?? $product->price ?? 0);

            return (object) [
                'product_name' => $product->name,
                'sku' => $product->sku,
                'damaged_qty' => $damagedQty,
                'current_stock' => $currentStock,
                'stock_before_damage' => $currentStock + $damagedQty,
                'damage_value' => $damagedQty * $unitCost,
            ];
        })->values();

        $payload = compact('damages', 'stockStatusRows', 'activeBranch', 'fromDate', 'toDate', 'search');
        if ($format === 'pdf') {
            return Pdf::loadView('Inventory.damage-report-pdf', $payload)
                ->setPaper('a4', 'landscape')
                ->download('stock-damage-report-' . now()->format('Y-m-d') . '.pdf');
        }

        $spreadsheet = new Spreadsheet();
        $damageSheet = $spreadsheet->getActiveSheet()->setTitle('Damage History');
        $damageSheet->fromArray([['Date', 'Product', 'SKU', 'Branch', 'Reason', 'Notes', 'Quantity', 'Cost Value']]);
        foreach ($damages as $damage) {
            $damageSheet->fromArray([[
                \Carbon\Carbon::parse($damage->created_at)->format('d M Y, H:i'), $damage->product_name,
                $damage->sku ?: 'N/A', $damage->branch_name ?: ($activeBranch['name'] ?? ''),
                $damage->reason, $damage->remarks ?: '-', (float) $damage->quantity, (float) $damage->line_value,
            ]], null, 'A' . ($damageSheet->getHighestRow() + 1));
        }
        $statusSheet = $spreadsheet->createSheet()->setTitle('Stock Status');
        $statusSheet->fromArray([['Product', 'SKU', 'Stock Before Damage', 'Damaged Quantity', 'Balance In Store', 'Damage Value']]);
        foreach ($stockStatusRows as $row) {
            $statusSheet->fromArray([[$row->product_name, $row->sku ?: 'N/A', (float) $row->stock_before_damage, (float) $row->damaged_qty, (float) $row->current_stock, (float) $row->damage_value]], null, 'A' . ($statusSheet->getHighestRow() + 1));
        }

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
        }, 'stock-damage-report-' . now()->format('Y-m-d') . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function storeDamageStock(Request $request)
    {
        $validated = $request->validate([
            'product_id' => 'required|exists:products,id',
            'quantity' => 'required|numeric|min:0.01',
            'damage_unit' => 'nullable|string|in:base,carton,roll',
            'damage_date' => 'nullable|date',
            'reason' => 'required|string|max:120',
            'remarks' => 'nullable|string|max:1000',
        ]);

        if (!Schema::hasTable('inventory_history')) {
            return redirect()->back()->with('error', 'Inventory history table is not available yet.');
        }

        try {
            DB::transaction(function () use ($validated) {
                $activeBranch = $this->getActiveBranchContext();
                if (($activeBranch['scope'] ?? 'branch') === 'all') {
                    throw new \RuntimeException('Select a specific branch before recording damaged stock.');
                }

                $product = Product::query()
                    ->lockForUpdate()
                    ->tap(fn ($q) => $this->applyTenantScope($q, 'products'))
                    ->findOrFail((int) $validated['product_id']);
                $enteredQuantity = (float) $validated['quantity'];
                $damageUnit = $validated['damage_unit'] ?? 'base';
                $conversionFactor = match ($damageUnit) {
                    'carton' => (float) $product->units_per_carton,
                    'roll' => (float) $product->units_per_roll,
                    default => 1.0,
                };

                if ($conversionFactor <= 0) {
                    throw new \RuntimeException("The selected {$damageUnit} unit is not configured for {$product->name}.");
                }

                $quantity = round($enteredQuantity * $conversionFactor, 6);
                $quantitySql = rtrim(rtrim(number_format($quantity, 4, '.', ''), '0'), '.');
                $availableStock = $this->branchInventory->getAvailableStock($product, $activeBranch);

                if ($availableStock < $quantity) {
                    throw new \RuntimeException("Insufficient stock for {$product->name} in " . ($activeBranch['name'] ?? 'the active branch') . '.');
                }

                $productPayload = ['updated_at' => now()];
                if (Schema::hasColumn('products', 'stock')) {
                    $productPayload['stock'] = DB::raw('GREATEST(COALESCE(stock, 0) - ' . $quantitySql . ', 0)');
                }
                if (Schema::hasColumn('products', 'stock_quantity')) {
                    $productPayload['stock_quantity'] = DB::raw('GREATEST(COALESCE(stock_quantity, 0) - ' . $quantitySql . ', 0)');
                }
                DB::table('products')->where('id', $product->id)->update($productPayload);

                $companyId = (int) ($product->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
                $this->branchInventory->adjustBranchStock($product, -1 * $quantity, $activeBranch, $companyId);
                $damageDate = !empty($validated['damage_date'])
                    ? \Carbon\Carbon::parse($validated['damage_date'])->setTimeFrom(now())
                    : now();

                $payload = [
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'type' => 'damage',
                    'reference' => 'Damaged Stock - ' . $validated['reason'],
                    'remarks' => $validated['remarks'] ?? null,
                    'created_at' => $damageDate,
                    'updated_at' => now(),
                ];
                if (Schema::hasColumn('inventory_history', 'user_id')) {
                    $payload['user_id'] = auth()->id() ?? (int) DB::table('users')->min('id');
                }
                if (Schema::hasColumn('inventory_history', 'company_id')) {
                    $payload['company_id'] = $companyId > 0 ? $companyId : null;
                }
                if (Schema::hasColumn('inventory_history', 'branch_id')) {
                    $payload['branch_id'] = $activeBranch['id'] ?? null;
                }
                if (Schema::hasColumn('inventory_history', 'branch_name')) {
                    $payload['branch_name'] = $activeBranch['name'] ?? null;
                }
                DB::table('inventory_history')->insert($payload);
            });
        } catch (\Throwable $exception) {
            return redirect()->back()->withInput()->with('error', $exception->getMessage());
        }

        $this->clearDashboardMetricsCache();

        return redirect()->back()->with('success', 'Damaged stock recorded and removed from available inventory.');
    }

    /**
     * Breakdown Logic (Carton to Units)
     */
    public function breakdown(Request $request, $productId)
    {
        $product = Product::findOrFail($productId);
        $cartons_to_break = $request->input('carton_qty');
        $total_units = $cartons_to_break * $product->units_per_carton;

        return response()->json([
            'product' => $product->name,
            'cartons' => $cartons_to_break,
            'resulting_units' => $total_units,
            'message' => "Broken down $cartons_to_break cartons into $total_units units on " . env('SESSION_DOMAIN')
        ]);
    }

    /**
     * Delete Product
     */
    public function destroy($id)
    {
        $image = DB::transaction(function () use ($id) {
            $product = Product::query()->lockForUpdate()->findOrFail($id);
            $this->ensureStockIsClearedBeforeDeletion($product);
            $product->delete();

            return $product->image;
        }, 3);
        if ($image) {
            Storage::disk('public')->delete($image);
        }
        $this->clearDashboardMetricsCache();

        return redirect()->route('product-list')->with('success', 'Product purged from ' . env('SESSION_DOMAIN'))
            ->with('inventory_deleted_product_ids', [(int) $id]);
    }

    public function bulkDestroy(Request $request)
    {
        $validated = $request->validate([
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'integer',
        ]);

        $ids = collect($validated['product_ids'])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return redirect()->route('product-list')->with('warning', 'Select at least one stock item to delete.');
        }

        $deleted = 0;
        $deletedIds = [];
        $images = [];

        DB::transaction(function () use ($ids, &$deleted, &$deletedIds, &$images) {
            Product::query()
                ->whereIn('id', $ids)
                ->tap(fn ($query) => $this->applyTenantScope($query, 'products'))
                ->lockForUpdate()
                ->chunkById(100, function ($products) use (&$deleted, &$deletedIds, &$images) {
                    foreach ($products as $product) {
                        $this->ensureStockIsClearedBeforeDeletion($product);
                        if ($product->image) {
                            $images[] = $product->image;
                        }

                        if (Schema::hasTable('product_branch_stocks')) {
                            DB::table('product_branch_stocks')->where('product_id', $product->id)->delete();
                        }
                        if (Schema::hasTable('inventory_history')) {
                            DB::table('inventory_history')->where('product_id', $product->id)->delete();
                        }

                        $product->delete();
                        $deletedIds[] = (int) $product->id;
                        $deleted++;
                    }
                });
        });

        Storage::disk('public')->delete($images);
        $this->clearDashboardMetricsCache();

        return redirect()
            ->route('product-list')
            ->with('success', "{$deleted} stock item(s) deleted successfully.")
            ->with('inventory_deleted_product_ids', $deletedIds);
    }

    private function ensureStockIsClearedBeforeDeletion(Product $product): void
    {
        if ((float) $product->purchase_price <= 0) {
            return;
        }

        $hasStock = max((float) $product->stock, (float) $product->stock_quantity) > 0
            || (Schema::hasTable('product_branch_stocks') && $product->branchStocks()
                ->withoutGlobalScope('tenant')->where('quantity', '>', 0)->exists());

        if ($hasStock) {
            throw ValidationException::withMessages([
                'product_ids' => "Adjust the remaining stock for {$product->name} to zero in each branch before deleting it so inventory value is recorded correctly.",
            ]);
        }
    }

    public function bulkUpdate(Request $request)
    {
        $validated = $request->validate([
            'target_scope' => 'required|in:selected,all',
            'product_ids' => 'required_if:target_scope,selected|array|min:1',
            'product_ids.*' => 'integer|min:1',
            'search' => 'nullable|string|max:200',
            'price' => 'nullable|numeric|min:0',
            'purchase_price' => 'nullable|numeric|min:0',
            'wholesale_price' => 'nullable|numeric|min:0',
            'special_price' => 'nullable|numeric|min:0',
            'category_id' => 'nullable|integer|min:1',
            'purchase_unit_id' => 'nullable|integer|min:1',
            'conversion_rate' => 'nullable|numeric|gt:0',
            'status' => 'nullable|in:active,inactive',
            'reorder_level' => 'nullable|integer|min:0',
        ]);

        $changes = [];
        foreach (['price', 'purchase_price', 'wholesale_price', 'special_price', 'category_id', 'purchase_unit_id', 'conversion_rate', 'status', 'reorder_level'] as $field) {
            if (array_key_exists($field, $validated) && $validated[$field] !== null && $validated[$field] !== '') {
                $changes[$field] = $validated[$field];
            }
        }
        if (isset($changes['price']) && Schema::hasColumn('products', 'retail_price')) {
            $changes['retail_price'] = $changes['price'];
        }
        if (isset($changes['category_id'])) {
            $categoryQuery = Category::query()->withoutGlobalScope('company_id');
            $this->applyTenantScope($categoryQuery, 'categories');
            abort_unless($categoryQuery->whereKey($changes['category_id'])->exists(), 422, 'The selected category is not available in this business.');
        }
        if (isset($changes['purchase_unit_id'])) {
            $purchaseUnitId = (int) $changes['purchase_unit_id'];
            abort_unless(
                Schema::hasTable('units') && $this->unitRows()->contains(fn ($unit) => (int) $unit->id === $purchaseUnitId),
                422,
                'The selected purchase unit is not available in this business.'
            );
            if (!isset($changes['conversion_rate'])) {
                throw ValidationException::withMessages([
                    'conversion_rate' => 'Enter the number of stock units contained in one purchase unit.',
                ]);
            }
        }
        $changes = array_filter($changes, fn ($value, $field) => Schema::hasColumn('products', $field), ARRAY_FILTER_USE_BOTH);
        if ($changes === []) {
            throw ValidationException::withMessages(['bulk_edit' => 'Enter at least one value to update.']);
        }

        $ids = collect($validated['product_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values();
        $search = trim((string) ($validated['search'] ?? ''));
        $updated = 0;

        DB::transaction(function () use ($validated, $ids, $search, $changes, &$updated) {
            $query = Product::query()->withoutGlobalScope('company_id');
            $this->applyTenantScope($query, 'products');

            if ($validated['target_scope'] === 'selected') {
                $query->whereIn('products.id', $ids);
            } elseif ($search !== '') {
                $hasName = Schema::hasColumn('products', 'name');
                $hasSku = Schema::hasColumn('products', 'sku');
                $hasVariants = Schema::hasColumn('products', 'brand')
                    && Schema::hasColumn('products', 'fashion_size')
                    && Schema::hasColumn('products', 'fashion_color');
                $query->where(function ($matches) use ($search, $hasName, $hasSku, $hasVariants) {
                    $started = false;
                    foreach (array_filter([
                        $hasName ? 'name' : null,
                        $hasSku ? 'sku' : null,
                        $hasVariants ? 'brand' : null,
                        $hasVariants ? 'fashion_size' : null,
                        $hasVariants ? 'fashion_color' : null,
                    ]) as $column) {
                        $method = $started ? 'orWhere' : 'where';
                        $matches->{$method}('products.' . $column, 'like', "%{$search}%");
                        $started = true;
                    }
                });
            }

            $syncPurchaseUnits = isset($changes['purchase_unit_id']) || isset($changes['conversion_rate']);
            $query->chunkById(200, function ($products) use ($changes, $syncPurchaseUnits, &$updated) {
                foreach ($products as $product) {
                    $product->fill($changes)->save();
                    if ($syncPurchaseUnits && Schema::hasTable('product_units')) {
                        if (isset($changes['purchase_unit_id'])) {
                            ProductUnit::query()
                                ->where('product_id', $product->id)
                                ->where('is_purchase_unit', true)
                                ->update(['is_purchase_unit' => false]);
                        }
                        $freshProduct = $product->fresh(['unit', 'baseUnit', 'purchaseUnit']);
                        if ($freshProduct) {
                            $this->syncProductUnitRows($freshProduct);
                        }
                    }
                    $updated++;
                }
            });
        });

        $this->clearDashboardMetricsCache();

        return redirect()->route('product-list', $search !== '' ? ['search' => $search] : [])
            ->with('success', "{$updated} inventory item(s) updated. On-hand stock was not changed.");
    }

    public function removeFromBranch(int $id)
    {
        $branch = $this->getActiveBranchContext();
        if (($branch['scope'] ?? 'branch') === 'all' || empty($branch['id'])) {
            return redirect()->back()->with('error', 'Select a single branch before removing a product from its catalog.');
        }

        abort_unless(Schema::hasTable('product_branch_stocks'), 404, 'Branch stock records are unavailable.');

        $productQuery = Product::query()->withoutGlobalScope('company_id');
        $this->applyTenantScope($productQuery, 'products');
        $product = $productQuery->findOrFail($id);
        $companyId = (int) ($product->company_id ?? $this->tenantCompanyId());

        $stockQuery = DB::table('product_branch_stocks')
            ->where('product_id', $product->id)
            ->where('branch_id', (string) $branch['id']);
        if ($companyId > 0 && Schema::hasColumn('product_branch_stocks', 'company_id')) {
            $stockQuery->where(function ($tenant) use ($companyId) {
                $tenant->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        $removalError = DB::transaction(function () use ($stockQuery, $branch) {
            $stock = $stockQuery->lockForUpdate()->first();
            if (!$stock) {
                return 'This product is not assigned to the selected branch.';
            }
            if ((float) $stock->quantity > 0) {
                return 'This product still has stock in ' . $branch['name'] . '. Transfer the remaining stock out before removing it from this branch.';
            }

            if (Schema::hasColumn('product_branch_stocks', 'is_available')) {
                $stockQuery->update(['is_available' => false, 'updated_at' => now()]);
            } else {
                $stockQuery->delete();
            }

            return null;
        });
        if ($removalError) {
            return redirect()->back()->with('error', $removalError);
        }

        $this->clearDashboardMetricsCache((string) $branch['id']);

        return redirect()->back()->with('success', $product->name . ' was removed from ' . $branch['name'] . '.');
    }

    /**
     * Inventory History
     */
    public function inventory_history($id)
    {
        $activeBranch = $this->getActiveBranchContext();
        $product = Product::query()
            ->with(['baseUnit', 'unit'])
            ->tap(fn ($q) => $this->applyTenantScope($q, 'products'))
            ->findOrFail($id);
        $inventoryHistories = collect();
        $allBranches = ($activeBranch['scope'] ?? 'branch') === 'all';
        $branchId = $allBranches ? '' : trim((string) ($activeBranch['id'] ?? ''));
        $branchName = $allBranches ? '' : trim((string) ($activeBranch['name'] ?? ''));
        $stockUnitLabel = $product->stockUnitSymbol();
        $currentStock = $this->branchInventory->getAvailableStock($product, $activeBranch);

        if (Schema::hasTable('inventory_history') && Schema::hasTable('products')) {
            $historyQuery = DB::table('inventory_history')
                ->join('products', 'inventory_history.product_id', '=', 'products.id')
                ->select(
                    'inventory_history.id',
                    'inventory_history.created_at',
                    'inventory_history.type',
                    'inventory_history.reference',
                    'inventory_history.quantity',
                    'products.name',
                    'products.sku',
                    'products.purchase_price',
                    'products.unit_type'
                )
                ->where('inventory_history.product_id', $id)
                ->tap(fn ($q) => $this->applyTenantScope($q, 'products'));

            if (Schema::hasColumn('inventory_history', 'branch_id')) {
                $historyQuery->addSelect('inventory_history.branch_id as movement_branch_id');
            }
            if (Schema::hasColumn('inventory_history', 'remarks')) {
                $historyQuery->addSelect('inventory_history.remarks');
            }

            if ($branchId !== '' || $branchName !== '') {
                $historyQuery->where(function ($sub) use ($branchId, $branchName) {
                    $matched = false;
                    if ($branchId !== '' && Schema::hasColumn('inventory_history', 'branch_id')) {
                        $sub->where('inventory_history.branch_id', $branchId);
                        $matched = true;
                    }
                    if ($branchName !== '' && Schema::hasColumn('inventory_history', 'branch_name')) {
                        $method = $matched ? 'orWhere' : 'where';
                        $sub->{$method}('inventory_history.branch_name', $branchName);
                        $matched = true;
                    }

                    if ($branchId !== '' && Schema::hasColumn('products', 'branch_id')) {
                        $method = $matched ? 'orWhere' : 'where';
                        $sub->{$method}(function ($fallback) use ($branchId) {
                            if (Schema::hasColumn('inventory_history', 'branch_id')) {
                                $fallback->whereNull('inventory_history.branch_id');
                            }
                            if (Schema::hasColumn('inventory_history', 'branch_name')) {
                                $fallback->whereNull('inventory_history.branch_name');
                            }
                            $fallback->where('products.branch_id', $branchId);
                        });
                        $matched = true;
                    }
                    if ($branchName !== '' && Schema::hasColumn('products', 'branch_name')) {
                        $method = $matched ? 'orWhere' : 'where';
                        $sub->{$method}(function ($fallback) use ($branchName) {
                            if (Schema::hasColumn('inventory_history', 'branch_id')) {
                                $fallback->whereNull('inventory_history.branch_id');
                            }
                            if (Schema::hasColumn('inventory_history', 'branch_name')) {
                                $fallback->whereNull('inventory_history.branch_name');
                            }
                            $fallback->where('products.branch_name', $branchName);
                        });
                    }
                });
            }

            $inventoryHistories = $inventoryHistories->merge($historyQuery->get()->map(function ($movement) {
                $details = json_decode((string) ($movement->remarks ?? ''), true);
                if (is_array($details) && !empty($details['sale_id'])) {
                    $movement->sale_id = (int) $details['sale_id'];
                }

                return $movement;
            }));
        }

        if (Schema::hasTable('purchase_items') && Schema::hasTable('purchases') && Schema::hasTable('products')) {
            $purchaseQtyColumn = Schema::hasColumn('purchase_items', 'qty')
                ? 'qty'
                : (Schema::hasColumn('purchase_items', 'quantity') ? 'quantity' : null);
            $purchaseReferenceColumn = Schema::hasColumn('purchases', 'reference_no')
                ? 'reference_no'
                : (Schema::hasColumn('purchases', 'purchase_no') ? 'purchase_no' : null);
            $purchaseIdExpression = DB::connection()->getDriverName() === 'sqlite'
                ? "'purchase-' || purchase_items.id"
                : "CONCAT('purchase-', purchase_items.id)";
            $purchaseFallbackReference = DB::connection()->getDriverName() === 'sqlite'
                ? "'PUR-' || purchases.id"
                : "CONCAT('PUR-', purchases.id)";

            if ($purchaseQtyColumn) {
                $purchaseUnitColumn = Schema::hasColumn('purchase_items', 'unit_type')
                    ? 'purchase_items.unit_type'
                    : (Schema::hasColumn('purchase_items', 'unit')
                        ? 'purchase_items.unit'
                        : 'NULL');
                $purchaseHistoryQuery = DB::table('purchase_items')
                    ->join('purchases', 'purchase_items.purchase_id', '=', 'purchases.id')
                    ->join('products', 'purchase_items.product_id', '=', 'products.id')
                    ->selectRaw("
                        {$purchaseIdExpression} as id,
                        purchase_items.id as purchase_item_id,
                        purchases.created_at as created_at,
                        'in' as type,
                        COALESCE(" . ($purchaseReferenceColumn ? "purchases.{$purchaseReferenceColumn}" : 'NULL') . ", purchases.purchase_no, {$purchaseFallbackReference}) as reference,
                        " . InventoryQuantity::purchaseStockUnitsExpression('purchase_items', 'products') . " as quantity,
                        CASE
                            WHEN COALESCE(purchase_items.stock_units, 0) > 0
                                AND COALESCE(purchase_items.conversion_factor, 0) > 0
                                THEN COALESCE(purchase_items.stock_units, 0) / purchase_items.conversion_factor
                            ELSE COALESCE(purchase_items.{$purchaseQtyColumn}, 0)
                        END as display_quantity,
                        COALESCE(NULLIF({$purchaseUnitColumn}, ''), CASE
                            WHEN COALESCE(purchase_items.conversion_factor, 0) > 0
                                AND COALESCE(purchase_items.conversion_factor, 0) <> 1
                                THEN 'unknown unit'
                            ELSE COALESCE(products.base_unit_name, 'pcs')
                        END) as display_unit_label,
                        products.name as name,
                        products.sku as sku,
                        products.purchase_price as purchase_price,
                        products.unit_type as unit_type
                    ")
                    ->where('purchase_items.product_id', $id)
                    ->tap(fn ($q) => $this->applyTenantScope($q, 'products'))
                    ->tap(fn ($q) => $this->applyTenantScope($q, 'purchases'));

                if (Schema::hasColumn('purchases', 'purchase_no')) {
                    $purchaseHistoryQuery->where(function ($query) {
                        $query->whereNull('purchases.purchase_no')
                            ->orWhere(function ($syntheticPurchases) {
                                $syntheticPurchases
                                    ->where('purchases.purchase_no', 'not like', 'AUTO-STK-%')
                                    ->where('purchases.purchase_no', 'not like', 'HIST-INV-%');
                            });
                    });
                }

                if (Schema::hasColumn('purchases', 'status')) {
                    $purchaseHistoryQuery->where(function ($query) {
                        $query->whereNull('purchases.status')
                            ->orWhereNotIn(DB::raw('LOWER(TRIM(purchases.status))'), ['pending', 'draft', 'cancelled', 'canceled']);
                    });
                }

                if ($branchId !== '' || $branchName !== '') {
                    $purchaseHistoryQuery->where(function ($sub) use ($branchId, $branchName) {
                        $matched = false;
                        if ($branchId !== '' && Schema::hasColumn('purchase_items', 'branch_id')) {
                            $sub->where('purchase_items.branch_id', $branchId);
                            $matched = true;
                        }
                        if ($branchName !== '' && Schema::hasColumn('purchase_items', 'branch_name')) {
                            $method = $matched ? 'orWhere' : 'where';
                            $sub->{$method}('purchase_items.branch_name', $branchName);
                            $matched = true;
                        }
                        if ($branchId !== '' && Schema::hasColumn('purchases', 'branch_id')) {
                            $method = $matched ? 'orWhere' : 'where';
                            $sub->{$method}('purchases.branch_id', $branchId);
                            $matched = true;
                        }
                        if ($branchName !== '' && Schema::hasColumn('purchases', 'branch_name')) {
                            $method = $matched ? 'orWhere' : 'where';
                            $sub->{$method}('purchases.branch_name', $branchName);
                            $matched = true;
                        }
                        if ($branchId !== '' && Schema::hasColumn('products', 'branch_id')) {
                            $method = $matched ? 'orWhere' : 'where';
                            $sub->{$method}(function ($fallback) use ($branchId) {
                                if (Schema::hasColumn('purchase_items', 'branch_id')) {
                                    $fallback->whereNull('purchase_items.branch_id');
                                }
                                if (Schema::hasColumn('purchase_items', 'branch_name')) {
                                    $fallback->whereNull('purchase_items.branch_name');
                                }
                                if (Schema::hasColumn('purchases', 'branch_id')) {
                                    $fallback->whereNull('purchases.branch_id');
                                }
                                if (Schema::hasColumn('purchases', 'branch_name')) {
                                    $fallback->whereNull('purchases.branch_name');
                                }
                                $fallback->where('products.branch_id', $branchId);
                            });
                            $matched = true;
                        }
                        if ($branchName !== '' && Schema::hasColumn('products', 'branch_name')) {
                            $method = $matched ? 'orWhere' : 'where';
                            $sub->{$method}(function ($fallback) use ($branchName) {
                                if (Schema::hasColumn('purchase_items', 'branch_id')) {
                                    $fallback->whereNull('purchase_items.branch_id');
                                }
                                if (Schema::hasColumn('purchase_items', 'branch_name')) {
                                    $fallback->whereNull('purchase_items.branch_name');
                                }
                                if (Schema::hasColumn('purchases', 'branch_id')) {
                                    $fallback->whereNull('purchases.branch_id');
                                }
                                if (Schema::hasColumn('purchases', 'branch_name')) {
                                    $fallback->whereNull('purchases.branch_name');
                                }
                                $fallback->where('products.branch_name', $branchName);
                            });
                        }
                    });
                }

                // A stock backfill posts its own movement at the time stock was credited.
                // Keep that entry and omit the synthetic movement for the same receipt line.
                $backfilledReferences = $inventoryHistories
                    ->filter(fn ($row) => in_array(strtolower(trim((string) $row->type)), ['in', 'stock in'], true))
                    ->pluck('reference')->filter()->flip();
                $purchaseEvents = $purchaseHistoryQuery->get()->reject(
                    fn ($row) => $backfilledReferences->has('Purchase stock backfill item '.$row->purchase_item_id)
                );
                $matchedHistoryIds = [];
                foreach ($purchaseEvents as $purchaseEvent) {
                    $purchaseTime = strtotime((string) $purchaseEvent->created_at);
                    $matchingHistory = $inventoryHistories->first(function ($history) use ($purchaseEvent, $purchaseTime, $matchedHistoryIds) {
                        $reference = strtolower(trim((string) ($history->reference ?? '')));
                        $historyTime = strtotime((string) ($history->created_at ?? ''));

                        return is_numeric($history->id)
                            && ! in_array((int) $history->id, $matchedHistoryIds, true)
                            && in_array(strtolower((string) ($history->type ?? '')), ['in', 'stock in'], true)
                            && abs((float) $history->quantity - (float) $purchaseEvent->quantity) < 0.000001
                            && in_array($reference, ['', 'stock in', strtolower(trim((string) $purchaseEvent->reference))], true)
                            && $purchaseTime !== false
                            && $historyTime !== false
                            && abs($purchaseTime - $historyTime) <= 5;
                    });
                    if ($matchingHistory) {
                        $matchedHistoryIds[] = (int) $matchingHistory->id;
                    }
                }

                if ($matchedHistoryIds !== []) {
                    $inventoryHistories = $inventoryHistories->reject(
                        fn ($history) => is_numeric($history->id)
                            && in_array((int) $history->id, $matchedHistoryIds, true)
                    );
                }
                $inventoryHistories = $inventoryHistories->merge($purchaseEvents);
            }
        }

        if (Schema::hasTable('sale_items') && Schema::hasTable('sales') && Schema::hasTable('products')) {
            $saleQtyColumn = Schema::hasColumn('sale_items', 'qty')
                ? 'qty'
                : (Schema::hasColumn('sale_items', 'quantity') ? 'quantity' : null);
            $saleReferenceColumn = Schema::hasColumn('sales', 'invoice_no')
                ? 'invoice_no'
                : (Schema::hasColumn('sales', 'order_number') ? 'order_number' : null);
            $saleIdExpression = DB::connection()->getDriverName() === 'sqlite'
                ? "'sale-' || sale_items.id"
                : "CONCAT('sale-', sale_items.id)";
            $saleFallbackReference = DB::connection()->getDriverName() === 'sqlite'
                ? "'SALE-' || sales.id"
                : "CONCAT('SALE-', sales.id)";

            if ($saleQtyColumn) {
                $saleHistoryQuery = DB::table('sale_items')
                    ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
                    ->join('products', 'sale_items.product_id', '=', 'products.id')
                    ->selectRaw("
                        {$saleIdExpression} as id,
                        sale_items.id as sale_item_id,
                        sales.id as sale_id,
                        sale_items.created_at as item_created_at,
                        sales.created_at as created_at,
                        'out' as type,
                        COALESCE(" . ($saleReferenceColumn ? "sales.{$saleReferenceColumn}" : 'NULL') . ", {$saleFallbackReference}) as reference,
                        " . InventoryQuantity::saleStockUnitsExpression('sale_items', 'products') . " as quantity,
                        products.name as name,
                        products.sku as sku,
                        products.purchase_price as purchase_price,
                        products.unit_type as unit_type
                    ")
                    ->where('sale_items.product_id', $id)
                    ->tap(fn ($q) => $this->applyTenantScope($q, 'products'))
                    ->tap(fn ($q) => $this->applyTenantScope($q, 'sales'));

                if (Schema::hasColumn('sales', 'branch_id')) {
                    $saleHistoryQuery->addSelect('sales.branch_id as movement_branch_id');
                }
                if (Schema::hasColumn('sales', 'deleted_at')) {
                    $saleHistoryQuery->whereNull('sales.deleted_at');
                }

                if (Schema::hasColumn('sales', 'source_type')) {
                    $saleHistoryQuery->where(function ($query) {
                        $query->whereNull('sales.source_type')
                            ->orWhere('sales.source_type', '<>', 'online_store_order');
                    });
                }

                if ($branchId !== '' || $branchName !== '') {
                    $saleHistoryQuery->where(function ($sub) use ($branchId, $branchName) {
                        $matched = false;
                        if ($branchId !== '' && Schema::hasColumn('sale_items', 'branch_id')) {
                            $sub->where('sale_items.branch_id', $branchId);
                            $matched = true;
                        }
                        if ($branchName !== '' && Schema::hasColumn('sale_items', 'branch_name')) {
                            $method = $matched ? 'orWhere' : 'where';
                            $sub->{$method}('sale_items.branch_name', $branchName);
                            $matched = true;
                        }
                        if ($branchId !== '' && Schema::hasColumn('sales', 'branch_id')) {
                            $method = $matched ? 'orWhere' : 'where';
                            $sub->{$method}('sales.branch_id', $branchId);
                            $matched = true;
                        }
                        if ($branchName !== '' && Schema::hasColumn('sales', 'branch_name')) {
                            $method = $matched ? 'orWhere' : 'where';
                            $sub->{$method}('sales.branch_name', $branchName);
                            $matched = true;
                        }
                        if ($branchId !== '' && Schema::hasColumn('products', 'branch_id')) {
                            $method = $matched ? 'orWhere' : 'where';
                            $sub->{$method}(function ($fallback) use ($branchId) {
                                if (Schema::hasColumn('sale_items', 'branch_id')) {
                                    $fallback->whereNull('sale_items.branch_id');
                                }
                                if (Schema::hasColumn('sale_items', 'branch_name')) {
                                    $fallback->whereNull('sale_items.branch_name');
                                }
                                if (Schema::hasColumn('sales', 'branch_id')) {
                                    $fallback->whereNull('sales.branch_id');
                                }
                                if (Schema::hasColumn('sales', 'branch_name')) {
                                    $fallback->whereNull('sales.branch_name');
                                }
                                $fallback->where('products.branch_id', $branchId);
                            });
                            $matched = true;
                        }
                        if ($branchName !== '' && Schema::hasColumn('products', 'branch_name')) {
                            $method = $matched ? 'orWhere' : 'where';
                            $sub->{$method}(function ($fallback) use ($branchName) {
                                if (Schema::hasColumn('sale_items', 'branch_id')) {
                                    $fallback->whereNull('sale_items.branch_id');
                                }
                                if (Schema::hasColumn('sale_items', 'branch_name')) {
                                    $fallback->whereNull('sale_items.branch_name');
                                }
                                if (Schema::hasColumn('sales', 'branch_id')) {
                                    $fallback->whereNull('sales.branch_id');
                                }
                                if (Schema::hasColumn('sales', 'branch_name')) {
                                    $fallback->whereNull('sales.branch_name');
                                }
                                $fallback->where('products.branch_name', $branchName);
                            });
                        }
                    });
                }

                $inventoryHistories = $this->mergeInventorySaleMovements($inventoryHistories, $saleHistoryQuery->get());
            }
        }

        if (
            Schema::hasTable('online_store_orders')
            && Schema::hasTable('online_store_order_items')
            && Schema::hasTable('products')
        ) {
            $onlineOrderHistoryQuery = DB::table('online_store_order_items as order_items')
                ->join('online_store_orders as online_orders', 'order_items.online_store_order_id', '=', 'online_orders.id')
                ->join('products', 'order_items.product_id', '=', 'products.id')
                ->select(
                    'order_items.id as item_id',
                    'order_items.quantity',
                    'online_orders.order_number',
                    'online_orders.status',
                    'online_orders.created_at as ordered_at',
                    'online_orders.updated_at as order_updated_at',
                    'products.name',
                    'products.sku',
                    'products.purchase_price',
                    'products.unit_type'
                )
                ->where('order_items.product_id', $id)
                ->tap(fn ($q) => $this->applyTenantScope($q, 'products'));

            if (Schema::hasColumn('online_store_orders', 'company_id') && $product->company_id) {
                $onlineOrderHistoryQuery->where('online_orders.company_id', $product->company_id);
            }

            if ($branchId !== '' || $branchName !== '') {
                $onlineOrderBranchId = Schema::hasColumn('online_store_orders', 'branch_id');
                $onlineOrderBranchName = Schema::hasColumn('online_store_orders', 'branch_name');
                $productBranchId = Schema::hasColumn('products', 'branch_id');
                $productBranchName = Schema::hasColumn('products', 'branch_name');

                $onlineOrderHistoryQuery->where(function ($sub) use (
                    $branchId,
                    $branchName,
                    $onlineOrderBranchId,
                    $onlineOrderBranchName,
                    $productBranchId,
                    $productBranchName
                ) {
                    $matched = false;
                    if ($branchId !== '' && $onlineOrderBranchId) {
                        $sub->where('online_orders.branch_id', $branchId);
                        $matched = true;
                    }
                    if ($branchName !== '' && $onlineOrderBranchName) {
                        $method = $matched ? 'orWhere' : 'where';
                        $sub->{$method}('online_orders.branch_name', $branchName);
                        $matched = true;
                    }

                    if (($branchId !== '' && $productBranchId) || ($branchName !== '' && $productBranchName)) {
                        $method = $matched ? 'orWhere' : 'where';
                        $sub->{$method}(function ($fallback) use (
                            $branchId,
                            $branchName,
                            $onlineOrderBranchId,
                            $onlineOrderBranchName,
                            $productBranchId,
                            $productBranchName
                        ) {
                            if ($onlineOrderBranchId) {
                                $fallback->whereNull('online_orders.branch_id');
                            }
                            if ($onlineOrderBranchName) {
                                $fallback->whereNull('online_orders.branch_name');
                            }
                            if ($branchId !== '' && $productBranchId) {
                                $fallback->where('products.branch_id', $branchId);
                            }
                            if ($branchName !== '' && $productBranchName) {
                                $fallback->where('products.branch_name', $branchName);
                            }
                        });
                    }
                });
            }

            $existingReferences = $inventoryHistories
                ->pluck('reference')
                ->filter()
                ->map(fn ($reference) => (string) $reference)
                ->all();

            foreach ($onlineOrderHistoryQuery->get() as $orderItem) {
                $orderNumber = (string) $orderItem->order_number;
                $outReference = 'Online Store Order: ' . $orderNumber;
                if (! in_array($outReference, $existingReferences, true)) {
                    $inventoryHistories->push((object) [
                        'id' => 'online-store-out-' . $orderItem->item_id,
                        'created_at' => $orderItem->ordered_at,
                        'type' => 'out',
                        'reference' => $outReference,
                        'quantity' => $orderItem->quantity,
                        'name' => $orderItem->name,
                        'sku' => $orderItem->sku,
                        'purchase_price' => $orderItem->purchase_price,
                        'unit_type' => $orderItem->unit_type,
                    ]);
                    $existingReferences[] = $outReference;
                }

                if (strtolower((string) $orderItem->status) === 'cancelled') {
                    $inReference = 'Online Store Order Cancelled: ' . $orderNumber;
                    if (! in_array($inReference, $existingReferences, true)) {
                        $inventoryHistories->push((object) [
                            'id' => 'online-store-cancel-' . $orderItem->item_id,
                            'created_at' => $orderItem->order_updated_at,
                            'type' => 'in',
                            'reference' => $inReference,
                            'quantity' => $orderItem->quantity,
                            'name' => $orderItem->name,
                            'sku' => $orderItem->sku,
                            'purchase_price' => $orderItem->purchase_price,
                            'unit_type' => $orderItem->unit_type,
                        ]);
                        $existingReferences[] = $inReference;
                    }
                }

                $status = strtolower((string) $orderItem->status);
                if (! in_array($status, ['pending_confirmation', 'cancelled'], true)) {
                    $statusReference = $status === 'fulfilled'
                        ? 'Online Store Order Fulfilled: ' . $orderNumber
                        : 'Online Store Order Status: ' . str_replace('_', ' ', ucfirst($status)) . ' - ' . $orderNumber;
                    if (! in_array($statusReference, $existingReferences, true)) {
                        $inventoryHistories->push((object) [
                            'id' => 'online-store-status-' . $orderItem->item_id,
                            'created_at' => $orderItem->order_updated_at,
                            'type' => 'status',
                            'reference' => $statusReference,
                            'quantity' => 0,
                            'name' => $orderItem->name,
                            'sku' => $orderItem->sku,
                            'purchase_price' => $orderItem->purchase_price,
                            'unit_type' => $orderItem->unit_type,
                        ]);
                        $existingReferences[] = $statusReference;
                    }
                }
            }
        }

        $saleIds = $inventoryHistories->pluck('sale_id')
            ->filter(fn ($saleId) => (int) $saleId > 0)
            ->map(fn ($saleId) => (int) $saleId)
            ->unique()
            ->values();
        $user = auth()->user();
        $canViewInvoices = $user && ($user->isSuperAdmin()
            || collect(['sales.invoices.view_all', 'sales.invoices.view_own', 'sales.invoices.view'])
                ->contains(fn (string $permission) => $user->hasPermissionTo($permission)));
        $availableSaleIds = $canViewInvoices && $saleIds->isNotEmpty()
            ? $this->applyTenantScope(Sale::query(), 'sales')
                ->whereIn('sales.id', $saleIds)
                ->pluck('sales.id')
                ->map(fn ($saleId) => (int) $saleId)
                ->all()
            : [];
        $editedSaleIds = Schema::hasTable('activities') && $saleIds->isNotEmpty()
            ? DB::table('activities')
                ->whereIn('sale_id', $saleIds)
                ->where('description', 'like', 'Invoice edited.%')
                ->distinct()
                ->pluck('sale_id')
                ->map(fn ($saleId) => (int) $saleId)
                ->all()
            : [];

        $inventoryHistories = $inventoryHistories->map(function ($row) use ($stockUnitLabel, $editedSaleIds, $availableSaleIds) {
            $row->display_quantity ??= $row->quantity;
            $row->display_unit_label ??= $stockUnitLabel;
            $row->is_edited_invoice = !empty($row->sale_id)
                && in_array((int) $row->sale_id, $editedSaleIds, true);
            $row->source_invoice_url = !empty($row->sale_id)
                && in_array((int) $row->sale_id, $availableSaleIds, true)
                    ? route('invoice-details-admin', (int) $row->sale_id)
                    : null;

            return $row;
        });

        $totalIn = (float) $inventoryHistories
            ->filter(fn ($row) => in_array(strtolower((string) ($row->type ?? '')), ['in', 'stock in'], true))
            ->sum(fn ($row) => (float) ($row->quantity ?? 0));
        $outMovementTypes = ['out', 'stock out', 'damage', 'damaged', 'waste', 'spoilage', 'write_off'];
        $damageMovementTypes = ['damage', 'damaged', 'waste', 'spoilage', 'write_off'];
        $totalOut = (float) $inventoryHistories
            ->filter(fn ($row) => in_array(strtolower((string) ($row->type ?? '')), $outMovementTypes, true))
            ->sum(fn ($row) => (float) ($row->quantity ?? 0));
        $totalDamaged = (float) $inventoryHistories
            ->filter(fn ($row) => in_array(strtolower((string) ($row->type ?? '')), $damageMovementTypes, true))
            ->sum(fn ($row) => (float) ($row->quantity ?? 0));

        $orderedHistories = $inventoryHistories->sort(function ($left, $right) {
            $dateOrder = strcmp((string) ($left->created_at ?? ''), (string) ($right->created_at ?? ''));
            if ($dateOrder !== 0) {
                return $dateOrder;
            }

            if (is_numeric($left->id) && is_numeric($right->id)) {
                return (int) $left->id <=> (int) $right->id;
            }

            return strnatcasecmp((string) $left->id, (string) $right->id);
        })->values();
        $inventoryHistories = $orderedHistories->reverse()->values();
        $runningBalance = round($currentStock, 6);
        $historyReconciles = $runningBalance >= 0;
        foreach ($inventoryHistories as $row) {
            $row->running_balance = $runningBalance;
            $row->stock_value = $runningBalance * (float) ($row->purchase_price ?? 0);

            $type = strtolower(trim((string) ($row->type ?? '')));
            $quantity = (float) ($row->quantity ?? 0);
            if (in_array($type, ['in', 'stock in'], true)) {
                $runningBalance -= $quantity;
            } elseif (in_array($type, $outMovementTypes, true)) {
                $runningBalance += $quantity;
            }
            $runningBalance = round($runningBalance, 6);
            if ($runningBalance < 0) {
                $historyReconciles = false;
            }
        }
        $openingBalance = $historyReconciles ? $runningBalance : null;

        return view('Inventory.inventory-history', compact(
            'inventoryHistories',
            'activeBranch',
            'product',
            'currentStock',
            'openingBalance',
            'historyReconciles',
            'totalIn',
            'totalOut',
            'totalDamaged',
            'stockUnitLabel'
        ));
    }

    private function mergeInventorySaleMovements(\Illuminate\Support\Collection $histories, \Illuminate\Support\Collection $saleEvents): \Illuminate\Support\Collection
    {
        $legacy = collect();
        $linked = [];
        $recordedSales = [];

        foreach ($histories as $movement) {
            if (strtolower(trim((string) $movement->reference)) !== 'sales' || strtolower($movement->type) !== 'out') {
                continue;
            }

            $details = json_decode((string) ($movement->remarks ?? ''), true);
            if (is_array($details) && !empty($details['sale_item_id'])) {
                $linked[(int) $details['sale_item_id']] = true;
                if (!empty($details['sale_id'])) {
                    $movement->sale_id = (int) $details['sale_id'];
                    $recordedSales[(int) $details['sale_id']] = true;
                }
                $movement->reference = $details['invoice_no'] ?? $movement->reference;
            } else {
                $legacy->put($movement->id, $movement);
            }
        }

        foreach ($saleEvents as $saleEvent) {
            if (isset($linked[$saleEvent->sale_item_id]) || isset($recordedSales[$saleEvent->sale_id])) {
                continue;
            }

            $saleTime = strtotime((string) ($saleEvent->item_created_at ?? $saleEvent->created_at));
            $quantity = round((float) $saleEvent->quantity, 2);
            $matching = $legacy->filter(function ($row) use ($saleEvent, $saleTime, $quantity) {
                $time = strtotime((string) $row->created_at);
                $movementBranch = (string) ($row->movement_branch_id ?? '');
                $saleBranch = (string) ($saleEvent->movement_branch_id ?? '');

                return $saleTime !== false && $time !== false
                    && ($movementBranch === '' || $saleBranch === '' || $movementBranch === $saleBranch)
                    && abs($saleTime - $time) <= 5
                    && (float) $row->quantity >= $quantity;
            });
            $exact = $matching->first(fn ($row) => (float) $row->quantity === $quantity);
            $recorded = $exact ?? ($matching->count() === 1 ? $matching->first() : null);
            if ($recorded) {
                $recorded->reference = $saleEvent->reference;
                $legacy->forget($recorded->id);
            } else {
                $histories->push($saleEvent);
            }
        }

        return $histories;
    }

    public function update_history(Request $request)
    {
        return redirect()->back()->with(
            'error',
            'Stock history is read-only to preserve an accurate audit trail. Use a stock adjustment to correct the actual balance.'
        );
    }

    public function delete_history(Request $request)
    {
        return redirect()->back()->with(
            'error',
            'Stock history is read-only to preserve an accurate audit trail. Use a stock adjustment to correct the actual balance.'
        );
    }

    public function exportStock(Request $request, string $format = 'csv')
    {
        if (!Schema::hasTable('products')) {
            return redirect()->route('product-list')->with('error', 'Products table is not available for export.');
        }

        $format = in_array(Str::lower($format), ['csv', 'xls'], true) ? Str::lower($format) : 'csv';
        $filename = 'stock-export-' . now()->format('Y-m-d-His') . '.' . $format;
        $delimiter = $format === 'xls' ? "\t" : ',';
        $contentType = $format === 'xls' ? 'application/vnd.ms-excel' : 'text/csv';
        $search = trim((string) $request->input('search', ''));
        $activeBranch = $this->getActiveBranchContext();

        return response()->streamDownload(function () use ($delimiter, $search, $activeBranch) {
            $out = fopen('php://output', 'w');
            $writeRow = function (array $row) use ($out, $delimiter) {
                fputcsv($out, $row, $delimiter);
            };

            $writeRow([
                'name', 'sku', 'barcode', 'category', 'unit', 'unit_type',
                'units_per_carton', 'units_per_roll', 'stock_cartons', 'stock_rolls',
                'stock_units', 'retail_price', 'wholesale_price', 'special_price',
                'purchase_price', 'stock', 'description',
            ]);

            $query = Product::query();
            $this->applyTenantScope($query, 'products');

            if (Schema::hasTable('categories') && Schema::hasColumn('products', 'category_id')) {
                $query->with('category');
            }
            if (($activeBranch['scope'] ?? 'branch') !== 'all' && Schema::hasTable('product_branch_stocks') && !empty($activeBranch['id'])) {
                $query->with(['branchStocks' => function ($branchQuery) use ($activeBranch) {
                    $branchQuery->where('branch_id', $activeBranch['id']);
                }]);
                $query->where(function ($branchScoped) use ($activeBranch) {
                    $branchScoped->whereHas('branchStocks', function ($branchQuery) use ($activeBranch) {
                        $branchQuery->where('branch_id', $activeBranch['id']);
                    });
                    $branchScoped->orWhereDoesntHave('branchStocks');
                });
            } elseif (($activeBranch['scope'] ?? 'branch') !== 'all' && !empty($activeBranch['name']) && Schema::hasColumn('products', 'branch_name')) {
                $query->where('products.branch_name', $activeBranch['name']);
            } elseif (($activeBranch['scope'] ?? 'branch') !== 'all' && !empty($activeBranch['id']) && Schema::hasColumn('products', 'branch_id')) {
                $query->where('products.branch_id', $activeBranch['id']);
            }

            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    if (Schema::hasColumn('products', 'name')) {
                        $q->where('products.name', 'like', "%{$search}%");
                    }
                    if (Schema::hasColumn('products', 'sku')) {
                        $q->orWhere('products.sku', 'like', "%{$search}%");
                    }
                    if (Schema::hasColumn('products', 'barcode')) {
                        $q->orWhere('products.barcode', 'like', "%{$search}%");
                    }
                });
            }

            $query->orderBy('products.id')->chunkById(1000, function ($products) use ($writeRow, $activeBranch) {
                foreach ($products as $product) {
                    $stock = $this->branchInventory->getAvailableStock($product, $activeBranch);
                    $writeRow([
                        $product->name,
                        $product->sku,
                        $product->barcode,
                        $product->category->name ?? '',
                        $product->base_unit_name ?? '',
                        $product->unit_type ?? 'unit',
                        $product->units_per_carton ?? 0,
                        $product->units_per_roll ?? 0,
                        '',
                        '',
                        $stock,
                        $product->retail_price ?? $product->price ?? 0,
                        $product->wholesale_price ?? '',
                        $product->special_price ?? '',
                        $product->purchase_price ?? 0,
                        $stock,
                        $product->description ?? '',
                    ]);
                }
            }, 'id');

            fclose($out);
        }, $filename, [
            'Content-Type' => $contentType,
        ]);
    }
    private function productImportTemplateHeaders(): array
    {
        return [
            'Product Name', 'Category', 'Stock Unit', 'Rolls per Carton',
            'Pcs / Units per Roll', 'Units per Carton (no rolls)', 'Number of Cartons', 'Extra Rolls', 'Extra Pieces / Stock Units',
            'Selling Price', 'Cost Price', 'Wholesale Price', 'Special Price',
            'SKU', 'Barcode', 'Description', 'Purchase Unit', 'Stock Units per Purchase Unit',
        ];
    }

    public function downloadImportTemplate()
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet()->setTitle('Products');
        $sheet->fromArray([$this->productImportTemplateHeaders()], null, 'A2');
        foreach ([
            'A1:B1' => ['Product details', '15304F'],
            'C1:F1' => ['Packaging / measurements', '245879'],
            'G1:I1' => ['Opening stock quantity', '26704F'],
            'J1:M1' => ['Prices per stock unit', '805C25'],
            'N1:P1' => ['Optional details', '5C547A'],
            'Q1:R1' => ['Purchase unit', '245879'],
        ] as $range => [$title, $color]) {
            $sheet->mergeCells($range);
            $sheet->setCellValue(explode(':', $range)[0], $title);
            $sheet->getStyle($range)->getFill()->setFillType('solid')->getStartColor()->setRGB($color);
        }
        $sheet->getStyle('A1:R2')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle('A1:R1')->getAlignment()->setHorizontal('center');
        $sheet->getStyle('A2:R2')->getFill()->setFillType('solid')->getStartColor()->setRGB('15304F');
        $sheet->freezePane('A3');
        $sheet->setAutoFilter('A2:R2');
        foreach (range('A', 'R') as $column) {
            $sheet->getColumnDimension($column)->setWidth(in_array($column, ['A', 'E', 'F', 'I', 'P'], true) ? 28 : 20);
        }
        $textStyle = new Style();
        $textStyle->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $spreadsheet->addCellXf($textStyle);
        $sheet->getColumnDimension('N')->setXfIndex($textStyle->getIndex());
        $sheet->getColumnDimension('O')->setXfIndex($textStyle->getIndex());
        $validation = $sheet->getCell('C3')->getDataValidation();
        $validation->setType(DataValidation::TYPE_LIST);
        $validation->setFormula1('"pcs,kg,litre,roll,carton,pack,bag,bottle,sachet,g,metre"');
        $validation->setShowDropDown(true);
        $validation->setShowInputMessage(true);
        $validation->setPromptTitle('Stock unit');
        $validation->setPrompt('Choose a unit or type another unit.');
        $validation->setShowErrorMessage(false);
        $validation->setSqref('C3:C10002');
        $purchaseValidation = clone $validation;
        $purchaseValidation->setPromptTitle('Purchase unit');
        $purchaseValidation->setPrompt('How you buy this product, e.g. carton or bag.');
        $purchaseValidation->setSqref('Q3:Q10002');
        $sheet->getCell('Q3')->setDataValidation($purchaseValidation);
        $sheet->getColumnDimension('R')->setWidth(32);

        $guide = $spreadsheet->createSheet()->setTitle('How to use');
        $guide->fromArray([
            ['How to fill in the Products sheet'],
            ['1. Enter one product per row, starting below the column headings. Product Name is required; the other fields are optional.'],
            ['2. Stock Unit is how the app counts and prices the product: choose pcs for individual pieces, kg for kilograms, or roll or carton for whole rolls or cartons. You may also enter c for carton.'],
            ['3. Packaging / measurements describes what fits inside one carton or roll. It is not the quantity you have.'],
            ['4. Opening stock quantity is what you currently have for the new product in the selected branch: Number of Cartons, Extra Rolls and Extra Pieces / Stock Units.'],
            ['5. For cartons without rolls, use Units per Carton (no rolls) instead. Leave the roll columns empty.'],
            ['6. If counting whole rolls, choose roll as the Stock Unit; use Rolls per Carton and Extra Rolls, and leave Pcs / Units per Roll empty.'],
            ['7. If counting only cartons, choose carton as the Stock Unit and enter Number of Cartons.'],
            ['8. Prices are per Stock Unit. Carton and roll prices are calculated from their sizes and can be edited later.'],
            ['9. Leave SKU blank to generate it automatically. Format barcodes as text to preserve leading zeroes.'],
            ['10. Purchase Unit is how you buy (e.g. carton or bag). Stock Units per Purchase Unit says how many stock units it contains (e.g. 25 kg in a bag). For carton or roll, the packaging size can supply this number. Leave Purchase Unit empty to use the stock unit. Save and upload; existing products are skipped.'],
            [],
            ['Product Name', 'Category', 'Stock Unit', 'Rolls per Carton', 'Pcs / Units per Roll', 'Units per Carton (no rolls)', 'Number of Cartons', 'Extra Rolls', 'Extra Pieces / Stock Units', 'Selling Price', 'Cost Price', 'Purchase Unit', 'Stock Units per Purchase Unit'],
            ['Sachets', 'Food', 'pcs', 10, 12, '', 2, 3, 4, 250, 180, 'carton', 120],
            ['Noodles', 'Food', 'pcs', '', '', 40, 10, '', 5, 250, 180, 'carton', 40],
            ['Rice', 'Food', 'kg', '', '', 25, 2, '', 1.5, 1500, 1200, 'bag', 25],
            ['Tissue', 'Household', 'roll', 12, '', '', 5, 2, '', 500, 400, 'carton', 12],
            ['Sealed boxes', 'Food', 'carton', '', '', '', 10, '', '', 5000, 4000, 'carton', 1],
            [],
            ['Sachets: (2 x 10 x 12) + (3 x 12) + 4 = 280 pcs. Noodles: (10 x 40) + 5 = 405 pcs.'],
            ['Examples are for guidance only; enter your own products on the Products sheet.'],
        ]);
        $guide->getColumnDimension('A')->setWidth(95);
        foreach (range('B', 'M') as $column) {
            $guide->getColumnDimension($column)->setWidth(25);
        }
        $guide->getStyle('A1:A1')->getFont()->setBold(true)->setSize(14);
        $guide->getStyle('A13:M13')->getFont()->setBold(true);
        $spreadsheet->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($spreadsheet) {
            try {
                (new Xlsx($spreadsheet))->save('php://output');
            } finally {
                $spreadsheet->disconnectWorksheets();
            }
        }, 'product-import-template.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function import(Request $request)
    {
        $request->attributes->set('product_import_cache_schema', true);
        Log::info('Product import request received.', [
            'user_id' => auth()->id(),
            'has_file' => $request->hasFile('import_file'),
            'filename' => $request->file('import_file')?->getClientOriginalName(),
            'size' => $request->file('import_file')?->getSize(),
            'branch_id' => $request->input('branch_id'),
        ]);

        $request->validate([
            'import_file' => 'required|file|mimes:csv,txt,xls,xlsx|max:20480',
            'branch_id' => 'nullable|string',
            'update_existing' => 'nullable|boolean',
        ]);

        if (!Schema::hasTable('products') || !Schema::hasTable('categories')) {
            return redirect()->back()->with('error', 'Products and categories tables are required for import.');
        }

        try {
            $file = $request->file('import_file');
            $header = null;
            $headerRowNumber = null;
            $simpleTemplate = false;
            $rollTemplate = false;

            foreach ($this->spreadsheetRowIterator($file) as $rowNumber => $row) {
                $candidateHeader = array_map(fn ($value) => $this->normalizeImportHeaderCell($value), $row);
                if (!$this->isImportHeaderRow($candidateHeader)) {
                    // Recover only the complete template affected by replacing "c" with "Carton".
                    $templateHeaders = $this->productImportTemplateHeaders();
                    $restoredRow = array_map(fn ($value) => str_ireplace('carton', 'c', (string) $value), $row);
                    $normalize = fn ($value) => Str::lower(trim((string) $value));
                    foreach ([$templateHeaders, array_slice($templateHeaders, 0, 16)] as $expectedHeaders) {
                        if (array_map($normalize, array_slice($restoredRow, 0, count($expectedHeaders))) === array_map($normalize, $expectedHeaders)
                            && count(array_filter(array_slice($row, count($expectedHeaders)), fn ($value) => trim((string) $value) !== '')) === 0) {
                            $row = $restoredRow;
                            $candidateHeader = array_map(fn ($value) => $this->normalizeImportHeaderCell($value), $row);
                            break;
                        }
                    }
                }
                if ($this->isImportHeaderRow($candidateHeader)) {
                    $header = $candidateHeader;
                    $headerRowNumber = $rowNumber;
                    $rawHeader = array_map(fn ($value) => Str::lower(trim((string) $value)), $row);
                    $simpleTemplate = in_array('loose_stock', $header, true)
                        || in_array('stock unit', $rawHeader, true)
                        || in_array('cartons in stock', $rawHeader, true);
                    $rollTemplate = in_array('rolls_per_carton', $header, true)
                        || in_array('extra rolls', $rawHeader, true)
                        || in_array('number of cartons', $rawHeader, true);
                    $simpleTemplate = $simpleTemplate || $rollTemplate;
                    break;
                }
            }

            if (!$header) {
                Log::warning('Product import header was not recognized.', [
                    'user_id' => auth()->id(),
                    'filename' => $file?->getClientOriginalName(),
                ]);
                return redirect()->back()->with('error', 'No valid product header row was found. At minimum, include a Product Name or name column.');
            }

            Log::info('Product import header parsed.', [
                'user_id' => auth()->id(),
                'header' => $header,
                'header_row' => $headerRowNumber !== null ? $headerRowNumber + 1 : null,
            ]);
            $required = ['name'];
            foreach ($required as $column) {
                if (!in_array($column, $header, true)) {
                    Log::warning('Product import missing required column.', [
                        'user_id' => auth()->id(),
                        'missing' => $column,
                        'header' => $header,
                    ]);
                    return redirect()->back()->with('error', 'Missing required import column: ' . $column);
                }
            }
            if ($simpleTemplate) {
                $expectedColumns = ['unit', 'units_per_carton', 'stock_cartons', 'loose_stock'];
                if ($rollTemplate) {
                    $expectedColumns = array_merge($expectedColumns, ['rolls_per_carton', 'units_per_roll', 'stock_rolls']);
                }
                $missingColumns = array_diff($expectedColumns, $header);
                $nonEmptyHeader = array_filter($header, fn ($column) => $column !== '');
                if ($missingColumns || count($nonEmptyHeader) !== count(array_unique($nonEmptyHeader))) {
                    return redirect()->back()->with('error', 'The simple template has missing or repeated columns. Download a fresh template and keep all column headings unchanged.');
                }
            }

            $created = 0;
            $updated = 0;
            $updatedExisting = 0;
            $skipped = 0;
            $duplicates = 0;
            $missingRequired = 0;
            $openingStockAdded = 0.0;
            $rowErrors = [];
            $updateExisting = $request->boolean('update_existing');
            if ($simpleTemplate && $updateExisting) {
                return redirect()->back()->with('error', 'The simple template is for new products only. Uncheck "Update existing products" and upload again.');
            }
            $createdIds = [];

            DB::transaction(function () use ($file, $header, $headerRowNumber, &$created, &$updated, &$updatedExisting, &$skipped, &$duplicates, &$missingRequired, &$openingStockAdded, &$rowErrors, &$createdIds, $updateExisting, $simpleTemplate, $rollTemplate, $request) {
                $activeBranch = $this->resolveBranchContext($request->input('branch_id'));
                $importCategories = [];
                $importUnits = [];

                foreach ($this->spreadsheetRowIterator($file) as $rowNumber => $row) {
                    if ($headerRowNumber !== null && $rowNumber <= $headerRowNumber) {
                        continue;
                    }

                    $rowData = [];
                    foreach ($header as $index => $column) {
                        $rowData[$column] = trim((string) ($row[$index] ?? ''));
                    }

                    if ($simpleTemplate && Str::lower($rowData['unit'] ?? '') === 'c') {
                        $rowData['unit'] = 'carton';
                    }

                    if ($simpleTemplate && collect($rowData)->every(fn ($value) => $value === '')) {
                        continue;
                    }

                    $requiredFields = ['name'];
                    $missing = [];
                    foreach ($requiredFields as $field) {
                        if (($rowData[$field] ?? '') === '') {
                            $missing[] = $field;
                        }
                    }
                    if (!empty($missing)) {
                        $skipped++;
                        $missingRequired++;
                        if (count($rowErrors) < 10) {
                            $rowErrors[] = 'Row ' . ($rowNumber + 1) . ': missing ' . implode(', ', $missing);
                        }
                        continue;
                    }

                    $rowTransactionStarted = false;
                    try {
                        if ($simpleTemplate) {
                            $numberFields = [
                                'units_per_carton' => $rollTemplate ? 'Units per Carton (no rolls)' : 'Units per Carton',
                                'stock_cartons' => $rollTemplate ? 'Number of Cartons' : 'Cartons in Stock',
                                'loose_stock' => $rollTemplate ? 'Extra Pieces / Stock Units' : 'Loose Stock',
                                'retail_price' => 'Selling Price',
                                'purchase_price' => 'Cost Price',
                                'wholesale_price' => 'Wholesale Price',
                                'special_price' => 'Special Price',
                            ];
                            if ($rollTemplate) {
                                $numberFields += [
                                    'rolls_per_carton' => 'Rolls per Carton',
                                    'units_per_roll' => 'Pcs / Units per Roll',
                                    'stock_rolls' => 'Extra Rolls',
                                ];
                            }
                            $error = null;
                            foreach ($numberFields as $field => $label) {
                                $value = str_replace(',', '', $rowData[$field] ?? '');
                                if ($value !== '' && (!is_numeric($value) || (float) $value < 0)) {
                                    $error = $label . ' must be a non-negative number';
                                    break;
                                }
                            }
                            $cartons = $this->importNumericValue($rowData['stock_cartons'] ?? '');
                            $perCarton = $this->importNumericValue($rowData['units_per_carton'] ?? '');
                            $unit = Str::lower(trim($rowData['unit'] ?? ''));
                            $rollsPerCarton = $rollTemplate ? $this->importNumericValue($rowData['rolls_per_carton'] ?? '') : 0;
                            $perRoll = $rollTemplate ? $this->importNumericValue($rowData['units_per_roll'] ?? '') : 0;
                            $extraRolls = $rollTemplate ? $this->importNumericValue($rowData['stock_rolls'] ?? '') : 0;
                            $extraStock = $this->importNumericValue($rowData['loose_stock'] ?? '');
                            $isCarton = in_array($unit, ['carton', 'cartons', 'ctn'], true);
                            $isRoll = in_array($unit, ['roll', 'rolls'], true);
                            if (!$error && $rollTemplate && $perCarton > 0 && $rollsPerCarton > 0) {
                                $error = 'use either Rolls per Carton or Units per Carton (no rolls), not both';
                            } elseif (!$error && $rollTemplate && (floor($rollsPerCarton) !== $rollsPerCarton || floor($extraRolls) !== $extraRolls)) {
                                $error = 'Rolls per Carton and Extra Rolls must be whole numbers';
                            } elseif (!$error && $rollTemplate && $isRoll && $perRoll > 0) {
                                $error = 'for stock counted as rolls, leave Pcs / Units per Roll blank';
                            } elseif (!$error && $rollTemplate && $isRoll && $extraRolls > 0 && $extraStock > 0) {
                                $error = 'for stock counted as rolls, enter extra rolls in only one stock column';
                            } elseif (!$error && $rollTemplate && !$isRoll && ($rollsPerCarton > 0 || $extraRolls > 0) && $perRoll <= 1) {
                                $error = 'enter Pcs / Units per Roll greater than 1 when using rolls';
                            } elseif (!$error && $rollTemplate && $perRoll > 0 && $perRoll <= 1) {
                                $error = 'Pcs / Units per Roll must be greater than 1';
                            } elseif (!$error && $rollTemplate && $isCarton && ($perCarton > 0 || $rollsPerCarton > 0 || $perRoll > 0 || $extraRolls > 0 || $extraStock > 0)) {
                                $error = 'for stock counted as cartons, enter only Number of Cartons';
                            } elseif (!$error && $cartons > 0 && $perCarton <= 0 && (!$rollTemplate || (!$isCarton && $rollsPerCarton <= 0))) {
                                $error = $rollTemplate ? 'enter Rolls per Carton or Units per Carton (no rolls) when Number of Cartons is entered' : 'enter Units per Carton when Cartons in Stock is entered';
                            } elseif (!$error && !$rollTemplate && $isCarton && ($cartons > 0 || $perCarton > 0)) {
                                $error = 'for stock counted as cartons, put the carton count in Loose Stock and leave the carton columns blank';
                            } elseif (!$error && $perCarton > 0 && $perCarton <= 1) {
                                $error = 'Units per Carton must be greater than 1; use a smaller stock unit or count cartons directly';
                            }
                            if ($error) {
                                $skipped++;
                                if (count($rowErrors) < 10) {
                                    $rowErrors[] = 'Row ' . ($rowNumber + 1) . ': ' . $error;
                                }
                                continue;
                            }
                        }

                        if ($simpleTemplate) {
                            DB::beginTransaction();
                            $rowTransactionStarted = true;
                        }
                        $categoryName = trim((string) ($rowData['category'] ?? 'General'));
                        $categoryName = $categoryName !== '' ? $categoryName : 'General';
                        $category = $simpleTemplate && isset($importCategories[$categoryName])
                            ? $importCategories[$categoryName]
                            : $this->firstOrCreateImportCategory($categoryName);

                        $rawUnitType = trim((string) ($rowData['unit_type'] ?? ''));
                        $unitType = $this->normalizeImportUnitType($rawUnitType);
                        $importUnitValue = $rowData['unit']
                            ?? $rowData['unit_of_measure']
                            ?? $rowData['uom']
                            ?? $rowData['measurement_unit']
                            ?? $rowData['base_unit_name']
                            ?? '';
                        $unitCacheKey = serialize([$importUnitValue, $rawUnitType]);
                        $importUnit = $simpleTemplate && isset($importUnits[$unitCacheKey])
                            ? $importUnits[$unitCacheKey]
                            : $this->resolveImportUnit($importUnitValue, $rawUnitType, $simpleTemplate);

                        $providedSku = $rowData['sku'] ?? null;
                        $barcode = $rowData['barcode'] ?? null;
                        $productQuery = Product::query()
                            ->tap(fn ($query) => $this->applyTenantScope($query, 'products'))
                            ->when($providedSku, fn ($query) => $query->where('sku', $providedSku))
                            ->when(!$providedSku && $barcode, fn ($query) => $query->where('barcode', $barcode))
                            ->when(!$providedSku && !$barcode, fn ($query) => $query->where('name', $rowData['name'])->where('category_id', $category->id))
                            ->limit(1);
                        $existing = $productQuery->first();
                        if ($existing && !$updateExisting) {
                            if ($rowTransactionStarted) {
                                DB::rollBack();
                                $rowTransactionStarted = false;
                            }
                            $skipped++;
                            $duplicates++;
                            if (count($rowErrors) < 10) {
                                $rowErrors[] = 'Row ' . ($rowNumber + 1) . ': duplicate product detected';
                            }
                            continue;
                        }

                        $sku = $existing?->sku ?: $this->generateUniqueSku($providedSku, $rowData['name']);
                        $product = Product::query()
                            ->tap(fn ($query) => $this->applyTenantScope($query, 'products'))
                            ->where('sku', $sku)
                            ->first();
                        $isNew = $product === null;
                        $product = $product ?: new Product();

                        $packagingValues = [
                            'stock_cartons' => $this->importNumericValue($rowData['stock_cartons'] ?? 0),
                            'stock_rolls' => $this->importNumericValue($rowData['stock_rolls'] ?? 0),
                            'stock_units' => $this->importNumericValue($simpleTemplate ? ($rowData['loose_stock'] ?? 0) : ($rowData['stock_units'] ?? 0)),
                            'units_per_carton' => max(0, $simpleTemplate ? $this->importNumericValue($rowData['units_per_carton'] ?? 0) : (int) $this->importNumericValue($rowData['units_per_carton'] ?? 0)),
                            'units_per_roll' => max(0, $rollTemplate ? $this->importNumericValue($rowData['units_per_roll'] ?? 0) : (int) $this->importNumericValue($rowData['units_per_roll'] ?? 0)),
                        ];
                        if ($rollTemplate && $this->importNumericValue($rowData['rolls_per_carton'] ?? 0) > 0) {
                            $packagingValues['units_per_carton'] = $this->importNumericValue($rowData['rolls_per_carton'])
                                * (in_array(Str::lower(trim((string) $importUnitValue)), ['roll', 'rolls'], true) ? 1 : $packagingValues['units_per_roll']);
                        }

                        $isMeasuredUnit = $this->isMeasuredImportUnit((string) $importUnitValue, $rawUnitType)
                            || $this->isMeasuredImportUnit((string) ($importUnit['symbol'] ?? ''), $rawUnitType);
                        $stock = $simpleTemplate
                            ? round($packagingValues['stock_cartons'] * ($rollTemplate && in_array(Str::lower(trim((string) $importUnitValue)), ['carton', 'cartons', 'ctn'], true) ? 1 : $packagingValues['units_per_carton'])
                                + ($rollTemplate ? $packagingValues['stock_rolls'] * (in_array(Str::lower(trim((string) $importUnitValue)), ['roll', 'rolls'], true) ? 1 : $packagingValues['units_per_roll']) : 0)
                                + $packagingValues['stock_units'], 6)
                            : ($isMeasuredUnit
                            ? $packagingValues['stock_units']
                            : (is_numeric(str_replace(',', '', (string) ($rowData['stock'] ?? '')))
                            ? (int) $this->importNumericValue($rowData['stock'])
                            : $this->calculateStockFromPackaging([
                                'stock_cartons' => $packagingValues['stock_cartons'],
                                'stock_rolls' => $packagingValues['stock_rolls'],
                                'stock_units' => $packagingValues['stock_units'],
                                'units_per_carton' => $packagingValues['units_per_carton'],
                                'units_per_roll' => $packagingValues['units_per_roll'],
                            ])));
                        if ($simpleTemplate) {
                            $unitType = $packagingValues['units_per_carton'] > 0
                                || in_array(Str::lower(trim((string) $importUnitValue)), ['carton', 'cartons', 'ctn'], true)
                                ? 'carton'
                                : (Str::lower(trim((string) $importUnitValue)) === 'roll' ? 'roll' : 'unit');
                        }

                        $purchaseUnit = null;
                        $purchaseConversion = null;
                        $purchaseUnitValue = trim((string) ($rowData['purchase_unit'] ?? ''));
                        $purchaseUnitCacheKey = serialize([$purchaseUnitValue, '', 'purchase']);
                        if ($purchaseUnitValue !== '') {
                            if (Str::lower($purchaseUnitValue) === 'c') {
                                $purchaseUnitValue = 'carton';
                            }
                            $purchaseUnit = $importUnits[$purchaseUnitCacheKey]
                                ?? $this->resolveImportUnit($purchaseUnitValue, '', true);
                            if ($purchaseUnit['id'] !== $importUnit['id']) {
                                $rawConversion = str_replace(',', '', (string) ($rowData['purchase_conversion'] ?? ''));
                                $purchaseConversion = $rawConversion !== '' ? (is_numeric($rawConversion) ? (float) $rawConversion : 0) : match (Str::lower($purchaseUnit['symbol'])) {
                                    'ctn', 'carton' => (float) $packagingValues['units_per_carton'],
                                    'roll' => (float) $packagingValues['units_per_roll'],
                                    default => 0,
                                };
                                if ($purchaseConversion < 1 || !is_finite($purchaseConversion)) {
                                    throw new \InvalidArgumentException('Stock Units per Purchase Unit must be at least 1 for ' . $purchaseUnitValue . '.');
                                }
                            }
                        }

                        $retailPrice = ($rowData['retail_price'] ?? '') !== '' ? $rowData['retail_price'] : ($rowData['price'] ?? '');
                        $payload = $this->sanitizeForProductColumns([
                            'name' => $rowData['name'],
                            'sku' => $sku,
                            'barcode' => ($rowData['barcode'] ?? '') ?: null,
                            'category_id' => $category->id,
                            'base_unit_name' => $importUnit['symbol'] ?: 'pcs',
                            'unit_id' => $importUnit['id'],
                            'base_unit_id' => $importUnit['id'],
                            'purchase_unit_id' => $purchaseConversion !== null ? $purchaseUnit['id'] : null,
                            'conversion_rate' => $purchaseConversion,
                            'unit_type' => $unitType,
                            'units_per_carton' => $packagingValues['units_per_carton'],
                            'units_per_roll' => $packagingValues['units_per_roll'],
                            'price' => $this->importPriceValue($retailPrice),
                            'retail_price' => $this->importPriceValue($retailPrice),
                            'wholesale_price' => $this->importPriceValue($rowData['wholesale_price'] ?? 0),
                            'special_price' => $this->importPriceValue($rowData['special_price'] ?? 0),
                            'purchase_price' => $this->importPriceValue($rowData['purchase_price'] ?? 0),
                            'stock' => $stock,
                            'stock_quantity' => $stock,
                            'status' => 'active',
                            'description' => ($rowData['description'] ?? '') ?: null,
                            'branch_id' => $activeBranch['id'] ?? null,
                            'branch_name' => $activeBranch['name'] ?? null,
                            'company_id' => session('current_tenant_id') ?? auth()->user()?->company_id,
                            'user_id' => auth()->id(),
                        ]);

                        $product->fill($payload);
                        $product->save();
                        $this->branchInventory->seedOpeningStock(
                            $product,
                            $stock,
                            $activeBranch,
                            (int) ($product->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0)
                        );
                        if ($simpleTemplate) {
                            $this->syncProductUnitRows($product->fresh(['unit', 'baseUnit', 'purchaseUnit']));
                            if ($purchaseConversion !== null && Schema::hasTable('product_units')) {
                                // Template cost prices are per stock unit; bills use the full purchase pack.
                                ProductUnit::where('product_id', $product->id)->where('unit_id', $purchaseUnit['id'])
                                    ->where('is_purchase_unit', true)
                                    ->update(['purchase_price' => round((float) $product->purchase_price * $purchaseConversion, 2)]);
                            }
                            DB::commit();
                            $rowTransactionStarted = false;
                            $importCategories[$categoryName] = $category;
                            if ($purchaseUnit !== null && $purchaseUnit['id'] !== null) {
                                $importUnits[$purchaseUnitCacheKey] = $purchaseUnit;
                            }
                            if ($importUnit['id'] !== null) {
                                $importUnits[$unitCacheKey] = $importUnit;
                            }
                        }
                        $openingStockAdded += max(0.0, (float) $stock);

                        if ($isNew) {
                            $created++;
                            $createdIds[] = $product->id;
                        } else {
                            $updated++;
                            if ($existing) {
                                $updatedExisting++;
                            }
                        }
                    } catch (\Throwable $rowException) {
                        if ($rowTransactionStarted) {
                            DB::rollBack();
                        }
                        $skipped++;
                        if ($simpleTemplate && count($rowErrors) < 10) {
                            $rowErrors[] = 'Row ' . ($rowNumber + 1) . ': ' . ($rowException instanceof \InvalidArgumentException ? $rowException->getMessage() : 'could not be imported; check the product details');
                        }
                        Log::warning('Product import row skipped.', [
                            'row' => $rowNumber + 1,
                            'name' => $rowData['name'] ?? null,
                            'error' => $rowException->getMessage(),
                        ]);
                    }
                }
            });
            $this->clearDashboardMetricsCache($request->input('branch_id'));
            if (!empty($createdIds)) {
                Cache::put('product_import_last_' . auth()->id(), [
                    'ids' => array_values(array_unique($createdIds)),
                    'created_at' => now(),
                ], now()->addHours(6));
            }

            Log::info('Product import completed.', [
                'user_id' => auth()->id(),
                'created' => $created,
                'updated' => $updated,
                'updated_existing' => $updatedExisting,
                'skipped' => $skipped,
                'duplicates' => $duplicates,
                'missing_required' => $missingRequired,
                'opening_stock_added' => $openingStockAdded,
            ]);

            $openingStockFormatted = rtrim(rtrim(number_format($openingStockAdded, 2), '0'), '.');
            $summary = "Product import completed. Created: {$created}, Updated: {$updated}, Skipped: {$skipped}, Opening Stock Added: {$openingStockFormatted}.";
            if ($updatedExisting > 0) {
                $summary .= " Updated existing: {$updatedExisting}.";
            }
            if ($duplicates > 0 || $missingRequired > 0) {
                $summary .= " Duplicates skipped: {$duplicates}, Missing required: {$missingRequired}.";
            }

            $redirect = redirect()->route('product-list')->with('success', $summary);
            if (!empty($rowErrors)) {
                $redirect->with('warning', 'Some rows were skipped: ' . implode(' | ', $rowErrors));
            }
            return $redirect;
        } catch (\Throwable $exception) {
            Log::error('Product import failed.', [
                'user_id' => auth()->id(),
                'error' => $exception->getMessage(),
            ]);

            return redirect()->back()->withInput()->with(
                'error',
                'The product import could not be completed. Please confirm the spreadsheet columns and try again.'
            );
        }
    }

    private function generateUniqueSku(?string $providedSku, string $name, ?int $ignoreId = null): string
    {
        $candidate = strtoupper(trim((string) $providedSku));
        if ($candidate !== '' && !$this->skuExists($candidate, $ignoreId)) {
            return $candidate;
        }

        $prefix = strtoupper(Str::of($name)->replaceMatches('/[^A-Za-z0-9]+/', '')->substr(0, 4)->value());
        $prefix = $prefix !== '' ? $prefix : 'PRD';

        do {
            $candidate = $prefix . '-' . now()->format('ymd') . '-' . strtoupper(Str::random(4));
        } while ($this->skuExists($candidate, $ignoreId));

        return $candidate;
    }

    private function skuExists(string $sku, ?int $ignoreId = null): bool
    {
        return Product::query()
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->where('sku', $sku)
            ->exists();
    }
}
