<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Account;
use App\Models\Bank;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Signature;
use App\Models\Product;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\CustomerCreditLimitExceededNotification;
use App\Services\DeletedInvoiceService;
use App\Services\JournalService;
use App\Support\BranchInventoryService;
use App\Support\GeoCurrency;
use App\Support\InventoryQuantity;
use App\Support\LedgerService as LedgerPostingService;
use App\Support\PriceListUsage;
use App\Support\TenantOwnershipScope;
use App\Services\CustomerWalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Carbon\Carbon;

class InvoiceController extends Controller
{
    public function __construct(
        private readonly BranchInventoryService $branchInventory,
        private readonly JournalService $journalService,
        private readonly PriceListUsage $priceListUsage,
    ) {
    }

    private function creditLimitWarningResponse(Request $request, Customer $customer, float $newCreditAmount, ?int $excludeSaleId = null)
    {
        $customerQuery = Customer::query()->whereKey($customer->id);
        $this->applyTenantScope($customerQuery, 'customers');
        $customer = $customerQuery->lockForUpdate()->firstOrFail();
        $warning = app(\App\Support\CustomerReceivables::class)->creditLimitWarning(
            $customer,
            (int) (session('current_tenant_id') ?? $request->user()?->company_id ?? 0),
            $newCreditAmount,
            $excludeSaleId
        );

        return $warning ? back()->withInput()->with('credit_limit_warning', $warning) : null;
    }

    private function notifyCreditLimitExceeded(Customer $customer, array $creditWarning): void
    {
        $owners = User::query()
            ->where(function ($query) {
                $query->whereIn('role', ['owner', 'admin', 'administrator', 'super_admin'])
                    ->orWhereHas('role', fn ($roleQuery) => $roleQuery->whereIn('name', ['owner', 'admin', 'administrator', 'super_admin']));
            });

        if (Schema::hasColumn('users', 'company_id') && !empty($customer->company_id)) {
            $owners->where('company_id', $customer->company_id);
        }

        foreach ($owners->get() as $owner) {
            $owner->notify(new CustomerCreditLimitExceededNotification($customer, $creditWarning));
        }
    }

    private function syncGlobalStockFromBranches(Product $product): void
    {
        if (!Schema::hasTable('product_branch_stocks')) {
            return;
        }

        $branchStockTotal = (float) $product->branchStocks()->sum('quantity');

        $updates = [
            'stock' => max(0, $branchStockTotal),
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('products', 'stock_quantity')) {
            $updates['stock_quantity'] = max(0, $branchStockTotal);
        }

        DB::table('products')
            ->where('id', $product->id)
            ->update($updates);
    }

    private function decrementSellableStock(Product $product, float $quantity, Sale $sale, SaleItem $saleItem, ?array $branch = null): void
    {
        if ($quantity <= 0) {
            return;
        }

        $branch = $branch ?: $this->getActiveBranchContext();
        $hasBranchContext = !empty($branch['id']) && Schema::hasTable('product_branch_stocks');

        if ($hasBranchContext) {
            $branchAvailable = (float) $this->branchInventory->getAvailableStock($product, $branch);

            if ($branchAvailable < $quantity) {
                throw new \RuntimeException("Insufficient stock for {$product->name}. Negative stock is not allowed.");
            }

            $updates = [
                'stock' => DB::raw('GREATEST(COALESCE(stock, 0) - ' . $quantity . ', 0)'),
                'updated_at' => now(),
            ];

            if (Schema::hasColumn('products', 'stock_quantity')) {
                $updates['stock_quantity'] = DB::raw('GREATEST(COALESCE(stock_quantity, 0) - ' . $quantity . ', 0)');
            }

            DB::table('products')
                ->where('id', $product->id)
                ->update($updates);

            $this->writeInventoryHistorySale($product, $quantity, $sale, $saleItem, $branch);
            return;
        }

        $updates = [
            'stock' => DB::raw('stock - ' . $quantity),
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('products', 'stock_quantity')) {
            $updates['stock_quantity'] = DB::raw('stock_quantity - ' . $quantity);
        }

        $updated = DB::table('products')
            ->where('id', $product->id)
            ->where('stock', '>=', $quantity)
            ->update($updates);

        if ($updated === 0) {
            throw new \RuntimeException("Insufficient stock for {$product->name}. Negative stock is not allowed.");
        }

        $this->writeInventoryHistorySale($product, $quantity, $sale, $saleItem, $branch);
    }

