<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Product;
use App\Models\PosSuspendedSale;
use Illuminate\Support\Str;
use App\Models\Customer;
use App\Models\Company;
use App\Models\GuestFolio;
use App\Models\Payment;
use App\Models\Quotation;
use App\Models\Account;
use App\Models\Bank;
use App\Models\Setting;
use App\Services\DeletedInvoiceService;
use App\Models\User;
use App\Traits\HasUniqueReceiptNumber;
use App\Events\NewSaleRegistered; // The Pusher event we created
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Collection;
use App\Support\BranchInventoryService;
use App\Support\CustomerReceivables;
use App\Support\GeoCurrency;
use App\Support\InventoryQuantity;
use App\Support\LedgerService;
use App\Support\PlanAccess;
use App\Support\PriceListUsage;
use App\Support\SalesPaymentModeFilter;
use App\Support\PosSalesAccountFilter;
use App\Support\SchemaColumnCache;
use App\Support\TenantOwnershipScope;
use App\Services\Hotel\HotelFolioService;
use App\Services\CustomerWalletService;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class SaleController extends Controller
{
    use HasUniqueReceiptNumber;

    public function __construct(
        private readonly BranchInventoryService $branchInventory,
        private readonly PriceListUsage $priceListUsage,
        private readonly HotelFolioService $hotelFolioService
    )
    {
    }

    private function hasDatabaseConnection(): bool
    {
        try {
            DB::connection()->getPdo();

            return true;
        } catch (\Throwable $e) {
            Log::error('SaleController database connection failure', [
                'message' => $e->getMessage(),
                'user_id' => auth()->id(),
            ]);

            return false;
        }
    }

    private function hasTableColumn(string $table, string $column): bool
    {
        return app(SchemaColumnCache::class)->hasTable($table) && app(SchemaColumnCache::class)->hasColumn($table, $column);
    }

    private function customerNameColumn(): ?string
    {
        if ($this->hasTableColumn('customers', 'customer_name')) {
            return 'customer_name';
        }

        if ($this->hasTableColumn('customers', 'name')) {
            return 'name';
        }

        return null;
    }

    private function bankLabelColumn(): string
    {
        if ($this->hasTableColumn('banks', 'name')) {
            return 'name';
        }

        if ($this->hasTableColumn('banks', 'account_number')) {
            return 'account_number';
        }

        return 'id';
    }

    private function applyCustomerNameFilter($query, string $term): void
    {
        $customerNameColumn = $this->customerNameColumn();

        $query->where(function ($builder) use ($term, $customerNameColumn) {
            if (app(SchemaColumnCache::class)->hasColumn('sales', 'customer_name')) {
                $builder->where('customer_name', 'like', '%' . $term . '%');
            }

            if ($customerNameColumn) {
                $builder->orWhereHas('customer', function ($customerQuery) use ($term, $customerNameColumn) {
                    $customerQuery->where($customerNameColumn, 'like', '%' . $term . '%');
                });
            }
        });
    }

    private function posSalesPaymentBreakdown(Collection $sales): array
    {
        $summary = [];
        $countedGroups = [];
        $add = static function (string $key, string $label, float $amount) use (&$summary, &$countedGroups): void {
            $amount = round($amount, 2);
            if ($amount <= 0) {
                return;
            }
            $summary[$key] ??= ['label' => $label, 'amount' => 0.0, 'count' => 0];
            $summary[$key]['amount'] += $amount;
            if (!isset($countedGroups[$key])) {
                $summary[$key]['count']++;
                $countedGroups[$key] = true;
            }
        };
        $addChannel = static function (string $channel, array $account, float $amount) use ($add): void {
            if ($channel === 'cash') {
                // Historic sales can refer to multiple cash accounts or have no account ID.
                $add('cash', 'Cash', $amount);

                return;
            }

            $label = match (strtolower($account['name'])) {
                '' => 'Account not recorded',
                'cash' => $account['name'].' (Transfer / POS)',
                default => $account['name'],
            };
            $add(!empty($account['id']) ? 'account:'.$account['id'] : $channel, $label, $amount);
        };

        foreach ($sales as $sale) {
            $countedGroups = [];
            $method = strtolower((string) ($sale->payment_method ?? 'cash'));
            $details = $sale->payment_details;

            if (is_string($details)) {
                $details = json_decode($details, true) ?: [];
            }

            $details = is_array($details) ? $details : [];
            $split = $this->normalizeSplitDetails($details['split'] ?? []);
            $wallet = (float) ($details['wallet_applied'] ?? $details['wallet_requested'] ?? 0);
            $recordedPaid = max(0, (float) ($sale->amount_paid ?? 0), (float) ($sale->paid ?? 0));
            if ($sale->amount_paid === null && $sale->paid === null) {
                $recordedPaid = (float) ($sale->total ?? 0);
            }
            $walletMethod = str_contains($method, 'wallet');
            if ($wallet <= 0 && $walletMethod) {
                $wallet = $recordedPaid > 0
                    ? $recordedPaid
                    : (strtolower((string) ($sale->payment_status ?? '')) === 'paid' ? (float) ($sale->total ?? 0) : 0.0);
            }
            $splitTotal = (float) $split['cash'] + (float) $split['transfer'] + (float) $split['card'];
            $channelAccounts = [
                'cash' => [],
                'transfer' => ['id' => $details['transfer_account_id'] ?? null, 'name' => trim((string) ($details['transfer_account_name'] ?? ''))],
                'card' => ['id' => $details['card_account_id'] ?? null, 'name' => trim((string) ($details['card_account_name'] ?? ''))],
            ];

            if ($splitTotal > 0 && ($method === 'split' || ($details['source'] ?? null) === 'pos')) {
                // POS tender details can be stale or inconsistent (for example, an
                // offline sale may retain its locally entered tender while the saved
                // sale is still unpaid). Only report amounts supported by the saved
                // paid total, with wallet settlement reported separately below.
                $remainingChannelPaid = max(0, $recordedPaid - min($recordedPaid, $wallet));
                foreach (['cash', 'transfer', 'card'] as $key) {
                    $channelAmount = min(max(0, (float) $split[$key]), $remainingChannelPaid);
                    $addChannel($key, $channelAccounts[$key], $channelAmount);
                    $remainingChannelPaid = round(max(0, $remainingChannelPaid - $channelAmount), 2);
                }
            } elseif (in_array($method, ['charge_to_room', 'chargetoroom', 'charge-room'], true)) {
                $add('charge_to_room', 'Charge to Room', (float) ($sale->total ?? 0));
            } else {
                // Sale paid fields include wallet settlement for invoice status.
                // Count only the tender that actually entered a cash/bank channel.
                $amount = max(0, $recordedPaid - min($recordedPaid, $wallet));
                $channel = match (true) {
                    in_array($method, ['transfer', 'bank_transfer', 'bank transfer'], true) => 'transfer',
                    in_array($method, ['card', 'pos', 'credit_card', 'credit card'], true) => 'card',
                    default => 'cash',
                };
                if ($amount > 0) {
                    $addChannel($channel, $channelAccounts[$channel], $amount);
                }
            }

            if ($wallet > 0) {
                $add('wallet', 'Customer Wallet', $wallet);
            }
        }

        return collect($summary)->map(fn ($row) => [
            'label' => $row['label'],
            'amount' => round((float) $row['amount'], 2),
            'count' => (int) $row['count'],
        ])->all();
    }

    private function posChargeToRoomEnabled(): bool
    {
        $company = auth()->user()?->company;
        $industry = strtolower((string) ($company?->industry ?? ''));

        return str_contains($industry, 'hotel') || str_contains($industry, 'hospitality');
    }

    private function posFallbackView(array $activeBranch, string $message)
    {
        session()->flash('error', $message);

        return view('pos.index', array_merge([
            'products' => collect(),
            'customers' => collect(),
            'sales' => collect(),
            'activeBranch' => $activeBranch,
            'bankAccounts' => collect(),
            'depositAccounts' => collect(),
            'cashDepositAccount' => null,
            'priceLists' => collect(),
            'priceListData' => [],
        ], $this->posViewMeta()));
    }

    private function posRouteUrls(): array
    {
        return [
            'posReturnToPosUrl' => Route::has('sales.returnToPos')
                ? route('sales.returnToPos')
                : (Route::has('returnToPos') ? route('returnToPos') : url('/pos')),
            'posSalesLogUrl' => Route::has('pos.sales') ? route('pos.sales') : url('/pos/sales'),
            'posReturnUrl' => Route::has('pos.return.show') ? route('pos.return.show') : url('/pos/return'),
            'posHomeUrl' => Route::has('home') ? route('home') : url('/home'),
            'posChartAccountsUrl' => Route::has('chart-of-accounts') ? route('chart-of-accounts') : url('/settings/chart-of-accounts'),
            'posSaleStoreUrl' => Route::has('sales.store') ? route('sales.store') : url('/sales'),
        ];
    }

    private function posViewMeta(): array
    {
        $defaultAvatar = asset('assets/img/profiles/avatar-07.jpg');
        $expiryAlertMonths = (int) $this->getCompanyScopedSettingValue('expiry_notification_months', '1');
        $allowStaffPriceEdit = (string) $this->getCompanyScopedSettingValue('pos_allow_staff_price_edit', '0') === '1';

        return array_merge($this->posRouteUrls(), [
            'isStarterPos' => PlanAccess::resolveTierForUser(auth()->user()) === 'starter',
            'defaultAvatar' => $defaultAvatar,
            'profileImagePath' => auth()->user()?->avatar_url ?: $defaultAvatar,
            'posExpiryAlertsEnabled' => (string) $this->getCompanyScopedSettingValue('expiry_notification_enabled', '0') === '1',
            'posExpiryAlertMonths' => in_array($expiryAlertMonths, [1, 2, 6], true) ? $expiryAlertMonths : 1,
            'posAllowStaffPriceEdit' => $allowStaffPriceEdit,
            'posCanManagePriceEditSetting' => $this->userIsPosAdmin(),
            'posCanSelectWholesale' => \App\Support\SalesPriceLevelAccess::canSelect(auth()->user(), 'wholesale'),
            'posCanSelectSpecial' => \App\Support\SalesPriceLevelAccess::canSelect(auth()->user(), 'special'),
            'posCanManageSuspense' => true,
        ]);
    }

    private function userIsPosAdmin(): bool
    {
        $user = auth()->user();
        return $user && (
            $user->isSuperAdmin()
            || $user->hasRole('administrator')
        );
    }

    private function userCanEditPosPrices(): bool
    {
        return $this->userIsPosAdmin()
            || (string) $this->getCompanyScopedSettingValue('pos_allow_staff_price_edit', '0') === '1';
    }

    public function updatePosPriceEditSetting(Request $request)
    {
        if (!$this->userIsPosAdmin()) {
            abort(403);
        }

        Setting::updateOrCreate(
            ['key' => $this->companyScopedSettingKey('pos_allow_staff_price_edit')],
            ['value' => $request->boolean('allow_staff_price_edit') ? '1' : '0']
        );

        return back()->with('success', 'POS price edit setting updated.');
    }

    private function resolvePosListPrice(Collection $priceLists, int $priceListId, int $productId, float $quantity, float $retailPrice): ?float
    {
        $priceList = $priceLists->firstWhere('id', $priceListId);
        if (!$priceList) {
            return null;
        }

        $items = $priceList['items'] ?? [];
        $productItems = collect($items[$productId] ?? []);
        if (count($items) > 0 && $productItems->isEmpty()) {
            return null;
        }

        if ($productItems->isNotEmpty()) {
            $match = $productItems
                ->filter(fn ($row) => $quantity >= (float) ($row['min_quantity'] ?? 1))
                ->last();

            if ((float) ($match['price'] ?? 0) > 0) {
                return (float) $match['price'];
            }
        }

        $discountValue = (float) ($priceList['discount_value'] ?? 0);
        if ($discountValue > 0 && $retailPrice > 0) {
            return match ($priceList['discount_type'] ?? null) {
                'fixed' => max(0, $retailPrice - $discountValue),
                'percentage' => max(0, $retailPrice - ($retailPrice * $discountValue / 100)),
                default => null,
            };
        }

        return null;
    }

    private function resolvePosSystemUnitPrice(Product $product, array $itemData, Collection $priceLists): array
    {
        $unitType = strtolower(trim((string) ($itemData['unitType'] ?? 'unit')));
        $requestedUnit = in_array($unitType, ['unit', 'units'], true)
            ? strtolower(trim((string) ($product->base_unit_name ?: $product->stockUnitSymbol())))
            : $unitType;
        if (app(SchemaColumnCache::class)->hasColumn('product_units', 'is_sales_unit')) {
            $activeUnits = $product->productUnits()->where('status', 'active')->get();
            if ($activeUnits->isNotEmpty()) {
                $hasEnabledSalesUnit = $activeUnits->contains(fn ($unit) => (bool) ($unit->is_sales_unit ?? true));
                $baseUnitName = strtolower(trim((string) ($product->base_unit_name ?: $product->stockUnitSymbol())));

                $hasConfiguredCartonUnit = $activeUnits->contains(function ($unit) {
                    $unitName = strtolower(trim((string) ($unit->unit_name ?: $unit->unit_symbol)));
                    $unitSymbol = strtolower(trim((string) ($unit->unit_symbol ?: $unit->unit_name)));

                    return in_array($unitName, ['carton', 'cartons', 'ctn'], true)
                        || in_array($unitSymbol, ['carton', 'cartons', 'ctn'], true);
                });
                $isImplicitStandaloneCarton = in_array($requestedUnit, ['carton', 'cartons', 'ctn'], true)
                    && $product->usesStandaloneCartonStockUnit()
                    && !$hasConfiguredCartonUnit;
                if ($isImplicitStandaloneCarton) {
                    $activeUnits = collect();
                }
                $matchedUnit = $activeUnits->first(function ($unit) use ($requestedUnit) {
                    return strtolower(trim((string) $unit->unit_name)) === $requestedUnit
                        || strtolower(trim((string) $unit->unit_symbol)) === $requestedUnit;
                });
                if (!$matchedUnit && !$isImplicitStandaloneCarton) {
                    throw new \RuntimeException("The {$requestedUnit} unit is not configured for sale for {$product->name}.");
                }
                $isBaseUnitFallback = !$hasEnabledSalesUnit
                    && $matchedUnit
                    && ((bool) ($matchedUnit->is_base_unit ?? false)
                        || in_array(strtolower(trim((string) $matchedUnit->unit_name)), ['', $baseUnitName], true)
                        || in_array(strtolower(trim((string) $matchedUnit->unit_symbol)), ['', $baseUnitName], true))
                    && in_array($requestedUnit, [$baseUnitName, strtolower(trim((string) $matchedUnit->unit_name)), strtolower(trim((string) $matchedUnit->unit_symbol))], true);
                if ($matchedUnit && !($matchedUnit->is_sales_unit ?? true) && !$isBaseUnitFallback) {
                    throw new \RuntimeException("The {$requestedUnit} unit is not enabled for sale for {$product->name}.");
                }
            }
        }
        $unitConversion = $product->resolveUnitConversion($requestedUnit);
        $multiplier = max(1, (float) ($unitConversion['conversion_factor'] ?? 1));
        $priceLevel = strtolower(trim((string) ($itemData['priceLevel'] ?? 'retail')));
        $quantity = max(0.01, (float) ($itemData['qty'] ?? 1));

        $retailPrice = (float) ($product->price ?? $product->retail_price ?? $product->product_price ?? 0);
        $wholesalePrice = (float) ($product->wholesale_price ?? 0);
        $specialPrice = (float) ($product->special_price ?? 0);

        $basePrice = $retailPrice;
        if ($priceLevel === 'list') {
            $listPrice = $this->resolvePosListPrice(
                $priceLists,
                (int) ($itemData['priceListId'] ?? $itemData['price_list_id'] ?? 0),
                (int) $product->id,
                $quantity,
                $retailPrice
            );
            if ($listPrice > 0) {
                $basePrice = $listPrice;
            } else {
                $priceLevel = 'retail';
            }
        } elseif ($priceLevel === 'wholesale') {
            if ($wholesalePrice > 0 || (float) ($unitConversion['wholesale_price'] ?? 0) > 0) {
                $basePrice = $wholesalePrice;
            } else {
                $priceLevel = 'retail';
            }
        } elseif ($priceLevel === 'special') {
            if ($specialPrice > 0) {
                $basePrice = $specialPrice;
            } else {
                $priceLevel = 'retail';
            }
        }

        $unitPrice = match ($priceLevel) {
            'retail' => $unitConversion['selling_price'] ?? null,
            'wholesale' => $unitConversion['wholesale_price'] ?? null,
            default => null,
        };

        $useUnitPrice = (float) $unitPrice > 0
            && !($priceLevel === 'retail' && $multiplier <= 1 && $retailPrice > 0);
        $price = $useUnitPrice ? (float) $unitPrice : $basePrice * $multiplier;

        return [round(max(0, $price), 2), $priceLevel];
    }

    private function decrementSellableStock(Product $product, float $quantity, SaleItem $saleItem, string $invoiceNumber): void
    {
        if ($quantity <= 0) {
            return;
        }

        $updates = [
            'stock' => DB::raw('stock - ' . $quantity),
            'updated_at' => now(),
        ];

        if (app(SchemaColumnCache::class)->hasColumn('products', 'stock_quantity')) {
            $updates['stock_quantity'] = DB::raw('stock_quantity - ' . $quantity);
        }

        $updated = DB::table('products')
            ->where('id', $product->id)
            ->where('stock', '>=', $quantity)
            ->update($updates);

        if ($updated === 0) {
            throw new \RuntimeException("Insufficient stock for {$product->name}. Negative stock is not allowed.");
        }

        // Write inventory_history manually (raw-DB update bypasses the Eloquent observer,
        // so no history entry is created automatically for POS sales).
        if (app(SchemaColumnCache::class)->hasTable('inventory_history')) {
            $activeBranch = $this->getActiveBranchContext();
            $companyId    = $this->tenantCompanyId();
            $row = [
                'product_id' => $product->id,
                'quantity'   => $quantity,
                'type'       => 'out',
                'reference'  => 'Sales',
                'user_id'    => auth()->id(),
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if (app(SchemaColumnCache::class)->hasColumn('inventory_history', 'remarks')) {
                $row['remarks'] = json_encode([
                    'sale_item_id' => $saleItem->id,
                    'sale_id' => $saleItem->sale_id,
                    'invoice_no' => $invoiceNumber,
                ], JSON_THROW_ON_ERROR);
            }
            if (app(SchemaColumnCache::class)->hasColumn('inventory_history', 'company_id') && $companyId > 0) {
                $row['company_id'] = $companyId;
            }
            if (!empty($activeBranch['id']) && app(SchemaColumnCache::class)->hasColumn('inventory_history', 'branch_id')) {
                $row['branch_id'] = $activeBranch['id'];
            }
            if (!empty($activeBranch['name']) && app(SchemaColumnCache::class)->hasColumn('inventory_history', 'branch_name')) {
                $row['branch_name'] = $activeBranch['name'];
            }
            DB::table('inventory_history')->insert($row);
        }
    }

    private function syncGlobalStockFromBranches(Product $product): void
    {
        if (!app(SchemaColumnCache::class)->hasTable('product_branch_stocks')) {
            return;
        }

        $branchStockTotal = (float) $product->branchStocks()->sum('quantity');
        $updates = [
            'stock' => max(0, $branchStockTotal),
            'updated_at' => now(),
        ];
        if (app(SchemaColumnCache::class)->hasColumn('products', 'stock_quantity')) {
            $updates['stock_quantity'] = max(0, $branchStockTotal);
        }

        DB::table('products')->where('id', $product->id)->update($updates);
    }

    private function recordEditedSaleStockMovement(
        Product $product,
        float $quantity,
        string $type,
        Sale $sale,
        int $companyId,
        array $branch
    ): void {
        $schema = app(SchemaColumnCache::class);
        if ($quantity <= 0 || !$schema->hasTable('inventory_history')) {
            return;
        }

        $row = [
            'product_id' => $product->id,
            'quantity' => $quantity,
            'type' => $type,
            'reference' => 'Invoice Edit',
            'user_id' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if ($schema->hasColumn('inventory_history', 'company_id') && $companyId > 0) {
            $row['company_id'] = $companyId;
        }
        if (!empty($branch['id']) && $schema->hasColumn('inventory_history', 'branch_id')) {
            $row['branch_id'] = $branch['id'];
        }
        if (!empty($branch['name']) && $schema->hasColumn('inventory_history', 'branch_name')) {
            $row['branch_name'] = $branch['name'];
        }
        if ($schema->hasColumn('inventory_history', 'remarks')) {
            $row['remarks'] = json_encode([
                'sale_id' => $sale->id,
                'invoice_no' => $sale->invoice_no,
            ], JSON_THROW_ON_ERROR);
        }

        DB::table('inventory_history')->insert($row);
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

        if ($table === 'sales') {
            $user = auth()->user();
            $canViewAllInvoices = $user && (
                $user->hasPermissionTo('sales.invoices.view_all')
                || $user->hasPermissionTo('sales.invoices.view')
            );
            TenantOwnershipScope::apply($query, $table, $companyId, $userId, (bool) $canViewAllInvoices);
        } elseif ($companyId > 0 && app(SchemaColumnCache::class)->hasColumn($table, 'company_id')) {
            $query->where(function ($sub) use ($table, $companyId, $userId) {
                $sub->where("{$table}.company_id", $companyId);

                if ($userId > 0 && app(SchemaColumnCache::class)->hasColumn($table, 'user_id')) {
                    $sub->orWhere(function ($fallback) use ($table, $userId) {
                        $fallback->whereNull("{$table}.company_id")
                            ->where("{$table}.user_id", $userId);
                    });
                }
            });
        } elseif ($userId > 0 && app(SchemaColumnCache::class)->hasColumn($table, 'user_id')) {
            $query->where("{$table}.user_id", $userId);
        }

        $user = auth()->user();
        if ($table === 'sales' && $user && !$user->hasPermissionTo('sales.invoices.view_all')
            && !$user->hasPermissionTo('sales.invoices.view')
            && $user->hasPermissionTo('sales.invoices.view_own')) {
            abort_unless(app(SchemaColumnCache::class)->hasColumn('sales', 'user_id'), 403);
            $query->where('sales.user_id', $user->id);
        }

        return $query;
    }

    private function applyBranchScope($query, string $table)
    {
        if (strtolower(trim((string) session('active_branch_scope', ''))) === 'all') {
            return $query;
        }

        $activeBranch = $this->getActiveBranchContext();
        $branchId = trim((string) ($activeBranch['id'] ?? ''));
        $branchName = trim((string) ($activeBranch['name'] ?? ''));

        if ($branchId === '' && $branchName === '') {
            return $query;
        }

        return $query->where(function ($sub) use ($table, $branchId, $branchName) {
            if ($branchId !== '' && app(SchemaColumnCache::class)->hasColumn($table, 'branch_id')) {
                $sub->where("{$table}.branch_id", $branchId);
                return;
            }
            if ($branchName !== '' && app(SchemaColumnCache::class)->hasColumn($table, 'branch_name')) {
                $sub->where("{$table}.branch_name", $branchName);
            }
        });
    }

    private function findScopedSale(int|string $saleId, array $with = []): ?Sale
    {
        $baseQuery = Sale::query()->with($with);
        $this->applyTenantScope($baseQuery, 'sales');

        $branchQuery = clone $baseQuery;
        $this->applyBranchScope($branchQuery, 'sales');
        $sale = $branchQuery->find($saleId);

        return $sale ?: $baseQuery->find($saleId);
    }

    private function scopedCustomers()
    {
        $query = Customer::withoutGlobalScope('tenant');
        $user = auth()->user();
        if ($user && ($user->hasPermissionTo('customers.customers.view_all') || $user->hasPermissionTo('customers.customers.view'))) {
            TenantOwnershipScope::apply($query, 'customers', $this->tenantCompanyId(), (int) $user->id, true);
        } else {
            $this->applyTenantScope($query, 'customers');
        }
        if (strtolower(trim((string) session('active_branch_scope', ''))) !== 'all') {
            $branch = $this->getActiveBranchContext();
            $branchId = trim((string) ($branch['id'] ?? ''));
            $branchName = trim((string) ($branch['name'] ?? ''));
            $schema = app(SchemaColumnCache::class);
            $hasBranchId = $schema->hasColumn('customers', 'branch_id');
            $hasBranchName = $schema->hasColumn('customers', 'branch_name');

            if (($branchId !== '' || $branchName !== '') && ($hasBranchId || $hasBranchName)) {
                $query->where(function ($scope) use ($branchId, $branchName, $hasBranchId, $hasBranchName) {
                    if ($hasBranchId && $branchId !== '') {
                        $scope->where('customers.branch_id', $branchId);
                    } elseif ($hasBranchName && $branchName !== '') {
                        $scope->where('customers.branch_name', $branchName);
                    }
                    $scope->orWhere(function ($shared) use ($branchName, $hasBranchId, $hasBranchName) {
                        if ($hasBranchId) {
                            $shared->where(fn ($id) => $id->whereNull('customers.branch_id')->orWhere('customers.branch_id', ''));
                        }
                        if ($hasBranchName) {
                            $shared->where(fn ($name) => $name->whereNull('customers.branch_name')
                                ->orWhereIn('customers.branch_name', ['', $branchName]));
                        }
                    });
                });
            }
        }

        if (auth()->user()?->isDemoUser()) {
            $previewCustomerId = (int) session('demo_customer_preview_id', 0);
            if ($previewCustomerId > 0) {
                $query->whereKey($previewCustomerId);
            }
        }

        $customerNameColumn = $this->customerNameColumn() ?: 'id';
        return $query->orderBy($customerNameColumn, 'asc');
    }

    private function scopedProducts()
    {
        $query = Product::query()
            ->with(app(SchemaColumnCache::class)->hasTable('units') ? ['unit', 'baseUnit', 'purchaseUnit'] : [])
            ->orderBy('name', 'asc');
        $this->applyTenantScope($query, 'products');
        $this->applyBranchScope($query, 'products');

        return $query;
    }

    private function scopedPosProducts()
    {
        $query = Product::query()
            ->with(app(SchemaColumnCache::class)->hasTable('units') ? ['unit', 'baseUnit', 'purchaseUnit'] : []);
        $this->applyTenantScope($query, 'products');

        $branch = $this->getActiveBranchContext();
        $hasBranchStocks = app(SchemaColumnCache::class)->hasTable('product_branch_stocks')
            && app(SchemaColumnCache::class)->hasColumn('product_branch_stocks', 'branch_id');

        if (!empty($branch['id']) && $hasBranchStocks) {
            $branchId = (string) $branch['id'];
            $branchName = (string) ($branch['name'] ?? '');
            $query->where(function ($sub) use ($branchId, $branchName) {
                $sub->whereHas('branchStocks', fn ($stocks) => $stocks->where('branch_id', $branchId))
                    ->orWhereDoesntHave('branchStocks');

                if (app(SchemaColumnCache::class)->hasColumn('products', 'branch_id')) {
                    $sub->orWhere('products.branch_id', $branchId);
                }
                if ($branchName !== '' && app(SchemaColumnCache::class)->hasColumn('products', 'branch_name')) {
                    $sub->orWhere('products.branch_name', $branchName);
                }
            });
        } else {
            $this->applyBranchScope($query, 'products');
        }

        return $query;
    }

    private function scopedBanks()
    {
        $query = Bank::query()->orderBy($this->bankLabelColumn());
        $this->applyTenantScope($query, 'banks');
        $this->applyBranchScope($query, 'banks');

        return $query;
    }

    private function scopedDepositAccounts()
    {
        $query = Account::query()
            ->where('type', Account::TYPE_ASSET)
            ->where('is_active', true)
            ->orderBy('name');

        // Account's tenant scope includes both branch and company-wide accounts.
        $this->applyTenantScope($query, 'accounts');

        // Keep the POS deposit dropdown focused on real collection accounts,
        // not operational asset ledgers like inventory or receivables.
        if (app(SchemaColumnCache::class)->hasColumn('accounts', 'sub_type')) {
            $query->where(function ($sub) {
                $sub->whereNull('accounts.sub_type')
                    ->orWhere('accounts.sub_type', '')
                    ->orWhereIn(DB::raw('LOWER(accounts.sub_type)'), [
                        'cash & bank',
                        'cash',
                        'cash account',
                        'bank',
                        'bank account',
                        strtolower(Account::SUBTYPE_CURRENT_ASSET),
                        'other asset',
                    ]);
            });
        }

        if (app(SchemaColumnCache::class)->hasColumn('accounts', 'name')) {
            $query->whereRaw(
                'LOWER(accounts.name) NOT LIKE ? AND LOWER(accounts.name) NOT LIKE ?',
                ['%inventory%', '%receivable%']
            );
        }

        return $query;
    }

    private function scopedBankDepositAccounts()
    {
        $query = $this->scopedDepositAccounts();
        if (app(SchemaColumnCache::class)->hasColumn('accounts', 'sub_type')) {
            $query->where(function ($accounts) {
                $accounts->whereNull('accounts.sub_type')
                    ->orWhereNotIn(DB::raw('LOWER(accounts.sub_type)'), ['cash', 'cash account']);
            });
        }

        return $query->where(function ($accounts) {
            $accounts->whereRaw('LOWER(accounts.name) NOT LIKE ?', ['%cash%'])
                ->orWhereRaw('LOWER(accounts.name) LIKE ?', ['%bank%']);
        });
    }

    private function findScopedBankDepositAccount(?int $accountId): ?Account
    {
        return $accountId ? $this->scopedBankDepositAccounts()->whereKey($accountId)->first() : null;
    }

    private function scopedCashDepositAccount(): ?Account
    {
        $branch = $this->getActiveBranchContext();
        $cashAccounts = $this->scopedDepositAccounts()->get()
            ->filter(fn (Account $account) => $account->cashOrBankType() === 'Cash'
                && $account->matchesAccountingBranch($branch['id'] ?? '', $branch['name'] ?? ''))
            ->sortBy(fn (Account $account) => $account->isCompanyWide() ? 1 : 0);

        return $cashAccounts->first(fn (Account $account) => in_array(
            strtolower(trim((string) $account->sub_type)), ['cash', 'cash account'], true
        )) ?? $cashAccounts->first();
    }

    private function clearDashboardMetricsCache(?string $branchId = null): void
    {
        $companyId = $this->tenantCompanyId();
        if ($companyId <= 0) {
            return;
        }

        Cache::forget('metrics_co_' . $companyId);
        Cache::forget('metrics_co_' . $companyId . '_global');

        $activeBranchId = $branchId ?: ($this->getActiveBranchContext()['id'] ?? null);
        if ($activeBranchId) {
            Cache::forget('metrics_co_' . $companyId . '_branch_' . $activeBranchId);
        }
    }

    private function companyScopedSettingKey(string $baseKey): string
    {
        $companyId = $this->tenantCompanyId();

        return $companyId > 0 ? "{$baseKey}_company_{$companyId}" : $baseKey;
    }

    private function getCompanyScopedSettingValue(string $baseKey, mixed $default = null): mixed
    {
        $value = Setting::where('key', $this->companyScopedSettingKey($baseKey))->value('value');

        if ($value !== null) {
            return $value;
        }

        return Setting::where('key', $baseKey)->value('value') ?? $default;
    }

    private function getAvailableBranches(): array
    {
        $raw = Setting::where('key', $this->companyScopedSettingKey('branches_json'))->value('value');
        $decoded = json_decode((string) $raw, true);

        return collect(is_array($decoded) ? $decoded : [])
            ->filter(fn ($branch) => !empty($branch['id']) && !empty($branch['name']))
            ->values()
            ->all();
    }

    public function index(Request $request)
    {
        // 1. Start the query with relationships
        $query = Sale::with(['customer', 'user']);
        $activeBranch = $this->getActiveBranchContext();
        $this->applyTenantScope($query, 'sales');
        $this->applyBranchScope($query, 'sales');
        $salesDateColumn = app(SchemaColumnCache::class)->hasColumn('sales', 'order_date') ? 'order_date' : 'created_at';

        // 2. Apply Filters
        if ($request->invoice_no) {
            $query->where('invoice_no', 'like', '%' . $request->invoice_no . '%');
        }
        if ($request->customer_name) {
            $this->applyCustomerNameFilter($query, (string) $request->customer_name);
        }
        if ($request->sale_date) {
            $query->whereDate($salesDateColumn, $request->sale_date);
        }
        if ($request->filled('date_from')) {
            $query->whereDate($salesDateColumn, '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate($salesDateColumn, '<=', $request->date_to);
        }

        // 3. Calculate Stats before pagination
        $totalRevenue = $query->sum('total');
        $totalSalesCount = $query->count();

        // 4. Paginate
        $sales = $query->orderByDesc($salesDateColumn)->orderByDesc('created_at')->paginate(\App\Support\PageSize::resolve())->withQueryString();

        return view('Sales.index', compact('sales', 'totalRevenue', 'totalSalesCount', 'activeBranch'));
    }

    public function report(Request $request)
    {
        $baseStockExpression = app(SchemaColumnCache::class)->hasColumn('products', 'stock')
            ? 'COALESCE(products.stock, 0)'
            : (app(SchemaColumnCache::class)->hasColumn('products', 'stock_quantity') ? 'COALESCE(products.stock_quantity, 0)' : '0');
        $priceExpression = app(SchemaColumnCache::class)->hasColumn('products', 'product_price')
            ? 'COALESCE(products.product_price, 0)'
            : (app(SchemaColumnCache::class)->hasColumn('products', 'price') ? 'COALESCE(products.price, 0)' : '0');

        $branchOptions = collect($this->getAvailableBranches())
            ->mapWithKeys(fn ($branch) => [(string) $branch['id'] => (string) $branch['name']])
            ->all();
        $activeBranch = $this->getActiveBranchContext();
        $selectedBranchId = trim((string) ($request->branch_id ?: ($activeBranch['id'] ?? '')));
        $selectedBranchName = $selectedBranchId !== ''
            ? (string) ($branchOptions[$selectedBranchId] ?? ($activeBranch['name'] ?? ''))
            : trim((string) ($activeBranch['name'] ?? ''));

        $staffOptions = [];
        if (app(SchemaColumnCache::class)->hasTable('users')) {
            $staffQuery = User::query()->select(['id', 'name', 'email']);
            $this->applyTenantScope($staffQuery, 'users');
            $staffOptions = $staffQuery->orderBy('name')->get()
                ->mapWithKeys(function ($user) {
                    $label = trim((string) ($user->name ?? ''));
                    $label = $label !== '' ? $label : (string) ($user->email ?? ('User #' . $user->id));
                    if (!empty($user->email) && $label !== $user->email) {
                        $label .= ' (' . $user->email . ')';
                    }
                    return [(string) $user->id => $label];
                })
                ->all();
        }

        $salesAgg = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->join('products as sale_products', 'sale_items.product_id', '=', 'sale_products.id')
            ->selectRaw("
                sale_items.product_id,
                COALESCE(SUM(" . InventoryQuantity::saleStockUnitsExpression('sale_items', 'sale_products') . "), 0) as total_sold_qty,
                COALESCE(SUM(
                    CASE
                        WHEN sale_items.total_price IS NOT NULL THEN sale_items.total_price
                        WHEN sale_items.subtotal IS NOT NULL THEN sale_items.subtotal
                        ELSE " . InventoryQuantity::saleItemQuantityColumn('sale_items') . " * COALESCE(sale_items.unit_price, 0)
                    END
                ), 0) as total_sold_amount
            ")
            ->groupBy('sale_items.product_id');
        $this->applyTenantScope($salesAgg, 'sales');

        if ($selectedBranchId !== '' || $selectedBranchName !== '') {
            $salesAgg->where(function ($builder) use ($selectedBranchId, $selectedBranchName) {
                $matched = false;

                if ($selectedBranchId !== '' && app(SchemaColumnCache::class)->hasColumn('sales', 'branch_id')) {
                    $builder->where('sales.branch_id', $selectedBranchId);
                    $matched = true;
                }

                if ($selectedBranchName !== '' && app(SchemaColumnCache::class)->hasColumn('sales', 'branch_name')) {
                    $method = $matched ? 'orWhere' : 'where';
                    $builder->{$method}('sales.branch_name', $selectedBranchName);
                }
            });
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
        } else {
            $search = '';
        }

        if ($request->filled('date_from') && app(SchemaColumnCache::class)->hasColumn('sales', 'created_at')) {
            $salesAgg->whereDate('sales.created_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to') && app(SchemaColumnCache::class)->hasColumn('sales', 'created_at')) {
            $salesAgg->whereDate('sales.created_at', '<=', $request->date_to);
        }

        if ($request->filled('staff_id') && app(SchemaColumnCache::class)->hasColumn('sales', 'user_id')) {
            $salesAgg->where('sales.user_id', (int) $request->staff_id);
        }

        if ($request->filled('payment_status') && app(SchemaColumnCache::class)->hasColumn('sales', 'payment_status')) {
            $salesAgg->where('sales.payment_status', (string) $request->payment_status);
        }

        $branchStockValueExpression = $baseStockExpression;
        $branchStockSelect = "CASE WHEN {$branchStockValueExpression} < 0 THEN 0 ELSE {$branchStockValueExpression} END as instock_qty";

        $query = Product::query()
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id');

        if (app(SchemaColumnCache::class)->hasTable('product_branch_stocks') && ($selectedBranchId !== '' || $selectedBranchName !== '')) {
            $branchStockSub = DB::table('product_branch_stocks')
                ->selectRaw('product_id, MAX(COALESCE(quantity, 0)) as branch_quantity')
                ->groupBy('product_id');

            if ($selectedBranchId !== '' && app(SchemaColumnCache::class)->hasColumn('product_branch_stocks', 'branch_id')) {
                $branchStockSub->where('branch_id', $selectedBranchId);
            } elseif ($selectedBranchName !== '' && app(SchemaColumnCache::class)->hasColumn('product_branch_stocks', 'branch_name')) {
                $branchStockSub->where('branch_name', $selectedBranchName);
            }

            $query->leftJoinSub($branchStockSub, 'branch_stock', function ($join) {
                $join->on('branch_stock.product_id', '=', 'products.id');
            });

            $branchStockValueExpression = "COALESCE(branch_stock.branch_quantity, {$baseStockExpression}, 0)";
            $branchStockSelect = "CASE WHEN {$branchStockValueExpression} < 0 THEN 0 ELSE {$branchStockValueExpression} END as instock_qty";
        }

        $query->leftJoinSub($salesAgg, 'sales_report', function ($join) {
                $join->on('products.id', '=', 'sales_report.product_id');
            })
            ->selectRaw("
                products.id,
                products.name as product_name,
                products.sku,
                categories.name as category_name,
                {$priceExpression} as product_price,
                {$branchStockSelect},
                COALESCE(sales_report.total_sold_qty, 0) as total_sold_qty,
                COALESCE(sales_report.total_sold_amount, 0) as total_sold_amount
            ");
        $this->applyTenantScope($query, 'products');

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder->where('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "%{$search}%")
                    ->orWhere('categories.name', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category_id')) {
            $query->where('products.category_id', $request->integer('category_id'));
        }

        $reports = $query
            // Keep report rows stable by product creation order so new items append at the end.
            ->orderBy('products.id')
            ->paginate(\App\Support\PageSize::resolve())->withQueryString();

        return view('pos.reports', compact('reports', 'branchOptions', 'staffOptions'));
    }

    public function posSales(Request $request)
    {
        $filters = $request->validate(['invoice_no' => ['nullable', 'string', 'max:100']]);
        $reportingPeriod = \App\Support\ReportingPeriod::fromRequest($request, 'all');
        $reportRelations = ['customer', 'user', 'items'];
        if (app(SchemaColumnCache::class)->hasTable('payments') && app(SchemaColumnCache::class)->hasTable('accounts')
            && (app(SchemaColumnCache::class)->hasColumn('payments', 'payment_account_id') || app(SchemaColumnCache::class)->hasColumn('payments', 'account_id'))) {
            $reportRelations[] = 'payments.account';
        }
        $query = Sale::with($reportRelations)->select('sales.*')->selectRaw(\App\Support\SalesReportingDate::expression().' as reporting_sale_date');
        $activeBranch = $this->getActiveBranchContext();
        $this->applyTenantScope($query, 'sales');
        $this->applyBranchScope($query, 'sales');
        $salesDateColumn = 'reporting_sale_date';
        $branchOptions = collect($this->getAvailableBranches())
            ->mapWithKeys(fn ($branch) => [(string) $branch['id'] => (string) $branch['name']])
            ->all();
        $paymentAccountOptions = app(SchemaColumnCache::class)->hasTable('accounts')
            ? $this->scopedBankDepositAccounts()->get(['accounts.id', 'accounts.name'])
            : collect();
        $selectedPaymentAccount = null;
        $paymentMode = (string) $request->input('payment_method', '');
        if (str_starts_with($paymentMode, 'account:')) {
            $accountId = substr($paymentMode, strlen('account:'));
            abort_unless(ctype_digit($accountId), 422, 'Select a valid payment account.');
            $selectedPaymentAccount = $paymentAccountOptions->firstWhere('id', (int) $accountId);
            abort_unless($selectedPaymentAccount, 422, 'The selected payment account is unavailable for this business and branch.');
            if (app(SchemaColumnCache::class)->hasTable('payments')) {
                $query->with('payments');
            }
        }
        $staffOptions = [];

        if (app(SchemaColumnCache::class)->hasTable('users')) {
            $staffQuery = User::query()->select(['id', 'name', 'email']);
            $this->applyTenantScope($staffQuery, 'users');
            $staffOptions = $staffQuery->orderBy('name')->get()
                ->mapWithKeys(function ($user) {
                    $label = trim((string) ($user->name ?? ''));
                    $label = $label !== '' ? $label : (string) ($user->email ?? ('User #' . $user->id));

                    return [(string) $user->id => $label];
                })
                ->all();
        }

        $this->applyPosSalesSource($query);

        $reference = ltrim(trim((string) ($filters['invoice_no'] ?? '')), '# ');
        if ($reference !== '') {
            $hasReceiptNo = app(SchemaColumnCache::class)->hasColumn('sales', 'receipt_no');
            $query->where(function ($search) use ($reference, $hasReceiptNo) {
                $search->whereRaw('LOWER(sales.invoice_no) LIKE ?', ['%'.mb_strtolower($reference).'%']);
                if ($hasReceiptNo) {
                    $search->orWhereRaw('LOWER(sales.receipt_no) LIKE ?', ['%'.mb_strtolower($reference).'%']);
                }
                if (ctype_digit($reference)) {
                    $search->orWhere('sales.id', $reference);
                }
            });
        }
        if ($request->customer_name) {
            $this->applyCustomerNameFilter($query, (string) $request->customer_name);
        }
        if ($request->filled('branch_id') && app(SchemaColumnCache::class)->hasColumn('sales', 'branch_id')) {
            $query->where('branch_id', (string) $request->branch_id);
        }
        if ($request->filled('user_id') && app(SchemaColumnCache::class)->hasColumn('sales', 'user_id')) {
            $query->where('user_id', (int) $request->user_id);
        }
        if ($request->filled('payment_status')) {
            $query->where('payment_status', strtolower((string) $request->payment_status));
        }
        if ($selectedPaymentAccount) {
            PosSalesAccountFilter::apply($query, (int) $selectedPaymentAccount->id);
        } elseif ($request->filled('payment_method')) {
            SalesPaymentModeFilter::apply($query, (string) $request->payment_method);
        }
        $reportingPeriod->apply($query, \App\Support\SalesReportingDate::expression(), 'sales.created_at');

        if ($request->get('export') === 'xlsx') {
            $exportSales = (clone $query)->orderByDesc($salesDateColumn)->orderByDesc('created_at')->get();

            return Excel::download(new class($exportSales, $salesDateColumn, $selectedPaymentAccount?->id) implements FromCollection, WithHeadings {
                public function __construct(
                    private readonly \Illuminate\Support\Collection $sales,
                    private readonly string $salesDateColumn,
                    private readonly ?int $paymentAccountId
                ) {
                }

                public function collection(): \Illuminate\Support\Collection
                {
                    return $this->sales->map(function ($sale) {
                        $saleDate = $sale->{$this->salesDateColumn} ?? $sale->created_at;
                        $formattedDate = $saleDate instanceof Carbon
                            ? $saleDate->format('Y-m-d H:i:s')
                            : (string) $saleDate;

                        $row = [
                            'sale_date' => $formattedDate,
                            'invoice_no' => (string) ($sale->invoice_no ?? ''),
                            'customer' => (string) ($sale->customer_name ?? optional($sale->customer)->customer_name ?? optional($sale->customer)->name ?? 'Customer'),
                            'items_count' => (int) ($sale->items?->count() ?? 0),
                            'quantity' => (float) ($sale->items?->sum('qty') ?? 0),
                            'total_amount' => (float) ($sale->total ?? 0),
                            'amount_paid' => (float) ($sale->amount_paid ?? $sale->paid ?? 0),
                            'payment_method' => $sale->payment_report_label,
                            'payment_status' => strtoupper((string) ($sale->payment_status ?? '')),
                        ];
                        if ($this->paymentAccountId) {
                            $row['selected_account_amount'] = PosSalesAccountFilter::amount($sale, $this->paymentAccountId);
                        }
                        return $row;
                    });
                }

                public function headings(): array
                {
                    return array_merge([
                        'Sale Date',
                        'Invoice No',
                        'Customer',
                        'Items Count',
                        'Quantity',
                        'Total Amount',
                        'Amount Paid',
                        'Payment Method',
                        'Payment Status',
                    ], $this->paymentAccountId ? ['Paid Into Selected Account'] : []);
                }
            }, 'pos-sales-' . now()->format('Y-m-d-His') . '.xlsx');
        }

        if ($selectedPaymentAccount) {
            $filteredSalesForTotals = (clone $query)
                ->setEagerLoads([])
                ->get(['id', 'total', 'paid', 'amount_paid', 'payment_method', 'payment_status', 'payment_details']);
            if (app(SchemaColumnCache::class)->hasTable('payments')) {
                $filteredSalesForTotals->load('payments');
            }
        } else {
            $filteredSalesForTotals = (clone $query)
                ->reorder()
                ->toBase()
                ->get([
                    'sales.total',
                    'sales.paid',
                    'sales.amount_paid',
                    'sales.payment_method',
                    'sales.payment_status',
                    'sales.payment_details',
                ]);
        }
        $selectedAccountTotal = $selectedPaymentAccount
            ? round((float) $filteredSalesForTotals->sum(fn ($sale) => PosSalesAccountFilter::amount($sale, (int) $selectedPaymentAccount->id)), 2)
            : null;
        $totalRevenue = $filteredSalesForTotals->sum(fn ($sale) => (float) ($sale->total ?? 0));
        $totalAmountPaid = $filteredSalesForTotals->sum(fn ($sale) => (float) ($sale->amount_paid ?? $sale->paid ?? 0));
        $totalBalance = max(0, $totalRevenue - $totalAmountPaid);
        $totalSalesCount = $filteredSalesForTotals->count();
        $paymentBreakdown = $this->posSalesPaymentBreakdown($filteredSalesForTotals);
        $showChargeToRoomSummary = $this->posChargeToRoomEnabled()
            || (float) ($paymentBreakdown['charge_to_room']['amount'] ?? 0) > 0
            || $request->input('payment_method') === 'charge_to_room';
        $paymentStatusSummary = $filteredSalesForTotals
            ->groupBy(fn ($sale) => strtolower((string) ($sale->payment_status ?? 'unpaid')))
            ->map(fn ($rows, $status) => [
                'label' => ucfirst($status ?: 'unpaid'),
                'count' => $rows->count(),
                'amount' => $rows->sum(fn ($sale) => (float) ($sale->total ?? 0)),
            ])
            ->sortKeys()
            ->all();
        $sales = $query->orderByDesc($salesDateColumn)->orderByDesc('created_at')->paginate(\App\Support\PageSize::resolve())->withQueryString();

        return view('pos.sales', compact(
            'reportingPeriod',
            'sales',
            'totalRevenue',
            'totalAmountPaid',
            'totalBalance',
            'totalSalesCount',
            'activeBranch',
            'branchOptions',
            'staffOptions',
            'paymentAccountOptions',
            'selectedPaymentAccount',
            'selectedAccountTotal',
            'paymentBreakdown',
            'showChargeToRoomSummary',
            'paymentStatusSummary'
        ));
    }

    private function applyPosSalesSource($query): void
    {
        $schema = app(SchemaColumnCache::class);
        $hasTerminal = $schema->hasColumn('sales', 'terminal_id');
        $hasDetails = $schema->hasColumn('sales', 'payment_details');
        if (!$hasTerminal && !$hasDetails) {
            return;
        }

        $query->where(function ($source) use ($hasTerminal, $hasDetails) {
            if ($hasTerminal) {
                $source->whereNotNull('sales.terminal_id');
            }
            if ($hasDetails) {
                $source->orWhere('sales.payment_details->source', 'pos');
            }
        });
    }

    private function visibleSaleDocument(int|string $id, array $relations): Sale
    {
        $query = Sale::with(array_filter($relations, fn ($relation) => ! str_starts_with($relation, 'items.')));
        $this->applyTenantScope($query, 'sales');
        $user = auth()->user();
        if ($user && !$user->isSuperAdmin() && $user->hasPermissionTo('sales.pos.view')
            && !$user->hasPermissionTo('sales.invoices.view')
            && !$user->hasPermissionTo('sales.invoices.view_all')
            && !$user->hasPermissionTo('sales.invoices.view_own')) {
            $this->applyPosSalesSource($query);
            $this->applyBranchScope($query, 'sales');
        }

        return $query->findOrFail($id)->loadDocumentItems();
    }


public function customerDetails($id = null)
{
    // 1. Safety Check: If no ID, go back to list
    if (!$id) {
        return redirect()->route('customers.index')->with('error', 'Please select a customer.');
    }

    // 2. Fetch the Customer
    $customer = \App\Models\Customer::findOrFail($id);
    
    // 3. Fetch the Invoices (This was missing!)
    // Assuming your relationship is defined, or query directly:
    $invoices = \App\Models\Invoice::where('customer_id', $id)
                                   ->orderBy('created_at', 'desc')
                                   ->get();

    // 4. Prepare the Statistics for the invoices-card component
    $invoicescards = [
        'total_amount'   => $invoices->sum('total_amount'),
        'paid_amount'    => $invoices->sum('paid_amount'),
        'balance_amount' => $invoices->sum('balance'),
        'overdue_amount' => $invoices->where('status', 'overdue')->sum('balance'),
    ];

    // 5. Return View with all defined variables
    return view('Customers.customer-details', compact('customer', 'invoices', 'invoicescards'));
}


    public function showPos()
    {
        abort_if($this->tenantCompanyId() <= 0, 403, 'No business workspace is active.');
        $activeBranch = $this->getActiveBranchContext();
        if (!$this->hasDatabaseConnection()) {
            return $this->posFallbackView(
                $activeBranch,
                'POS is temporarily unavailable because the database connection failed.'
            );
        }

        try {
            $products = collect();
            $schema = app(\App\Support\SchemaColumnCache::class);
            if ($schema->hasTable('products')) {
                $this->branchInventory->backfillMissingBranchStocks($activeBranch, $this->tenantCompanyId());

                $hasCategories = $schema->hasTable('categories') && $schema->hasColumn('products', 'category_id');
                $hasBranchStocksBranchId = $schema->hasColumn('product_branch_stocks', 'branch_id');
                $productsQuery = Product::query();
                if ($hasCategories) {
                    $productsQuery->with('category');
                }
                if ($schema->hasTable('product_barcodes')) {
                    $productsQuery->with('barcodes');
                }
                if ($schema->hasTable('product_units')) {
                    $productsQuery->with('activeProductUnits');
                }
                if ($schema->hasTable('units')) {
                    $productsQuery->with(['unit', 'baseUnit', 'purchaseUnit']);
                }

                $salesRankingQuery = $this->posProductShelfRankingQuery($activeBranch);
                if ($salesRankingQuery) {
                    $productsQuery
                        ->select('products.*')
                        ->leftJoinSub($salesRankingQuery, 'pos_sales_rank', function ($join) {
                            $join->on('pos_sales_rank.product_id', '=', 'products.id');
                        })
                        ->selectRaw('COALESCE(pos_sales_rank.sold_rank_qty, 0) as pos_sold_rank_qty')
                        ->selectRaw('pos_sales_rank.last_sold_at as pos_last_sold_at');
                }

                $orderColumn = $schema->hasColumn('products', 'name')
                    ? 'name'
                    : ($schema->hasColumn('products', 'id') ? 'id' : null);
                if ($salesRankingQuery) {
                    $productsQuery
                        ->orderByRaw('CASE WHEN pos_sales_rank.last_sold_at IS NULL THEN 1 ELSE 0 END ASC')
                        ->orderByDesc('pos_sales_rank.last_sold_at')
                        ->orderByDesc('pos_sales_rank.sold_rank_qty');
                }
                if ($orderColumn) {
                    $productsQuery->orderBy('products.' . $orderColumn, 'asc');
                }

                $this->applyTenantScope($productsQuery, 'products');
                if (!empty($activeBranch['id']) && $hasBranchStocksBranchId) {
                    $branchId = (string) $activeBranch['id'];
                    $branchName = (string) ($activeBranch['name'] ?? '');
                    $productsQuery->where(function ($q) use ($branchId, $branchName, $schema) {
                        $q->whereHas('branchStocks', fn ($sub) => $sub->where('branch_id', $branchId));
                        $q->orWhereDoesntHave('branchStocks');
                        if ($schema->hasColumn('products', 'branch_id')) {
                            $q->orWhere('products.branch_id', $branchId);
                        }
                        if ($branchName !== '' && $schema->hasColumn('products', 'branch_name')) {
                            $q->orWhere('products.branch_name', $branchName);
                        }
                    });
                } else {
                    $this->applyBranchScope($productsQuery, 'products');
                }

                if ($hasBranchStocksBranchId && !empty($activeBranch['id'])) {
                    $productsQuery->with(['branchStocks' => function ($query) use ($activeBranch) {
                        $query->where('branch_id', $activeBranch['id']);
                    }]);
                }

                $products = $productsQuery
                    ->get()
                    ->map(function ($product) use ($activeBranch) {
                        $availableStock = $this->branchInventory->getAvailableStock($product, $activeBranch);
                        $product->setAttribute('available_stock', $availableStock);
                        $product->setAttribute('pos_sold_rank_qty', (float) ($product->pos_sold_rank_qty ?? 0));

                        return $product;
                    })
                    ->sort(function ($left, $right) {
                        $leftInStock = (float) ($left->available_stock ?? 0) > 0 ? 1 : 0;
                        $rightInStock = (float) ($right->available_stock ?? 0) > 0 ? 1 : 0;
                        if ($leftInStock !== $rightInStock) {
                            return $rightInStock <=> $leftInStock;
                        }

                        $leftLastSold = strtotime((string) ($left->pos_last_sold_at ?? '')) ?: 0;
                        $rightLastSold = strtotime((string) ($right->pos_last_sold_at ?? '')) ?: 0;
                        if ($leftLastSold !== $rightLastSold) {
                            return $rightLastSold <=> $leftLastSold;
                        }

                        $leftSoldQty = (float) ($left->pos_sold_rank_qty ?? 0);
                        $rightSoldQty = (float) ($right->pos_sold_rank_qty ?? 0);
                        if ($leftSoldQty !== $rightSoldQty) {
                            return $rightSoldQty <=> $leftSoldQty;
                        }

                        return strnatcasecmp((string) ($left->name ?? ''), (string) ($right->name ?? ''));
                    })
                    ->values();

                // Attach earliest upcoming expiry date per product (from product_lots)
                if ($schema->hasTable('product_lots')) {
                    $companyId = $this->tenantCompanyId();
                    $expiryByProduct = \App\Models\ProductLot::query()
                        ->where('company_id', $companyId)
                        ->whereNotNull('expiry_date')
                        ->where('quantity_available', '>', 0)
                        ->orderBy('expiry_date', 'asc')
                        ->get(['product_id', 'expiry_date'])
                        ->groupBy('product_id')
                        ->map(fn ($lots) => $lots->first()->expiry_date?->toDateString());

                    $products = $products->map(function ($product) use ($expiryByProduct) {
                        $fallbackExpiry = $product->expiry_date instanceof Carbon
                            ? $product->expiry_date->toDateString()
                            : (!empty($product->expiry_date) ? (string) $product->expiry_date : null);
                        $product->setAttribute('earliest_expiry', $expiryByProduct->get($product->id) ?? $fallbackExpiry);
                        return $product;
                    });
                } else {
                    $products = $products->map(function ($product) {
                        $fallbackExpiry = $product->expiry_date instanceof Carbon
                            ? $product->expiry_date->toDateString()
                            : (!empty($product->expiry_date) ? (string) $product->expiry_date : null);
                        $product->setAttribute('earliest_expiry', $fallbackExpiry);
                        return $product;
                    });
                }
            }

            $customers = collect();
            if ($schema->hasTable('customers')) {
                $customers = $this->scopedCustomers()->get();
                $walletBalances = collect();
                if ($schema->hasTable('customer_wallet_transactions') && $customers->isNotEmpty()) {
                    $walletBalances = DB::table('customer_wallet_transactions')
                        ->where('company_id', $this->tenantCompanyId())
                        ->whereIn('customer_id', $customers->pluck('id'))
                        ->where('status', 'Posted')
                        ->selectRaw("customer_id, COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount ELSE -amount END), 0) AS balance")
                        ->groupBy('customer_id')
                        ->pluck('balance', 'customer_id');
                }
                $customers->each(fn ($customer) => $customer->setAttribute(
                    'available_wallet_balance',
                    round((float) ($walletBalances[$customer->id] ?? 0), 2)
                ));
            }

            $sales = $schema->hasTable('sales')
                ? Sale::with('customer')
                    ->tap(fn ($query) => $this->applyTenantScope($query, 'sales'))
                    ->tap(fn ($query) => $this->applyBranchScope($query, 'sales'))
                    ->latest()
                    ->take(10)
                    ->get()
                : collect();

            $bankAccounts = $schema->hasTable('banks')
                ? $this->scopedBanks()->get()
                : collect();

            // Active Asset accounts from Chart of Accounts — used as deposit/collection accounts
            // These drive journal entries (Moniepoint, First Bank, Petty Cash, etc.)
            $depositAccounts = $schema->hasTable('accounts')
                ? $this->scopedBankDepositAccounts()->get()
                : collect();
            $cashDepositAccount = $schema->hasTable('accounts')
                ? $this->scopedCashDepositAccount()
                : null;

            $priceLists = $this->priceListUsage->activeForCurrentContext($this->tenantCompanyId());
            $priceListData = $this->priceListUsage->toFrontend($priceLists);

            return view('pos.index', array_merge(
                compact('products', 'customers', 'sales', 'activeBranch', 'bankAccounts', 'depositAccounts', 'cashDepositAccount', 'priceLists', 'priceListData'),
                $this->posViewMeta()
            ));
        } catch (\Throwable $e) {
            Log::error('POS page failed', [
                'error' => $e->getMessage(),
                'user_id' => auth()->id(),
            ]);

            return $this->posFallbackView(
                $activeBranch,
                'POS page hit a compatibility error and has been recovered with a safe fallback.'
            );
        }
    }

    public function showSale($id)
    {
        $sale = $this->visibleSaleDocument($id, ['customer', 'items.product', 'user']);
        $activeBranch = $this->getActiveBranchContext();
        $bankAccounts = app(SchemaColumnCache::class)->hasTable('banks')
            ? $this->scopedBanks()->get()
            : collect();

        return view('Sales.show', compact('sale', 'activeBranch', 'bankAccounts'));
    }

    public function destroy($id, DeletedInvoiceService $deletedInvoices)
    {
        $sale = $this->findScopedSale($id);
        if (!$sale) {
            return redirect()->route('pos.sales')->with('error', 'Sale record not found.');
        }

        $sale = $deletedInvoices->delete($sale, pos: true);
        $this->clearDashboardMetricsCache($sale->branch_id);

        $message = $sale->deletion_snapshot['stock'] === null
            ? 'Sale moved to Deleted Invoices. The original stock movements need review.'
            : 'Sale moved to Deleted Invoices and its verified stock was returned.';

        return redirect()->route('pos.sales')->with('success', $message);
    }

public function listPosSuspendedSales(Request $request)
{
    $this->authorizePosSaleAccess();
    $token = (string) ($request->validate(['claim_token' => 'nullable|uuid'])['claim_token'] ?? '');

    $sales = $this->posSuspenseWorkspaceQuery()
        ->latest()
        ->get()
        ->map(function (PosSuspendedSale $sale) use ($token) {
            $claimExpired = !$sale->claimed_at || $sale->claimed_at->lt(now()->subMinutes(15));

            return [
                'id' => $sale->id,
                'customer_name' => $sale->customer_name,
                'item_count' => $sale->item_count,
                'total' => (float) $sale->total,
                'created_at' => $sale->created_at?->toIso8601String(),
                'created_by' => $sale->created_by ? 'Cashier #' . $sale->created_by : 'POS cashier',
                'locked' => filled($sale->claim_token) && !$claimExpired,
                'locked_by_this_terminal' => filled($sale->claim_token)
                    && $sale->claim_token === $token
                    && (int) $sale->claimed_by === (int) auth()->id(),
                'claimed_by' => filled($sale->claim_token) && !$claimExpired
                    ? ((int) $sale->claimed_by === (int) auth()->id() ? 'This POS terminal' : 'Another POS terminal')
                    : null,
            ];
        });

    return response()->json(['sales' => $sales]);
}

public function storePosSuspendedSale(Request $request)
{
    $this->authorizePosSaleAccess();

    $validator = Validator::make($request->all(), [
        'id' => 'nullable|integer',
        'claim_token' => 'required|uuid',
        'customer_id' => 'nullable|integer',
        'customer_name' => 'nullable|string|max:255',
        'items' => 'required|array|min:1|max:100',
        'items.*.id' => 'required|integer',
        'items.*.name' => 'required|string|max:255',
        'items.*.qty' => 'required|numeric|min:0.01|decimal:0,2',
        'items.*.price' => 'required|numeric|min:0',
        'items.*.unitType' => 'nullable|string|max:50',
        'items.*.unitLabel' => 'nullable|string|max:100',
        'items.*.unitMultiplier' => 'nullable|numeric|gt:0|max:100000',
        'items.*.stockUnits' => 'nullable|numeric|gte:0',
        'items.*.stockAvailable' => 'nullable|numeric|gte:0',
        'items.*.baseUnit' => 'nullable|string|max:100',
        'items.*.priceLevel' => 'nullable|string|max:40',
        'items.*.priceLevelLabel' => 'nullable|string|max:100',
        'items.*.priceListId' => 'nullable|string|max:100',
        'items.*.discountType' => 'nullable|in:percent,fixed',
        'items.*.discountValue' => 'nullable|numeric|gte:0',
        'items.*.discount' => 'nullable|numeric|gte:0',
        'items.*.tax' => 'nullable|numeric|gte:0|lte:100',
        'invoice_discount_type' => 'nullable|in:percent,fixed',
        'invoice_discount_value' => 'nullable|numeric|min:0',
    ]);

    $validator->after(function ($validator) use ($request) {
        $customerId = (int) ($request->input('customer_id') ?? 0);
        if ($customerId > 0 && !$this->scopedCustomers()->whereKey($customerId)->exists()) {
            $validator->errors()->add('customer_id', 'The selected customer does not belong to this tenant/branch.');
        }

        $productIds = collect($request->input('items', []))
            ->pluck('id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $scopedProductIds = $this->scopedPosProducts()
            ->whereIn('id', $productIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($productIds->contains(fn ($id) => !in_array((int) $id, $scopedProductIds, true))) {
            $validator->errors()->add('items', 'One or more selected products do not belong to this tenant/branch.');
        }

        foreach ($request->input('items', []) as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            $discountType = $item['discountType'] ?? 'percent';
            $discount = (float) ($item['discountValue'] ?? $item['discount'] ?? 0);
            if ($discountType === 'percent' && $discount > 100) {
                $validator->errors()->add("items.{$index}.discountValue", 'Percentage discounts cannot exceed 100%.');
            }
        }
    });

    if ($validator->fails()) {
        return response()->json([
            'message' => $validator->errors()->first(),
            'errors' => $validator->errors(),
        ], 422);
    }

    $companyId = $this->tenantCompanyId();
    abort_if($companyId <= 0, 403, 'No business workspace is active.');
    $branch = $this->getActiveBranchContext();
    $token = (string) $request->input('claim_token');
    $customerId = $request->filled('customer_id') ? (int) $request->input('customer_id') : null;
    $items = collect($request->input('items'))->map(function (array $item) {
        $qty = (float) $item['qty'];
        $price = (float) $item['price'];
        $discountType = $item['discountType'] ?? 'percent';
        $discountValue = (float) ($item['discountValue'] ?? $item['discount'] ?? 0);
        $tax = (float) ($item['tax'] ?? 0);
        $subtotal = $price * $qty;
        $discount = $discountType === 'fixed'
            ? min($discountValue * $qty, $subtotal)
            : $subtotal * ($discountValue / 100);
        $taxAmount = max(0, $subtotal - $discount) * ($tax / 100);

        return [
            'id' => (int) $item['id'],
            'name' => $item['name'],
            'qty' => $qty,
            'price' => $price,
            'unitType' => $item['unitType'] ?? 'unit',
            'unitLabel' => $item['unitLabel'] ?? 'unit',
            'unitMultiplier' => (float) ($item['unitMultiplier'] ?? 1),
            'stockUnits' => (float) ($item['stockUnits'] ?? $qty),
            'stockAvailable' => isset($item['stockAvailable']) ? (float) $item['stockAvailable'] : null,
            'baseUnit' => $item['baseUnit'] ?? null,
            'priceLevel' => $item['priceLevel'] ?? 'retail',
            'priceLevelLabel' => $item['priceLevelLabel'] ?? null,
            'priceListId' => $item['priceListId'] ?? null,
            'manualPrice' => isset($item['manualPrice']) ? filter_var($item['manualPrice'], FILTER_VALIDATE_BOOLEAN) : null,
            'discountType' => $discountType,
            'discountValue' => $discountValue,
            'discount' => $discountType === 'fixed' ? 0 : $discountValue,
            'invoiceDiscountType' => $item['invoiceDiscountType'] ?? 'percent',
            'invoiceDiscountValue' => (float) ($item['invoiceDiscountValue'] ?? 0),
            'invoiceDiscountShare' => (float) ($item['invoiceDiscountShare'] ?? 0),
            'tax' => $tax,
            'sub' => round($subtotal, 2),
            'discVal' => round($discount, 2),
            'taxVal' => round($taxAmount, 2),
            'total' => round(max(0, $subtotal - $discount) + $taxAmount, 2),
        ];
    })->values()->all();
    $invoiceDiscountType = $request->input('invoice_discount_type') === 'fixed' ? 'fixed' : 'percent';
    $invoiceDiscountValue = max(0, (float) $request->input('invoice_discount_value', 0));
    if ($invoiceDiscountType === 'percent') {
        $invoiceDiscountValue = min(100, $invoiceDiscountValue);
    }
    $invoiceDiscountBase = array_sum(array_map(fn ($item) => max(0, (float) $item['sub'] - (float) $item['discVal']), $items));
    $invoiceDiscountAmount = $invoiceDiscountType === 'fixed'
        ? min($invoiceDiscountValue, $invoiceDiscountBase)
        : min($invoiceDiscountBase, round($invoiceDiscountBase * ($invoiceDiscountValue / 100), 2));
    $lastDiscountableItem = null;
    foreach ($items as $index => $item) {
        if (((float) $item['sub'] - (float) $item['discVal']) > 0) {
            $lastDiscountableItem = $index;
        }
    }
    $allocatedInvoiceDiscount = 0.0;
    foreach ($items as $index => &$item) {
        $lineBase = max(0, (float) $item['sub'] - (float) $item['discVal']);
        $share = 0.0;
        if ($invoiceDiscountAmount > 0 && $lineBase > 0 && $invoiceDiscountBase > 0) {
            $share = $index === $lastDiscountableItem
                ? round($invoiceDiscountAmount - $allocatedInvoiceDiscount, 2)
                : round($invoiceDiscountAmount * ($lineBase / $invoiceDiscountBase), 2);
            $share = min($lineBase, max(0, $share));
            $allocatedInvoiceDiscount += $share;
        }
        $taxable = max(0, $lineBase - $share);
        $item['invoiceDiscountType'] = $invoiceDiscountType;
        $item['invoiceDiscountValue'] = $invoiceDiscountValue;
        $item['invoiceDiscountShare'] = $share;
        $item['discVal'] = round((float) $item['discVal'] + $share, 2);
        $item['taxVal'] = round($taxable * ((float) $item['tax'] / 100), 2);
        $item['total'] = round($taxable + (float) $item['taxVal'], 2);
    }
    unset($item);
    $customerName = trim((string) $request->input('customer_name', ''));
    if ($customerId) {
        $customer = $this->scopedCustomers()->whereKey($customerId)->first();
        $customerName = (string) ($customer?->{$this->customerNameColumn() ?: 'name'} ?? $customerName);
    }
    if ($customerName === '') {
        $customerName = 'Walk-in Customer';
    }

    $sale = DB::transaction(function () use ($request, $companyId, $branch, $token, $customerId, $customerName, $items) {
        $sale = null;
        if ($request->filled('id')) {
            $sale = $this->posSuspenseWorkspaceQuery()
                ->whereKey((int) $request->input('id'))
                ->lockForUpdate()
                ->firstOrFail();

            if ($sale->claim_token !== $token || (int) $sale->claimed_by !== (int) auth()->id()) {
                abort(409, 'This suspended sale is no longer claimed by this POS terminal.');
            }
        }

        $attributes = [
            'company_id' => $companyId,
            'branch_id' => $branch['id'],
            'branch_name' => $branch['name'],
            'created_by' => $sale?->created_by ?? auth()->id(),
            'customer_id' => $customerId,
            'customer_name' => $customerName,
            'items' => $items,
            'item_count' => count($items),
            'total' => round(collect($items)->sum('total'), 2),
            'claim_token' => null,
            'claimed_by' => null,
            'claimed_at' => null,
        ];

        if ($sale) {
            $sale->update($attributes);
            return $sale->fresh();
        }

        return PosSuspendedSale::create($attributes);
    });

    return response()->json([
        'message' => 'Sale suspended.',
        'id' => $sale->id,
    ]);
}

public function claimPosSuspendedSale(Request $request, int $id)
{
    $this->authorizePosSaleAccess();
    $validated = $request->validate(['claim_token' => 'required|uuid']);
    $branch = $this->getActiveBranchContext();
    $token = $validated['claim_token'];

    $sale = DB::transaction(function () use ($id, $branch, $token) {
        $sale = $this->posSuspenseWorkspaceQuery()
            ->whereKey($id)
            ->lockForUpdate()
            ->firstOrFail();

        $claimIsActive = $sale->claimed_at && $sale->claimed_at->gte(now()->subMinutes(15));
        if ($claimIsActive && ($sale->claim_token !== $token || (int) $sale->claimed_by !== (int) auth()->id())) {
            abort(409, 'This suspended sale is being continued on another POS terminal.');
        }

        $productIds = collect($sale->items)->pluck('id')->map(fn ($productId) => (int) $productId)->unique();
        $availableProductIds = $this->scopedPosProducts()
            ->whereIn('id', $productIds)
            ->pluck('id')
            ->map(fn ($productId) => (int) $productId);
        if ($productIds->diff($availableProductIds)->isNotEmpty()) {
            abort(409, 'A product in this suspended sale is no longer available in this branch. Contact an administrator before continuing.');
        }
        if ($sale->customer_id && !$this->scopedCustomers()->whereKey($sale->customer_id)->exists()) {
            abort(409, 'The customer attached to this suspended sale is no longer available in this branch.');
        }

        $sale->update([
            'claim_token' => $token,
            'claimed_by' => auth()->id(),
            'claimed_at' => now(),
        ]);

        return $sale->fresh();
    });

    if ((string) $sale->branch_id !== (string) ($branch['id'] ?? '')) {
        abort(404);
    }

    return response()->json([
        'id' => $sale->id,
        'customer_id' => $sale->customer_id,
        'customer_name' => $sale->customer_name,
        'items' => $sale->items,
    ]);
}

public function touchPosSuspendedSale(Request $request, int $id)
{
    $this->authorizePosSaleAccess();
    $validated = $request->validate(['claim_token' => 'required|uuid']);
    $updated = $this->posSuspenseWorkspaceQuery()
        ->whereKey($id)
        ->where('claim_token', $validated['claim_token'])
        ->where('claimed_by', auth()->id())
        ->where('claimed_at', '>=', now()->subMinutes(15))
        ->update(['claimed_at' => now()]);

    abort_unless($updated === 1, 409, 'The suspended sale claim expired or is no longer held by this terminal.');

    return response()->json(['message' => 'Claim renewed.']);
}

public function releasePosSuspendedSale(Request $request, int $id)
{
    $this->authorizePosSaleAccess();
    $validated = $request->validate(['claim_token' => 'required|uuid']);
    $released = $this->posSuspenseWorkspaceQuery()
        ->whereKey($id)
        ->where('claim_token', $validated['claim_token'])
        ->where('claimed_by', auth()->id())
        ->update([
            'claim_token' => null,
            'claimed_by' => null,
            'claimed_at' => null,
        ]);

    abort_unless($released === 1, 409, 'The suspended sale is no longer claimed by this terminal.');

    return response()->json(['message' => 'Suspended sale released.']);
}

public function destroyPosSuspendedSale(Request $request, int $id)
{
    $this->authorizePosSaleAccess();
    $token = $request->validate(['claim_token' => 'nullable|uuid'])['claim_token'] ?? null;

    $deleted = DB::transaction(function () use ($id, $token) {
        $sale = $this->posSuspenseWorkspaceQuery()
            ->whereKey($id)
            ->lockForUpdate()
            ->firstOrFail();
        $claimIsActive = $sale->claimed_at && $sale->claimed_at->gte(now()->subMinutes(15));
        $claimedByAnotherTerminal = $claimIsActive
            && ($sale->claim_token !== $token || (int) $sale->claimed_by !== (int) auth()->id());

        abort_if($claimedByAnotherTerminal, 409, 'This suspended sale is being continued on another POS terminal.');
        return $sale->delete();
    });

    return response()->json(['deleted' => (bool) $deleted]);
}

private function authorizePosSaleAccess(): void
{
    abort_unless(auth()->check(), 401, 'Sign in to use Sales Suspense.');
}

private function posSuspenseWorkspaceQuery()
{
    abort_unless(
        class_exists(PosSuspendedSale::class) && app(SchemaColumnCache::class)->hasTable('pos_suspended_sales'),
        503,
        'Sales Suspense is not fully installed on this server. Deploy the latest code and run php artisan migrate --force.'
    );

    $companyId = $this->tenantCompanyId();
    abort_if($companyId <= 0, 403, 'No business workspace is active.');
    $branchId = $this->getActiveBranchContext()['id'] ?? null;

    return PosSuspendedSale::query()
        ->where('company_id', $companyId)
        ->when($branchId === null, fn ($query) => $query->whereNull('branch_id'))
        ->when($branchId !== null, fn ($query) => $query->where('branch_id', (string) $branchId));
}

public function store(Request $request)
{
    $isStarterPlan = PlanAccess::resolveTierForUser(auth()->user()) === 'starter';
    $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id);
    abort_if($companyId <= 0, 403, 'No business workspace is active.');
    $clientSaleId = trim((string) $request->input('client_sale_id', ''));

    if ($clientSaleId !== '' && $request->filled('offline_company_id')) {
        $activeBranch = $this->getActiveBranchContext();
        $sameCompany = (string) $request->input('offline_company_id') === (string) $companyId;
        $sameBranch = (string) $request->input('offline_branch_id', '') === (string) ($activeBranch['id'] ?? '');
        if ($sameBranch && (string) ($activeBranch['id'] ?? '') === '') {
            $sameBranch = (string) $request->input('offline_branch_name', '') === (string) ($activeBranch['name'] ?? '');
        }
        if (!$sameCompany || !$sameBranch) {
            return response()->json([
                'success' => false,
                'message' => 'This sale was recorded in a different business or branch. Switch back to that workspace, then retry synchronization.',
            ], 409);
        }
    }

    if ($clientSaleId !== '' && mb_strlen($clientSaleId) <= 64) {
        $existingSale = Sale::query()
            ->where('company_id', $companyId)
            ->where('client_sale_id', $clientSaleId)
            ->first();

        if ($existingSale) {
            return response()->json([
                'success' => true,
                'message' => 'Sale was already synchronized.',
                'sale_id' => $existingSale->id,
                'already_synced' => true,
            ]);
        }
    }

    $validator = Validator::make($request->all(), [
        'customer_id'    => 'nullable|integer',
        'payment_method' => 'required|string|in:Cash,cash,Wallet,wallet,Split,split,Credit,credit,ChargeToRoom,charge_to_room,charge-room',
        'total'          => 'required|numeric|min:0',
	    'invoice_discount_type' => 'nullable|in:percent,fixed',
	    'invoice_discount_value' => 'nullable|numeric|min:0',
	        'paid'           => 'required|numeric|min:0',
	        'wallet_amount'  => 'nullable|numeric|min:0',
	        'items'          => 'required|array|min:1',
        'items.*.id'     => 'required|integer',
        'items.*.qty'    => 'required|numeric|min:0.01|decimal:0,2',
	        'items.*.price'  => 'nullable|numeric|min:0',
        'items.*.unitType' => 'nullable|string|max:50',
        'items.*.stockUnits' => 'nullable|numeric|gt:0',
        'items.*.priceLevel' => 'nullable|in:list,retail,wholesale,special',
        'items.*.priceListId' => 'nullable|integer|min:1',
        'source' => 'nullable|string|max:40',
        'source_id' => 'nullable|integer',
        'source_reference' => 'nullable|string|max:120',
        'folio_id' => 'nullable|integer',
        'deposit_account_id' => 'nullable|integer',
        'payment_account_id' => 'nullable|integer',
        'split_details.card_account_id' => 'nullable|integer',
        'split_details.transfer_account_id' => 'nullable|integer',
        'client_sale_id' => 'nullable|string|max:64',
        'client_recorded_at' => 'nullable|date',
        'offline_company_id' => 'nullable|integer',
        'offline_branch_id' => 'nullable|string|max:100',
        'offline_branch_name' => 'nullable|string|max:255',
        'suspended_sale_id' => 'nullable|integer',
        'suspension_claim_token' => 'nullable|uuid',
    ]);
    $validator->after(function ($validator) use ($request) {
        if ($request->filled('suspended_sale_id') !== $request->filled('suspension_claim_token')) {
            $validator->errors()->add('suspended_sale_id', 'The suspended sale claim is incomplete. Recall the sale again before checkout.');
        }

        $customerId = (int) ($request->input('customer_id') ?? 0);
        if (in_array(strtolower((string) $request->input('payment_method')), ['credit'], true) && $customerId <= 0) {
            $validator->errors()->add('customer_id', 'Select a customer before recording a credit sale.');
        }
        if (in_array(strtolower((string) $request->input('payment_method')), ['wallet'], true) && $customerId <= 0) {
            $validator->errors()->add('customer_id', 'Select a customer before using Advance Payment.');
        }
        if ($customerId > 0 && !$this->scopedCustomers()->whereKey($customerId)->exists()) {
            $validator->errors()->add('customer_id', 'The selected customer does not belong to this tenant/branch.');
        }

        $productIds = collect($request->input('items', []))
            ->pluck('id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($productIds->isNotEmpty()) {
            $scopedProductIds = $this->scopedPosProducts()
                ->whereIn('id', $productIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $invalidProductId = $productIds->first(fn ($id) => !in_array($id, $scopedProductIds, true));
            if ($invalidProductId) {
                $validator->errors()->add('items', 'One or more selected products do not belong to this tenant/branch.');
            }
        }

        $transferAccountId = (int) data_get($request->all(), 'split_details.transfer_account_id', 0);
        $cardAccountId = (int) data_get($request->all(), 'split_details.card_account_id', 0);
        if ($transferAccountId > 0 && !$this->findScopedBankDepositAccount($transferAccountId)) {
            $validator->errors()->add('split_details.transfer_account_id', 'Select an active bank account for the bank transfer. Cash accounts cannot receive this payment.');
        }
        if ($cardAccountId > 0 && !$this->findScopedBankDepositAccount($cardAccountId)) {
            $validator->errors()->add('split_details.card_account_id', 'Select an active bank account for the POS/card payment. Cash accounts cannot receive this payment.');
        }

        $paymentMethod = strtolower((string) $request->input('payment_method'));
        if (in_array($paymentMethod, ['chargetoroom', 'charge_to_room', 'charge-room'], true)) {
            $folioId = (int) $request->input('folio_id', 0);
            if ($folioId <= 0) {
                $validator->errors()->add('folio_id', 'A guest folio is required for charge-to-room sales.');
                return;
            }

            $folio = GuestFolio::query()
                ->where('company_id', $this->tenantCompanyId())
                ->where('id', $folioId)
                ->whereIn('status', ['open', 'city_ledger'])
                ->first();

            if (!$folio) {
                $validator->errors()->add('folio_id', 'The selected folio is invalid or closed for this tenant.');
            }
        }
    });

    if ($validator->fails()) {
        return response()->json([
            'success' => false,
            'message' => $validator->errors()->first(),
            'errors' => $validator->errors(),
        ], 422);
    }

	    $paidAmount = (float) $request->paid;
	    $totalAmount = (float) $request->total;
        $invoiceDiscountType = $request->input('invoice_discount_type') === 'fixed' ? 'fixed' : 'percent';
        $invoiceDiscountValue = max(0, (float) $request->input('invoice_discount_value', 0));
        if ($invoiceDiscountType === 'percent') {
            $invoiceDiscountValue = min(100, $invoiceDiscountValue);
        }
        $saleItems = $this->mergeMatchingPosSaleItems($request->input('items', []));
        \App\Support\SalesPriceLevelAccess::assertItemsSelectable(
            $saleItems,
            auth()->user(),
            levelField: 'priceLevel'
        );
        $posCanEditPrices = $this->userCanEditPosPrices();
        $activePriceListsForPos = $this->priceListUsage
            ->toFrontend($this->priceListUsage->activeForCurrentContext($this->tenantCompanyId()));
        $activePriceListsForPos = collect($activePriceListsForPos);
	    $requestedWalletAmount = round(max(0, (float) $request->input('wallet_amount', 0)), 2);
	    $paymentMethod = strtolower((string) $request->payment_method);
	    $splitDetails = $this->normalizeSplitDetails($request->input('split_details', []));
	    $availableWalletAmount = 0.0;
	    $customerIdForWallet = (int) ($request->input('customer_id') ?? 0);
	    if ($customerIdForWallet > 0 && app(SchemaColumnCache::class)->hasColumn('customers', 'wallet_balance')) {
	        $walletCustomer = $this->scopedCustomers()->whereKey($customerIdForWallet)->first();
	        $availableWalletAmount = $walletCustomer
	            ? app(CustomerWalletService::class)->balance($walletCustomer)
	            : 0.0;
	    }
        $walletAmount = min($requestedWalletAmount, $availableWalletAmount, $totalAmount);
    $isChargeToRoom = in_array($paymentMethod, ['chargetoroom', 'charge_to_room', 'charge-room'], true);
    $isCreditSale = $paymentMethod === 'credit';
        if ($isCreditSale) {
            $paidAmount = 0.0;
        }
        $recordedPaymentMethod = $paymentMethod;
        if ($paymentMethod === 'split') {
            $usedChannels = array_keys(array_filter(
                array_intersect_key($splitDetails, array_flip(['cash', 'transfer', 'card'])),
                fn ($amount) => (float) $amount > 0
            ));
            if (count($usedChannels) === 1) {
                $recordedPaymentMethod = $usedChannels[0];
            }
        }

    if (!in_array($paymentMethod, ['cash', 'wallet', 'split', 'credit', 'chargetoroom', 'charge_to_room', 'charge-room'], true)) {
        return response()->json(['success' => false, 'message' => 'Select a supported POS payment method.'], 422);
    }

        if ($paymentMethod === 'wallet') {
            $paidAmount = 0.0;
            if ($walletAmount < $totalAmount) {
                return response()->json(['success' => false, 'message' => 'The customer advance payment balance is insufficient for this invoice. Choose another payment method.'], 422);
            }
        } elseif ($paymentMethod === 'split') {
	        $splitPaid = round(((float) $splitDetails['cash']) + ((float) $splitDetails['transfer']) + ((float) $splitDetails['card']), 2);
	        if ($splitPaid <= 0 && $walletAmount <= 0) {
	            return response()->json(['success' => false, 'message' => 'Enter split payment amounts before processing this sale.'], 422);
	        }
	        if (($splitPaid + $walletAmount) < $totalAmount) {
	            return response()->json(['success' => false, 'message' => 'POS split sales must be fully paid. Use Invoices for credit sales.'], 422);
	        }
	        $paidAmount = $splitPaid;
        } elseif (!$isChargeToRoom && !$isCreditSale) {
	        if (($paidAmount + $walletAmount) < $totalAmount) {
	            return response()->json(['success' => false, 'message' => 'POS cash sales must be fully paid. Use Invoices for credit sales.'], 422);
	        }
        } else {
            $paidAmount = 0;
	    }

    DB::beginTransaction();

    try {
        $claimedSuspendedSale = null;
        if ($request->filled('suspended_sale_id')) {
            $claimedSuspendedSale = $this->posSuspenseWorkspaceQuery()
                ->whereKey((int) $request->input('suspended_sale_id'))
                ->where('claim_token', (string) $request->input('suspension_claim_token'))
                ->where('claimed_by', auth()->id())
                ->where('claimed_at', '>=', now()->subMinutes(15))
                ->lockForUpdate()
                ->first();

            if (!$claimedSuspendedSale) {
                throw new \RuntimeException('This suspended sale claim expired or is no longer held by this POS terminal. Recall it again before checkout.');
            }
        }

        // --- 1. GENERATE REQUIRED NUMBERS ---
        $invoiceNo = $this->generateSaleInvoiceNo();
        $receiptNo = $this->generateSaleReceiptNo();
        $orderNumber = $this->generateSaleOrderNo();
        
        $totalAmount = (float) $request->total;
        $amountPaid = ($isChargeToRoom || $isCreditSale)
            ? 0.0
            : ($paymentMethod === 'split'
                ? round(((float) $splitDetails['cash']) + ((float) $splitDetails['transfer']) + ((float) $splitDetails['card']), 2)
                : (float) $request->paid);
        $changeAmount = $amountPaid > $totalAmount ? $amountPaid - $totalAmount : 0;
        $actualPaymentKept = $amountPaid - $changeAmount;
        $balance = $totalAmount > $actualPaymentKept ? $totalAmount - $actualPaymentKept : 0;

        $paymentStatus = ($isChargeToRoom || $isCreditSale)
            ? 'unpaid'
            : (($balance <= 0) ? 'paid' : (($actualPaymentKept > 0) ? 'partial' : 'unpaid'));

        $selectedCustomer = $request->customer_id
            ? $this->scopedCustomers()->whereKey((int) $request->customer_id)
                ->when($isCreditSale || $paymentMethod === 'wallet', fn ($query) => $query->lockForUpdate())->first()
            : null;
        if ($isCreditSale && !$selectedCustomer) {
            throw new \RuntimeException('Select an available customer before recording a credit sale.');
        }
        if ($paymentMethod === 'wallet') {
            if (!$selectedCustomer) {
                throw new \RuntimeException('Select an available customer before using Advance Payment.');
            }
            $lockedWalletBalance = round(app(CustomerWalletService::class)->balance($selectedCustomer), 2);
            if ($lockedWalletBalance < round($totalAmount, 2) || $walletAmount < round($totalAmount, 2)) {
                throw new \RuntimeException('The customer advance payment balance changed or is insufficient. Refresh the customer balance and try again.');
            }
            $walletAmount = round($totalAmount, 2);
        }
        $resolvedCustomerName = $selectedCustomer?->customer_name
            ?? $selectedCustomer?->name
            ?? 'Customer';

        $activeBranch = $this->getActiveBranchContext();
        $splitDetails = $this->normalizeSplitDetails($request->input('split_details', []));
        $sourceType = strtolower(trim((string) $request->input('source', '')));
        $sourceId = (int) $request->input('source_id', 0);
        $sourceReference = trim((string) $request->input('source_reference', ''));
        $folioId = (int) $request->input('folio_id', 0);
        $chargeFolio = $isChargeToRoom
            ? GuestFolio::query()
                ->where('company_id', $this->tenantCompanyId())
                ->where('id', $folioId)
                ->whereIn('status', ['open', 'city_ledger'])
                ->lockForUpdate()
                ->first()
            : null;
        $sourceQuotation = null;

        if ($sourceType === 'quotation' && $sourceId > 0) {
            $viewOwnQuotations = auth()->user()?->hasPermissionTo('sales.quotations.view_own')
                && !auth()->user()?->hasPermissionTo('sales.quotations.view_all')
                && !auth()->user()?->hasPermissionTo('sales.quotations.view');
            if ($viewOwnQuotations) {
                abort_unless(app(SchemaColumnCache::class)->hasColumn('quotations', 'user_id'), 403);
            }

            $sourceQuotation = Quotation::query()
                ->whereKey($sourceId)
                ->when(app(SchemaColumnCache::class)->hasColumn('quotations', 'company_id') && (session('current_tenant_id') ?? auth()->user()?->company_id), function ($query) {
                    $query->where('company_id', session('current_tenant_id') ?? auth()->user()?->company_id);
                })
                ->when($viewOwnQuotations, fn ($query) => $query->where('quotations.user_id', auth()->id()))
                ->lockForUpdate()
                ->first();

            if (!$sourceQuotation) {
                throw new \RuntimeException('The source quotation could not be found for this tenant.');
            }

            $quotationStatus = strtolower(trim((string) ($sourceQuotation->status ?? '')));
            $alreadyConverted = str_contains($quotationStatus, 'converted')
                || (app(SchemaColumnCache::class)->hasColumn('quotations', 'converted_to_type') && filled($sourceQuotation->converted_to_type))
                || (app(SchemaColumnCache::class)->hasColumn('quotations', 'converted_sale_id') && filled($sourceQuotation->converted_sale_id))
                || (app(SchemaColumnCache::class)->hasColumn('quotations', 'converted_receipt_no') && filled($sourceQuotation->converted_receipt_no))
                || (app(SchemaColumnCache::class)->hasColumn('quotations', 'converted_at') && filled($sourceQuotation->converted_at));

            if (!$alreadyConverted && app(SchemaColumnCache::class)->hasTable('sales')
                && app(SchemaColumnCache::class)->hasColumn('sales', 'source_type')
                && app(SchemaColumnCache::class)->hasColumn('sales', 'source_id')) {
                $alreadyConverted = Sale::query()
                    ->where('source_type', 'quotation')
                    ->where('source_id', $sourceQuotation->id)
                    ->when(app(SchemaColumnCache::class)->hasColumn('sales', 'company_id') && (session('current_tenant_id') ?? auth()->user()?->company_id), function ($query) {
                        $query->where('company_id', session('current_tenant_id') ?? auth()->user()?->company_id);
                    })
                    ->when(app(SchemaColumnCache::class)->hasColumn('sales', 'payment_status'), function ($query) {
                        $query->where('payment_status', 'paid');
                    })
                    ->exists();
            }

            if ($alreadyConverted) {
                throw new \RuntimeException('This quotation has already been converted and paid. Further conversion or payment is blocked to prevent duplicate transactions.');
            }

            $sourceReference = $sourceReference !== ''
                ? $sourceReference
                : (string) ($sourceQuotation->quotation_id ?? ('Quotation #' . $sourceQuotation->id));
        }
        // Resolve deposit/collection accounts from Chart of Accounts
        $cashTendered = $paymentMethod === 'cash'
            ? $paidAmount > 0
            : ($paymentMethod === 'split' && (float) $splitDetails['cash'] > 0);
        $paymentAccount = $cashTendered ? $this->scopedCashDepositAccount() : null;
        if ($cashTendered && !$paymentAccount) {
            throw new \RuntimeException('No active cash account is configured for this branch. Contact your administrator to configure one in Chart of Accounts.');
        }
        $cardSplitAccount = !$isStarterPlan && !empty($splitDetails['card_account_id'])
            ? $this->findScopedBankDepositAccount((int) $splitDetails['card_account_id'])
            : null;
        $transferSplitAccount = !$isStarterPlan && !empty($splitDetails['transfer_account_id'])
            ? $this->findScopedBankDepositAccount((int) $splitDetails['transfer_account_id'])
            : null;
        if ($paymentMethod === 'split' && (float) $splitDetails['transfer'] > 0 && !$transferSplitAccount) {
            throw new \RuntimeException('Select the bank account that received the transfer. Contact your administrator if none is configured.');
        }
        if ($paymentMethod === 'split' && (float) $splitDetails['card'] > 0 && !$cardSplitAccount) {
            throw new \RuntimeException('Select the bank account that received the POS/card payment. Contact your administrator if none is configured.');
        }

        // --- 2. CREATE THE SALE RECORD ---
$sale = Sale::create([
    'company_id'     => session('current_tenant_id') ?? auth()->user()?->company_id,
    'branch_id'      => $activeBranch['id'],
    'branch_name'    => $activeBranch['name'],
    'order_number'   => $orderNumber,
    'invoice_no'     => $invoiceNo,
    'receipt_no'     => $receiptNo,
    'customer_id'    => $request->customer_id,
    'customer_name'  => $resolvedCustomerName,
    'user_id'        => auth()->id() ?? 1,
    'terminal_id'    => 'POS1',
    'client_sale_id' => $clientSaleId !== '' ? $clientSaleId : null,
    'client_recorded_at' => $request->input('client_recorded_at'),
    'source_type'    => $sourceQuotation ? 'quotation' : null,
    'source_id'      => $sourceQuotation?->id,
    'source_reference' => $sourceQuotation ? $sourceReference : null,
    'subtotal'       => 0, 
    'discount'       => 0, 
    'tax'            => 0,
    'total'          => $totalAmount,
    'paid'           => $actualPaymentKept,
    'amount_paid'    => $actualPaymentKept,
    'change_amount'  => $changeAmount,
    'balance'        => $balance,
    'currency'       => 'NGN',
    'payment_method' => $isChargeToRoom ? 'charge_to_room' : $recordedPaymentMethod,
    'payment_status' => $paymentStatus,
        'payment_details' => [
        'source' => 'pos',
        'invoice_discount' => [
            'type' => $invoiceDiscountType,
            'value' => $invoiceDiscountValue,
        ],
        'offline_sync' => $clientSaleId !== '' ? [
            'client_sale_id' => $clientSaleId,
            'recorded_at' => $request->input('client_recorded_at'),
            'synced_at' => now()->toIso8601String(),
        ] : null,
        'converted_from' => $sourceQuotation ? [
            'type' => 'quotation',
            'id' => $sourceQuotation->id,
            'reference' => $sourceReference,
        ] : null,
        'cashier_id' => auth()->id(),
        'cashier_name' => auth()->user()?->name,
        'branch_id' => $activeBranch['id'],
        'branch_name' => $activeBranch['name'],
        'payment_account_id' => $paymentAccount?->id,
        'payment_account_name' => $paymentAccount?->name,
	        'split' => $splitDetails,
	        'wallet_requested' => $walletAmount,
	    ],
	]);

        $runningSubtotal = 0;
        $runningTax = 0;
        $runningDiscount = 0;
        $saleLineAdjustments = [];

        // --- 3. PROCESS ITEMS ---
        foreach ($saleItems as $itemData) {
            $product = Product::lockForUpdate()->find($itemData['id']);
            if (!$product) {
                throw new \RuntimeException('One or more selected products are not available for this tenant/branch.');
            }
            $availableStock = $this->branchInventory->getAvailableStock($product, $activeBranch);
            $qty = (float) $itemData['qty'];
            $requestedStockUnits = $this->resolveStockUnitsForSale($product, $itemData, $qty);

            if ($availableStock <= 0) {
                throw new \Exception("{$product->name} is out of stock and cannot be sold.");
            }

            if ($availableStock < $requestedStockUnits) {
                throw new \Exception("Insufficient stock for {$product->name}.");
            }

            $submittedPrice = round(max(0, (float) ($itemData['price'] ?? 0)), 2);
            $requestedPriceLevel = strtolower(trim((string) ($itemData['priceLevel'] ?? 'retail')));
            $usesManualPrice = filter_var($itemData['manualPrice'] ?? true, FILTER_VALIDATE_BOOLEAN);
            [$unitPrice, $priceLevel] = $posCanEditPrices && $usesManualPrice && $submittedPrice > 0
                ? [$submittedPrice, $requestedPriceLevel]
                : $this->resolvePosSystemUnitPrice($product, $itemData, $activePriceListsForPos);
            $discountType = strtolower((string) ($itemData['discountType'] ?? $itemData['discount_type'] ?? 'percent'));
            $discountValue = (float) ($itemData['discountValue'] ?? $itemData['discount_value'] ?? ($itemData['discount'] ?? 0));
            $taxPercent  = min(100, max(0, (float) ($itemData['tax'] ?? 0)));

            $itemSubtotal   = round($unitPrice * $qty, 2);
            if ($discountType === 'fixed') {
                $itemDiscAmount = round(min($discountValue * $qty, $itemSubtotal), 2);
                $discPercent = $itemSubtotal > 0 ? ($itemDiscAmount / $itemSubtotal) * 100 : 0;
            } else {
                // discountValue is the editable cart value. The legacy `discount`
                // alias can be stale after editing a line in the cart, so never let
                // it override the canonical percentage value.
                $discPercent = min(100, max(0, $discountValue));
                $itemDiscAmount = round($itemSubtotal * ($discPercent / 100), 2);
            }
            $afterDisc      = round(max(0, $itemSubtotal - $itemDiscAmount), 2);
            $itemTaxAmount  = round($afterDisc * ($taxPercent / 100), 2);
            $itemTotal      = round($afterDisc + $itemTaxAmount, 2);

            $itemPayload = [
                'sale_id'     => $sale->id,
                'product_id'  => $product->id,
                'qty'         => $qty,
                'unit_price'  => $unitPrice,
                'discount'    => $discPercent,
                'tax'         => $taxPercent,
                'subtotal'    => $itemSubtotal,
                'total_price' => $itemTotal, 
            ];
            if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'unit_cost')) {
                $itemPayload['unit_cost'] = SaleItem::costPerSaleUnit(
                    $product,
                    $qty,
                    $itemData['unitType'] ?? null,
                    $requestedStockUnits
                );
            }
            if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'unit_type')) {
                $itemPayload['unit_type'] = strtolower((string) ($itemData['unitType'] ?? $product->unit_type ?? 'unit'));
            }
            if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'stock_units')) {
                $itemPayload['stock_units'] = $requestedStockUnits;
            }
            if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'discount_type')) {
                $itemPayload['discount_type'] = $discountType === 'fixed' ? 'fixed' : 'percent';
            }
            if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'discount_value')) {
                $itemPayload['discount_value'] = $discountValue;
            }
            if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'price_level')) {
                $itemPayload['price_level'] = $priceLevel;
            }
            if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'price_list_id')) {
                $priceListId = (int) ($itemData['priceListId'] ?? $itemData['price_list_id'] ?? 0);
                $isActivePriceList = $priceListId > 0 && $activePriceListsForPos->contains(
                    fn ($priceList) => (int) data_get($priceList, 'id', 0) === $priceListId
                );
                $itemPayload['price_list_id'] = $priceLevel === 'list' && $isActivePriceList ? $priceListId : null;
            }
            if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'company_id')) {
                $itemPayload['company_id'] = $sale->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id;
            }
            if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'branch_id')) {
                $itemPayload['branch_id'] = $sale->branch_id ?? $activeBranch['id'];
            }
            if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'branch_name')) {
                $itemPayload['branch_name'] = $sale->branch_name ?? $activeBranch['name'];
            }

            $saleItem = SaleItem::create($itemPayload);
            $saleLineAdjustments[] = [
                'model' => $saleItem,
                'product_name' => $product->name,
                'subtotal' => $itemSubtotal,
                'item_discount' => $itemDiscAmount,
                'item_discount_type' => $discountType === 'fixed' ? 'fixed' : 'percent',
                'item_discount_value' => $discountValue,
                'tax_percent' => $taxPercent,
            ];

            $runningSubtotal = round($runningSubtotal + $itemSubtotal, 2);
            $runningDiscount = round($runningDiscount + $itemDiscAmount, 2);
            $runningTax      = round($runningTax + $itemTaxAmount, 2);

            $this->decrementSellableStock($product, $requestedStockUnits, $saleItem, $invoiceNo);
            $this->branchInventory->adjustBranchStock(
                $product->refresh(),
                -$requestedStockUnits,
                $activeBranch,
                (int) ($product->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0)
            );
        }

        // Apply an optional invoice-wide discount proportionally across the remaining
        // taxable value of each line, keeping item discounts as a separate adjustment.
        $invoiceDiscountBase = max(0, $runningSubtotal - $runningDiscount);
        $invoiceDiscountAmount = $invoiceDiscountType === 'fixed'
            ? min($invoiceDiscountValue, $invoiceDiscountBase)
            : min($invoiceDiscountBase, round($invoiceDiscountBase * ($invoiceDiscountValue / 100), 2));
        $posDiscountBreakdown = [];
        foreach ($saleLineAdjustments as $line) {
            $saleItemId = (string) $line['model']->id;
            $posDiscountBreakdown[$saleItemId] = [
                'item_type' => $line['item_discount_type'],
                'item_value' => (float) $line['item_discount_value'],
                'item_amount' => round((float) $line['item_discount'], 2),
                'invoice_amount' => 0.0,
            ];
        }
        if ($invoiceDiscountAmount > 0 && $invoiceDiscountBase > 0) {
            $adjustedTax = 0.0;
            $allocatedDiscount = 0.0;
            $lastEligibleIndex = null;
            foreach ($saleLineAdjustments as $index => $line) {
                if (($line['subtotal'] - $line['item_discount']) > 0) {
                    $lastEligibleIndex = $index;
                }
            }

            foreach ($saleLineAdjustments as $index => $line) {
                $lineBase = max(0, $line['subtotal'] - $line['item_discount']);
                if ($lineBase <= 0) {
                    continue;
                }
                $discountShare = $index === $lastEligibleIndex
                    ? round($invoiceDiscountAmount - $allocatedDiscount, 2)
                    : round($invoiceDiscountAmount * ($lineBase / $invoiceDiscountBase), 2);
                $discountShare = min($lineBase, max(0, $discountShare));
                $allocatedDiscount += $discountShare;
                $posDiscountBreakdown[(string) $line['model']->id]['invoice_amount'] = round($discountShare, 2);
                $taxableAmount = max(0, $lineBase - $discountShare);
                $lineTax = round($taxableAmount * ($line['tax_percent'] / 100), 2);
                $lineDiscount = min($line['subtotal'], $line['item_discount'] + $discountShare);
                $effectiveDiscountPercent = $line['subtotal'] > 0
                    ? ($lineDiscount / $line['subtotal']) * 100
                    : 0;

                $updates = [
                    'discount' => $effectiveDiscountPercent,
                    'total_price' => round($taxableAmount + $lineTax, 2),
                ];
                if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'discount_type')) {
                    $updates['discount_type'] = 'percent';
                }
                if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'discount_value')) {
                    $updates['discount_value'] = $effectiveDiscountPercent;
                }
                $line['model']->forceFill($updates)->save();
                $adjustedTax += $lineTax;
            }

            $runningDiscount += $invoiceDiscountAmount;
            $runningTax = $adjustedTax;
        }

        // --- 4. UPDATE TOTALS & LOG PAYMENT ---
        $calculatedTotal = round(max(0, ($runningSubtotal - $runningDiscount) + $runningTax), 2);
        if ($paymentMethod === 'wallet') {
            $lockedWalletBalance = round(app(CustomerWalletService::class)->balance($selectedCustomer), 2);
            if ($lockedWalletBalance < $calculatedTotal) {
                throw new \RuntimeException('The customer advance payment balance is insufficient for the final invoice total. The sale was not processed.');
            }
            $walletAmount = $calculatedTotal;
        }
        if (!$isChargeToRoom && !$isCreditSale && ($amountPaid + $walletAmount) < $calculatedTotal) {
            throw new \RuntimeException('Payment is below the final POS total. Refresh the item price and try again.');
        }
        $finalChange = $amountPaid > $calculatedTotal ? $amountPaid - $calculatedTotal : 0;
        $finalPaid = max(0, $amountPaid - $finalChange);
        $finalBalance = max(0, $calculatedTotal - $finalPaid - $walletAmount);
        if ($isCreditSale && $warning = app(CustomerReceivables::class)->creditLimitWarning($selectedCustomer, $companyId, $finalBalance, (int) $sale->id)) {
            $blocked = $this->authorizePosCreditSale($sale, $clientSaleId, $saleLineAdjustments, $warning);
            if ($blocked !== null) {
                return $blocked;
            }
        }

        $finalPaymentStatus = $isChargeToRoom ? 'unpaid' : ($finalBalance <= 0 ? 'paid' : (($finalPaid + $walletAmount) > 0 ? 'partial' : 'unpaid'));
        if ($paymentMethod === 'split') {
            $unappliedTender = max(0, round(
                (float) $splitDetails['cash']
                + (float) $splitDetails['transfer']
                + (float) $splitDetails['card']
                - $finalPaid,
                2
            ));
            foreach (['cash', 'transfer', 'card'] as $channel) {
                $deduction = min((float) $splitDetails[$channel], $unappliedTender);
                $splitDetails[$channel] = round((float) $splitDetails[$channel] - $deduction, 2);
                $unappliedTender = round($unappliedTender - $deduction, 2);
            }
        }

        $sale->update([
            'branch_id'       => $activeBranch['id'],
            'branch_name'     => $activeBranch['name'],
            'subtotal'       => $runningSubtotal,
            'discount'       => $runningDiscount,
            'tax'            => $runningTax,
            'total'          => $calculatedTotal,
            'paid'           => $finalPaid,
            'amount_paid'    => $finalPaid,
            'change_amount'  => $finalChange,
            'balance'        => $finalBalance,
            'payment_status' => $finalPaymentStatus,
            'payment_details' => [
                'source' => 'pos',
                'previous_customer_balance' => app(\App\Support\CustomerReceivables::class)->receiptPreviousBalance($sale, $selectedCustomer),
                'invoice_discount' => [
                    'type' => $invoiceDiscountType,
                    'value' => $invoiceDiscountValue,
                    'amount' => $invoiceDiscountAmount,
                ],
                'pos_discount_breakdown' => $posDiscountBreakdown,
                'offline_sync' => $clientSaleId !== '' ? [
                    'client_sale_id' => $clientSaleId,
                    'recorded_at' => $request->input('client_recorded_at'),
                    'synced_at' => now()->toIso8601String(),
                ] : null,
                'converted_from' => $sourceQuotation ? [
                    'type' => 'quotation',
                    'id' => $sourceQuotation->id,
                    'reference' => $sourceReference,
                ] : null,
                'cashier_id' => auth()->id(),
                'cashier_name' => auth()->user()?->name,
                'branch_id' => $activeBranch['id'],
                'branch_name' => $activeBranch['name'],
	                'split' => $splitDetails,
	                'wallet_requested' => $walletAmount,
	                'payment_account_id' => $paymentAccount?->id,
                'payment_account_name' => $paymentAccount?->name,
                'card_account_id' => $cardSplitAccount?->id,
                'card_account_name' => $cardSplitAccount?->name,
                'transfer_account_id' => $transferSplitAccount?->id,
                'transfer_account_name' => $transferSplitAccount?->name,
                'tendered' => round($amountPaid, 2),
                'applied' => round($finalPaid, 2),
                'change' => round($finalChange, 2),
            ],
        ]);

        if (!$isChargeToRoom && $finalPaid > 0) {
            $paymentRecordStatus = $finalBalance <= 0 ? 'Completed' : 'Pending';
            $paymentChannels = $paymentMethod === 'split'
                ? [
                    ['amount' => (float) $splitDetails['cash'], 'method' => 'Cash', 'account' => $paymentAccount],
                    ['amount' => (float) $splitDetails['transfer'], 'method' => 'Bank Transfer', 'account' => $transferSplitAccount],
                    ['amount' => (float) $splitDetails['card'], 'method' => 'POS/Card', 'account' => $cardSplitAccount],
                ]
                : [['amount' => $finalPaid, 'method' => 'Cash', 'account' => $paymentAccount]];

            foreach ($paymentChannels as $channel) {
                $channelAmount = round((float) $channel['amount'], 2);
                if ($channelAmount <= 0) {
                    continue;
                }

                $account = $channel['account'];
                $paymentPayload = [
                    'sale_id' => $sale->id,
                    'branch_id' => $activeBranch['id'],
                    'branch_name' => $activeBranch['name'],
                    'amount' => $channelAmount,
                    'method' => $channel['method'],
                    'status' => $paymentRecordStatus,
                    'note' => 'Initial POS payment via '.$channel['method'].($account?->name ? ' - '.$account->name : ''),
                    'receipt_no' => $this->generatePaymentReceiptNo(),
                    'created_by' => auth()->id(),
                ];
                if (app(SchemaColumnCache::class)->hasColumn('payments', 'payment_account_id')) {
                    $paymentPayload['payment_account_id'] = $account?->id;
                } elseif (app(SchemaColumnCache::class)->hasColumn('payments', 'account_id')) {
                    $paymentPayload['account_id'] = $account?->id;
                }

                Payment::create($paymentPayload);
            }
        }

        if ($sourceQuotation && $finalPaymentStatus === 'paid') {
            $quotationUpdate = [
                'status' => 'Converted to Cash Receipt',
            ];

            if (app(SchemaColumnCache::class)->hasColumn('quotations', 'converted_to_type')) {
                $quotationUpdate['converted_to_type'] = 'cash_receipt';
            }
            if (app(SchemaColumnCache::class)->hasColumn('quotations', 'converted_sale_id')) {
                $quotationUpdate['converted_sale_id'] = $sale->id;
            }
            if (app(SchemaColumnCache::class)->hasColumn('quotations', 'converted_receipt_no')) {
                $quotationUpdate['converted_receipt_no'] = $sale->receipt_no;
            }
            if (app(SchemaColumnCache::class)->hasColumn('quotations', 'converted_at')) {
                $quotationUpdate['converted_at'] = now();
            }

            $sourceQuotation->forceFill($quotationUpdate)->save();
        }

	        // Use the explicitly selected deposit account for journal entries
	        $primaryDepositAccount = $paymentAccount ?? $transferSplitAccount ?? $cardSplitAccount;
	        LedgerService::postSale($sale->fresh(), $primaryDepositAccount?->id);

            if ($isChargeToRoom && $chargeFolio) {
                $folioItem = $this->hotelFolioService->postCharge($chargeFolio, [
                    'description' => 'POS charge to room - ' . ($sale->invoice_no ?: ('SALE-' . $sale->id)),
                    'amount' => (float) $sale->total,
                    'type' => 'pos_charge',
                    'service_code' => 'POS_CHARGE',
                    'service_date' => now()->toDateString(),
                    'source_type' => Sale::class,
                    'source_id' => $sale->id,
                    'posting_key' => 'pos:folio:' . $sale->id,
                    'posted_by' => auth()->id(),
                ]);

                LedgerService::postHotelFolioCharge(
                    $folioItem,
                    $chargeFolio,
                    $sale->branch_id,
                    $sale->branch_name
                );

                $details = $sale->payment_details ?? [];
                $details['hotel_folio_id'] = $chargeFolio->id;
                $details['hotel_folio_number'] = $chargeFolio->folio_number;
                $sale->update(['payment_details' => $details]);
            }

	        if ($walletAmount > 0 && $selectedCustomer) {
	            $this->applyCustomerWalletToPosSale($sale->fresh(), $selectedCustomer, $activeBranch, $walletAmount);
	        }

        // Broadcast Real-time event
        broadcast(new NewSaleRegistered($sale))->toOthers();

        $claimedSuspendedSale?->delete();
        DB::commit();

        $this->clearDashboardMetricsCache($activeBranch['id'] ?? null);

        $receiptHtml = null;
        $receiptData = null;
        try {
            $receiptSale = $sale->fresh()->load(['items.product:id,name', 'customer', 'user:id,name']);
            $previousCustomerBalance = app(\App\Support\CustomerReceivables::class)->receiptPreviousBalance($receiptSale);
            $walletReceipt = $this->walletReceiptDetails($receiptSale);
            $receiptPaymentDetails = is_array($receiptSale->payment_details) ? $receiptSale->payment_details : [];
            $receiptInvoiceDiscount = is_array($receiptPaymentDetails['invoice_discount'] ?? null)
                ? $receiptPaymentDetails['invoice_discount']
                : [];
            $receiptInvoiceDiscountAmount = max(0, (float) ($receiptInvoiceDiscount['amount'] ?? 0));
            $receiptBreakdown = is_array($receiptPaymentDetails['pos_discount_breakdown'] ?? null)
                ? $receiptPaymentDetails['pos_discount_breakdown']
                : [];
            $receiptItems = $receiptSale->items->map(function ($item) use ($receiptBreakdown) {
                $lineSubtotal = round((float) ($item->qty ?? 0) * (float) ($item->unit_price ?? 0), 2);
                $lineBreakdown = $receiptBreakdown[(string) $item->id] ?? [];
                $lineDiscount = array_key_exists('item_amount', $lineBreakdown) || array_key_exists('invoice_amount', $lineBreakdown)
                    ? round((float) ($lineBreakdown['item_amount'] ?? 0) + (float) ($lineBreakdown['invoice_amount'] ?? 0), 2)
                    : round($lineSubtotal * max(0, (float) ($item->discount ?? 0)) / 100, 2);
                $taxPercent = max(0, (float) ($item->tax ?? 0));
                $taxable = max(0, $lineSubtotal - $lineDiscount);

                return [
                    'id' => $item->id,
                    'name' => $item->product?->name ?? $item->product_name ?? 'Product',
                    'qty' => (float) ($item->qty ?? 0),
                    'unitType' => $item->unit_type ?? 'unit',
                    'price' => (float) ($item->unit_price ?? 0),
                    'sub' => $lineSubtotal,
                    'discVal' => $lineDiscount,
                    'tax' => $taxPercent,
                    'taxVal' => round($taxable * $taxPercent / 100, 2),
                    'total' => (float) ($item->total_price ?? ($taxable + round($taxable * $taxPercent / 100, 2))),
                ];
            })->values()->all();
            $receiptData = [
                'receipt_no' => $receiptSale->receipt_no,
                'invoice_no' => $receiptSale->invoice_no,
                'created_at' => optional($receiptSale->created_at)->toIso8601String(),
                'branch_name' => $receiptSale->branch_name,
                'cashier_name' => $receiptSale->user?->name ?? auth()->user()?->name,
                'customer_name' => $receiptSale->customer_name ?? $receiptSale->customer?->name ?? 'Walk-in Customer',
                'payment_method' => $receiptSale->payment_method,
                'payment_details' => $receiptPaymentDetails,
                'split_details' => $receiptPaymentDetails['split'] ?? [],
                'subtotal' => (float) ($receiptSale->subtotal ?? 0),
                'item_discount' => max(0, (float) ($receiptSale->discount ?? 0) - $receiptInvoiceDiscountAmount),
                'invoice_discount_amount' => $receiptInvoiceDiscountAmount,
                'tax' => (float) ($receiptSale->tax ?? 0),
                'total' => (float) ($receiptSale->total ?? 0),
                'paid' => (float) ($receiptSale->amount_paid ?? $receiptSale->paid ?? 0),
                'amount_paid' => (float) ($receiptSale->amount_paid ?? $receiptSale->paid ?? 0),
                'balance' => (float) ($receiptSale->balance ?? 0),
                'previous_customer_balance' => $previousCustomerBalance,
                'wallet_amount' => $walletReceipt['amount'],
                'wallet_balance_after' => $walletReceipt['balance_after'],
                'change_amount' => (float) ($receiptSale->change_amount ?? 0),
                'items' => $receiptItems,
            ];
            $receiptFormat = (string) $request->input('receipt_format', 'standard');
            $receiptFormat = in_array($receiptFormat, ['standard', 'thermal-58', 'thermal-80'], true)
                ? $receiptFormat
                : 'standard';
            $paperWidth = $receiptFormat === 'thermal-58' ? 58 : 80;
            $receiptCompany = Company::find($receiptSale->company_id) ?? auth()->user()?->company;
            $receiptHtml = view($receiptFormat === 'standard' ? 'Sales.Invoices.print' : 'Sales.Invoices.thermal', [
                'sale' => $receiptSale,
                'company' => $receiptCompany,
                'paperWidth' => $paperWidth,
                'previousCustomerBalance' => $previousCustomerBalance,
                'walletAppliedAmount' => $walletReceipt['amount'],
                'walletBalanceAfter' => $walletReceipt['balance_after'],
                'backUrl' => route('sales.invoice.show', $receiptSale->id),
            ])->render();
        } catch (\Throwable $receiptError) {
            \Log::warning('POS sale saved but immediate receipt rendering failed.', [
                'sale_id' => $sale->id,
                'error' => $receiptError->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Sale processed successfully',
            'sale_id' => $sale->id,
            'receipt_html' => $receiptHtml,
            'receipt_data' => $receiptData,
        ]);

    } catch (\Exception $e) {
        DB::rollBack();
        return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
    }
}

    public function showInvoice($id)
    {
        $sale = $this->visibleSaleDocument($id, ['items.product', 'customer']);
        $company = Company::find($sale->company_id)
            ?? auth()->user()?->company
            ?? new Company();
        $currencySymbol = GeoCurrency::currentSymbol();
        $activeBranch = $this->getActiveBranchContext();

        return view('Sales.Invoices.index', compact('sale', 'company', 'currencySymbol', 'activeBranch'));
    }

    public function printInvoice(Request $request, $id)
    {
        $sale = $this->visibleSaleDocument($id, [
            'items.product:id,name',
            'customer',
            'user:id,name',
        ]);
        $previousCustomerBalance = app(\App\Support\CustomerReceivables::class)->receiptPreviousBalance($sale);
        $walletReceipt = $this->walletReceiptDetails($sale);

        $format = $request->query('format') === 'thermal' ? 'thermal' : 'standard';
        $paperWidth = in_array((int) $request->query('paper'), [58, 80], true)
            ? (int) $request->query('paper')
            : 80;
        $company = Company::find($sale->company_id) ?? auth()->user()?->company;

        return view($format === 'thermal' ? 'Sales.Invoices.thermal' : 'Sales.Invoices.print', [
            'sale' => $sale,
            'company' => $company,
            'paperWidth' => $paperWidth,
            'previousCustomerBalance' => $previousCustomerBalance,
            'walletAppliedAmount' => $walletReceipt['amount'],
            'walletBalanceAfter' => $walletReceipt['balance_after'],
            'backUrl' => route('sales.invoice.show', $sale->id),
        ]);
    }

    public function receiptPdf($id)
    {
        $sale = $this->visibleSaleDocument($id, [
            'items.product:id,name',
            'customer',
            'user:id,name',
        ]);
        $previousCustomerBalance = app(\App\Support\CustomerReceivables::class)->receiptPreviousBalance($sale);
        $walletReceipt = $this->walletReceiptDetails($sale);
        $company = Company::find($sale->company_id) ?? auth()->user()?->company;
        $paperHeightMm = min(1500, max(170, 150 + ($sale->items->count() * 18)));
        $paperHeightPoints = $paperHeightMm * 72 / 25.4;

        $pdf = Pdf::loadView('Sales.Invoices.thermal', [
            'sale' => $sale,
            'company' => $company,
            'paperWidth' => 80,
            'previousCustomerBalance' => $previousCustomerBalance,
            'walletAppliedAmount' => $walletReceipt['amount'],
            'walletBalanceAfter' => $walletReceipt['balance_after'],
            'pdfMode' => true,
        ])->setPaper([0, 0, 80 * 72 / 25.4, $paperHeightPoints]);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="receipt-'.$sale->id.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function walletReceiptDetails(Sale $sale): array
    {
        $details = $sale->payment_details;
        if (is_string($details)) {
            $details = json_decode($details, true);
        }
        $details = is_array($details) ? $details : [];
        $amount = max(0, (float) ($details['wallet_applied'] ?? $details['wallet_requested'] ?? 0));
        $paymentIds = [];

        if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'sale_id')) {
            $payments = DB::table('payments')->where('sale_id', $sale->id);
            if (Schema::hasColumn('payments', 'source')) {
                $payments->where('source', 'customer_wallet_application');
            }
            if (Schema::hasColumn('payments', 'status')) {
                $payments->whereNotIn('status', ['failed', 'cancelled', 'canceled', 'rejected', 'refunded', 'void']);
            }
            $paymentRows = $payments->get();
            foreach ($paymentRows as $payment) {
                $paymentIds[] = (int) $payment->id;
                $amount = max($amount, (float) ($payment->wallet_amount ?? $payment->amount ?? 0));
            }
        }

        $balanceAfter = null;
        if ($amount > 0 && Schema::hasTable('customer_wallet_transactions')
            && Schema::hasColumn('customer_wallet_transactions', 'source_type')
            && Schema::hasColumn('customer_wallet_transactions', 'source_id')
            && Schema::hasColumn('customer_wallet_transactions', 'balance_after')) {
            $transactions = DB::table('customer_wallet_transactions')
                ->where('customer_id', $sale->customer_id)
                ->where('source_type', Payment::class)
                ->whereIn('source_id', $paymentIds);
            if (Schema::hasColumn('customer_wallet_transactions', 'status')) {
                $transactions->where('status', 'Posted');
            }
            $balanceAfter = $transactions->orderByDesc('id')->value('balance_after');
            $balanceAfter = $balanceAfter === null ? null : (float) $balanceAfter;
        }

        return ['amount' => $amount, 'balance_after' => $balanceAfter];
    }

    private function applyCustomerWalletToPosSale(Sale $sale, Customer $customer, array $activeBranch, float $requestedAmount): float
    {
        if ($requestedAmount <= 0 || !app(SchemaColumnCache::class)->hasColumn('customers', 'wallet_balance') || !app(SchemaColumnCache::class)->hasTable('payments')) {
            return 0.0;
        }

        $customer = Customer::query()->lockForUpdate()->find($customer->id);
        if (!$customer) {
            return 0.0;
        }

        $walletBalance = round(app(CustomerWalletService::class)->balance($customer), 2);
        $saleBalance = round(max(0, (float) ($sale->total ?? 0) - (float) ($sale->amount_paid ?? $sale->paid ?? 0)), 2);
        $amount = min(round($requestedAmount, 2), $walletBalance, $saleBalance);
        if ($amount <= 0) {
            return 0.0;
        }

        $paymentPayload = [
            'sale_id' => $sale->id,
            'customer_id' => $customer->id,
            'reference' => 'WALLET-' . ($sale->receipt_no ?: $sale->id),
            'amount' => $amount,
            'method' => 'Customer Wallet',
            'status' => $amount >= $saleBalance ? 'Completed' : 'Pending',
            'note' => 'Customer wallet credit applied to POS sale.',
            'receipt_no' => $this->generatePaymentReceiptNo(),
            'created_by' => auth()->id(),
        ];

        if (app(SchemaColumnCache::class)->hasColumn('payments', 'wallet_amount')) {
            $paymentPayload['wallet_amount'] = $amount;
        }
        if (app(SchemaColumnCache::class)->hasColumn('payments', 'source')) {
            $paymentPayload['source'] = 'customer_wallet_application';
        }
        if (app(SchemaColumnCache::class)->hasColumn('payments', 'branch_id')) {
            $paymentPayload['branch_id'] = $sale->branch_id ?? $activeBranch['id'];
        }
        if (app(SchemaColumnCache::class)->hasColumn('payments', 'branch_name')) {
            $paymentPayload['branch_name'] = $sale->branch_name ?? $activeBranch['name'];
        }
        if (app(SchemaColumnCache::class)->hasColumn('payments', 'company_id')) {
            $paymentPayload['company_id'] = $sale->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id;
        }
        if (app(SchemaColumnCache::class)->hasColumn('payments', 'user_id')) {
            $paymentPayload['user_id'] = auth()->id();
        }

        $payment = Payment::create($paymentPayload);
        $newPaid = round(min((float) ($sale->total ?? 0), (float) ($sale->amount_paid ?? $sale->paid ?? 0) + $amount), 2);
        $newBalance = round(max(0, (float) ($sale->total ?? 0) - $newPaid), 2);

        $sale->update([
            'paid' => $newPaid,
            'amount_paid' => $newPaid,
            'balance' => $newBalance,
            'payment_status' => $newBalance <= 0 ? 'paid' : 'partial',
            'payment_method' => strtolower((string) ($sale->payment_method ?? '')) === 'wallet'
                ? 'Customer Wallet'
                : trim(((string) ($sale->payment_method ?? 'Cash')) . ' + Customer Wallet'),
        ]);

        app(CustomerWalletService::class)->settleSale(
            $customer,
            $sale,
            $amount,
            'settlement:sale:' . $sale->id . ':payment:' . $payment->id,
            [
                'branch_id' => $payment->branch_id,
                'branch_name' => $payment->branch_name,
                'transaction_reference' => (string) $payment->reference,
                'source_type' => Payment::class,
                'source_id' => $payment->id,
                'transaction_date' => $payment->created_at,
                'created_by' => auth()->id(),
                'description' => 'Customer wallet applied to POS sale.',
            ]
        );
        LedgerService::postCustomerWalletSettlement($sale->fresh(), $payment->fresh());

        return $amount;
    }

    private function resolveStockUnitsForSale(Product $product, array $itemData, float $qty): float
    {
        return InventoryQuantity::resolveSaleStockUnits(
            $product,
            $qty,
            $itemData['unitType'] ?? null,
            isset($itemData['stockUnits']) ? (float) $itemData['stockUnits'] : null
        );
    }

    private function mergeMatchingPosSaleItems(array $items): array
    {
        $merged = [];

        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            $productId = (int) ($item['id'] ?? 0);
            $qty = round(max(0, (float) ($item['qty'] ?? 0)), 2);
            if ($productId <= 0 || $qty <= 0) {
                continue;
            }

            $unitType = strtolower(trim((string) ($item['unitType'] ?? 'unit')));
            $price = round((float) ($item['price'] ?? 0), 2);
            $priceLevel = strtolower(trim((string) ($item['priceLevel'] ?? 'retail')));
            $priceListId = (int) ($item['priceListId'] ?? $item['price_list_id'] ?? 0);
            $discountType = strtolower(trim((string) ($item['discountType'] ?? $item['discount_type'] ?? 'percent')));
            $discountValue = round((float) ($item['discountValue'] ?? $item['discount_value'] ?? ($item['discount'] ?? 0)), 2);
            $discountPercent = $discountType === 'percent'
                ? round(min(100, max(0, $discountValue)), 4)
                : 0.0;
            $tax = round((float) ($item['tax'] ?? 0), 4);

            $key = implode('|', [
                $productId,
                $unitType,
                number_format($price, 2, '.', ''),
                $priceLevel,
                $priceListId,
                $priceLevel === 'list' ? $index : '',
                filter_var($item['manualPrice'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'manual' : 'catalog',
                $discountType,
                number_format($discountValue, 2, '.', ''),
                number_format($discountPercent, 4, '.', ''),
                number_format($tax, 4, '.', ''),
            ]);

            if (!isset($merged[$key])) {
                $item['id'] = $productId;
                $item['qty'] = $qty;
                $item['unitType'] = $unitType;
                $item['price'] = $price;
                $item['priceLevel'] = $priceLevel;
                $item['priceListId'] = $priceListId;
                $item['discountType'] = $discountType;
                $item['discountValue'] = $discountValue;
                $item['discount'] = $discountPercent;
                $item['tax'] = $tax;
                if (isset($item['stockUnits'])) {
                    $item['stockUnits'] = round(max(0, (float) $item['stockUnits']), 2);
                }
                $merged[$key] = $item;
                continue;
            }

            $merged[$key]['qty'] = round(((float) ($merged[$key]['qty'] ?? 0)) + $qty, 2);
            if (isset($item['stockUnits']) || isset($merged[$key]['stockUnits'])) {
                $merged[$key]['stockUnits'] = round(
                    max(0, (float) ($merged[$key]['stockUnits'] ?? 0)) + max(0, (float) ($item['stockUnits'] ?? 0)),
                    2
                );
            }
        }

        return array_values($merged);
    }

    private function generateInvoiceNo() {
        return $this->generateUniqueSaleReference('invoice_no', 'INV-' . strtoupper(Carbon::now()->format('ymd')) . '-');
    }

    private function generateReceiptNo() {
        return $this->generateUniqueSaleReference('receipt_no', 'REC-' . strtoupper(Carbon::now()->format('ymd')) . '-');
    }

    private function generateUniqueSaleReference(string $column, string $prefix): string
    {
        do {
            $candidate = $prefix . strtoupper(Str::random(6));
        } while (Sale::withTrashed()->where($column, $candidate)->exists());

        return $candidate;
    }

    public function convertNumberToWords($number) {
        $hyphen      = '-';
        $conjunction = ' and ';
        $separator   = ', ';
        $negative    = 'negative ';
        $dictionary  = [
            0 => 'zero', 1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine', 10 => 'ten',
            11 => 'eleven', 12 => 'twelve', 13 => 'thirteen', 14 => 'fourteen', 15 => 'fifteen', 16 => 'sixteen', 17 => 'seventeen', 18 => 'eighteen', 19 => 'nineteen',
            20 => 'twenty', 30 => 'thirty', 40 => 'forty', 50 => 'fifty', 60 => 'sixty', 70 => 'seventy', 80 => 'eighty', 90 => 'ninety',
            100 => 'hundred', 1000 => 'thousand', 1000000 => 'million'
        ];

        if (!is_numeric($number)) return "";
        $number = (int) round($number);
        if ($number < 0) return $negative . $this->convertNumberToWords(abs($number));

        $string = $fraction = null;

        switch (true) {
            case $number < 21: $string = $dictionary[$number]; break;
            case $number < 100:
                $tens   = ((int) ($number / 10)) * 10;
                $units  = $number % 10;
                $string = $dictionary[$tens];
                if ($units) $string .= $hyphen . $dictionary[$units];
                break;
            case $number < 1000:
                $hundreds  = (int)($number / 100);
                $remainder = $number % 100;
                $string = $dictionary[$hundreds] . ' ' . $dictionary[100];
                if ($remainder) $string .= $conjunction . $this->convertNumberToWords($remainder);
                break;
            default:
                $baseUnit = pow(1000, floor(log($number, 1000)));
                $numBaseUnits = (int) ($number / $baseUnit);
                $remainder = $number % $baseUnit;
                $string = $this->convertNumberToWords($numBaseUnits) . ' ' . $dictionary[$baseUnit];
                if ($remainder) {
                    $string .= $remainder < 100 ? $conjunction : $separator;
                    $string .= $this->convertNumberToWords($remainder);
                }
                break;
        }
        
        $string = str_replace(" Naira Only", "", $string);
        return ucfirst(trim($string)) . " Naira Only";
    }

    public function returnToPos()
    {
        session()->forget(['cart', 'current_customer', 'applied_discount']);
        return redirect()->route('sales.showPos')->with('success', 'Cart cleared for new transaction.');
    }


public function create()
{
    $customers = $this->scopedCustomers()->get();
    $products = $this->scopedProducts()->get();
    $selected_customer = (string) request()->input('customer_id', session('demo_customer_preview_id', ''));

    return view('Sales.Invoices.create-invoices', compact('customers', 'products', 'selected_customer'));
}

    public function edit($id)
    {
        $sale = $this->findScopedSale($id);
        abort_if(!$sale, 404);
        $sale->loadDocumentItems();

        $customers = $this->scopedCustomers()->get();
        if ($sale->customer_id && !$customers->contains('id', $sale->customer_id)) {
            $currentCustomer = Customer::query()->find($sale->customer_id);
            if ($currentCustomer) {
                $customers = $customers->prepend($currentCustomer)->unique('id')->values();
            }
        }

        $products = $this->scopedProducts()->get();

        return view('Sales.edit', compact('sale', 'customers', 'products'));
    }

    public function update(Request $request, $id)
    {
        $sale = $this->findScopedSale($id);
        abort_if(!$sale, 404);

        $request->validate([
            'customer_id' => 'required|exists:customers,id',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:1',
            'items.*.rate' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0|max:100',
            'items.*.price_level' => 'nullable|in:list,retail,wholesale,special',
        ]);

        $sale->loadDocumentItems();
        \App\Support\SalesPriceLevelAccess::assertItemsSelectable(
            $request->input('items', []),
            auth()->user(),
            $sale->items->toArray()
        );

        DB::transaction(function () use ($request, $sale) {
            $companyId = (int) ($sale->company_id ?: session('current_tenant_id') ?: auth()->user()?->company_id ?? 0);
            $customerId = (int) $request->customer_id;
            $customers = $companyId > 0 && $customerId === (int) $sale->customer_id
                ? Customer::withoutGlobalScope('tenant')->where('company_id', $companyId)
                : $this->scopedCustomers();
            $customer = $customers->whereKey($customerId)->lockForUpdate()->first();
            if (!$customer) {
                throw \Illuminate\Validation\ValidationException::withMessages(['customer_id' => 'Choose a customer in this business and branch.']);
            }
            $sale = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            $branch = ($sale->branch_id || $sale->branch_name)
                ? ['id' => $sale->branch_id, 'name' => $sale->branch_name]
                : $this->getActiveBranchContext();
            $schema = app(SchemaColumnCache::class);
            $lineScope = $schema->filterPayload('sale_items', [
                'company_id' => $companyId ?: null,
                'branch_id' => $branch['id'],
                'branch_name' => $branch['name'],
            ]);
            $existingItems = $sale->documentItems()->lockForUpdate()->get();
            $productsById = [];
            $existingStock = [];
            $companyScopedProduct = function (int $productId) use (&$productsById, $companyId, $schema): ?Product {
                if (!array_key_exists($productId, $productsById)) {
                    $productQuery = Product::withoutGlobalScope('company_id')
                        ->whereKey($productId)
                        ->lockForUpdate();
                    if ($companyId > 0 && $schema->hasColumn('products', 'company_id')) {
                        $productQuery->where('company_id', $companyId);
                    }
                    $productsById[$productId] = $productQuery->first();
                }

                return $productsById[$productId];
            };

            foreach ($existingItems as $existingItem) {
                $productId = (int) ($existingItem->product_id ?? 0);
                if ($productId <= 0) {
                    continue;
                }

                $product = $companyScopedProduct($productId);
                if (!$product) {
                    continue;
                }

                $stockUnits = (float) ($existingItem->stock_units ?? 0);
                if ($stockUnits <= 0) {
                    $stockUnits = InventoryQuantity::resolveSaleStockUnits(
                        $product,
                        (float) ($existingItem->qty ?? 0),
                        $existingItem->unit_type ?? null
                    );
                }
                $existingStock[$productId] = ($existingStock[$productId] ?? 0) + $stockUnits;
            }

            $requestedStock = [];
            $lines = collect($request->items)->map(function ($item) use (
                $lineScope,
                $companyScopedProduct,
                $existingItems,
                &$requestedStock,
                $schema
            ) {
                $productId = (int) $item['product_id'];
                $product = $companyScopedProduct($productId);
                if (!$product) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => 'One of the selected products could not be found in this business.',
                    ]);
                }

                $existingItem = $existingItems->firstWhere('product_id', $productId);
                $unitType = trim((string) ($item['unit_type'] ?? ''));
                if ($unitType === '') {
                    $unitType = (string) ($existingItem->unit_type ?? $product->unit_type ?? 'unit');
                }
                $quantity = (float) $item['quantity'];
                $stockUnits = InventoryQuantity::resolveSaleStockUnits($product, $quantity, $unitType);
                $requestedStock[$productId] = ($requestedStock[$productId] ?? 0) + $stockUnits;
                $subtotal = round((float) $item['quantity'] * (float) $item['rate'], 2);
                $discount = (float) ($item['discount'] ?? 0);

                $line = $lineScope + [
                    'product_id' => $item['product_id'],
                    'price_level' => $item['price_level'] ?? 'retail',
                    'qty' => $item['quantity'],
                    'unit_price' => $item['rate'],
                    'discount' => $discount,
                    'subtotal' => $subtotal,
                    'total_price' => round($subtotal * (1 - $discount / 100), 2),
                ];
                if ($schema->hasColumn('sale_items', 'unit_type')) {
                    $line['unit_type'] = $unitType;
                }
                if ($schema->hasColumn('sale_items', 'stock_units')) {
                    $line['stock_units'] = $stockUnits;
                }
                if ($schema->hasColumn('sale_items', 'unit_cost')) {
                    $line['unit_cost'] = SaleItem::costPerSaleUnit($product, $quantity, $unitType, $stockUnits);
                }

                return $schema->filterPayload('sale_items', $line);
            });

            foreach ($requestedStock as $productId => $quantity) {
                $product = $productsById[$productId];
                $availableStock = (float) $this->branchInventory->getAvailableStock($product, $branch);
                $availableAfterReturningSaleItems = $availableStock + (float) ($existingStock[$productId] ?? 0);
                if ($quantity > $availableAfterReturningSaleItems) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => "Insufficient stock for {$product->name}. Available: {$availableAfterReturningSaleItems}, requested: {$quantity}.",
                    ]);
                }
            }

            $subtotal = (float) $lines->sum('subtotal');
            $lineTotal = (float) $lines->sum('total_price');
            $total = round($lineTotal + (float) ($sale->tax ?? 0) + (float) ($sale->shipping_cost ?? 0), 2);
            $paid = max(0, (float) ($sale->amount_paid ?? $sale->paid ?? 0));
            $balance = round(max(0, $total - $paid), 2);
            $warning = app(CustomerReceivables::class)->creditLimitWarning($customer, $companyId, $balance, (int) $sale->id);
            if ($warning) {
                throw \Illuminate\Validation\ValidationException::withMessages(['customer_id' => 'This sale would exceed the customer credit limit by '.number_format($warning['excess'], 2).'.']);
            }

            $sale->update([
                'customer_id' => $customer->id,
                'customer_name' => $customer->customer_name ?? $customer->name,
                'reference_no' => trim((string) $request->reference_no) ?: ('REF-' . now()->format('ymd') . '-' . strtoupper(Str::random(4))),
                'subtotal' => $subtotal,
                'discount' => round($subtotal - $lineTotal, 2),
                'total' => $total,
                'balance' => $balance,
                'payment_status' => $balance <= 0 ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'),
            ]);

            $sale->documentItems()->delete();
            $sale->items()->createMany($lines->all());

            foreach (array_unique(array_merge(array_keys($existingStock), array_keys($requestedStock))) as $productId) {
                $stockDelta = (float) ($existingStock[$productId] ?? 0) - (float) ($requestedStock[$productId] ?? 0);
                if (abs($stockDelta) < 0.0001) {
                    continue;
                }

                $product = $productsById[$productId] ?? null;
                if (!$product) {
                    throw new \RuntimeException('A product on this sale could not be found while updating inventory.');
                }

                $stockUpdates = [
                    'stock' => DB::raw('COALESCE(stock, 0) + '.$stockDelta),
                    'updated_at' => now(),
                ];
                if ($schema->hasColumn('products', 'stock_quantity')) {
                    $stockUpdates['stock_quantity'] = DB::raw('COALESCE(stock_quantity, 0) + '.$stockDelta);
                }

                $stockUpdate = DB::table('products')->where('id', $product->id);
                if ($companyId > 0 && $schema->hasColumn('products', 'company_id')) {
                    $stockUpdate->where('company_id', $companyId);
                }
                if ($stockDelta < 0) {
                    $stockUpdate->where('stock', '>=', abs($stockDelta));
                }
                if ($stockUpdate->update($stockUpdates) === 0) {
                    throw new \RuntimeException("Insufficient stock for {$product->name}. Negative stock is not allowed.");
                }

                if (!empty($branch['id']) && $schema->hasTable('product_branch_stocks')) {
                    $this->branchInventory->adjustBranchStock(
                        $product->fresh(),
                        $stockDelta,
                        $branch,
                        $companyId > 0 ? $companyId : (int) ($product->company_id ?? 0)
                    );
                    $this->syncGlobalStockFromBranches($product->fresh());
                }

                $this->recordEditedSaleStockMovement(
                    $product,
                    abs($stockDelta),
                    $stockDelta > 0 ? 'in' : 'out',
                    $sale,
                    $companyId,
                    $branch
                );
            }

            LedgerService::postSale($sale->fresh());
        });

        return redirect()->route('sales.index')->with('success', "Invoice #{$sale->invoice_no} updated.");
    }

    private function posProductShelfRankingQuery(array $activeBranch): ?\Illuminate\Database\Query\Builder
    {
        if (!app(SchemaColumnCache::class)->hasTable('sale_items') || !app(SchemaColumnCache::class)->hasTable('sales')) {
            return null;
        }

        if (!app(SchemaColumnCache::class)->hasColumn('sale_items', 'product_id')) {
            return null;
        }

        $saleJoinColumn = app(SchemaColumnCache::class)->hasColumn('sale_items', 'sale_id')
            ? 'sale_id'
            : (app(SchemaColumnCache::class)->hasColumn('sale_items', 'order_id') ? 'order_id' : null);
        if (!$saleJoinColumn) {
            return null;
        }

        $dateExpression = app(SchemaColumnCache::class)->hasColumn('sales', 'created_at')
            ? 'sales.created_at'
            : (app(SchemaColumnCache::class)->hasColumn('sales', 'order_date') ? 'sales.order_date' : 'sale_items.created_at');

        $quantityExpression = app(SchemaColumnCache::class)->hasTable('products')
            ? InventoryQuantity::saleStockUnitsExpression('sale_items', 'sale_products')
            : InventoryQuantity::saleItemQuantityColumn('sale_items');

        $ranking = DB::table('sale_items')
            ->join('sales', "sale_items.{$saleJoinColumn}", '=', 'sales.id')
            ->join('products as sale_products', 'sale_items.product_id', '=', 'sale_products.id')
            ->whereNotNull('sale_items.product_id')
            ->selectRaw("sale_items.product_id, MAX({$dateExpression}) as last_sold_at")
            ->selectRaw("COALESCE(SUM({$quantityExpression}), 0) as sold_rank_qty")
            ->groupBy('sale_items.product_id');

        $this->applyTenantScope($ranking, 'sales');

        $branchId = trim((string) ($activeBranch['id'] ?? ''));
        $branchName = trim((string) ($activeBranch['name'] ?? ''));
        if ($branchId !== '' || $branchName !== '') {
            $ranking->where(function ($query) use ($branchId, $branchName) {
                $matched = false;

                if ($branchId !== '' && app(SchemaColumnCache::class)->hasColumn('sales', 'branch_id')) {
                    $query->where('sales.branch_id', $branchId);
                    $matched = true;
                }

                if ($branchName !== '' && app(SchemaColumnCache::class)->hasColumn('sales', 'branch_name')) {
                    $method = $matched ? 'orWhere' : 'where';
                    $query->{$method}('sales.branch_name', $branchName);
                }
            });
        }

        return $ranking;
    }

    private function authorizePosCreditSale(Sale $sale, string $attempt, array $lines, array $warning): ?\Illuminate\Http\JsonResponse
    {
        $approvalQuery = null;
        if ($attempt !== '' && (int) $sale->company_id > 0) {
            $items = array_map(static function (array $line) {
                $item = $line['model'];

                return [
                    'product_id' => (int) $item->product_id,
                    'name' => $line['product_name'],
                    'quantity' => (float) $item->qty,
                    'unit' => $item->unit_type ?? 'unit',
                    'stock_units' => (float) $item->stock_units,
                    'price' => round((float) $item->unit_price, 2),
                    'tax_rate' => (float) $line['tax_percent'],
                    'total' => round((float) $item->total_price, 2),
                ];
            }, $lines);
            $fingerprint = hash('sha256', json_encode([
                $attempt, (int) $sale->customer_id, $sale->branch_id ?: $sale->branch_name,
                $sale->source_type, $sale->source_id, $items, $warning,
            ], JSON_THROW_ON_ERROR));
            $key = ['company_id' => $sale->company_id, 'requested_by' => auth()->id(), 'fingerprint' => $fingerprint];
            $approvalQuery = DB::table('pos_credit_approvals')->where($key);
            $approval = (clone $approvalQuery)->lockForUpdate()->first();
            if ($approval?->status === 'approved') {
                $approvalQuery->update(['status' => 'used', 'sale_id' => $sale->id, 'updated_at' => now()]);

                return null;
            }
        }

        DB::rollBack();

        $message = 'This sale would exceed the customer credit limit of '
            . number_format($warning['credit_limit'], 2) . ' by ' . number_format($warning['excess'], 2)
            . '. Contact the Admin for approval.';
        if ($approvalQuery !== null) {
            // The attempted sale was rolled back. Persist only the review request.
            DB::table('pos_credit_approvals')->insertOrIgnore($key + [
                'customer_id' => $sale->customer_id,
                'branch_id' => $sale->branch_id,
                'branch_name' => $sale->branch_name,
                'details' => json_encode(['customer' => $warning['customer'], 'items' => $items], JSON_THROW_ON_ERROR),
                'credit_amount' => $warning['new_credit'],
                'projected_outstanding' => $warning['projected_outstanding'],
                'credit_limit' => $warning['credit_limit'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $approval = $approvalQuery->first();
            if ($approval) {
                $message .= $approval->status === 'rejected'
                    ? ' Request #'.$approval->id.' was rejected.'
                    : ' Request #'.$approval->id.'. After approval, retry checkout with the same cart.';
            }
        }

        return response()->json([
            'success' => false,
            'message' => $message,
            'credit_limit_warning' => $warning,
            'credit_approval_id' => $approval->id ?? null,
            'credit_approval_status' => $approval->status ?? null,
        ], 422);
    }

    private function getActiveBranchContext(): array
    {
        $branchId = session('active_branch_id');
        $branchName = session('active_branch_name');

        if (!$branchId && !$branchName && app(SchemaColumnCache::class)->hasTable('settings')) {
            $branch = app(\App\Support\ActiveBranchResolver::class)->resolvePostingBranch($this->tenantCompanyId());
            $branchId = $branch['id'] ?? null;
            $branchName = $branch['name'] ?? null;
        }

        return [
            'id' => $branchId !== null ? (string) $branchId : null,
            'name' => $branchName ? (string) $branchName : null,
        ];
    }

    private function normalizeSplitDetails(mixed $splitDetails): array
    {
        if (!is_array($splitDetails)) {
            return [];
        }

        $transferAccountId = !empty($splitDetails['transfer_account_id'])
            ? (int) $splitDetails['transfer_account_id']
            : (!empty($splitDetails['card_account_id']) ? (int) $splitDetails['card_account_id'] : null);
        $cardAccountId = !empty($splitDetails['card_account_id'])
            ? (int) $splitDetails['card_account_id']
            : $transferAccountId;

        return [
            'cash' => (float) ($splitDetails['cash'] ?? 0),
            'card' => (float) ($splitDetails['pos'] ?? $splitDetails['card'] ?? 0),
            'transfer' => (float) ($splitDetails['bank'] ?? $splitDetails['transfer'] ?? 0),
            'card_account_id' => $cardAccountId,
            'transfer_account_id' => $transferAccountId,
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // POS Stock Returns
    // ─────────────────────────────────────────────────────────────

    public function showPosReturn(Request $request)
    {
        $query = Sale::with(['customer', 'items.product']);
        $this->applyTenantScope($query, 'sales');
        $this->applyBranchScope($query, 'sales');

        // Filter to POS sales only
        if (app(SchemaColumnCache::class)->hasColumn('sales', 'terminal_id')) {
            $query->whereNotNull('terminal_id');
        } elseif (app(SchemaColumnCache::class)->hasColumn('sales', 'payment_details')) {
            $query->where(function ($builder) {
                $builder->where('payment_details->source', 'pos')
                    ->orWhere('payment_details', 'like', '%"source":"pos"%');
            });
        }

        $sales = $query->orderByDesc('created_at')->get();

        $selectedSale = null;
        if ($request->filled('sale_id')) {
            $selectedSale = $this->findScopedSale((int) $request->sale_id, ['items.product']);
        }

        return view('pos.return', compact('sales', 'selectedSale'));
    }

    public function storePosReturn(Request $request)
    {
        $request->validate([
            'sale_id'     => 'required|exists:sales,id',
            'return_date' => 'required|date',
            'items'       => 'required|array|min:1',
            'items.*.qty' => 'nullable|numeric|min:0|decimal:0,2',
        ]);

        DB::transaction(function () use ($request) {
            $saleQuery = Sale::with('items.product');
            $this->applyTenantScope($saleQuery, 'sales');
            $this->applyBranchScope($saleQuery, 'sales');
            $sale = $saleQuery->lockForUpdate()->findOrFail((int) $request->sale_id);
            $companyId  = (int) ($sale->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
            $activeBranch = $this->getActiveBranchContext();
            $branchCtx  = [
                'id' => $sale->branch_id ? (string) $sale->branch_id : ($activeBranch['id'] ?? null),
                'name' => $sale->branch_name ? (string) $sale->branch_name : ($activeBranch['name'] ?? null),
            ];
            $totalAmount = 0;
            $stockCost = 0.0;
            $returnLines = [];
            $creditNoteColumns = array_flip(Schema::getColumnListing('credit_notes'));

            foreach ($request->items as $productId => $data) {
                $qty = (float) ($data['qty'] ?? 0);
                if ($qty <= 0) {
                    continue;
                }

                $remainingSoldQty = (float) $sale->items
                    ->where('product_id', (int) $productId)
                    ->sum(fn ($item) => (float) ($item->qty ?? 0));

                if ($qty > $remainingSoldQty) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => 'Return quantity cannot exceed the remaining sold quantity.',
                    ]);
                }

                $unitPrice = (float) ($data['unit_price'] ?? 0);
                $returnLines[(int) $productId] = [
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'unit_type' => $data['unit_type'] ?? 'unit',
                    'line_total' => round($qty * $unitPrice, 2),
                ];
                $totalAmount += $returnLines[(int) $productId]['line_total'];
            }

            if (empty($returnLines)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'items' => 'Enter at least one return quantity before processing the return.',
                ]);
            }

            // Insert credit_notes header
            $cnInsert = [
                'sale_id'      => $sale->id,
                'credit_date'  => $request->return_date,
                'total_amount' => 0,
                'created_at'   => now(),
                'updated_at'   => now(),
            ];
            if (isset($creditNoteColumns['credit_note_no'])) {
                $cnInsert['credit_note_no'] = 'CN-' . strtoupper(Str::random(8));
            }
            if (isset($creditNoteColumns['note'])) {
                $cnInsert['note'] = $request->input('note', 'POS Stock Return');
            }
            if (isset($creditNoteColumns['notes'])) {
                $cnInsert['notes'] = $request->input('note', 'POS Stock Return');
            }
            if (isset($creditNoteColumns['company_id'])) {
                $cnInsert['company_id'] = $companyId;
            }
            if (isset($creditNoteColumns['branch_id'])) {
                $cnInsert['branch_id'] = $branchCtx['id'];
            }
            if (isset($creditNoteColumns['branch_name'])) {
                $cnInsert['branch_name'] = $branchCtx['name'];
            }
            if (isset($creditNoteColumns['user_id'])) {
                $cnInsert['user_id'] = auth()->id();
            }
            $creditNoteId = DB::table('credit_notes')->insertGetId(array_intersect_key($cnInsert, $creditNoteColumns));

            foreach ($returnLines as $productId => $data) {
                $qty = (float) $data['qty'];
                $unitPrice = (float) $data['unit_price'];
                $unitType = $data['unit_type'];
                $lineTotal = (float) $data['line_total'];

                $creditNoteItem = [
                    'credit_note_id' => $creditNoteId,
                    'product_id'     => $productId,
                    'qty'            => $qty,
                    'quantity'       => $qty,
                    'unit_type'      => $unitType,
                    'unit_price'     => $unitPrice,
                    'total_price'    => $lineTotal,
                    'subtotal'       => $lineTotal,
                    'company_id'     => $companyId,
                    'branch_id'      => $branchCtx['id'],
                    'branch_name'    => $branchCtx['name'],
                    'user_id'        => auth()->id(),
                    'created_at'     => now(),
                    'updated_at'     => now(),
                ];
                $creditNoteItemColumns = array_flip(Schema::getColumnListing('credit_note_items'));
                DB::table('credit_note_items')->insert(array_intersect_key($creditNoteItem, $creditNoteItemColumns));

                $sourceLines = $sale->items->where('product_id', (int) $productId)->sortBy('id');
                $returnedCost = LedgerService::returnedStockCost($sourceLines, $qty);
                $this->reduceSaleItemsForReturn($sale, (int) $productId, $qty);

                // Return stock
                $product = Product::lockForUpdate()->find((int) $productId);
                if ($product) {
                    $stockCost += $returnedCost;
                    $stockUnits = InventoryQuantity::resolveSaleStockUnits(
                        $product,
                        $qty,
                        $unitType,
                        null
                    );
                    Product::setInventoryContext('Stock Return');
                    $product->increment('stock', $stockUnits);
                    if (app(SchemaColumnCache::class)->hasColumn('products', 'stock_quantity')) {
                        $product->increment('stock_quantity', $stockUnits);
                    }
                    $product->refresh();
                    $this->branchInventory->adjustBranchStock(
                        $product,
                        $stockUnits,
                        $branchCtx,
                        $companyId
                    );
                }
            }

            // Update credit_notes total
            if (isset($creditNoteColumns['total_amount'])) {
                DB::table('credit_notes')->where('id', $creditNoteId)->update(['total_amount' => $totalAmount]);
            }
            // Post against the original payment state before recalculating the sale.
            LedgerService::postSalesReturn(
                (int) $creditNoteId,
                $totalAmount,
                'CN-' . $creditNoteId,
                $request->return_date
            );
            LedgerService::postReturnedStockCost((int) $creditNoteId, $sale->id, $companyId, $stockCost, $request->return_date, $branchCtx);
            $originalSaleWasPaid = strtolower((string) ($sale->payment_status ?? '')) === 'paid'
                || round((float) ($sale->balance ?? 0), 2) <= 0;
            if ($totalAmount > 0 && $originalSaleWasPaid && !empty($sale->customer_id)
                && app(SchemaColumnCache::class)->hasColumn('customers', 'wallet_balance')) {
                $returnCustomer = Customer::query()->lockForUpdate()->find((int) $sale->customer_id);
                if ($returnCustomer) {
                    app(CustomerWalletService::class)->creditSalesReturn(
                        $returnCustomer,
                        $totalAmount,
                        'CN-' . $creditNoteId,
                        (int) $creditNoteId,
                        [
                            'branch_id' => $branchCtx['id'] ?? null,
                            'branch_name' => $branchCtx['name'] ?? null,
                            'transaction_date' => $request->return_date,
                            'created_by' => auth()->id(),
                            'description' => 'Approved POS sales return credited to customer wallet.',
                        ]
                    );
                }
            }
            $this->recalculateSaleAfterReturn($sale);
        });

        return redirect()->route('pos.sales')->with('success', 'POS return processed successfully.');
    }

    private function reduceSaleItemsForReturn(Sale $sale, int $productId, float $returnQty): void
    {
        $remainingReturnQty = round(max(0, $returnQty), 4);
        if ($remainingReturnQty <= 0) {
            return;
        }

        $items = $sale->items
            ->where('product_id', $productId)
            ->sortBy('id');

        foreach ($items as $item) {
            if ($remainingReturnQty <= 0) {
                break;
            }

            $currentQty = (float) ($item->qty ?? 0);
            if ($currentQty <= 0) {
                continue;
            }

            $deductQty = min($currentQty, $remainingReturnQty);
            $newQty = round($currentQty - $deductQty, 4);

            if ($newQty <= 0) {
                $item->delete();
            } else {
                $lineSubtotal = round($newQty * (float) ($item->unit_price ?? 0), 2);
                $discountPercent = (float) ($item->discount ?? 0);
                $taxPercent = (float) ($item->tax ?? 0);
                $discountAmount = round($lineSubtotal * ($discountPercent / 100), 2);
                $taxAmount = round(($lineSubtotal - $discountAmount) * ($taxPercent / 100), 2);

                $updates = ['qty' => $newQty];
                if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'stock_units')) {
                    $stockUnits = (float) ($item->stock_units ?? 0);
                    $unitStock = $currentQty > 0 ? $stockUnits / $currentQty : 0;
                    $updates['stock_units'] = round(max(0, $stockUnits - ($unitStock * $deductQty)), 2);
                }
                if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'subtotal')) {
                    $updates['subtotal'] = $lineSubtotal;
                }
                if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'total_price')) {
                    $updates['total_price'] = round(($lineSubtotal - $discountAmount) + $taxAmount, 2);
                }

                $item->update($updates);
            }

            $remainingReturnQty = round($remainingReturnQty - $deductQty, 4);
        }

        $sale->unsetRelation('items');
        $sale->load('items.product');
    }

    private function recalculateSaleAfterReturn(Sale $sale): void
    {
        $sale->refresh();
        $items = $sale->items()->get();

        $subtotal = round($items->sum(function ($item) {
            if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'subtotal') && $item->subtotal !== null) {
                return (float) $item->subtotal;
            }

            return (float) ($item->qty ?? 0) * (float) ($item->unit_price ?? 0);
        }), 2);

        $lineTotal = round($items->sum(function ($item) {
            if (app(SchemaColumnCache::class)->hasColumn('sale_items', 'total_price')) {
                return (float) DB::table('sale_items')->where('id', $item->id)->value('total_price');
            }

            return (float) ($item->qty ?? 0) * (float) ($item->unit_price ?? 0);
        }), 2);

        $discount = (float) ($sale->discount ?? 0);
        $tax = (float) ($sale->tax ?? 0);
        $shipping = (float) ($sale->shipping_cost ?? 0);
        $newTotal = $items->isEmpty()
            ? 0.0
            : max(0, round(($lineTotal > 0 ? $lineTotal : $subtotal) + $tax + $shipping - $discount, 2));
        $currentPaid = (float) ($sale->amount_paid ?? $sale->paid ?? 0);
        $newPaid = min($currentPaid, $newTotal);
        $newBalance = max(0, round($newTotal - $newPaid, 2));

        $updates = [];
        if (app(SchemaColumnCache::class)->hasColumn('sales', 'subtotal')) {
            $updates['subtotal'] = $subtotal;
        }
        if (app(SchemaColumnCache::class)->hasColumn('sales', 'total')) {
            $updates['total'] = $newTotal;
        }
        if (app(SchemaColumnCache::class)->hasColumn('sales', 'amount_paid')) {
            $updates['amount_paid'] = $newPaid;
        }
        if (app(SchemaColumnCache::class)->hasColumn('sales', 'paid')) {
            $updates['paid'] = $newPaid;
        }
        if (app(SchemaColumnCache::class)->hasColumn('sales', 'balance')) {
            $updates['balance'] = $newBalance;
        }
        if (app(SchemaColumnCache::class)->hasColumn('sales', 'payment_status')) {
            $updates['payment_status'] = $newBalance <= 0 ? 'paid' : ($newPaid > 0 ? 'partial' : 'unpaid');
        }

        if (!empty($updates)) {
            $sale->update($updates);
        }
    }
}