    private function writeInventoryHistorySale(Product $product, float $quantity, Sale $sale, SaleItem $saleItem, ?array $branch = null): void
    {
        if (!Schema::hasTable('inventory_history')) {
            return;
        }

        $branch     = $branch ?: $this->getActiveBranchContext();
        $companyId  = (int) ($product->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);

        $row = [
            'product_id' => $product->id,
            'quantity'   => $quantity,
            'type'       => 'out',
            'reference'  => 'Sales',
            'user_id'    => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (Schema::hasColumn('inventory_history', 'company_id') && $companyId > 0) {
            $row['company_id'] = $companyId;
        }
        if (!empty($branch['id']) && Schema::hasColumn('inventory_history', 'branch_id')) {
            $row['branch_id'] = $branch['id'];
        }
        if (!empty($branch['name']) && Schema::hasColumn('inventory_history', 'branch_name')) {
            $row['branch_name'] = $branch['name'];
        }
        if (Schema::hasColumn('inventory_history', 'remarks')) {
            $row['remarks'] = json_encode([
                'sale_id' => $sale->id,
                'sale_item_id' => $saleItem->id,
                'invoice_no' => $sale->invoice_no,
            ], JSON_THROW_ON_ERROR);
        }
        DB::table('inventory_history')->insert($row);
    }

    private function incrementSellableStock(Product $product, float $quantity, ?array $branch = null): void
    {
        if ($quantity <= 0) {
            return;
        }

        $updates = [
            'stock' => DB::raw('stock + ' . $quantity),
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('products', 'stock_quantity')) {
            $updates['stock_quantity'] = DB::raw('stock_quantity + ' . $quantity);
        }

        DB::table('products')
            ->where('id', $product->id)
            ->update($updates);

        $branch = $branch ?: $this->getActiveBranchContext();
        if (!empty($branch['id']) && Schema::hasTable('product_branch_stocks')) {
            $this->syncGlobalStockFromBranches($product->fresh());
        }
    }

    private function recordInvoiceEditStockMovement(
        Product $product,
        float $quantity,
        string $type,
        Sale $sale,
        int $companyId,
        ?array $branch
    ): void {
        if ($quantity <= 0 || ! Schema::hasTable('inventory_history')) {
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
        if (Schema::hasColumn('inventory_history', 'company_id') && $companyId > 0) {
            $row['company_id'] = $companyId;
        }
        if (! empty($branch['id']) && Schema::hasColumn('inventory_history', 'branch_id')) {
            $row['branch_id'] = $branch['id'];
        }
        if (! empty($branch['name']) && Schema::hasColumn('inventory_history', 'branch_name')) {
            $row['branch_name'] = $branch['name'];
        }
        if (Schema::hasColumn('inventory_history', 'remarks')) {
            $row['remarks'] = json_encode([
                'sale_id' => $sale->id,
                'invoice_no' => $sale->invoice_no,
            ], JSON_THROW_ON_ERROR);
        }

        DB::table('inventory_history')->insert($row);
    }

    private function recordInvoiceEditActivity(Sale $sale, iterable $beforeItems, iterable $afterItems, float $beforeTotal, float $afterTotal): void
    {
        if (!Schema::hasTable('activities')) {
            return;
        }

        $formatLines = static function (iterable $items): string {
            return collect($items)->map(function ($item) {
                $value = static fn (string $key, mixed $default = null) => is_array($item)
                    ? ($item[$key] ?? $default)
                    : ($item->{$key} ?? $default);
                $name = trim((string) $value('product_name', $value('name', 'Item')));
                $quantity = (float) $value('qty', $value('quantity', 0));
                $price = (float) $value('unit_price', $value('rate', 0));

                return Str::limit($name, 24).':'.rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.')
                    .' x '.number_format($price, 2, '.', '');
            })->implode('; ');
        };
        $description = 'Invoice edited. Total: '.number_format($beforeTotal, 2, '.', '')
            .' -> '.number_format($afterTotal, 2, '.', '')
            .'. Previous: '.$formatLines($beforeItems)
            .'. Current: '.$formatLines($afterItems).'.';

        $activityPayload = [
            'user_id' => auth()->id(),
            'description' => Str::limit($description, 255, '...'),
        ];
        foreach ([
            'company_id' => $sale->company_id,
            'branch_id' => $sale->branch_id,
            'branch_name' => $sale->branch_name,
        ] as $column => $value) {
            if (Schema::hasColumn('activities', $column)) {
                $activityPayload[$column] = $value;
            }
        }

        $sale->activities()->create($activityPayload);
    }

    private function invoicePaymentMethod(float $paidAmount, ?Sale $sale = null): string
    {
        $received = $sale ? (float) ($this->resolveAppliedPaymentAmount($sale) ?? 0) : 0;
        if ($paidAmount <= 0 && $received <= 0) {
            return 'credit';
        }
        $existing = trim((string) ($sale?->payment_method ?? ''));
        return in_array(strtolower($existing), ['', 'manual', 'send', 'credit', 'unspecified'], true)
            ? 'unspecified' : $existing;
    }

    private function ignoredAppliedPaymentStatuses(): array
    {
        return ['failed', 'cancelled', 'pending approval'];
    }

    private function resolveAppliedPaymentAmount(Sale $sale): ?float
    {
        if (!Schema::hasTable('payments') || empty($sale->id)) {
            return null;
        }

        $ignoredStatuses = $this->ignoredAppliedPaymentStatuses();

        if ($sale->relationLoaded('payments')) {
            $payments = collect($sale->payments)->filter(function ($payment) use ($ignoredStatuses) {
                $status = strtolower(trim((string) ($payment->status ?? '')));
                return !in_array($status, $ignoredStatuses, true);
            });

            if ($payments->isEmpty()) {
                return null;
            }

            return (float) $payments->sum(fn ($payment) => (float) ($payment->amount ?? 0));
        }

        $paymentQuery = DB::table('payments')->where('sale_id', $sale->id);

        if (Schema::hasColumn('payments', 'company_id')) {
            $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
            if ($companyId > 0) {
                $paymentQuery->where('company_id', $companyId);
            }
        }

        if (Schema::hasColumn('payments', 'status')) {
            foreach ($ignoredStatuses as $ignoredStatus) {
                $paymentQuery->whereRaw('LOWER(COALESCE(status, "")) <> ?', [$ignoredStatus]);
            }
        }

        $paymentSum = (float) $paymentQuery->sum('amount');

        return $paymentSum > 0 ? $paymentSum : null;
    }

    private function applyComputedInvoiceState(Sale $sale): Sale
    {
        $financials = $this->normalizeInvoiceFinancials($sale);
        $sale->effective_total = $financials['total'];
        $sale->effective_paid = $financials['paid'];
        $sale->effective_balance = $financials['balance'];
        $sale->effective_payment_status = $financials['status'];

        return $sale;
    }

    private function normalizeInvoiceFinancials(Sale $sale): array
    {
        $total = max(0, (float) ($sale->total ?? 0));

        $storedPaid = max(0, (float) ($sale->amount_paid ?? $sale->paid ?? 0));
        $storedBalanceRaw = $sale->balance;
        $hasStoredBalance = $storedBalanceRaw !== null && $storedBalanceRaw !== '';
        $storedBalance = $hasStoredBalance ? max(0, (float) $storedBalanceRaw) : null;
        $storedStatus = strtolower(trim((string) ($sale->payment_status ?? '')));

        // If the stored record explicitly shows fully paid (balance = 0 or status = paid),
        // trust it directly — don't let a stale partial sum from the payments table override it.
        if ($storedStatus === 'paid' || ($hasStoredBalance && $storedBalance <= 0.0001)) {
            return [
                'total'  => $total,
                'paid'   => $total,
                'balance' => 0.0,
                'status' => 'paid',
            ];
        }

        $appliedPaymentAmount = $this->resolveAppliedPaymentAmount($sale);
        $computedBalance = max(0, $total - $storedPaid);

        if ($appliedPaymentAmount !== null) {
            $effectivePaid = min($total, max(0, $appliedPaymentAmount));
            $effectiveBalance = max(0, $total - $effectivePaid);
        } else {
            $effectiveBalance = $hasStoredBalance ? min($total, $storedBalance) : $computedBalance;
            $effectivePaid = min($total, max(0, $total - $effectiveBalance));

            if (!$hasStoredBalance && $storedPaid > 0) {
                $effectivePaid = min($total, $storedPaid);
                $effectiveBalance = max(0, $total - $effectivePaid);
            }
        }

        $effectiveStatus = $effectiveBalance <= 0.0001
            ? 'paid'
            : ($effectivePaid > 0.0001 ? 'partial' : 'unpaid');

        return [
            'total'  => $total,
            'paid'   => $effectivePaid,
            'balance' => $effectiveBalance,
            'status' => $effectiveStatus,
        ];
    }

    private function onlyExistingColumns(string $table, array $payload): array
    {
        if (!Schema::hasTable($table)) {
            return $payload;
        }

        return collect($payload)
            ->filter(fn ($value, $column) => Schema::hasColumn($table, $column))
            ->all();
    }

    private function assertInvoiceSalesUnitAvailable(Product $product, ?string $unitName): void
    {
        if (!Schema::hasColumn('product_units', 'is_sales_unit')) {
            return;
        }

        $activeUnits = $product->productUnits()->where('status', 'active')->get();
        if ($activeUnits->isEmpty()) {
            return;
        }

        $requestedUnit = strtolower(trim((string) $unitName));
        if (!$activeUnits->contains(fn ($unit) => (bool) ($unit->is_sales_unit ?? true))) {
            throw new \RuntimeException("{$product->name} has no units enabled for sale.");
        }
        if (in_array($requestedUnit, ['unit', 'units'], true)) {
            $requestedUnit = strtolower(trim((string) ($product->base_unit_name ?: $product->stockUnitSymbol())));
        }
        if ($requestedUnit === '') {
            return;
        }

        $isCartonUnit = in_array($requestedUnit, ['carton', 'cartons', 'ctn'], true);
        $hasConfiguredCartonUnit = $activeUnits->contains(function ($unit) {
            $unitName = strtolower(trim((string) ($unit->unit_name ?: $unit->unit_symbol)));
            $unitSymbol = strtolower(trim((string) ($unit->unit_symbol ?: $unit->unit_name)));

            return in_array($unitName, ['carton', 'cartons', 'ctn'], true)
                || in_array($unitSymbol, ['carton', 'cartons', 'ctn'], true);
        });
        if ($isCartonUnit && $product->usesStandaloneCartonStockUnit() && !$hasConfiguredCartonUnit) {
            return;
        }

        $matchedUnit = $activeUnits->first(function ($unit) use ($requestedUnit) {
            return strtolower(trim((string) $unit->unit_name)) === $requestedUnit
                || strtolower(trim((string) $unit->unit_symbol)) === $requestedUnit;
        });

        if (!$matchedUnit) {
            throw new \RuntimeException("The {$requestedUnit} unit is not configured for sale for {$product->name}.");
        }
        if ($matchedUnit && !($matchedUnit->is_sales_unit ?? true)) {
            throw new \RuntimeException("The {$requestedUnit} unit is not enabled for sale for {$product->name}.");
        }
    }

    private function applyCustomerWalletToSale(Sale $sale, Customer $customer, array $activeBranch): float
    {
        if (!Schema::hasColumn('customers', 'wallet_balance') || !Schema::hasTable('payments')) {
            return 0.0;
        }

        $customer = Customer::query()->lockForUpdate()->find($customer->id);
        if (!$customer) {
            return 0.0;
        }

        $saleBalance = round(max(0, (float) ($sale->balance ?? ((float) ($sale->total ?? 0) - (float) ($sale->amount_paid ?? 0)))), 2);
        $amount = $this->invoiceWalletAmount($customer, $saleBalance);

        if ($amount <= 0) {
            return 0.0;
        }

        $paymentPayload = [
            'sale_id' => $sale->id,
            'customer_id' => $customer->id,
            'reference' => 'WALLET-' . ($sale->invoice_no ?: $sale->id),
            'amount' => $amount,
            'receipt_no' => 'WAL-' . strtoupper(Str::random(8)),
            'method' => 'Customer Wallet',
            'status' => $amount >= $saleBalance ? 'Completed' : 'Pending',
            'note' => 'Customer wallet credit applied to invoice.',
            'created_by' => auth()->id(),
        ];

        if (Schema::hasColumn('payments', 'wallet_amount')) {
            $paymentPayload['wallet_amount'] = $amount;
        }
        if (Schema::hasColumn('payments', 'source')) {
            $paymentPayload['source'] = 'customer_wallet_application';
        }
        if (Schema::hasColumn('payments', 'branch_id')) {
            $paymentPayload['branch_id'] = $sale->branch_id ?? $activeBranch['id'];
        }
        if (Schema::hasColumn('payments', 'branch_name')) {
            $paymentPayload['branch_name'] = $sale->branch_name ?? $activeBranch['name'];
        }
        if (Schema::hasColumn('payments', 'company_id')) {
            $paymentPayload['company_id'] = $sale->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id;
        }
        if (Schema::hasColumn('payments', 'user_id')) {
            $paymentPayload['user_id'] = auth()->id();
        }

        $payment = Payment::create($this->onlyExistingColumns('payments', $paymentPayload));

        $newPaid = round(min((float) ($sale->total ?? 0), (float) ($sale->amount_paid ?? $sale->paid ?? 0) + $amount), 2);
        $newBalance = round(max(0, (float) ($sale->total ?? 0) - $newPaid), 2);
        $sale->update($this->onlyExistingColumns('sales', [
            'paid' => $newPaid,
            'amount_paid' => $newPaid,
            'balance' => $newBalance,
            'payment_status' => $newBalance <= 0 ? 'paid' : 'partial',
            'payment_method' => trim(((string) ($sale->payment_method ?? 'manual')) . ' + Customer Wallet'),
        ]));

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
                'description' => 'Customer wallet applied to invoice.',
            ]
        );
        LedgerPostingService::postCustomerWalletSettlement($sale->fresh(), $payment->fresh());

        return $amount;
    }

    private function invoiceWalletAmount(Customer $customer, float $balance): float
    {
        if (!Schema::hasColumn('customers', 'wallet_balance') || !Schema::hasTable('payments')) {
            return 0.0;
        }

        return round(min($balance, max(0, app(CustomerWalletService::class)->balance($customer))), 2);
    }

    private function applyTenantScope($query, string $table)
    {
        $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $userId = (int) (auth()->id() ?? 0);

        if ($table === 'sales') {
            $user = auth()->user();
            $canViewAllInvoices = $user && (
                $user->hasPermissionTo('sales.invoices.view_all')
                || $user->hasPermissionTo('sales.invoices.view')
            );
            TenantOwnershipScope::apply($query, $table, $companyId, $userId, (bool) $canViewAllInvoices);
        } elseif ($companyId > 0 && Schema::hasColumn($table, 'company_id')) {
            $query->where("{$table}.company_id", $companyId);
        } elseif ($userId > 0 && Schema::hasColumn($table, 'user_id')) {
            $query->where("{$table}.user_id", $userId);
        }

        $user = auth()->user();
        if ($table === 'sales' && $user && !$user->hasPermissionTo('sales.invoices.view_all')
            && !$user->hasPermissionTo('sales.invoices.view')
            && $user->hasPermissionTo('sales.invoices.view_own')) {
            abort_unless(Schema::hasColumn('sales', 'user_id'), 403);
            $query->where('sales.user_id', $user->id);
        }

        return $query;
    }

    private function getActiveBranchContext(): array
    {
        return [
            'id' => session('active_branch_id') ? (string) session('active_branch_id') : null,
            'name' => session('active_branch_name') ? (string) session('active_branch_name') : null,
        ];
    }

    private function resolveInvoicePostingBranchContext(): array
    {
        $resolver = app(\App\Support\ActiveBranchResolver::class);
        $resolver->ensureSession(auth()->user());

        $activeBranch = $this->getActiveBranchContext();
        if ($activeBranch['id'] || $activeBranch['name']) {
            return $activeBranch;
        }

        $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $branch = $resolver->resolvePostingBranch($companyId) ?? $resolver->resolveDefaultBranch(auth()->user());
        $branchId = trim((string) ($branch['id'] ?? ''));
        $branchName = trim((string) ($branch['name'] ?? ''));

        if ($branchId === '' && $branchName === '') {
            throw new \RuntimeException('A branch is required to post this invoice. Select an active branch and try again.');
        }

        $activeBranch = [
            'id' => $branchId !== '' ? $branchId : null,
            'name' => $branchName !== '' ? $branchName : null,
        ];
        session([
            'active_branch_id' => $activeBranch['id'],
            'active_branch_name' => $activeBranch['name'],
        ]);

        return $activeBranch;
    }

    /**
     * Display a listing of invoices with statistics and company branding.
     */
    public function index(Request $request)
    {
        return $this->renderInvoiceView($request);
    }

    public function invoices(Request $request)
    {
        return $this->renderInvoiceView($request);
    }

    /**
     * Centralized logic for rendering invoice views across different filters.
     */
    private function renderInvoiceView(Request $request, $statusFilter = null)
    {
        $query = Sale::with([
            'customer',
            'payments' => function ($paymentQuery) {
                $paymentQuery->select('id', 'sale_id', 'amount', 'status', 'method');
            },
        ])->latest();
        $this->applyTenantScope($query, 'sales');

        $effectiveStatus = $statusFilter ?: trim((string) $request->input('status', ''));
        if ($effectiveStatus !== '') {
            $query->where('payment_status', strtolower($effectiveStatus));
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder->where('invoice_no', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($customerQuery) use ($search) {
                        $customerQuery->where('customer_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->input('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->input('date_to'));
        }

        $invoices = $query->paginate(\App\Support\PageSize::resolve())->withQueryString();
        $invoices->getCollection()->transform(fn ($invoice) => $this->applyComputedInvoiceState($invoice));
        $invoicescards = $this->getInvoiceStats();
        
        $latestSale = $this->applyTenantScope(Sale::query()->latest(), 'sales')->first();
        $logo = ($latestSale && isset($latestSale->company_logo)) ? asset('storage/' . $latestSale->company_logo) : null;

        return view('Sales.Invoices.invoices', compact('invoices', 'invoicescards', 'logo'));
    }

    /**
     * Calculate Summary Statistics for Dashboard Cards.
     */
    private function getInvoiceStats()
    {
        $salesQuery = $this->applyTenantScope(Sale::query(), 'sales');
        $sales = $salesQuery
            ->with(['payments' => function ($paymentQuery) {
                $paymentQuery->select('id', 'sale_id', 'amount', 'status', 'method');
            }])
            ->get(['id', 'total', 'amount_paid', 'balance', 'payment_status']);

        $financialRows = $sales->map(function ($sale) {
            return $this->normalizeInvoiceFinancials($sale);
        });

        $allInvoiceAmount = (float) $financialRows->sum('total');
        $paidInvoices = $financialRows->filter(fn ($row) => $row['status'] === 'paid');
        $outstandingInvoices = $financialRows->filter(fn ($row) => $row['balance'] > 0.0001);
        $paidInvoiceAmount = (float) $paidInvoices->sum('total');
        $outstandingAmount = (float) $outstandingInvoices->sum('balance');
        $totalReceivedAmount = (float) $financialRows->sum('paid');

        return [
            [
                'title' => 'All Invoices',
                'amount' => $allInvoiceAmount,
                'count' => $financialRows->count(),
                'icon' => 'file-text',
                'class' => 'bg-primary-light'
            ],
            [
                'title' => 'Paid Invoices',
                'amount' => $paidInvoiceAmount,
                'count' => $paidInvoices->count(),
                'icon' => 'check-square',
                'class' => 'bg-success-light'
            ],
            [
                'title' => 'Unpaid Invoices',
                'amount' => $outstandingAmount,
                'count' => $outstandingInvoices->count(),
                'icon' => 'clock',
                'class' => 'bg-warning-light'
            ],
            [
                'title' => 'Total Received',
                'amount' => $totalReceivedAmount,
                'count' => $financialRows->filter(fn ($row) => $row['paid'] > 0.0001)->count(),
                'icon' => 'dollar-sign',
                'class' => 'bg-info-light'
            ]
        ];
    }

    /**
     * Show the form for creating a new invoice.
     */
    public function create()
    {
        $customersQuery = $this->applyTenantScope(Customer::query(), 'customers');
        if (auth()->user()?->isDemoUser()) {
            $previewCustomerId = (int) session('demo_customer_preview_id', 0);
            if ($previewCustomerId > 0) {
                $customersQuery->whereKey($previewCustomerId);
            }
        }
        $customers = $customersQuery->get();
        $customerBalances = app(\App\Support\CustomerReceivables::class)->outstandingBalances(
            $customers,
            $this->applyTenantScope(Sale::query(), 'sales')
        );
        $customers->each(function ($customer) use ($customerBalances) {
            $customer->setAttribute('outstanding_balance', (float) ($customerBalances[$customer->id] ?? 0));
        });
        $productsQuery = $this->applyTenantScope(Product::query(), 'products');
        if (Schema::hasTable('product_units')) {
            $productsQuery->with('activeProductUnits');
        }
        $products = $productsQuery->get();
        $quotationPrefill = session('quotation_prefill');
        $selected_customer = (string) request()->input('customer_id', session('demo_customer_preview_id', ''));
        $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $priceLists = $this->priceListUsage->activeForCurrentContext($companyId);
        $priceListData = $this->priceListUsage->toFrontend($priceLists);

        return view('Sales.Invoices.create-invoices', compact('customers', 'products', 'quotationPrefill', 'priceLists', 'priceListData', 'selected_customer'));
    }

    public function add_invoice()
    {
        return $this->create();
    }

    /**
     * Store a newly created invoice and its items.
     */
    public function store(Request $request)
    {
        $request->validate([
            'customer_id' => 'required|exists:customers,id',
            'invoice_date' => 'required',
            'due_date' => 'nullable|date',
            'items' => 'required|array|min:1',
            'items.*.qty' => 'required|numeric|min:1',
            'items.*.rate' => 'required|numeric|min:0',
            'price_list_id' => 'nullable|exists:price_lists,id',
            'items.*.price_list_id' => 'nullable|exists:price_lists,id',
            'items.*.price_level' => 'nullable|in:list,retail,wholesale,special',
            'items.*.unit_type' => 'nullable|string|max:50',
            'total_amount' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0',
            'items.*.tax' => 'nullable|numeric|min:0',
            'expenses' => 'nullable|numeric|min:0',
        ]);
        \App\Support\SalesPriceLevelAccess::assertItemsSelectable(
            $request->input('items', []),
            auth()->user()
        );

        try {
            DB::beginTransaction();

            $invoiceDate = $request->invoice_date ? Carbon::parse($request->invoice_date)->toDateString() : now()->toDateString();
            $dueDate = $request->filled('due_date') ? Carbon::parse($request->due_date)->toDateString() : null;

            $items = collect($request->input('items', []))
                ->filter(fn ($item) => filled($item['name'] ?? null) || filled($item['product_id'] ?? null))
                ->values();

            if ($items->isEmpty()) {
                DB::rollBack();
                return back()->withInput()->with('error', 'Add at least one invoice item before saving.');
            }

            $customer = $this->applyTenantScope(Customer::query(), 'customers')
                ->lockForUpdate()
                ->findOrFail((int) $request->customer_id);
            $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
            $activeBranch = $this->resolveInvoicePostingBranchContext();
            $branchId = $activeBranch['id'];
            $branchName = $activeBranch['name'];

            $action = trim((string) $request->input('action', 'save'));
            $requestedStatus = strtolower(trim((string) $request->input('status', 'unpaid')));
            $isDraft = $action === 'save' || $requestedStatus === 'draft';
            $isPaid = $requestedStatus === 'paid' && !$isDraft;

            do {
                $invoiceNo = 'INV-' . now()->format('ymd') . '-' . strtoupper(Str::random(6));
            } while (Sale::withTrashed()->where('invoice_no', $invoiceNo)->exists());

            $subtotal = 0;
            $taxTotal = 0;
            $discountTotal = 0;

            foreach ($items as $item) {
                $qty = (float) ($item['qty'] ?? 0);
                $rate = (float) ($item['rate'] ?? 0);
                $discount = (float) ($item['discount'] ?? 0);
                $tax = (float) ($item['tax'] ?? 0);
                $lineBase = $qty * $rate;
                $subtotal += $lineBase;
                $discountTotal += $discount;
                $taxTotal += $tax;
            }

            foreach ($items as $item) {
                $productId = (int) ($item['product_id'] ?? 0);
                if ($productId <= 0) {
                    continue;
                }

                $productQuery = Product::query()->lockForUpdate()->whereKey($productId);
                if ($companyId > 0 && Schema::hasColumn('products', 'company_id')) {
                    $productQuery->where('company_id', $companyId);
                }

                $product = $productQuery->first();
                if (!$product) {
                    throw new \Exception('One of the selected products could not be found for this workspace.');
                }

                $this->assertInvoiceSalesUnitAvailable($product, $item['unit_type'] ?? $item['unitType'] ?? null);
                $requestedQty = max(0, (float) ($item['qty'] ?? 0));
                $requestedStockUnits = InventoryQuantity::resolveSaleStockUnits(
                    $product,
                    $requestedQty,
                    $item['unit_type'] ?? $item['unitType'] ?? null,
                    isset($item['stock_units']) ? (float) $item['stock_units'] : (isset($item['stockUnits']) ? (float) $item['stockUnits'] : null)
                );
                $availableStock = (float) $this->branchInventory->getAvailableStock($product, $activeBranch);

                if ($availableStock <= 0) {
                    throw new \Exception("{$product->name} is out of stock and cannot be invoiced.");
                }

                if ($requestedStockUnits > $availableStock) {
                    throw new \Exception("Insufficient stock for {$product->name}. Available: {$availableStock}, requested: {$requestedStockUnits}.");
                }
            }

            $totalAmount = round(max(0, $subtotal - $discountTotal + $taxTotal + (float) $request->input('expenses', 0)), 2);
            $paidAmount = $isPaid ? $totalAmount : 0;
            $balanceAmount = max(0, $totalAmount - $paidAmount);
            $paymentStatus = $isPaid
                ? 'paid'
                : ($requestedStatus === 'partially paid' ? 'partial' : 'unpaid');
            $orderStatus = $isDraft ? 'draft' : ($action === 'send' ? 'sent' : 'pending');

            $newCredit = $balanceAmount - $this->invoiceWalletAmount($customer, $balanceAmount);
            if (!$isDraft && $creditLimitResponse = $this->creditLimitWarningResponse($request, $customer, $newCredit)) {
                DB::rollBack();
                $creditWarning = session('credit_limit_warning');
                if (is_array($creditWarning)) {
                    $this->notifyCreditLimitExceeded($customer, $creditWarning);
                }
                return $creditLimitResponse;
            }

            $previousCustomerBalance = app(\App\Support\CustomerReceivables::class)->outstandingBalances(
                [$customer],
                $this->applyTenantScope(Sale::query(), 'sales')
            )[(int) $customer->id] ?? 0.0;
            $paymentDetails = [
                'description' => $request->description,
                'action' => $action,
                'source' => 'invoice-create',
                'price_list_id' => $request->input('price_list_id'),
            ];
            if (!$isDraft) {
                $paymentDetails['previous_customer_balance'] = $previousCustomerBalance;
            }

            $salePayload = [
                'invoice_no' => $invoiceNo,
                'customer_id' => $customer->id,
                'customer_name' => $customer->customer_name ?? $customer->name,
                'user_id' => auth()->id(),
                'subtotal' => $subtotal,
                'discount' => $discountTotal,
                'tax' => $taxTotal,
                'total' => $totalAmount,
                'paid' => $paidAmount,
                'amount_paid' => $paidAmount,
                'balance' => $balanceAmount,
                'currency' => 'NGN',
                'payment_method' => $this->invoicePaymentMethod($paidAmount),
                'payment_status' => $paymentStatus,
                'payment_details' => $paymentDetails,
            ];

            if (Schema::hasColumn('sales', 'order_date')) {
                $salePayload['order_date'] = $invoiceDate;
            }
            if (Schema::hasColumn('sales', 'delivery_date')) {
                $salePayload['delivery_date'] = $dueDate;
            }
            if (Schema::hasColumn('sales', 'shipping_cost')) {
                $salePayload['shipping_cost'] = (float) ($request->expenses ?? 0);
            }
            if (Schema::hasColumn('sales', 'price_list_id')) {
                $salePayload['price_list_id'] = $request->filled('price_list_id') ? (int) $request->input('price_list_id') : null;
            }

            if ($companyId > 0 && Schema::hasColumn('sales', 'company_id')) {
                $salePayload['company_id'] = $companyId;
            }
            if ($branchId && Schema::hasColumn('sales', 'branch_id')) {
                $salePayload['branch_id'] = $branchId;
            }
            if ($branchName && Schema::hasColumn('sales', 'branch_name')) {
                $salePayload['branch_name'] = $branchName;
            }
            if (Schema::hasColumn('sales', 'order_status')) {
                $salePayload['order_status'] = $orderStatus;
            }

            $sale = Sale::create($this->onlyExistingColumns('sales', $salePayload));

            foreach ($items as $item) {
                $qty = (float) ($item['qty'] ?? 0);
                $rate = (float) ($item['rate'] ?? 0);
                $discount = (float) ($item['discount'] ?? 0);
                $tax = (float) ($item['tax'] ?? 0);
                $lineBase = $qty * $rate;
                $lineAmount = max(0, $lineBase - $discount + $tax);
                $lineDiscountPercent = $lineBase > 0
                    ? round(min(100, ($discount / $lineBase) * 100), 2)
                    : 0;

                $productId = (int) ($item['product_id'] ?? 0);
                $product = null;
                $stockUnits = $qty;

                if ($productId > 0) {
                    $productQuery = Product::query()->lockForUpdate()->whereKey($productId);
                    if ($companyId > 0 && Schema::hasColumn('products', 'company_id')) {
                        $productQuery->where('company_id', $companyId);
                    }

                    $product = $productQuery->first();
                    if ($product) {
                        $stockUnits = InventoryQuantity::resolveSaleStockUnits(
                            $product,
                            $qty,
                            $item['unit_type'] ?? $item['unitType'] ?? null,
                            isset($item['stock_units']) ? (float) $item['stock_units'] : (isset($item['stockUnits']) ? (float) $item['stockUnits'] : null)
                        );
                    }
                }

                $saleItemPayload = [
                    'sale_id' => $sale->id,
                    'product_id' => $productId ?: null,
                    'price_level' => $item['price_level'] ?? 'retail',
                    'price_list_id' => !empty($item['price_list_id']) ? (int) $item['price_list_id'] : null,
                    'qty' => $qty,
                    'unit_price' => $rate,
                    'discount' => $lineDiscountPercent,
                    'tax' => $tax,
                    'subtotal' => $lineBase,
                    'total_price' => $lineAmount,
                ];
                if (Schema::hasColumn('sale_items', 'unit_cost')) {
                    $saleItemPayload['unit_cost'] = SaleItem::costPerSaleUnit(
                        $product,
                        $qty,
                        $item['unit_type'] ?? $item['unitType'] ?? null,
                        $stockUnits
                    );
                }
                if (Schema::hasColumn('sale_items', 'unit_type')) {
                    $saleItemPayload['unit_type'] = strtolower((string) ($item['unit_type'] ?? $item['unitType'] ?? $product?->unit_type ?? 'unit'));
                }
                if (Schema::hasColumn('sale_items', 'stock_units')) {
                    $saleItemPayload['stock_units'] = $stockUnits;
                }

                if ($companyId > 0 && Schema::hasColumn('sale_items', 'company_id')) {
                    $saleItemPayload['company_id'] = $companyId;
                }
                if ($branchId && Schema::hasColumn('sale_items', 'branch_id')) {
                    $saleItemPayload['branch_id'] = $branchId;
                }
                if ($branchName && Schema::hasColumn('sale_items', 'branch_name')) {
                    $saleItemPayload['branch_name'] = $branchName;
                }
                if (Schema::hasColumn('sale_items', 'product_name')) {
                    $saleItemPayload['product_name'] = $item['name'] ?? $product?->name ?? null;
                }

                $saleItem = $sale->items()->create($this->onlyExistingColumns('sale_items', $saleItemPayload));

                if ($product && $stockUnits > 0) {
                    $this->decrementSellableStock($product, $stockUnits, $sale, $saleItem, $activeBranch);

                    $this->branchInventory->adjustBranchStock(
                        $product,
                        -$stockUnits,
                        $activeBranch,
                        $companyId > 0 ? $companyId : (int) ($product->company_id ?? 0)
                    );
                    $this->syncGlobalStockFromBranches($product->fresh());
                }
            }

            // Post double-entry journal entries (skip draft invoices)
	            if ($isDraft) {
	                $this->journalService->removeInvoiceJournals($sale);
	            } else {
	                $this->journalService->postInvoiceCreated($sale->fresh('customer'));
	                $this->applyCustomerWalletToSale($sale->fresh(), $customer, $activeBranch);
	            }

            DB::commit();
            $message = $action === 'send'
                ? 'Invoice saved and marked ready to send.'
                : ($isDraft ? 'Invoice draft saved successfully.' : 'Invoice created successfully.');

            if ($action === 'print') {
                return redirect()->route('sales.invoice.print', [
                    'id' => $sale->id,
                    'autoprint' => 1,
                ]);
            }

            return redirect()->route('invoices.index')->with('success', $message);

        } catch (\Exception $e) {
            DB::rollback();
            return back()->withInput()->with('error', 'Something went wrong: ' . $e->getMessage());
        }
    }


    
    /**
     * Edit and Update Logic.
     */
    public function edit($id)
    {
        $invoice = $this->applyTenantScope(
            Sale::with([
                'payments' => function ($paymentQuery) {
                    $paymentQuery->select('id', 'sale_id', 'amount', 'status', 'method');
                },
            ]),
            'sales'
        )->findOrFail($id);
        $invoice->loadDocumentItems();
        $invoice = $this->applyComputedInvoiceState($invoice);
        $customers = $this->applyTenantScope(Customer::query(), 'customers')->get();
        $productsQuery = $this->applyTenantScope(Product::query(), 'products');
        if (Schema::hasTable('product_units')) {
            $productsQuery->with('activeProductUnits');
        }
        $products = $productsQuery->get();
        $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $priceLists = $this->priceListUsage->activeForCurrentContext($companyId);
        $priceListData = $this->priceListUsage->toFrontend($priceLists);

        $invoiceFormDefaults = [
            'customer_id' => $invoice->customer_id,
            'price_list_id' => $invoice->price_list_id ?? data_get($invoice->payment_details, 'price_list_id'),
            'invoice_date' => optional($invoice->order_date)->format('d-m-Y') ?: now()->format('d-m-Y'),
            'due_date' => optional($invoice->delivery_date)->format('d-m-Y')
                ?: optional($invoice->order_date)?->copy()->addDays(30)->format('d-m-Y')
                ?: now()->addDays(30)->format('d-m-Y'),
            'status' => match (strtolower((string) ($invoice->payment_status ?? 'unpaid'))) {
                'paid' => 'Paid',
                'partial' => 'Partially paid',
                'draft' => 'Draft',
                'overdue' => 'Overdue',
                default => 'Unpaid',
            },
            'description' => data_get($invoice->payment_details, 'description', ''),
            'expenses' => (float) ($invoice->shipping_cost ?? 0),
            'items' => $invoice->items->map(function ($item) use ($invoice) {
                $product = $item->product;
                $qty = (float) ($item->qty ?? $item->quantity ?? 1);
                $rate = (float) ($item->unit_price ?? 0);
                $discountPercent = (float) ($item->discount ?? 0);
                $lineBase = $qty * $rate;
                $discountAmount = $lineBase > 0 ? round(($discountPercent / 100) * $lineBase, 2) : 0;
                $taxAmount = (float) ($item->tax ?? 0);

                return [
                    'product_id' => $item->product_id,
                    'name' => $item->product_name ?? $product?->name ?? ($item->product_id ? 'Product #'.$item->product_id : 'Custom Item'),
                    'price_level' => $item->price_level ?? 'retail',
                    'unit_type' => $item->unit_type ?? $product?->unit_type ?? 'unit',
                    'qty' => $qty,
                    'rate' => number_format($rate, 2, '.', ''),
                    'price_list_id' => $item->price_list_id ?? data_get($invoice->payment_details, 'price_list_id'),
                    'discount' => $discountAmount,
                    'tax' => $taxAmount,
                    'amount' => (float) ($item->total_price ?? max(0, $lineBase - $discountAmount + $taxAmount)),
                ];
            })->values()->all(),
        ];

        if (empty($invoiceFormDefaults['items'])) {
            $invoiceFormDefaults['items'] = [[
                'product_id' => '',
                'name' => '',
                'price_level' => 'retail',
                'qty' => 1,
                'rate' => '0.00',
                'discount' => 0,
                'tax' => 0,
                'amount' => 0,
            ]];
        }

        return view('Sales.Invoices.create-invoices', [
            'customers' => $customers,
            'products' => $products,
            'priceLists' => $priceLists,
            'priceListData' => $priceListData,
            'invoice' => $invoice,
            'formMode' => 'edit',
            'invoiceFormDefaults' => $invoiceFormDefaults,
            'quotationPrefill' => [],
        ]);
    }

    public function edit_invoice($id)
    {
        return $this->edit($id);
    }

    public function update(Request $request, $id)
    {
        $sale = $this->applyTenantScope(Sale::query(), 'sales')->findOrFail($id);

        if (!$request->has('items')) {
            $request->validate([
                'customer_name'  => 'required',
                'total'          => 'required|numeric|min:0',
                'amount_paid'    => 'nullable|numeric|min:0',
                'payment_status' => 'required'
            ]);

            $total = max(0, (float) $request->total);
            $requestedStatus = strtolower(trim((string) $request->payment_status));
            $inputPaid = max(0, (float) ($request->amount_paid ?? 0));

            if ($requestedStatus === 'paid') {
                $amountPaid = $total;
            } elseif ($requestedStatus === 'unpaid') {
                $amountPaid = 0;
            } else {
                $amountPaid = min($inputPaid, $total);
            }

            $balance = max(0, $total - $amountPaid);
            $computedStatus = $balance <= 0.0001 ? 'paid' : ($amountPaid > 0.0001 ? 'partial' : 'unpaid');
            $previousTotal = (float) $sale->total;
            $previousItems = $sale->documentItems()->get();

            $warningResponse = DB::transaction(function () use ($request, $sale, $total, $amountPaid, $balance, $computedStatus, $previousTotal, $previousItems) {
                if ($sale->customer && ($warning = $this->creditLimitWarningResponse($request, $sale->customer, $balance, (int) $sale->id))) {
                    return $warning;
                }

                $sale->update([
                    'customer_name'  => $request->customer_name,
                    'total'          => $total,
                    'tax'            => $request->tax ?? 0,
                    'payment_status' => $computedStatus,
                    'payment_method' => $this->invoicePaymentMethod($amountPaid, $sale),
                    'paid'           => $amountPaid,
                    'amount_paid'    => $amountPaid,
                    'balance'        => $balance,
                ]);

                $this->recordInvoiceEditActivity($sale, $previousItems, $previousItems, $previousTotal, $total);
                $this->journalService->postInvoiceCreated($sale->fresh('customer'));

                return null;
            });
            if ($warningResponse) {
                return $warningResponse;
            }

            return redirect()->route('invoices.index')->with('success', 'Invoice updated successfully');
        }

        $request->validate([
            'customer_id' => 'required|exists:customers,id',
            'invoice_date' => 'required',
            'due_date' => 'nullable|date',
            'items' => 'required|array|min:1',
            'items.*.qty' => 'required|numeric|min:1',
            'items.*.rate' => 'required|numeric|min:0',
            'price_list_id' => 'nullable|exists:price_lists,id',
            'items.*.price_list_id' => 'nullable|exists:price_lists,id',
            'items.*.price_level' => 'nullable|in:list,retail,wholesale,special',
            'total_amount' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0',
            'items.*.tax' => 'nullable|numeric|min:0',
            'expenses' => 'nullable|numeric|min:0',
        ]);

        $sale->loadDocumentItems();
        \App\Support\SalesPriceLevelAccess::assertItemsSelectable(
            $request->input('items', []),
            auth()->user(),
            $sale->items->toArray()
        );

        try {
            $items = collect($request->input('items', []))
                ->filter(fn ($item) => filled($item['name'] ?? null) || filled($item['product_id'] ?? null))
                ->values();

            if ($items->isEmpty()) {
                return back()->withInput()->with('error', 'Add at least one invoice item before saving.');
            }

            DB::beginTransaction();

            $invoiceDate = $request->invoice_date ? Carbon::parse($request->invoice_date)->toDateString() : now()->toDateString();
            $dueDate = $request->filled('due_date') ? Carbon::parse($request->due_date)->toDateString() : null;
            $sale = $this->applyTenantScope(Sale::query(), 'sales')->lockForUpdate()->findOrFail($id);

            $customer = $this->applyTenantScope(Customer::query(), 'customers')
                ->lockForUpdate()
                ->findOrFail((int) $request->customer_id);
            $companyId = (int) ($sale->company_id ?: session('current_tenant_id') ?: auth()->user()?->company_id ?? 0);
            $activeBranch = ($sale->branch_id || $sale->branch_name)
                ? ['id' => $sale->branch_id, 'name' => $sale->branch_name]
                : $this->resolveInvoicePostingBranchContext();
            $branchId = $activeBranch['id'];
            $branchName = $activeBranch['name'];
            $action = trim((string) $request->input('action', 'update'));
            $requestedStatus = strtolower(trim((string) $request->input('status', 'unpaid')));
            $previousTotal = (float) $sale->total;
            $isDraft = $requestedStatus === 'draft'
                || (in_array($action, ['save', 'update'], true) && $sale->order_status === 'draft');
            $isPaid = $requestedStatus === 'paid' && !$isDraft;

            $existingItems = $sale->documentItems()->get();
            $existingStock = [];
            foreach ($existingItems as $existingItem) {
                $productId = (int) ($existingItem->product_id ?? 0);
                if ($productId <= 0) {
                    continue;
                }

                $productQuery = Product::query()->lockForUpdate()->whereKey($productId);
                if ($companyId > 0 && Schema::hasColumn('products', 'company_id')) {
                    $productQuery->where('company_id', $companyId);
                }

                $product = $productQuery->first();
                if (!$product) {
                    continue;
                }

                $existingStockUnits = (float) ($existingItem->stock_units ?? 0);
                if ($existingStockUnits <= 0) {
                    $existingStockUnits = InventoryQuantity::resolveSaleStockUnits(
                        $product,
                        (float) ($existingItem->qty ?? $existingItem->quantity ?? 0),
                        $existingItem->unit_type ?? null,
                        null
                    );
                }

                if ($existingStockUnits > 0) {
                    $existingStock[$productId] = ($existingStock[$productId] ?? 0) + $existingStockUnits;
                }
            }

            $subtotal = 0;
            $taxTotal = 0;
            $discountTotal = 0;

            foreach ($items as $item) {
                $qty = (float) ($item['qty'] ?? 0);
                $rate = (float) ($item['rate'] ?? 0);
                $discount = (float) ($item['discount'] ?? 0);
                $tax = (float) ($item['tax'] ?? 0);
                $lineBase = $qty * $rate;
                $subtotal += $lineBase;
                $discountTotal += $discount;
                $taxTotal += $tax;
            }

            $requestedStock = [];
            foreach ($items as $item) {
                $productId = (int) ($item['product_id'] ?? 0);
                if ($productId <= 0) {
                    continue;
                }

                $productQuery = Product::query()->lockForUpdate()->whereKey($productId);
                if ($companyId > 0 && Schema::hasColumn('products', 'company_id')) {
                    $productQuery->where('company_id', $companyId);
                }

                $product = $productQuery->first();
                if (!$product) {
                    throw new \Exception('One of the selected products could not be found for this workspace.');
                }

                $this->assertInvoiceSalesUnitAvailable($product, $item['unit_type'] ?? $item['unitType'] ?? null);
                $requestedQty = max(0, (float) ($item['qty'] ?? 0));
                $requestedStockUnits = InventoryQuantity::resolveSaleStockUnits(
                    $product,
                    $requestedQty,
                    $item['unit_type'] ?? $item['unitType'] ?? null,
                    isset($item['stock_units']) ? (float) $item['stock_units'] : (isset($item['stockUnits']) ? (float) $item['stockUnits'] : null)
                );
                $availableStock = (float) $this->branchInventory->getAvailableStock($product, $activeBranch);

                $availableAfterReturningInvoiceItems = $availableStock + ($existingStock[$productId] ?? 0);
                if ($availableAfterReturningInvoiceItems <= 0) {
                    throw new \Exception("{$product->name} is out of stock and cannot be invoiced.");
                }

                $requestedStock[$productId] = ($requestedStock[$productId] ?? 0) + $requestedStockUnits;
                if ($requestedStock[$productId] > $availableAfterReturningInvoiceItems) {
                    throw new \Exception("Insufficient stock for {$product->name}. Available: {$availableAfterReturningInvoiceItems}, requested: {$requestedStock[$productId]}.");
                }
            }

            $totalAmount = round(max(0, $subtotal - $discountTotal + $taxTotal + (float) $request->input('expenses', 0)), 2);
            $recordedPaid = (float) ($this->resolveAppliedPaymentAmount($sale) ?? 0);
            $paidAmount = $isPaid ? $totalAmount : min($totalAmount, $recordedPaid);
            $balanceAmount = max(0, $totalAmount - $paidAmount);
            $paymentStatus = $balanceAmount <= 0 ? 'paid' : ($paidAmount > 0 ? 'partial' : 'unpaid');
            $orderStatus = $isDraft ? 'draft' : ($action === 'send' ? 'sent' : ($sale->order_status ?: 'pending'));

            $newCredit = $balanceAmount - $this->invoiceWalletAmount($customer, $balanceAmount);
            if (!$isDraft && $creditLimitResponse = $this->creditLimitWarningResponse($request, $customer, $newCredit, (int) $sale->id)) {
                DB::rollBack();
                $creditWarning = session('credit_limit_warning');
                if (is_array($creditWarning)) {
                    $this->notifyCreditLimitExceeded($customer, $creditWarning);
                }
                return $creditLimitResponse;
            }

            $salePayload = [
                'customer_id' => $customer->id,
                'customer_name' => $customer->customer_name ?? $customer->name,
                'subtotal' => $subtotal,
                'discount' => $discountTotal,
                'tax' => $taxTotal,
                'total' => $totalAmount,
                'paid' => $paidAmount,
                'amount_paid' => $paidAmount,
                'balance' => $balanceAmount,
                'currency' => 'NGN',
                'payment_method' => $this->invoicePaymentMethod($paidAmount, $sale),
                'payment_status' => $paymentStatus,
                'payment_details' => array_merge((array) $sale->payment_details, [
                    'description' => $request->description,
                    'action' => $action,
                    'source' => 'invoice-update',
                    'price_list_id' => $request->input('price_list_id'),
                ]),
            ];

            if (Schema::hasColumn('sales', 'order_date')) {
                $salePayload['order_date'] = $invoiceDate;
            }
            if (Schema::hasColumn('sales', 'delivery_date')) {
                $salePayload['delivery_date'] = $dueDate;
            }
            if (Schema::hasColumn('sales', 'shipping_cost')) {
                $salePayload['shipping_cost'] = (float) ($request->expenses ?? 0);
            }
            if (Schema::hasColumn('sales', 'price_list_id')) {
                $salePayload['price_list_id'] = $request->filled('price_list_id') ? (int) $request->input('price_list_id') : null;
            }
            if ($branchId && Schema::hasColumn('sales', 'branch_id')) {
                $salePayload['branch_id'] = $branchId;
            }
            if ($branchName && Schema::hasColumn('sales', 'branch_name')) {
                $salePayload['branch_name'] = $branchName;
            }
            if (Schema::hasColumn('sales', 'order_status')) {
                $salePayload['order_status'] = $orderStatus;
            }

            $sale->update($this->onlyExistingColumns('sales', $salePayload));
            $sale->documentItems()->delete();

            foreach ($items as $item) {
                $qty = (float) ($item['qty'] ?? 0);
                $rate = (float) ($item['rate'] ?? 0);
                $discount = (float) ($item['discount'] ?? 0);
                $tax = (float) ($item['tax'] ?? 0);
                $lineBase = $qty * $rate;
                $lineAmount = max(0, $lineBase - $discount + $tax);
                $lineDiscountPercent = $lineBase > 0
                    ? round(min(100, ($discount / $lineBase) * 100), 2)
                    : 0;

                $productId = (int) ($item['product_id'] ?? 0);
                $product = null;
                $stockUnits = $qty;

                if ($productId > 0) {
                    $productQuery = Product::query()->lockForUpdate()->whereKey($productId);
                    if ($companyId > 0 && Schema::hasColumn('products', 'company_id')) {
                        $productQuery->where('company_id', $companyId);
                    }

                    $product = $productQuery->first();
                    if ($product) {
                        $stockUnits = InventoryQuantity::resolveSaleStockUnits(
                            $product,
                            $qty,
                            $item['unit_type'] ?? $item['unitType'] ?? null,
                            isset($item['stock_units']) ? (float) $item['stock_units'] : (isset($item['stockUnits']) ? (float) $item['stockUnits'] : null)
                        );
                    }
                }

                $saleItemPayload = [
                    'sale_id' => $sale->id,
                    'product_id' => $productId ?: null,
                    'price_level' => $item['price_level'] ?? 'retail',
                    'price_list_id' => !empty($item['price_list_id']) ? (int) $item['price_list_id'] : null,
                    'qty' => $qty,
                    'unit_price' => $rate,
                    'discount' => $lineDiscountPercent,
                    'tax' => $tax,
                    'subtotal' => $lineBase,
                    'total_price' => $lineAmount,
                ];
                if (Schema::hasColumn('sale_items', 'unit_cost')) {
                    $saleItemPayload['unit_cost'] = SaleItem::costPerSaleUnit(
                        $product,
                        $qty,
                        $item['unit_type'] ?? $item['unitType'] ?? null,
                        $stockUnits
                    );
                }
                if (Schema::hasColumn('sale_items', 'unit_type')) {
                    $saleItemPayload['unit_type'] = strtolower((string) ($item['unit_type'] ?? $item['unitType'] ?? $product?->unit_type ?? 'unit'));
                }
                if (Schema::hasColumn('sale_items', 'stock_units')) {
                    $saleItemPayload['stock_units'] = $stockUnits;
                }
                if ($companyId > 0 && Schema::hasColumn('sale_items', 'company_id')) {
                    $saleItemPayload['company_id'] = $companyId;
                }
                if ($branchId && Schema::hasColumn('sale_items', 'branch_id')) {
                    $saleItemPayload['branch_id'] = $branchId;
                }
                if ($branchName && Schema::hasColumn('sale_items', 'branch_name')) {
                    $saleItemPayload['branch_name'] = $branchName;
                }
                if (Schema::hasColumn('sale_items', 'product_name')) {
                    $saleItemPayload['product_name'] = $item['name'] ?? $product?->name ?? null;
                }

                $sale->items()->create($this->onlyExistingColumns('sale_items', $saleItemPayload));

            }

            foreach (array_unique(array_merge(array_keys($existingStock), array_keys($requestedStock))) as $productId) {
                $stockDelta = (float) ($existingStock[$productId] ?? 0) - (float) ($requestedStock[$productId] ?? 0);
                if (abs($stockDelta) < 0.0001) {
                    continue;
                }

                $productQuery = Product::query()->lockForUpdate()->whereKey((int) $productId);
                if ($companyId > 0 && Schema::hasColumn('products', 'company_id')) {
                    $productQuery->where('company_id', $companyId);
                }
                $product = $productQuery->first();
                if (! $product) {
                    throw new \RuntimeException('A product on this invoice could not be found while updating inventory.');
                }

                $columnUpdates = [
                    'stock' => DB::raw('COALESCE(stock, 0) + '.$stockDelta),
                    'updated_at' => now(),
                ];
                if (Schema::hasColumn('products', 'stock_quantity')) {
                    $columnUpdates['stock_quantity'] = DB::raw('COALESCE(stock_quantity, 0) + '.$stockDelta);
                }

                $stockUpdate = DB::table('products')->where('id', $product->id);
                if ($stockDelta < 0) {
                    $stockUpdate->where('stock', '>=', abs($stockDelta));
                }
                if ($stockUpdate->update($columnUpdates) === 0) {
                    throw new \RuntimeException("Insufficient stock for {$product->name}. Negative stock is not allowed.");
                }

                $hasBranchContext = ! empty($activeBranch['id']) && Schema::hasTable('product_branch_stocks');
                if ($hasBranchContext) {
                    $this->branchInventory->adjustBranchStock(
                        $product->fresh(),
                        $stockDelta,
                        $activeBranch,
                        $companyId > 0 ? $companyId : (int) ($product->company_id ?? 0)
                    );
                    $this->syncGlobalStockFromBranches($product->fresh());
                }

                $this->recordInvoiceEditStockMovement(
                    $product,
                    abs($stockDelta),
                    $stockDelta > 0 ? 'in' : 'out',
                    $sale,
                    $companyId,
                    $activeBranch
                );
            }

	            if ($isDraft) {
	                $this->journalService->removeInvoiceJournals($sale);
	            } else {
	                $this->journalService->postInvoiceCreated($sale->fresh('customer'));
	                $this->applyCustomerWalletToSale($sale->fresh(), $customer, $activeBranch);
	            }

	            $this->recordInvoiceEditActivity($sale, $existingItems, $items, $previousTotal, $totalAmount);
            DB::commit();

            return redirect()->route('invoices.index')->with('success', 'Invoice updated successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withInput()->with('error', 'Something went wrong: ' . $e->getMessage());
        }
    }

    /**
     * Detailed Views.
     */
    public function show($id)
    {
        $sale = $this->applyTenantScope(
            Sale::with([
                'customer',
                'payments' => function ($paymentQuery) {
                    $paymentQuery->select('id', 'sale_id', 'amount', 'status', 'method');
                },
                'activities.user',
            ]),
            'sales'
        )->findOrFail($id);
        $sale = $this->applyComputedInvoiceState($sale->loadDocumentItems());
        $previousCustomerBalance = app(\App\Support\CustomerReceivables::class)->receiptPreviousBalance($sale);
        return view('Sales.Invoices.invoice-details-admin', compact('sale', 'previousCustomerBalance'));
    }

    public function invoice_details_admin($id)
    {
        return $this->show($id);
    }

    public function invoice_details_admin_print($id)
    {
        $sale = $this->applyTenantScope(
            Sale::with([
                'customer',
                'payments' => function ($paymentQuery) {
                    $paymentQuery->select('id', 'sale_id', 'amount', 'status', 'method');
                },
            ]),
            'sales'
        )->findOrFail($id);
        $sale = $this->applyComputedInvoiceState($sale->loadDocumentItems());
        $previousCustomerBalance = app(\App\Support\CustomerReceivables::class)->receiptPreviousBalance($sale);

        return view('Sales.Invoices.print', [
            'sale' => $sale,
            'previousCustomerBalance' => $previousCustomerBalance,
            'backUrl' => route('invoice-details-admin', $sale->id),
        ]);
    }

    public function invoice_details($id)
    {
        $sale = $this->applyTenantScope(
            Sale::with([
                'customer',
                'payments' => function ($paymentQuery) {
                    $paymentQuery->select('id', 'sale_id', 'amount', 'status', 'method');
                },
            ]),
            'sales'
        )->findOrFail($id);
        $sale = $this->applyComputedInvoiceState($sale->loadDocumentItems());
        $previousCustomerBalance = app(\App\Support\CustomerReceivables::class)->receiptPreviousBalance($sale);
        return view('Sales.Invoices.invoice-details', compact('sale', 'previousCustomerBalance'));
    }

    public function invoice_details_print($id)
    {
        $sale = $this->applyTenantScope(
            Sale::with([
                'customer',
                'payments' => function ($paymentQuery) {
                    $paymentQuery->select('id', 'sale_id', 'amount', 'status', 'method');
                },
            ]),
            'sales'
        )->findOrFail($id);
        $sale = $this->applyComputedInvoiceState($sale->loadDocumentItems());
        $previousCustomerBalance = app(\App\Support\CustomerReceivables::class)->receiptPreviousBalance($sale);

        return view('Sales.Invoices.print', [
            'sale' => $sale,
            'previousCustomerBalance' => $previousCustomerBalance,
            'backUrl' => route('invoice-details', $sale->id),
        ]);
    }

    /**
     * Status Filter Shortcuts.
     */
    public function invoices_paid(Request $request)      { return $this->renderInvoiceView($request, 'paid'); }
    public function invoices_unpaid(Request $request)    { return $this->renderInvoiceView($request, 'unpaid'); }
    public function invoices_cancelled(Request $request) { return $this->renderInvoiceView($request, 'cancelled'); }
    public function invoices_draft(Request $request)     { return $this->renderInvoiceView($request, 'draft'); }
    public function invoices_overdue(Request $request)   { return $this->renderInvoiceView($request, 'overdue'); }
    public function invoices_recurring(Request $request) { return $this->renderInvoiceView($request, 'recurring'); }
    public function invoices_refunded(Request $request)  { return $this->renderInvoiceView($request, 'refunded'); }

    /**
     * Recurring Invoices Management.
     */
    public function recurringInvoices()
    {
        $sales = $this->applyTenantScope(Sale::with('customer')->latest(), 'sales')->get();

        $invoices = $sales->map(function ($sale) {
            return [
                'id'          => $sale->id,
                'InvoiceID'   => $sale->invoice_no,
                'Category'    => 'Sales',
                'IssuedOn'    => optional($sale->created_at)->format('d M Y') ?? date('d M Y'),
                'InvoiceTo'   => $sale->display_customer_name,
                'Image'       => 'avatar-01.jpg',
                'Email'       => $sale->customer?->email ?? 'No customer email',
                'TotalAmount' => GeoCurrency::format((float) ($sale->total ?? 0), 'NGN'),
                'PaidAmount'  => GeoCurrency::format((float) ($sale->paid ?? 0), 'NGN'),
                'PaymentMode' => $sale->payment_method,
                'Balance'     => GeoCurrency::format((float) ($sale->balance ?? 0), 'NGN'),
                'DueDate'     => date('d M Y', strtotime($sale->created_at . ' + 30 days')),
                'Status'      => ucfirst($sale->payment_status),
                'Class'       => ($sale->payment_status == 'paid') ? 'bg-success-light' : 'bg-danger-light',
            ];
        });

        $invoicescards = [
            ['title' => 'All Invoices', 'amount' => $sales->count(), 'class' => 'bg-primary-light', 'icon' => 'fe fe-file-text'],
            ['title' => 'Total Sales', 'amount' => GeoCurrency::format((float) $sales->sum('total'), 'NGN'), 'class' => 'bg-success-light', 'icon' => 'fe fe-database'],
            ['title' => 'Total Paid', 'amount' => GeoCurrency::format((float) $sales->sum('paid'), 'NGN'), 'class' => 'bg-info-light', 'icon' => 'fe fe-check-square'],
            ['title' => 'Total Balance', 'amount' => GeoCurrency::format((float) $sales->sum('balance'), 'NGN'), 'class' => 'bg-warning-light', 'icon' => 'fe fe-clock']
        ];

        return view('Sales.recurring-invoices', compact('invoices', 'invoicescards'));
    }

    /**
     * Signature Management.
     */
    public function signature_list()
    {
        $signatures = Signature::latest()->get();
        return view('Sales.Invoices.signature-list', compact('signatures'));
    }

    public function signature_store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'signature_image' => 'required|image|mimes:png,jpg,jpeg|max:2048',
        ]);

        if ($request->hasFile('signature_image')) {
            $path = $request->file('signature_image')->store('signatures', 'public');
            Signature::create([
                'name' => $request->name,
                'image_path' => $path,
                'status' => 'active',
            ]);
            return back()->with('success', 'Signature uploaded successfully!');
        }
        return back()->with('error', 'File upload failed.');
    }

    public function signature_invoice($id = null) 
    {
        $invoice = $id
            ? $this->applyTenantScope(Sale::with(['items', 'customer']), 'sales')->findOrFail($id)
            : $this->applyTenantScope(Sale::query()->latest(), 'sales')->first();
        $signature = Signature::where('status', 'active')->first();
        return view('Sales.Invoices.signature-invoice', compact('invoice', 'signature'));
    }

    /**
     * Miscellaneous Helpers.
     */
    public function getRecentInvoices()
    {
        return response()->json($this->applyTenantScope(Sale::query()->latest(), 'sales')->take(5)->get());
    }

    public function cashreceipt_4() { return view('Sales.Invoices.cashreceipt-4'); }
    public function signature_preview_invoice() { return view('Sales.Invoices.signature-preview-invoice'); }
    public function mail_pay_invoice() { return view('Sales.Invoices.mail-pay-invoice'); }
    public function pay_online(Request $request)
    {
        $id = $request->query('id');
        $invoice = null;
        if ($id) {
            $invoice = $this->applyTenantScope(Sale::with(['items.product', 'customer']), 'sales')->find($id);
        }

        $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $accounts  = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('type', Account::TYPE_ASSET)
            ->where('is_active', true)
            ->where('code', '!=', '1100')  // exclude Accounts Receivable — it's the clearing account
            ->orderBy('name')
            ->get();

        return view('Sales.Invoices.pay-online', compact('invoice', 'accounts'));
    }

    public function processPayment(Request $request, $id)
    {
        $invoice = $this->applyTenantScope(Sale::query(), 'sales')->findOrFail($id);

        $request->validate([
            'amount'     => 'required|numeric|min:0.01',
            'account_id' => 'required|integer|exists:accounts,id',
            'notes'      => 'nullable|string|max:500',
        ]);

        $amount  = (float) $request->amount;
        $newPaid = (float) ($invoice->amount_paid ?? 0) + $amount;
        $total   = (float) ($invoice->total ?? 0);
        $balance = max(0, $total - $newPaid);
        $status  = $balance <= 0 ? 'paid' : 'partial';

        /** @var \App\Models\Account $depositAccount */
        $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $depositAccount = Account::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->findOrFail((int) $request->account_id);

        $invoice->update([
            'amount_paid'    => $newPaid,
            'balance'        => $balance,
            'payment_status' => $status,
            'payment_method' => $depositAccount->name,
        ]);

        // Post double-entry journal: DR chosen account, CR Accounts Receivable
        $this->journalService->postPaymentJournal($invoice, $amount, $depositAccount);

        return redirect()
            ->route('pay-online', ['id' => $id])
            ->with('success', 'Payment of ₦' . \App\Support\CompactNumber::format($amount, 2) . ' recorded successfully.');
    }

    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|string',
        ]);

        $sale = $this->applyTenantScope(Sale::query(), 'sales')->findOrFail($id);
        $status = trim((string) $request->status);

        $sale->update([
            'status' => $status,
            'payment_status' => strtolower($status),
        ]);

        return back()->with('success', 'Invoice status updated successfully.');
    }

    public function destroy($id, DeletedInvoiceService $deletedInvoices)
    {
        $sale = $this->applyTenantScope(Sale::query(), 'sales')->findOrFail($id);
        $sale = $deletedInvoices->delete($sale, pos: false);

        $message = $sale->deletion_snapshot['stock'] === null
            ? 'Invoice moved to Deleted Invoices. The original stock movements need review.'
            : 'Invoice moved to Deleted Invoices.';

        return redirect()->route('invoices.index')->with('success', $message);
    }
}
