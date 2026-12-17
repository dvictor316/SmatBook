<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Bank;
use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use App\Models\FinanceApproval;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\Transaction;
use App\Support\LedgerService;
use App\Support\TenantOwnershipScope;
use App\Services\CustomerWalletService;
use App\Traits\HasUniqueReceiptNumber;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Illuminate\Validation\ValidationException;

class CustomerController extends Controller
{
    use HasUniqueReceiptNumber;

    private function applyTenantScope($query, bool $workspaceRead = false)
    {
        $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $userId = (int) (auth()->id() ?? 0);

        $user = auth()->user();
        if ($workspaceRead && $user && ($user->hasPermissionTo('customers.customers.view_all') || $user->hasPermissionTo('customers.customers.view'))) {
            TenantOwnershipScope::apply($query, 'customers', $companyId, $userId, true);
        } elseif ($companyId > 0 && Schema::hasColumn('customers', 'company_id')) {
            $query->where('company_id', $companyId);
        } elseif ($userId > 0 && Schema::hasColumn('customers', 'user_id')) {
            $query->where('user_id', $userId);
        }

        if ($user && !$user->hasPermissionTo('customers.customers.view_all')
            && !$user->hasPermissionTo('customers.customers.view')
            && $user->hasPermissionTo('customers.customers.view_own')) {
            abort_unless(Schema::hasColumn('customers', 'user_id'), 403);
            $query->where('customers.user_id', $user->id);
        }

        if (auth()->user()?->isDemoUser()) {
            $previewCustomerId = (int) session('demo_customer_preview_id', 0);
            if ($previewCustomerId > 0) {
                $query->where('customers.id', $previewCustomerId);
            }
        }

        return $query;
    }

    /**
     * Display a listing of customers.
     */
    public function index(Request $request)
    {
        $customerQuery = $this->buildCustomerQuery($request);
        $summaryCustomers = (clone $customerQuery)->get();

        $customers = $customerQuery
            ->paginate(\App\Support\PageSize::resolve())->withQueryString();

        $this->applyCustomerListBalances($customers->getCollection());

        $summary = $this->buildCustomerListSummary($summaryCustomers);
        $reportMeta = $this->buildCustomerListReportMeta($request, $summaryCustomers);

        return view('Customers.customers', compact('customers', 'summary', 'reportMeta'));
    }

    /**
     * Show the form for creating a new customer.
     */
    public function create()
    {
        $availableBranches = $this->getAvailableBranches();
        $returnTo = request()->query('return_to') === 'pos' ? 'pos' : 'customers';
        $returnUrl = $returnTo === 'pos' && \Illuminate\Support\Facades\Route::has('sales.showPos')
            ? route('sales.showPos')
            : route('customers.index');

        return view('Customers.add-customer', compact('availableBranches', 'returnTo', 'returnUrl'));
    }

    /**
     * Store a newly created customer in storage.
     */
    public function store(Request $request)
    {
        $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $clientRecordId = trim((string) $request->input('client_record_id', ''));

        if ($clientRecordId !== '' && mb_strlen($clientRecordId) <= 64) {
            $existingCustomer = Customer::query()
                ->where('company_id', $companyId)
                ->where('client_record_id', $clientRecordId)
                ->first();

            if ($existingCustomer) {
                return response()->json([
                    'success' => true,
                    'message' => 'Customer was already synchronized.',
                    'customer_id' => $existingCustomer->id,
                    'already_synced' => true,
                ]);
            }
        }

        $request->validate([
            'customer_name' => 'required|string|max:191',
            'email'         => 'nullable|email|max:191',
            'phone'         => 'nullable|string|max:191',
            'balance'       => 'nullable|numeric|min:0',
            'opening_balance_date' => 'nullable|date',
            'credit_limit'  => 'nullable|numeric|min:0',
            'image'         => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
            'client_record_id' => 'nullable|string|max:64',
            'client_recorded_at' => 'nullable|date',
            'return_to' => 'nullable|in:pos,customers',
        ]);

        $this->rejectDuplicateCustomerName((string) $request->input('customer_name'));

        // Capture all possible form fields, then keep only real DB columns.
        $data = $request->only([
            'customer_name', 'email', 'phone', 'currency', 'website', 'notes', 'credit_limit',
            'opening_balance_date',
            'billing_name', 'billing_address_line1', 'billing_address_line2', 
            'billing_country', 'billing_city', 'billing_state', 'billing_pincode',
            'shipping_name', 'shipping_address_line1', 'shipping_address_line2', 
            'shipping_country', 'shipping_city', 'shipping_state', 'shipping_pincode',
            'bank_name', 'branch', 'account_holder', 'account_number', 'ifsc'
        ]);
        $data['customer_name'] = trim((string) $data['customer_name']);

        $data['status'] = 'active'; 
        $data['balance'] = (float) $request->input('balance', 0.00);
        if ($request->filled('opening_balance_date')) {
            $data['opening_balance_date'] = $request->input('opening_balance_date');
        }
        if ($request->filled('credit_limit')) {
            $data['credit_limit'] = (float) $request->input('credit_limit', 0.00);
        }

        if ($request->hasFile('image')) {
            $data['image'] = $request->file('image')->store('profiles', 'public');
        }

        if ($request->filled('opening_balance_date')) {
            $data['opening_balance_date'] = $request->input('opening_balance_date');
        }
        $data = $this->sanitizeForCustomerColumns($data);

        if (Schema::hasColumn('customers', 'company_id')) {
            $data['company_id'] = session('current_tenant_id') ?? auth()->user()?->company_id;
        }
        if (Schema::hasColumn('customers', 'user_id')) {
            $data['user_id'] = auth()->id();
        }
        if (Schema::hasColumn('customers', 'client_record_id')) {
            $data['client_record_id'] = $clientRecordId !== '' ? $clientRecordId : null;
        }
        if (Schema::hasColumn('customers', 'client_recorded_at')) {
            $data['client_recorded_at'] = $request->input('client_recorded_at');
        }
        $selectedBranchId = trim((string) $request->input('branch_id', ''));
        $branchMatch = $selectedBranchId !== ''
            ? collect($this->getAvailableBranches())->firstWhere('id', $selectedBranchId)
            : null;
        $resolvedBranch = $branchMatch ?? $this->getActiveBranchContext();
        if (Schema::hasColumn('customers', 'branch_id')) {
            $data['branch_id'] = $resolvedBranch['id'] ?? null;
        }
        if (Schema::hasColumn('customers', 'branch_name')) {
            $data['branch_name'] = $resolvedBranch['name'] ?? null;
        }

        $customer = Customer::create($data);

        // Post opening balance journal entry so it reflects on the balance sheet
        $openingBalance = (float) ($data['balance'] ?? 0);
        if ($openingBalance > 0) {
            $this->postCustomerOpeningBalanceJournal($customer, $openingBalance);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Customer added successfully.',
                'customer_id' => $customer->id,
                'customer' => [
                    'id' => $customer->id,
                    'name' => $customer->customer_name ?? $customer->name,
                    'price_list_id' => $customer->price_list_id,
                    'outstanding_balance' => (float) ($customer->balance ?? 0),
                ],
                'return_url' => $request->input('return_to') === 'pos' && \Illuminate\Support\Facades\Route::has('sales.showPos')
                    ? route('sales.showPos')
                    : route('customers.index'),
            ], 201);
        }

        if ($request->input('return_to') === 'pos' && \Illuminate\Support\Facades\Route::has('sales.showPos')) {
            return redirect()->route('sales.showPos')->with('success', 'Customer added successfully.');
        }

        return redirect()->route('customers.index')->with('success', 'Customer added successfully.');
    }

    /**
     * Display the specified customer.
     */
    public function show($id)
    {
        $customerQuery = $this->applyTenantScope(Customer::query(), workspaceRead: true);
        $this->withSalesBalances($customerQuery);
        $customer = $customerQuery->findOrFail($id);
        $walletBalance = app(CustomerWalletService::class)->balance($customer);
        $this->applyCustomerListBalance($customer);
        $salesQuery = Sale::query()->withoutGlobalScope('company_id')->where('customer_id', $customer->id);
        $this->applySaleTenantScope($salesQuery);
        $sales = $salesQuery->get();
        $customer->setRelation('sales', $sales);

        $paidQuery = Payment::query()->withoutGlobalScope('tenant')->where(function ($query) use ($customer, $sales) {
            $query->where('customer_id', $customer->id);
            if ($sales->isNotEmpty()) {
                $query->orWhereIn('sale_id', $sales->pluck('id'));
            }
        });
        $this->applyCustomerPaymentTenantScope($paidQuery, $customer);
        $ignoredStatuses = ['failed', 'cancelled', 'canceled', 'pending approval', 'rejected', 'refunded', 'void'];
        $recordedPayments = $paidQuery->get()->reject(fn ($payment) => in_array(strtolower(trim((string) ($payment->status ?? ''))), $ignoredStatuses, true));
        $totalCustomerPaid = max((float) $sales->sum(fn ($sale) => (float) ($sale->paid ?? $sale->amount_paid ?? 0)), (float) $recordedPayments->sum('amount'));

        $invoicesQuery = Invoice::query()->withoutGlobalScope('tenant')->where('customer_id', $customer->id);
        $companyId = (int) ($customer->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $userId = (int) (auth()->id() ?? 0);
        if ($companyId > 0 && Schema::hasColumn('invoices', 'company_id')) {
            $invoicesQuery->where(function ($tenant) use ($companyId, $userId) {
                $tenant->where('company_id', $companyId);
                if ($userId > 0 && Schema::hasColumn('invoices', 'user_id')) {
                    $tenant->orWhere(fn ($legacy) => $legacy->whereNull('company_id')->where('user_id', $userId));
                }
            });
        } elseif ($userId > 0 && Schema::hasColumn('invoices', 'user_id')) {
            $invoicesQuery->where('user_id', $userId);
        }
        $user = auth()->user();
        if ($user && !$user->hasPermissionTo('sales.invoices.view_all')
            && !$user->hasPermissionTo('sales.invoices.view')
            && $user->hasPermissionTo('sales.invoices.view_own')) {
            if (Schema::hasColumn('invoices', 'user_id')) {
                $invoicesQuery->where('invoices.user_id', $user->id);
            } else {
                $invoicesQuery->whereRaw('1 = 0');
            }
        }
        $invoices = $invoicesQuery->get();
        $customer->setRelation('invoices', $invoices);

        $invoicescards = [
            [
                'title'  => 'Total Invoices',
                'amount' => $invoices->count(),
                'icon'   => 'clipboard-text',
                'class'  => 'bg-blue-light',
            ],
            [
                'title'  => 'Total Sales',
                'amount' => '₦' . \App\Support\CompactNumber::format($customer->sales->sum('total'), 2),
                'icon'   => 'archive',
                'class'  => 'bg-green-light',
            ],
            [
                'title'  => 'Pending Balance',
                'amount' => '₦' . \App\Support\CompactNumber::format($customer->computed_balance, 2),
                'icon'   => 'clock',
                'class'  => 'bg-orange-light',
            ],
            [
                'title'  => 'Total Paid',
                'amount' => '₦' . \App\Support\CompactNumber::format($totalCustomerPaid, 2),
                'icon'   => 'check-circle',
                'class'  => 'bg-emerald-light',
            ]
        ];

        $recentSales = collect();
        if ($user && ($user->hasPermissionTo('sales.invoices.view_all')
            || $user->hasPermissionTo('sales.invoices.view_own')
            || $user->hasPermissionTo('sales.invoices.view'))) {
            $invoiceQuery = Sale::query()->where('sales.customer_id', $customer->id);
            $this->applySaleTenantScope($invoiceQuery, includeWorkspaceOwners: true);
            $recentSales = $this->excludeOpeningBalanceSales($invoiceQuery)->latest('sales.created_at')
                ->limit(20)->get(['id', 'invoice_no', 'created_at', 'total', 'payment_status']);
        }

        return view('Customers.customer-details', compact('customer', 'invoices', 'invoicescards', 'recentSales', 'walletBalance'));
    }

    /**
     * Show the form for editing the specified customer.
     */
    public function edit($id)
    {
        $customer = $this->applyTenantScope(Customer::query())->findOrFail($id);
        return view('Customers.edit-customer', compact('customer'));
    }

   /**
     * Update the specified customer in storage.
     */
    public function update(Request $request, $id)
    {
        $customer = $this->applyTenantScope(Customer::query())->findOrFail($id);

        $request->validate([
            'customer_name' => 'required|string|max:191',
            'email'         => 'nullable|email|max:191',
            'phone'         => 'nullable|string|max:191',
            'image'         => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            'status'        => 'required|in:active,deactive',
            'balance'       => 'nullable|numeric|min:0',
            'opening_balance_date' => 'nullable|date',
            'credit_limit'  => 'nullable|numeric|min:0',
        ]);

        $this->rejectDuplicateCustomerName((string) $request->input('customer_name'), (int) $customer->id);

        // Capture all possible form fields for update, then keep only real DB columns.
        $data = $request->only([
            'customer_name', 'email', 'phone', 'status', 'currency', 'website', 'notes', 'balance', 'credit_limit',
            'opening_balance_date',
            'billing_name', 'billing_address_line1', 'billing_address_line2', 
            'billing_country', 'billing_city', 'billing_state', 'billing_pincode',
            'shipping_name', 'shipping_address_line1', 'shipping_address_line2', 
            'shipping_country', 'shipping_city', 'shipping_state', 'shipping_pincode',
            'bank_name', 'branch', 'account_holder', 'account_number', 'ifsc'
        ]);
        $data['customer_name'] = trim((string) $data['customer_name']);

        if ($request->hasFile('image')) {
            if ($customer->image && Storage::disk('public')->exists($customer->image)) {
                Storage::disk('public')->delete($customer->image);
            }
            $data['image'] = $request->file('image')->store('profiles', 'public');
        }

        $data = $this->sanitizeForCustomerColumns($data);

        $customer->update($data);

        // Sync opening balance journal entries so the balance sheet always stays current
        $this->reverseCustomerOpeningBalanceJournal($customer->id);
        $freshBalance = (float) ($customer->fresh()->balance ?? 0);
        if ($freshBalance > 0) {
            $this->postCustomerOpeningBalanceJournal($customer->fresh(), $freshBalance);
        }

        // CHANGE THIS LINE: 
        // From: return redirect()->route('customers.show', $customer->id)
        // To:   return redirect()->route('customers.index')
        
        $redirectTo = (string) $request->input('redirect_to', '');
        if ($redirectTo === 'show') {
            return redirect()->route('customers.show', $customer->id)
                ->with('success', 'Customer record updated successfully.');
        }

        return redirect()->route('customers.index')
            ->with('success', 'Customer record updated successfully.');
    }

    private function rejectDuplicateCustomerName(string $customerName, ?int $exceptCustomerId = null): void
    {
        $normalizedName = mb_strtolower(trim($customerName));
        if ($normalizedName === '') {
            return;
        }

        $query = Customer::query()
            ->whereRaw('LOWER(TRIM(customer_name)) = ?', [$normalizedName]);

        $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        if (Schema::hasColumn('customers', 'company_id') && $companyId > 0) {
            $query->where('company_id', $companyId);
        } elseif (Schema::hasColumn('customers', 'user_id')) {
            $query->where('user_id', (int) auth()->id());
        } elseif (Schema::hasColumn('customers', 'company_id')) {
            $query->whereNull('company_id');
        }

        if ($exceptCustomerId !== null) {
            $query->whereKeyNot($exceptCustomerId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'customer_name' => 'A customer with this name already exists in this business. Edit the existing customer instead of creating another one.',
            ]);
        }
    }

    /**
     * Toggle Status and Filters.
     */
    public function activeView(Request $request)
    {
        $customerQuery = $this->buildCustomerQuery($request, 'active');
        $summaryCustomers = (clone $customerQuery)->get();

        $customers = $customerQuery
            ->paginate(\App\Support\PageSize::resolve())->withQueryString();

        $this->applyCustomerListBalances($customers->getCollection());

        $summary = $this->buildCustomerListSummary($summaryCustomers);
        $reportMeta = $this->buildCustomerListReportMeta($request, $summaryCustomers, 'Active Customers');

        return view('Customers.customers', compact('customers', 'summary', 'reportMeta'));
    }

    public function deactiveView(Request $request)
    {
        $customerQuery = $this->buildCustomerQuery($request, 'deactive');
        $summaryCustomers = (clone $customerQuery)->get();

        $customers = $customerQuery
            ->paginate(\App\Support\PageSize::resolve())->withQueryString();

        $this->applyCustomerListBalances($customers->getCollection());

        $summary = $this->buildCustomerListSummary($summaryCustomers);
        $reportMeta = $this->buildCustomerListReportMeta($request, $summaryCustomers, 'Inactive Customers');

        return view('Customers.customers', compact('customers', 'summary', 'reportMeta'));
    }

    private function buildCustomerQuery(Request $request, ?string $fixedStatus = null)
    {
        $query = Customer::query()->latest();
        $this->applyTenantScope($query, workspaceRead: true);

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder->where('customer_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        if ($fixedStatus !== null) {
            $query->where('status', $fixedStatus);
        } elseif ($request->filled('status')) {
            $query->where('status', trim((string) $request->input('status')));
        }

        $this->applyCustomerCreatedAtFilter($query, $request);

        $this->withSalesBalances($query);

        return $query;
    }

    private function applyCustomerCreatedAtFilter($query, Request $request): void
    {
        [$rangeStart, $rangeEnd] = $this->resolveCustomerQuickRange($request->input('quick_range'));

        $startDate = $request->filled('start_date')
            ? Carbon::parse($request->input('start_date'))->startOfDay()
            : $rangeStart;
        $endDate = $request->filled('end_date')
            ? Carbon::parse($request->input('end_date'))->endOfDay()
            : $rangeEnd;

        if ($startDate) {
            $query->where('created_at', '>=', $startDate);
        }

        if ($endDate) {
            $query->where('created_at', '<=', $endDate);
        }
    }

    private function resolveCustomerQuickRange(?string $quickRange): array
    {
        $quickRange = strtolower(trim((string) $quickRange));
        $now = now();

        return match ($quickRange) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'yesterday' => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay()],
            'this_week' => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'last_week' => [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek()],
            'last_7_days' => [$now->copy()->subDays(6)->startOfDay(), $now->copy()->endOfDay()],
            'last_30_days' => [$now->copy()->subDays(29)->startOfDay(), $now->copy()->endOfDay()],
            'this_month' => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            'last_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'this_year' => [$now->copy()->startOfYear(), $now->copy()->endOfYear()],
            'last_year' => [$now->copy()->subYear()->startOfYear(), $now->copy()->subYear()->endOfYear()],
            default => [null, null],
        };
    }

    private function buildCustomerListSummary($customers): array
    {
        $normalized = collect($customers);
        $this->applyCustomerListBalances($normalized);

        return [
            'total_customers' => $normalized->count(),
            'active_customers' => $normalized->filter(fn ($customer) => strtolower((string) ($customer->status ?? '')) === 'active')->count(),
            'contacts_on_file' => $normalized->filter(fn ($customer) => filled($customer->phone) || filled($customer->email))->count(),
            'total_opening_balance' => (float) $normalized->sum(fn ($customer) => (float) ($customer->opening_balance_original_display ?? 0)),
            'total_invoice_due' => (float) $normalized->sum(fn ($customer) => (float) ($customer->sales_balance_sum ?? 0)),
            'total_receivables' => (float) $normalized->sum(fn ($customer) => (float) ($customer->computed_balance ?? 0)),
            'total_advance_balance' => (float) $normalized->sum(fn ($customer) => (float) ($customer->wallet_balance_available ?? 0)),
        ];
    }

    private function applyCustomerListBalances($customers): void
    {
        $customers = collect($customers);
        $customers->each(fn ($customer) => $this->applyCustomerListBalance($customer));
        if ($customers->isEmpty()) {
            return;
        }

        $balances = collect();
        if (Schema::hasTable('customer_wallet_transactions')) {
            $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
            $balances = CustomerWalletTransaction::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereIn('customer_id', $customers->pluck('id'))
                ->where('status', 'Posted')
                ->selectRaw("customer_id, COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount ELSE -amount END), 0) AS balance")
                ->groupBy('customer_id')
                ->pluck('balance', 'customer_id');
        }

        $customers->each(fn ($customer) => $customer->setAttribute(
            'wallet_balance_available',
            round((float) ($balances[$customer->id] ?? 0), 2)
        ));
    }

    private function applyCustomerListBalance(Customer $customer): void
    {
        $openingOriginal = $customer->opening_balance_original;
        $openingPaid = max(0, (float) ($customer->opening_balance_paid ?? 0));
        $recordedPaid = max(0, (float) ($customer->opening_balance_recorded_paid ?? 0));
        $recordedDue = max(0, (float) ($customer->opening_balance_recorded_due ?? 0));
        $openingOriginal = $openingOriginal !== null
            ? max((float) $openingOriginal, $recordedPaid + $recordedDue, (float) ($customer->balance ?? 0) + $openingPaid)
            : max(0, (float) ($customer->balance ?? 0) + $openingPaid);
        $openingDue = max(0, round($openingOriginal - $openingPaid, 2));

        $customer->opening_balance_original_display = $openingOriginal;
        $customer->opening_balance_due = $openingDue;
        $customer->computed_balance = $openingDue + (float) ($customer->sales_balance_sum ?? 0);
    }

    private function buildCustomerListReportMeta(Request $request, $customers, string $title = 'Customers'): array
    {
        [$rangeStart, $rangeEnd] = $this->resolveCustomerQuickRange($request->input('quick_range'));

        $periodFrom = $request->filled('start_date')
            ? Carbon::parse($request->input('start_date'))->startOfDay()
            : $rangeStart;
        $periodTo = $request->filled('end_date')
            ? Carbon::parse($request->input('end_date'))->endOfDay()
            : $rangeEnd;

        $quickRangeLabels = [
            'today' => 'Today',
            'yesterday' => 'Yesterday',
            'this_week' => 'This Week',
            'last_week' => 'Last Week',
            'last_7_days' => 'Last 7 Days',
            'last_30_days' => 'Last 30 Days',
            'this_month' => 'This Month',
            'last_month' => 'Last Month',
            'this_year' => 'This Year',
            'last_year' => 'Last Year',
        ];

        $quickRange = strtolower(trim((string) $request->input('quick_range')));
        $branch = $this->getActiveBranchContext();
        $latestCustomer = collect($customers)->sortByDesc('created_at')->first();

        return [
            'title' => $title,
            'generated_at' => now(),
            'period_from' => $periodFrom,
            'period_to' => $periodTo,
            'period_label' => $periodFrom && $periodTo
                ? $periodFrom->format('d M Y') . ' to ' . $periodTo->format('d M Y')
                : ($quickRangeLabels[$quickRange] ?? 'All customer records'),
            'branch_name' => $branch['name'] ?? 'Workspace Default',
            'status_scope' => $request->filled('status') ? ucfirst((string) $request->input('status')) : 'All statuses',
            'latest_customer_date' => $latestCustomer?->created_at,
        ];
    }

    private function getActiveBranchContext(): array
    {
        $branchId = session('active_branch_id') ? (string) session('active_branch_id') : null;
        $branchName = session('active_branch_name') ? (string) session('active_branch_name') : null;

        if (!$branchId && !$branchName && Schema::hasTable('settings')) {
            $companyId = (int) (auth()->user()?->company_id ?? 0);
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
        ];
    }

    private function getAvailableBranches(): array
    {
        $companyId = (int) (auth()->user()?->company_id ?? 0);
        if ($companyId <= 0) {
            return [];
        }
        $key = 'branches_json_company_' . $companyId;
        $raw = (string) (DB::table('settings')->where('key', $key)->value('value') ?? '');
        $decoded = json_decode($raw, true);

        return collect(is_array($decoded) ? $decoded : [])
            ->filter(fn ($branch) => !empty($branch['id']) && !empty($branch['name']))
            ->values()
            ->all();
    }

    private function applySaleBranchFilter($query, string $salesTable = 'sales')
    {
        $branchId = trim((string) ($this->getActiveBranchContext()['id'] ?? ''));
        $branchName = trim((string) ($this->getActiveBranchContext()['name'] ?? ''));

        if ($branchId === '' && $branchName === '') {
            return $query;
        }

        return $query->where(function ($sub) use ($salesTable, $branchId, $branchName) {
            if ($branchId !== '' && Schema::hasColumn('sales', 'branch_id')) {
                $sub->where("{$salesTable}.branch_id", $branchId);
            } elseif ($branchName !== '' && Schema::hasColumn('sales', 'branch_name')) {
                $sub->where("{$salesTable}.branch_name", $branchName);
            }

            if ($branchName !== '') {
                $sub->orWhereRaw(
                    "JSON_UNQUOTE(JSON_EXTRACT(COALESCE({$salesTable}.payment_details, '{}'), '$.branch_name')) = ?",
                    [$branchName]
                )->orWhereRaw(
                    "JSON_UNQUOTE(JSON_EXTRACT(COALESCE({$salesTable}.payment_details, '{}'), '$.branch.name')) = ?",
                    [$branchName]
                );
            }
        });
    }

    private function applySaleTenantScope($query, bool $includeWorkspaceOwners = false)
    {
        $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $userId = (int) (auth()->id() ?? 0);

        $user = auth()->user();
        if ($includeWorkspaceOwners && $user && ($user->hasPermissionTo('sales.invoices.view_all') || $user->hasPermissionTo('sales.invoices.view'))) {
            TenantOwnershipScope::apply($query, 'sales', $companyId, $userId, true);
        } elseif ($companyId > 0 && Schema::hasColumn('sales', 'company_id')) {
            $query->where(function ($tenant) use ($companyId, $userId) {
                $tenant->where('sales.company_id', $companyId);
                if ($userId > 0 && Schema::hasColumn('sales', 'user_id')) {
                    $tenant->orWhere(function ($legacy) use ($userId) {
                        $legacy->whereNull('sales.company_id')->where('sales.user_id', $userId);
                    });
                }
            });
        } elseif ($userId > 0 && Schema::hasColumn('sales', 'user_id')) {
            $query->where('user_id', $userId);
        }

        if ($user && !$user->hasPermissionTo('sales.invoices.view_all')
            && !$user->hasPermissionTo('sales.invoices.view')
            && $user->hasPermissionTo('sales.invoices.view_own')) {
            abort_unless(Schema::hasColumn('sales', 'user_id'), 403);
            $query->where('sales.user_id', $user->id);
        }

        if (auth()->user()?->isDemoUser()) {
            $previewCustomerId = (int) session('demo_customer_preview_id', 0);
            if ($previewCustomerId > 0 && Schema::hasColumn('sales', 'customer_id')) {
                $query->where('customer_id', $previewCustomerId);
            }
        }

        return $query;
    }

    private function excludeOpeningBalanceSales($query, string $salesTable = 'sales')
    {
        if (!Schema::hasColumn('sales', 'invoice_no')) {
            return $query;
        }

        return $query->where(function ($sub) use ($salesTable) {
            $sub->whereNull("{$salesTable}.invoice_no")
                ->orWhere("{$salesTable}.invoice_no", 'not like', 'OPENING-BAL-%');
        });
    }

    private function withSalesBalances($query): void
    {
        if (!Schema::hasTable('sales') || !Schema::hasColumn('sales', 'customer_id')) {
            return;
        }

        if (Schema::hasColumn('sales', 'invoice_no') && Schema::hasColumn('sales', 'total')) {
            $openingSaleFinancials = function ($saleQuery) {
                $saleQuery->withoutGlobalScope('company_id')
                    ->where('invoice_no', 'like', 'OPENING-BAL-%');
                $this->applySaleTenantScope($saleQuery);
            };
            $query->withMax(['sales as opening_balance_original' => $openingSaleFinancials], 'total');

            if (Schema::hasColumn('sales', 'balance')) {
                $query->withMax(['sales as opening_balance_recorded_due' => $openingSaleFinancials], 'balance');
            }
            $openingPaidColumn = Schema::hasColumn('sales', 'paid') ? 'paid' : (Schema::hasColumn('sales', 'amount_paid') ? 'amount_paid' : null);
            if ($openingPaidColumn) {
                $query->withMax(['sales as opening_balance_recorded_paid' => $openingSaleFinancials], $openingPaidColumn);
            }
        }

        if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'amount') && Schema::hasColumn('sales', 'invoice_no')) {
            $openingPaymentsQuery = DB::table('payments')
                ->join('sales', 'sales.id', '=', 'payments.sale_id')
                ->selectRaw('COALESCE(SUM(payments.amount), 0)')
                ->whereColumn('sales.customer_id', 'customers.id')
                ->where('sales.invoice_no', 'like', 'OPENING-BAL-%');

            $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
            $userId = (int) (auth()->id() ?? 0);
            if ($companyId > 0 && Schema::hasColumn('sales', 'company_id')) {
                $openingPaymentsQuery->where(function ($tenant) use ($companyId, $userId) {
                    $tenant->where('sales.company_id', $companyId);
                    if ($userId > 0 && Schema::hasColumn('sales', 'user_id')) {
                        $tenant->orWhere(fn ($legacy) => $legacy->whereNull('sales.company_id')->where('sales.user_id', $userId));
                    }
                });
            } elseif ($userId > 0 && Schema::hasColumn('sales', 'user_id')) {
                $openingPaymentsQuery->where('sales.user_id', $userId);
            }
            if ($companyId > 0 && Schema::hasColumn('payments', 'company_id')) {
                $openingPaymentsQuery->where(function ($tenant) use ($companyId, $userId) {
                    $tenant->where('payments.company_id', $companyId);
                    if ($userId > 0 && Schema::hasColumn('payments', 'user_id')) {
                        $tenant->orWhere(fn ($legacy) => $legacy->whereNull('payments.company_id')->where('payments.user_id', $userId));
                    }
                });
            } elseif ($userId > 0 && Schema::hasColumn('payments', 'user_id')) {
                $openingPaymentsQuery->where('payments.user_id', $userId);
            }
            if (auth()->user()?->isDemoUser()) {
                $previewCustomerId = (int) session('demo_customer_preview_id', 0);
                if ($previewCustomerId > 0) {
                    $openingPaymentsQuery->where('sales.customer_id', $previewCustomerId);
                }
            }
            if (Schema::hasColumn('payments', 'status')) {
                $openingPaymentsQuery->whereNotIn(DB::raw("LOWER(COALESCE(payments.status, ''))"), [
                    'failed', 'cancelled', 'canceled', 'pending approval', 'rejected', 'refunded', 'void',
                ]);
            }
            $query->selectSub($openingPaymentsQuery, 'opening_balance_paid');
        }

        if (Schema::hasColumn('sales', 'balance')) {
            $query->withSum(['sales as sales_balance_sum' => function ($saleQuery) {
                $saleQuery->withoutGlobalScope('company_id');
                $saleQuery->where('balance', '>', 0);
                $this->excludeOpeningBalanceSales($saleQuery, 'sales');
                $this->applySaleTenantScope($saleQuery);
            }], 'balance');
        }
    }

    private function calculateCustomerSalesBalance(int $customerId): float
    {
        if (!Schema::hasTable('sales') || !Schema::hasColumn('sales', 'customer_id') || !Schema::hasColumn('sales', 'balance')) {
            return 0.0;
        }

        $query = Sale::query()->withoutGlobalScope('company_id')->where('customer_id', $customerId)->where('balance', '>', 0);
        $this->excludeOpeningBalanceSales($query, 'sales');
        $this->applySaleTenantScope($query);

        return (float) $query->sum('balance');
    }

    private function calculateTotalReceivables(): float
    {
        $openingBalances = 0.0;
        $salesBalances = 0.0;

        $customerQuery = Customer::query();
        $this->applyTenantScope($customerQuery);
        if (Schema::hasColumn('customers', 'balance')) {
            $openingBalances = (float) $customerQuery->sum('balance');
        }

        if (Schema::hasTable('sales') && Schema::hasColumn('sales', 'balance')) {
            $salesQuery = Sale::query()->withoutGlobalScope('company_id')->where('balance', '>', 0);
            $this->excludeOpeningBalanceSales($salesQuery, 'sales');
            $this->applySaleTenantScope($salesQuery);
            $salesBalances = (float) $salesQuery->sum('balance');
        }

        return $openingBalances + $salesBalances;
    }

    private function paymentsRequireSaleId(): bool
    {
        if (!Schema::hasTable('payments')) {
            return false;
        }

        try {
            $columnInfo = DB::select("SHOW COLUMNS FROM payments WHERE Field = 'sale_id'");
            if (!empty($columnInfo) && isset($columnInfo[0]->Null)) {
                return strtolower((string) $columnInfo[0]->Null) === 'no';
            }
        } catch (\Throwable $exception) {
            return false;
        }

        return false;
    }

    private function resolveCustomerOpeningBalanceSnapshot(Customer $customer): array
    {
        $openingSaleQuery = Sale::query()
            ->withoutGlobalScope('company_id')
            ->where('customer_id', $customer->id)
            ->where('invoice_no', 'like', 'OPENING-BAL-%');
        $this->applySaleTenantScope($openingSaleQuery);
        $openingSale = $openingSaleQuery->latest('id')->first();

        $openingPaymentsQuery = Payment::query()
            ->withoutGlobalScope('tenant')
            ->where('customer_id', $customer->id);
        $this->applyCustomerPaymentTenantScope($openingPaymentsQuery, $customer);

        $openingPayments = $openingSale
            ? (clone $openingPaymentsQuery)->where('sale_id', $openingSale->id)->get()
            : collect();
        $ignoredStatuses = ['failed', 'cancelled', 'canceled', 'pending approval', 'rejected', 'refunded', 'void'];
        $openingPayments = $openingPayments->reject(fn ($payment) => in_array(strtolower(trim((string) ($payment->status ?? ''))), $ignoredStatuses, true))->values();
        $openingPaid = round((float) $openingPayments->sum('amount'), 2);

        $openingOriginal = $openingSale
            ? max(
                (float) ($openingSale->total ?? 0),
                (float) ($openingSale->paid ?? $openingSale->amount_paid ?? 0) + (float) ($openingSale->balance ?? 0),
                (float) ($customer->balance ?? 0) + $openingPaid
            )
            : max(0, (float) ($customer->balance ?? 0) + $openingPaid);

        return [
            'sale' => $openingSale,
            'payments' => $openingPayments,
            'original' => round($openingOriginal, 2),
            'paid' => $openingPaid,
            'due' => round(max(0, $openingOriginal - $openingPaid), 2),
        ];
    }

    private function applyCustomerPaymentTenantScope($query, ?Customer $customer = null)
    {
        $companyId = (int) ($customer?->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $userId = (int) (auth()->id() ?? 0);

        if ($companyId > 0 && Schema::hasColumn('payments', 'company_id')) {
            $query->where(function ($tenant) use ($companyId, $userId) {
                $tenant->where('payments.company_id', $companyId);
                if ($userId > 0 && Schema::hasColumn('payments', 'user_id')) {
                    $tenant->orWhere(fn ($legacy) => $legacy->whereNull('payments.company_id')->where('payments.user_id', $userId));
                }
            });
        } elseif ($userId > 0 && Schema::hasColumn('payments', 'user_id')) {
            $query->where('payments.user_id', $userId);
        }

        return $query;
    }

    private function resolveReceivePaymentAccountId(?string $paymentTarget): ?int
    {
        $paymentTarget = trim((string) $paymentTarget);
        if ($paymentTarget === '') {
            return null;
        }

        [$targetType, $targetId] = array_pad(explode(':', $paymentTarget, 2), 2, null);
        $targetType = strtolower((string) $targetType);
        $targetId = (int) $targetId;

        if ($targetId <= 0) {
            return null;
        }

        if ($targetType === 'account' && Schema::hasTable('accounts')) {
            return Account::query()->whereKey($targetId)->value('id');
        }

        if ($targetType === 'bank' && Schema::hasTable('banks')) {
            $bank = Bank::query()->find($targetId);
            if (!$bank) {
                return null;
            }

            if (!Schema::hasTable('accounts')) {
                return null;
            }

            $accountName = $bank->name ?? $bank->bank_name ?? 'Bank Account';
            $payload = [
                'type' => 'Asset',
                'is_active' => 1,
                'company_id' => session('current_tenant_id') ?? auth()->user()?->company_id,
                'user_id' => auth()->id(),
            ];
            if (Schema::hasColumn('accounts', 'code')) {
                $payload['code'] = 'BANK-' . str_pad((string) ($targetId ?: 1), 5, '0', STR_PAD_LEFT);
            }
            if (Schema::hasColumn('accounts', 'opening_balance')) {
                $payload['opening_balance'] = 0;
            }
            if (Schema::hasColumn('accounts', 'current_balance')) {
                $payload['current_balance'] = 0;
            }

            $account = Account::firstOrCreate(['name' => $accountName], $payload);
            return (int) $account->id;
        }

        return null;
    }

    public function receivePayment($id)
    {
        $customerQuery = $this->applyTenantScope(Customer::query());
        $this->withSalesBalances($customerQuery);
        $customer = $customerQuery->findOrFail($id);
        $this->applyCustomerListBalance($customer);
        $customer->setAttribute(
            'wallet_balance_available',
            app(\App\Services\CustomerWalletService::class)->balance($customer)
        );

        $outstandingSalesQuery = Sale::query()
            ->withoutGlobalScope('company_id')
            ->where('customer_id', $customer->id)
            ->where(function ($query) {
                $query->whereNull('invoice_no')
                    ->orWhere('invoice_no', 'not like', 'OPENING-BAL-%');
            })
            ->orderBy('order_date')
            ->orderBy('id');
        $this->applySaleTenantScope($outstandingSalesQuery);
        $customerSales = $outstandingSalesQuery->get();
        $outstandingSales = $customerSales->filter(fn ($sale) => (float) ($sale->balance ?? 0) > 0)->values();

        $paymentDestinations = collect();
        if (Schema::hasTable('accounts')) {
            $accountsQuery = Account::query()->orderBy('name');
            $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
            $userId = (int) (auth()->id() ?? 0);
            if ($companyId > 0 && Schema::hasColumn('accounts', 'company_id')) {
                $accountsQuery->where('company_id', $companyId);
            } elseif ($userId > 0 && Schema::hasColumn('accounts', 'user_id')) {
                $accountsQuery->where('user_id', $userId);
            }
            if (Schema::hasColumn('accounts', 'is_active')) {
                $accountsQuery->where('is_active', 1);
            }
            $paymentDestinations = $paymentDestinations->merge(
                $accountsQuery->get()->map(function ($account) {
                    return (object) [
                        'value' => 'account:' . $account->id,
                        'label' => $account->name,
                        'type' => 'Account',
                    ];
                })
            );
        }

        if (Schema::hasTable('banks')) {
            $banksQuery = Bank::query()->orderBy('name');
            $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
            $userId = (int) (auth()->id() ?? 0);
            if ($companyId > 0 && Schema::hasColumn('banks', 'company_id')) {
                $banksQuery->where('company_id', $companyId);
            } elseif ($userId > 0 && Schema::hasColumn('banks', 'user_id')) {
                $banksQuery->where('user_id', $userId);
            }
            $activeBranch = $this->getActiveBranchContext();
            $branchId = trim((string) ($activeBranch['id'] ?? ''));
            $branchName = trim((string) ($activeBranch['name'] ?? ''));
            if ($branchId !== '' || $branchName !== '') {
                $banksQuery->where(function ($sub) use ($branchId, $branchName) {
                    if ($branchId !== '' && Schema::hasColumn('banks', 'branch_id')) {
                        $sub->where('branch_id', $branchId);
                    }
                    if ($branchName !== '' && Schema::hasColumn('banks', 'branch_name')) {
                        $sub->orWhere('branch_name', $branchName);
                    }
                });
            }

            $existingLabels = $paymentDestinations->pluck('label')->map(fn ($label) => strtolower((string) $label))->all();
            $paymentDestinations = $paymentDestinations->merge(
                $banksQuery->get()
                    ->reject(fn ($bank) => in_array(strtolower((string) ($bank->name ?? '')), $existingLabels, true))
                    ->map(function ($bank) {
                        return (object) [
                            'value' => 'bank:' . $bank->id,
                            'label' => $bank->name,
                            'type' => 'Bank',
                        ];
                    })
            );
        }

        $openingSnapshot = $this->resolveCustomerOpeningBalanceSnapshot($customer);
        $outstandingOpeningBalance = (float) ($openingSnapshot['due'] ?? 0);
        $outstandingInvoicesTotal = (float) $outstandingSales->sum('balance');
        $customer->computed_balance = $outstandingOpeningBalance + $outstandingInvoicesTotal;
        $supportsStandalonePayments = !$this->paymentsRequireSaleId();
        $activeBranch = $this->getActiveBranchContext();
        $paymentHistoryQuery = Payment::query()->withoutGlobalScope('tenant')->with([
            'account',
            'sale' => fn ($saleQuery) => $saleQuery->withoutGlobalScope('company_id'),
            'creator',
        ])
            ->where(function ($query) use ($customer, $customerSales) {
                $query->where('customer_id', $customer->id);
                if ($customerSales->isNotEmpty()) {
                    $query->orWhereIn('sale_id', $customerSales->pluck('id'));
                }
            })
            ->orderBy('created_at')
            ->orderBy('id');
        $this->applyCustomerPaymentTenantScope($paymentHistoryQuery, $customer);
        $paymentHistory = $paymentHistoryQuery->get();

        $paymentTimeline = collect();
        $runningOpeningBalance = (float) ($openingSnapshot['original'] ?? 0);
        if ($runningOpeningBalance > 0) {
            $openingDate = $customer->opening_balance_date
                ? \Illuminate\Support\Carbon::parse($customer->opening_balance_date)->startOfDay()
                : ($openingSnapshot['sale']?->order_date
                    ? \Illuminate\Support\Carbon::parse($openingSnapshot['sale']->order_date)->startOfDay()
                    : ($openingSnapshot['sale']?->created_at ?: $customer->created_at));

            $paymentTimeline->push([
                'date' => $openingDate,
                'reference' => 'OPENING',
                'payment_id' => $openingSnapshot['sale']?->invoice_no ?: 'OPENING-BAL-' . $customer->id,
                'type' => 'Opening Balance',
                'entry_icon' => 'fa-flag-checkered',
                'method' => 'Opening Entry',
                'status' => $runningOpeningBalance > 0 ? 'Outstanding' : 'Cleared',
                'status_class' => $runningOpeningBalance > 0 ? 'warning' : 'success',
                'account' => 'Customer Opening Balance',
                'branch' => $openingSnapshot['sale']?->branch_name ?: ($activeBranch['name'] ?? 'Workspace Default'),
                'note' => 'Opening balance carried into customer ledger.',
                'source_label' => 'Opening Entry',
                'invoice_amount' => $runningOpeningBalance,
                'payment_amount' => 0.0,
                'amount' => $runningOpeningBalance,
                'running_balance' => $runningOpeningBalance,
                'created_by' => 'System',
            ]);
        }

        foreach ($customerSales as $sale) {
            $paymentTimeline->push([
                'date' => $sale->order_date ?: $sale->created_at,
                'reference' => $sale->invoice_no ?: ('SALE-' . $sale->id),
                'payment_id' => $sale->invoice_no ?: ('SALE-' . $sale->id),
                'type' => 'Invoice',
                'entry_icon' => 'fa-file-invoice',
                'method' => 'Invoice',
                'status' => (float) ($sale->balance ?? 0) <= 0 ? 'Paid' : ((float) ($sale->balance ?? 0) < (float) ($sale->total ?? 0) ? 'Partial' : 'Outstanding'),
                'status_class' => (float) ($sale->balance ?? 0) <= 0 ? 'success' : 'warning',
                'account' => 'Accounts Receivable',
                'branch' => $sale->branch_name ?: ($activeBranch['name'] ?? 'Workspace Default'),
                'note' => 'Credit invoice issued.',
                'source_label' => 'Invoice',
                'invoice_amount' => (float) ($sale->total ?? 0),
                'payment_amount' => 0.0,
                'amount' => (float) ($sale->total ?? 0),
                'running_balance' => null,
                'created_by' => 'System',
            ]);

            $salePayments = $paymentHistory->where('sale_id', $sale->id)
                ->reject(fn ($payment) => in_array(strtolower(trim((string) ($payment->status ?? ''))), ['failed', 'cancelled', 'canceled', 'pending approval', 'rejected', 'refunded', 'void'], true));
            $recordedPaid = (float) $salePayments->sum('amount');
            $storedPaid = max((float) ($sale->paid ?? 0), (float) ($sale->amount_paid ?? 0));
            $untrackedPaid = max(0, round($storedPaid - $recordedPaid, 2));
            if ($untrackedPaid > 0) {
                $paymentTimeline->push([
                    'date' => $sale->updated_at ?: $sale->created_at,
                    'reference' => ($sale->invoice_no ?: ('SALE-' . $sale->id)) . '-APPLIED',
                    'payment_id' => ($sale->invoice_no ?: ('SALE-' . $sale->id)) . '-APPLIED',
                    'type' => 'Payment',
                    'entry_icon' => 'fa-money-bill-wave',
                    'method' => 'Invoice allocation',
                    'status' => 'Completed',
                    'status_class' => 'success',
                    'account' => 'Not assigned',
                    'branch' => $sale->branch_name ?: ($activeBranch['name'] ?? 'Workspace Default'),
                    'note' => 'Payment recorded on invoice.',
                    'source_label' => $sale->invoice_no ?: 'Invoice payment',
                    'invoice_amount' => 0.0,
                    'payment_amount' => $untrackedPaid,
                    'amount' => $untrackedPaid,
                    'running_balance' => null,
                    'created_by' => 'System',
                ]);
            }
        }

        $paymentBatches = $paymentHistory->groupBy(function ($payment) {
            $reference = trim((string) ($payment->reference ?? ''));
            if ($reference === '') {
                return 'payment:' . $payment->id;
            }

            $date = $payment->created_at
                ? \Illuminate\Support\Carbon::parse($payment->created_at)->format('Y-m-d')
                : 'undated';
            return implode('|', [
                'receipt:' . $reference,
                $date,
                strtolower(trim((string) ($payment->method ?? ''))),
                (string) ($payment->created_by ?? ''),
            ]);
        });

        foreach ($paymentBatches as $paymentBatch) {
            // One received amount can be allocated across several invoices and
            // an advance. Collapse exact repeated allocations from old retry
            // submissions so one receipt is shown once in customer history.
            $allocations = $paymentBatch->unique(function ($payment) {
                return implode('|', [
                    (string) ($payment->sale_id ?? 'wallet'),
                    number_format((float) ($payment->amount ?? 0), 2, '.', ''),
                    strtolower(trim((string) ($payment->method ?? ''))),
                    strtolower(trim((string) ($payment->status ?? ''))),
                    (string) ($payment->source ?? ''),
                    (string) ($payment->payment_account_id ?? $payment->account_id ?? ''),
                    (string) ($payment->created_by ?? ''),
                ]);
            })->values();
            $payment = $allocations->first();
            if (!$payment) {
                continue;
            }

            $allocationIds = $allocations->pluck('id')->map(fn ($paymentId) => (int) $paymentId)->all();
            $isOpeningPayment = $allocations->contains(function ($allocation) use ($openingSnapshot) {
                return !empty($openingSnapshot['sale'])
                    && (int) $allocation->sale_id === (int) $openingSnapshot['sale']->id;
            });
            $receivedAmount = round((float) $allocations->sum('amount'), 2);
            $appliedAmount = round((float) $allocations
                ->reject(fn ($allocation) => ($allocation->source ?? null) === 'customer_wallet_deposit' || empty($allocation->sale_id))
                ->sum('amount'), 2);
            $walletAmount = round(max(0, $receivedAmount - $appliedAmount), 2);
            if ($isOpeningPayment) {
                $runningOpeningBalance = max(0, $runningOpeningBalance - $appliedAmount);
            }

            // A batch containing both invoice allocation and wallet remainder
            // is one receipt; state the split in its note, while the running
            // receivable balance only deducts the applied portion.
            $note = $allocations->pluck('note')->filter()->unique()->implode(' · ')
                ?: ($isOpeningPayment ? 'Customer opening balance payment received.' : 'Customer payment received.');
            if ($walletAmount > 0 && $appliedAmount > 0) {
                $note .= ' Applied ₦' . number_format($appliedAmount, 2) . ' to balances; ₦'
                    . number_format($walletAmount, 2) . ' credited to wallet.';
            }
            $accountNames = $allocations->map(fn ($allocation) => $allocation->account?->name)
                ->filter()->unique()->values();
            $receiptNumbers = $allocations->pluck('receipt_no')->filter()->unique()->values();
            $paymentStatus = trim((string) ($payment->status ?: 'Completed'));
            if ($isOpeningPayment && strtolower($paymentStatus) === 'pending') {
                $paymentStatus = 'Completed';
            }

            $paymentTimeline->push([
                'date' => $payment->created_at,
                'reference' => $payment->reference ?: ($payment->payment_id ?: ('PAY-' . $payment->id)),
                'payment_id' => $receiptNumbers->count() > 1
                    ? count($allocationIds) . ' allocation(s)'
                    : ($payment->payment_id ?: ('PAY-' . $payment->id)),
                'type' => $isOpeningPayment ? 'Opening Balance / Payment' : 'Payment',
                'entry_icon' => $isOpeningPayment ? 'fa-wallet' : 'fa-money-bill-wave',
                'method' => $payment->method ?: 'Unspecified',
                'status' => $paymentStatus,
                'status_class' => match (strtolower($paymentStatus)) {
                    'completed', 'paid', 'success' => 'success',
                    'pending', 'partial' => 'warning',
                    'failed', 'cancelled' => 'danger',
                    default => 'info',
                },
                'account' => $accountNames->count() > 1 ? 'Multiple accounts' : ($accountNames->first() ?: 'Not assigned'),
                'branch' => $payment->branch_name ?: ($payment->sale?->branch_name ?: ($activeBranch['name'] ?? 'Workspace Default')),
                'note' => $note,
                'source_label' => 'Customer Receipt',
                'invoice_amount' => 0.0,
                'payment_amount' => $receivedAmount,
                'balance_payment_amount' => $appliedAmount,
                'amount' => $receivedAmount,
                'running_balance' => $isOpeningPayment ? $runningOpeningBalance : null,
                'created_by' => $payment->creator?->name ?: 'System',
            ]);
        }

        $paymentTimeline = $paymentTimeline->sortBy(function ($entry) {
            $type = (string) ($entry['type'] ?? '');
            $rank = $type === 'Opening Balance' ? '0' : ($type === 'Invoice' ? '1' : '2');
            return \Illuminate\Support\Carbon::parse($entry['date'] ?? now())->format('Y-m-d H:i:s.u') . '|' . $rank;
        })->values();
        $timelineBalance = 0.0;
        $paymentTimeline = $paymentTimeline->map(function ($entry) use (&$timelineBalance) {
            $status = strtolower((string) ($entry['status'] ?? 'completed'));
            if (in_array($status, ['completed', 'paid', 'success', 'outstanding', 'partial', 'pending'], true)) {
                $timelineBalance += (float) ($entry['invoice_amount'] ?? 0)
                    - (float) ($entry['balance_payment_amount'] ?? $entry['payment_amount'] ?? 0);
            }
            $entry['running_balance'] = round($timelineBalance, 2);
            return $entry;
        });
        $timelineDates = $paymentTimeline->pluck('date')->filter();

        $reportMeta = [
            'generated_at' => now(),
            'period_from' => $timelineDates->isNotEmpty() ? \Illuminate\Support\Carbon::parse($paymentTimeline->min('date'))->copy() : now(),
            'period_to' => $timelineDates->isNotEmpty() ? \Illuminate\Support\Carbon::parse($paymentTimeline->max('date'))->copy() : now(),
            'branch_name' => 'All branches',
            'customer_code' => 'CL-' . str_pad((string) $customer->id, 4, '0', STR_PAD_LEFT),
            'open_invoice_count' => $outstandingSales->count(),
            'history_count' => $paymentTimeline->count(),
            'latest_account' => $paymentHistory->last()?->account?->name ?: 'Not assigned',
            'latest_method' => $paymentHistory->last()?->method ?: 'Not specified',
        ];

        return view('Customers.receive-payment', compact(
            'customer',
            'outstandingSales',
            'paymentDestinations',
            'outstandingOpeningBalance',
            'outstandingInvoicesTotal',
            'supportsStandalonePayments',
            'paymentHistory',
            'openingSnapshot',
            'paymentTimeline',
            'reportMeta'
        ));
    }

    public function walletTransactions($id)
    {
        $user = auth()->user();
        abort_unless($user && ($user->isSuperAdmin() || $user->hasPermissionTo('customers.wallet.view')
            || $user->hasPermissionTo('customers.customers.view_all') || $user->hasPermissionTo('customers.customers.view')
            || $user->hasPermissionTo('customers.customers.view_own')), 403);
        $customer = $this->applyTenantScope(Customer::query(), workspaceRead: true)->findOrFail($id);
        $history = $customer->walletTransactions()->where('status', 'Posted');
        $totals = (clone $history)->selectRaw("\n            COALESCE(SUM(CASE WHEN direction = 'credit' AND transaction_type = 'Advance Deposit' THEN amount ELSE 0 END), 0) AS deposits,\n            COALESCE(SUM(CASE WHEN direction = 'debit' AND transaction_type IN ('Sales Settlement', 'Invoice Settlement') THEN amount ELSE 0 END), 0) AS utilisation,\n            COALESCE(SUM(CASE WHEN direction = 'debit' AND transaction_type = 'Customer Refund' THEN amount ELSE 0 END), 0) AS refunds\n        ")->first();
        $transactions = (clone $history)
            ->latest('transaction_date')
            ->latest('id')
            ->paginate(\App\Support\PageSize::resolve());

        $service = app(CustomerWalletService::class);
        $data = [
            'customer_id' => $customer->id,
            'available_balance' => $service->balance($customer),
            'reconciliation' => $service->reconcile($customer),
            'transactions' => $transactions,
        ];
        if (request()->expectsJson()) {
            return response()->json($data);
        }

        $companyId = (int) ($customer->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $accounts = Account::query()->orderBy('name')
            ->when($companyId > 0 && Schema::hasColumn('accounts', 'company_id'), fn ($query) => $query->where('company_id', $companyId))
            ->when(Schema::hasColumn('accounts', 'is_active'), fn ($query) => $query->where('is_active', 1))
            ->get();
        $openSalesQuery = Sale::query()->withoutGlobalScope('company_id')->where('customer_id', $customer->id)->where('balance', '>', 0);
        $this->applySaleTenantScope($openSalesQuery);
        $openSales = $openSalesQuery->orderBy('order_date')->orderBy('id')->get();

        return view('Customers.wallet-transactions', [
            'customer' => $customer,
            'transactions' => $transactions,
            'availableBalance' => $data['available_balance'],
            'reconciliation' => $data['reconciliation'],
            'totals' => $totals,
            'accounts' => $accounts,
            'openSales' => $openSales,
        ]);
    }

    public function applyWalletToInvoice(Request $request, $id)
    {
        $customer = $this->applyTenantScope(Customer::query())->findOrFail($id);
        $user = auth()->user();
        abort_unless($user && ($user->isSuperAdmin() || $user->hasPermissionTo('customers.wallet.settle')), 403);
        $validated = $request->validate([
            'sale_id' => 'required|integer|min:1',
            'amount' => 'required|numeric|min:0.01',
            'reference' => 'required|string|max:191',
        ]);
        $amount = round((float) $validated['amount'], 2);
        $activeBranch = $this->getActiveBranchContext();

        try {
            DB::transaction(function () use ($customer, $validated, $amount, $activeBranch) {
                $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
                $saleQuery = Sale::query()->withoutGlobalScope('company_id')->whereKey($validated['sale_id'])
                    ->where('customer_id', $customer->id);
                $this->applySaleTenantScope($saleQuery);
                $sale = $saleQuery->lockForUpdate()->firstOrFail();
                if (round((float) $sale->balance, 2) <= 0 || $amount > round((float) $sale->balance, 2)) {
                    throw new \RuntimeException('Settlement amount cannot exceed the invoice balance.');
                }
                $existing = Payment::query()->withoutGlobalScope('tenant')->where('customer_id', $customer->id)
                    ->where('reference', $validated['reference'])->first();
                if ($existing) {
                    if (($existing->source ?? null) === 'customer_wallet_application'
                        && round((float) $existing->amount, 2) === $amount
                        && (int) $existing->sale_id === (int) $sale->id) {
                        return;
                    }
                    throw new \RuntimeException('That reference is already used for a different payment.');
                }
                if (app(CustomerWalletService::class)->balance($customer) < $amount) {
                    throw new \RuntimeException('Insufficient customer wallet balance.');
                }

                $payload = [
                    'sale_id' => $sale->id, 'customer_id' => $customer->id,
                    'reference' => $validated['reference'], 'receipt_no' => $this->generatePaymentReceiptNo(),
                    'amount' => $amount, 'method' => 'Customer Wallet', 'status' => 'Completed',
                    'note' => 'Customer wallet applied to outstanding invoice.', 'created_by' => auth()->id(),
                ];
                if (Schema::hasColumn('payments', 'wallet_amount')) $payload['wallet_amount'] = $amount;
                if (Schema::hasColumn('payments', 'source')) $payload['source'] = 'customer_wallet_application';
                if (Schema::hasColumn('payments', 'company_id')) $payload['company_id'] = $sale->company_id;
                if (Schema::hasColumn('payments', 'user_id')) $payload['user_id'] = auth()->id();
                if (Schema::hasColumn('payments', 'branch_id')) $payload['branch_id'] = $activeBranch['id'] ?? $sale->branch_id;
                if (Schema::hasColumn('payments', 'branch_name')) $payload['branch_name'] = $activeBranch['name'] ?? $sale->branch_name;
                $payment = Payment::create($payload);

                $newPaid = round((float) ($sale->paid ?? $sale->amount_paid ?? 0) + $amount, 2);
                $newBalance = round(max(0, (float) $sale->total - $newPaid), 2);
                $sale->update(['paid' => $newPaid, 'amount_paid' => $newPaid, 'balance' => $newBalance,
                    'payment_status' => $newBalance <= 0 ? 'paid' : 'partial']);
                app(CustomerWalletService::class)->settleSale($customer, $sale, $amount,
                    'settlement:sale:' . $sale->id . ':payment:' . $payment->id, [
                        'branch_id' => $payment->branch_id, 'branch_name' => $payment->branch_name,
                        'transaction_reference' => $payment->reference, 'source_type' => Payment::class,
                        'source_id' => $payment->id, 'created_by' => auth()->id(),
                        'description' => 'Customer wallet applied to outstanding invoice.',
                    ]);
                LedgerService::postCustomerWalletSettlement($sale->fresh(), $payment->fresh());
            });
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages(['amount' => $exception->getMessage()]);
        }

        return back()->with('success', 'Wallet funds applied to the selected invoice.');
    }

    public function walletDepositForm($id)
    {
        $user = auth()->user();
        abort_unless($user && ($user->isSuperAdmin() || $user->hasPermissionTo('customers.wallet.deposit')), 403);
        $customer = $this->applyTenantScope(Customer::query())->findOrFail($id);
        $companyId = (int) ($customer->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $accounts = Account::query()->where('type', 'Asset')->orderBy('name')
            ->when($companyId > 0 && Schema::hasColumn('accounts', 'company_id'), fn ($query) => $query->where('company_id', $companyId))
            ->when(Schema::hasColumn('accounts', 'is_active'), fn ($query) => $query->where('is_active', 1))
            ->get();

        return view('Customers.wallet-deposit', compact('customer', 'accounts'));
    }

    public function storeWalletDeposit(Request $request, $id)
    {
        $customer = $this->applyTenantScope(Customer::query())->findOrFail($id);
        abort_unless(auth()->user()?->isSuperAdmin() || auth()->user()?->hasPermissionTo('customers.wallet.deposit'), 403);
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'payment_date' => 'required|date',
            'payment_target' => 'required|string|max:50',
            'method' => 'required|string|max:100',
            'reference' => 'nullable|string|max:191',
            'note' => 'nullable|string|max:1000',
            'attachment' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);
        $accountId = $this->resolveReceivePaymentAccountId($validated['payment_target']);
        $account = $accountId ? Account::query()->whereKey($accountId)->where('type', 'Asset')
            ->when(Schema::hasColumn('accounts', 'is_active'), fn ($query) => $query->where('is_active', 1))->first() : null;
        if (!$account) {
            throw ValidationException::withMessages(['payment_target' => 'Select an active cash or bank asset account.']);
        }

        $amount = round((float) $validated['amount'], 2);
        $reference = trim((string) ($validated['reference'] ?? '')) ?: 'ADV-' . strtoupper(Str::random(12));
        $activeBranch = $this->getActiveBranchContext();
        $attachmentPath = null;
        try {
            DB::transaction(function () use ($request, $customer, $amount, $reference, $validated, $accountId, $activeBranch, &$attachmentPath) {
                $lockedCustomer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
                $duplicate = Payment::query()->withoutGlobalScope('tenant')->where('customer_id', $lockedCustomer->id)
                    ->where('reference', $reference)->first();
                if ($duplicate) {
                    if (($duplicate->source ?? null) !== 'customer_wallet_deposit' || round((float) $duplicate->amount, 2) !== $amount) {
                        throw ValidationException::withMessages(['reference' => 'That reference is already used for a different payment.']);
                    }
                    return;
                }

                $payload = [
                    'customer_id' => $lockedCustomer->id,
                    'reference' => $reference,
                    'receipt_no' => $this->generatePaymentReceiptNo(),
                    'amount' => $amount,
                    'method' => $validated['method'],
                    'status' => 'Completed',
                    'note' => $validated['note'] ?: 'Customer advance deposit credited to wallet.',
                    'created_by' => auth()->id(),
                ];
                if (Schema::hasColumn('payments', 'wallet_amount')) $payload['wallet_amount'] = $amount;
                if (Schema::hasColumn('payments', 'source')) $payload['source'] = 'customer_wallet_deposit';
                if (Schema::hasColumn('payments', 'company_id')) $payload['company_id'] = $lockedCustomer->company_id ?? session('current_tenant_id');
                if (Schema::hasColumn('payments', 'user_id')) $payload['user_id'] = auth()->id();
                if (Schema::hasColumn('payments', 'branch_id')) $payload['branch_id'] = $activeBranch['id'];
                if (Schema::hasColumn('payments', 'branch_name')) $payload['branch_name'] = $activeBranch['name'];
                if (Schema::hasColumn('payments', 'payment_account_id')) $payload['payment_account_id'] = $accountId;
                elseif (Schema::hasColumn('payments', 'account_id')) $payload['account_id'] = $accountId;
                if ($request->hasFile('attachment') && Schema::hasColumn('payments', 'attachment')) {
                    $file = $request->file('attachment');
                    $fileName = now()->format('YmdHis') . '_' . Str::uuid() . '.' . strtolower((string) $file->getClientOriginalExtension());
                    $attachmentPath = $file->storeAs('payments', $fileName, 'public');
                    $payload['attachment'] = $attachmentPath;
                }

                $paymentDate = $this->normalizePaymentTimestamp($validated['payment_date']);
                $payment = Payment::create($payload);
                $payment->forceFill(['created_at' => $paymentDate, 'updated_at' => $paymentDate])->saveQuietly();
                app(CustomerWalletService::class)->recordDeposit($lockedCustomer, $amount, $reference, 'deposit:payment:' . $payment->id, [
                    'branch_id' => $payment->branch_id,
                    'branch_name' => $payment->branch_name,
                    'payment_method' => $payment->method,
                    'payment_account_id' => $accountId,
                    'source_type' => Payment::class,
                    'source_id' => $payment->id,
                    'transaction_date' => $payment->created_at,
                    'created_by' => auth()->id(),
                    'description' => $payment->note,
                ]);
                LedgerService::postCustomerAdvanceDeposit($payment->fresh());
            });
        } catch (\Throwable $exception) {
            if ($attachmentPath) {
                Storage::disk('public')->delete($attachmentPath);
            }
            if (!$exception instanceof \RuntimeException) {
                throw $exception;
            }
            throw ValidationException::withMessages(['amount' => $exception->getMessage()]);
        }

        $postedPayment = Payment::query()->where('customer_id', $customer->id)
            ->where('reference', $reference)->firstOrFail();

        return redirect()->route('payments.receipt', $postedPayment->id)
            ->with('success', 'Customer advance deposit posted to the wallet.');
    }

    public function walletReconciliation(Request $request)
    {
        $user = auth()->user();
        abort_unless($user && ($user->isSuperAdmin() || $user->hasPermissionTo('customers.wallet.view')), 403);
        $companyId = (int) (session('current_tenant_id') ?? $user->company_id ?? 0);
        abort_unless($companyId > 0, 403);
        $validated = $request->validate(['as_of' => 'nullable|date_format:Y-m-d']);
        $asOf = Carbon::parse($validated['as_of'] ?? now()->toDateString())->endOfDay();

        $walletBalance = (float) CustomerWalletTransaction::withoutGlobalScopes()
            ->where('company_id', $companyId)->where('status', 'Posted')
            ->where('transaction_date', '<=', $asOf)
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount ELSE -amount END), 0) as balance")
            ->value('balance');

        $advanceAccounts = Account::withoutGlobalScopes()->where('company_id', $companyId)
            ->whereRaw('LOWER(type) = ?', ['liability'])
            ->where(function ($query) {
                $query->whereRaw('LOWER(name) IN (?, ?, ?, ?)', [
                    'customer advances', 'customer advance payments', 'customer deposits',
                    'customer advance payments / customer deposits',
                ]);
            })->get(['id', 'name', 'code']);
        $glBalance = $advanceAccounts->isEmpty() ? 0.0 : (float) Transaction::withoutGlobalScopes()
            ->where('company_id', $companyId)->whereIn('account_id', $advanceAccounts->pluck('id'))
            ->whereNull('deleted_at')->whereDate('transaction_date', '<=', $asOf->toDateString())
            ->selectRaw('COALESCE(SUM(credit - debit), 0) as balance')->value('balance');

        return view('Customers.wallet-reconciliation', [
            'companyId' => $companyId,
            'asOf' => $asOf,
            'walletBalance' => round($walletBalance, 2),
            'glBalance' => round($glBalance, 2),
            'difference' => round($glBalance - $walletBalance, 2),
            'accounts' => $advanceAccounts,
        ]);
    }

    public function refundWallet(Request $request, $id)
    {
        $customer = $this->applyTenantScope(Customer::query())->findOrFail($id);
        $user = auth()->user();
        abort_unless(
            $user && ($user->isSuperAdmin() || $user->hasPermissionTo('customers.wallet.refund')),
            403,
            'You are not authorised to refund customer wallet balances.'
        );

        $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'payment_target' => 'required|string|max:50',
            'reference' => 'nullable|string|max:191',
            'method' => 'nullable|string|max:100',
            'reason' => 'required|string|max:1000',
        ]);

        $amount = round((float) $request->input('amount'), 2);
        $reference = trim((string) $request->input('reference'));
        $reference = $reference ?: 'WREF-' . strtoupper(Str::random(12));
        $activeBranch = $this->getActiveBranchContext();
        $resolvedAccountId = $this->resolveReceivePaymentAccountId($request->input('payment_target'));
        if (!$resolvedAccountId) {
            throw ValidationException::withMessages([
                'payment_target' => 'Select a valid cash or bank account for the refund.',
            ]);
        }
        $refundAccount = Account::query()->whereKey($resolvedAccountId)
            ->where('type', 'Asset')
            ->when(Schema::hasColumn('accounts', 'is_active'), fn ($query) => $query->where('is_active', 1))
            ->first();
        if (!$refundAccount) {
            throw ValidationException::withMessages([
                'payment_target' => 'Refunds must be paid from an active cash or bank asset account.',
            ]);
        }

        try {
            DB::transaction(function () use ($customer, $amount, $reference, $request, $activeBranch, $resolvedAccountId, $user) {
                $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
                $existing = Payment::query()
                    ->withoutGlobalScope('tenant')
                    ->where('customer_id', $customer->id)
                    ->where('reference', $reference)
                    ->first();
                if ($existing) {
                    return;
                }

                $paymentPayload = [
                    'customer_id' => $customer->id,
                    'reference' => $reference,
                    'amount' => $amount,
                    'receipt_no' => $this->generatePaymentReceiptNo(),
                    'method' => $request->input('method') ?: 'Bank Transfer',
                    'status' => 'Pending Approval',
                    'note' => 'Customer wallet refund: ' . $request->input('reason'),
                    'created_by' => auth()->id(),
                    'payment_account_id' => $resolvedAccountId,
                    'source' => 'customer_wallet_refund',
                    'wallet_amount' => $amount,
                ];
                if (Schema::hasColumn('payments', 'company_id')) {
                    $paymentPayload['company_id'] = $customer->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id;
                }
                if (Schema::hasColumn('payments', 'branch_id')) {
                    $paymentPayload['branch_id'] = $activeBranch['id'] ?? null;
                }
                if (Schema::hasColumn('payments', 'branch_name')) {
                    $paymentPayload['branch_name'] = $activeBranch['name'] ?? null;
                }
                if (Schema::hasColumn('payments', 'user_id')) {
                    $paymentPayload['user_id'] = auth()->id();
                }

                $payment = Payment::create($paymentPayload);
                $payment->forceFill([
                    'created_at' => now(),
                    'updated_at' => now(),
                ])->saveQuietly();
                FinanceApproval::create([
                    'company_id' => $payment->company_id,
                    'branch_id' => $payment->branch_id,
                    'branch_name' => $payment->branch_name,
                    'requested_by' => $user->id,
                    'approval_type' => 'payment',
                    'approvable_type' => Payment::class,
                    'approvable_id' => $payment->id,
                    'reference_no' => $reference,
                    'title' => 'Customer wallet refund for ' . ($customer->customer_name ?? ('Customer #' . $customer->id)),
                    'amount' => $amount,
                    'status' => 'pending',
                    'submitted_at' => now(),
                    'snapshot' => ['defer_posting' => true, 'wallet_refund' => true, 'reason' => $request->input('reason')],
                ]);
            });
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages([
                'amount' => $exception->getMessage(),
            ]);
        }

        return back()->with('success', 'Customer wallet refund submitted for approval. The wallet balance will change only after approval.');
    }

    public function storeReceivedPayment(Request $request, $id)
    {
        $customer = $this->applyTenantScope(Customer::query())->findOrFail($id);

        $request->validate([
            'payment_date' => 'required|date',
            'received_amount' => 'required|numeric|min:0.01',
            'payment_target' => 'nullable|string|max:50',
            'reference' => 'nullable|string|max:191',
            'method' => 'nullable|string|max:100',
            'note' => 'nullable|string|max:1000',
        ]);

        $receivedAmount = round((float) $request->input('received_amount', 0), 2);

        $activeBranch = $this->getActiveBranchContext();
        $referenceBase = trim((string) $request->input('reference', ''));
        $paymentDate = $this->normalizePaymentTimestamp($request->input('payment_date'));
        $resolvedAccountId = $this->resolveReceivePaymentAccountId($request->input('payment_target'));
        $alreadyRecorded = false;
        $paymentSummary = null;

        try {
            DB::transaction(function () use (
                $customer,
                $receivedAmount,
                $request,
                $activeBranch,
                $referenceBase,
                $paymentDate,
                $resolvedAccountId,
                &$alreadyRecorded,
                &$paymentSummary
            ) {
                $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);

                // The receipt reference doubles as an idempotency key. A
                // browser retry/double-click must not create a second set of
                // payment allocations for the same received amount.
                if ($referenceBase !== '' && Schema::hasColumn('payments', 'reference')) {
                    $existingReceiptQuery = Payment::query()
                        ->withoutGlobalScope('tenant')
                        ->where('customer_id', $customer->id)
                        ->where('reference', $referenceBase);
                    if (Schema::hasColumn('payments', 'created_by')) {
                        $existingReceiptQuery->where('created_by', auth()->id());
                    }
                    $this->applyCustomerPaymentTenantScope($existingReceiptQuery, $customer);
                    $existingReceiptAmount = (float) $existingReceiptQuery->lockForUpdate()->sum('amount');
                    if ($existingReceiptAmount >= $receivedAmount - 0.005) {
                        $alreadyRecorded = true;
                        return;
                    }
                }

                // Get outstanding sales ordered by date
                $outstandingSalesQuery = Sale::query()
                    ->withoutGlobalScope('company_id')
                    ->where('customer_id', $customer->id)
                    ->where('balance', '>', 0)
                    ->where(function ($query) use ($customer) {
                        $query->whereNull('invoice_no')
                            ->orWhere('invoice_no', 'not like', 'OPENING-BAL-%');
                    })
                    ->orderBy('order_date')
                    ->orderBy('id');
                $this->applySaleTenantScope($outstandingSalesQuery);
                $outstandingSales = $outstandingSalesQuery->lockForUpdate()->get();

                $remainingAmount = $receivedAmount;
                $invoiceApplied = 0.0;
                $openingApplied = 0.0;

                foreach ($outstandingSales as $sale) {
                    if ($remainingAmount <= 0) {
                        break;
                    }

                    $remaining = round((float) ($sale->balance ?? 0), 2);
                    $amount = min($remaining, $remainingAmount);
                    if ($amount <= 0) {
                        continue;
                    }

                    $paymentPayload = [
                        'sale_id' => $sale->id,
                        'customer_id' => $customer->id,
                        'reference' => $referenceBase !== '' ? $referenceBase : ($sale->invoice_no ?: ('SALE-' . $sale->id . '-PAY')),
                        'amount' => $amount,
                        'receipt_no' => $this->generatePaymentReceiptNo(),
                        'method' => $request->input('method') ?: 'Bank Transfer',
                        'status' => 'Completed',
                        'note' => $request->input('note') ?: 'Customer payment received.',
                        'created_by' => auth()->id(),
                    ];

                    if (Schema::hasColumn('payments', 'branch_id')) {
                        $paymentPayload['branch_id'] = $sale->branch_id ?? $activeBranch['id'];
                    }
                    if (Schema::hasColumn('payments', 'branch_name')) {
                        $paymentPayload['branch_name'] = $sale->branch_name ?? $sale->branch_label ?? $activeBranch['name'];
                    }

                    if (Schema::hasColumn('payments', 'payment_account_id')) {
                        $paymentPayload['payment_account_id'] = $resolvedAccountId;
                    } elseif (Schema::hasColumn('payments', 'account_id')) {
                        $paymentPayload['account_id'] = $resolvedAccountId;
                    }
                    if (Schema::hasColumn('payments', 'company_id')) {
                        $paymentPayload['company_id'] = session('current_tenant_id') ?? auth()->user()?->company_id;
                    }
                    if (Schema::hasColumn('payments', 'user_id')) {
                        $paymentPayload['user_id'] = auth()->id();
                    }

                    $payment = Payment::create($paymentPayload);
                    $payment->forceFill([
                        'created_at' => $paymentDate,
                        'updated_at' => $paymentDate,
                    ])->saveQuietly();

                    $newPaid = min((float) ($sale->total ?? 0), (float) ($sale->paid ?? $sale->amount_paid ?? 0) + $amount);
                    $newBalance = max(0, (float) ($sale->total ?? 0) - $newPaid);
                    $saleUpdate = [];
                    if (Schema::hasColumn('sales', 'paid')) {
                        $saleUpdate['paid'] = $newPaid;
                    }
                    if (Schema::hasColumn('sales', 'amount_paid')) {
                        $saleUpdate['amount_paid'] = $newPaid;
                    }
                    if (Schema::hasColumn('sales', 'balance')) {
                        $saleUpdate['balance'] = $newBalance;
                    }
                    if (Schema::hasColumn('sales', 'payment_status')) {
                        $saleUpdate['payment_status'] = $newBalance <= 0 ? 'paid' : 'partial';
                    }
                    if (Schema::hasColumn('sales', 'order_status')) {
                        $saleUpdate['order_status'] = $newBalance <= 0 ? 'completed' : ($sale->order_status ?? 'pending');
                    }
                    if (!empty($saleUpdate)) {
                        $sale->update($saleUpdate);
                    }

                    LedgerService::postSalePayment($sale->fresh(), $payment->fresh(), $payment->reference);

                    $remainingAmount -= $amount;
                    $invoiceApplied = round($invoiceApplied + $amount, 2);
                }

                $openingOutstanding = round((float) ($customer->balance ?? 0), 2);
	                if ($remainingAmount > 0 && $openingOutstanding > 0) {
                    $openingPaymentAmount = min($openingOutstanding, $remainingAmount);
                    $openingSale = $this->createOrRefreshOpeningBalanceSale(
                        $customer,
                        $openingOutstanding,
                        $activeBranch,
                        $paymentDate
                    );

                    $paymentPayload = [
                        'sale_id' => $openingSale?->id,
                        'customer_id' => $customer->id,
                        'reference' => $referenceBase !== '' ? $referenceBase : ('OPENING-BAL-' . $customer->id),
                        'amount' => $openingPaymentAmount,
                        'receipt_no' => $this->generatePaymentReceiptNo(),
                        'method' => $request->input('method') ?: 'Bank Transfer',
                        // This row represents money received, so its status must
                        // not depend on whether the opening debt is fully cleared.
                        'status' => 'Completed',
                        'note' => $request->input('note') ?: 'Customer opening balance payment received.',
                        'created_by' => auth()->id(),
                    ];

                    if (Schema::hasColumn('payments', 'branch_id')) {
                        $paymentPayload['branch_id'] = $openingSale?->branch_id ?? $activeBranch['id'];
                    }
                    if (Schema::hasColumn('payments', 'branch_name')) {
                        $paymentPayload['branch_name'] = $openingSale?->branch_name ?? $activeBranch['name'];
                    }

                    if (Schema::hasColumn('payments', 'payment_account_id')) {
                        $paymentPayload['payment_account_id'] = $resolvedAccountId;
                    } elseif (Schema::hasColumn('payments', 'account_id')) {
                        $paymentPayload['account_id'] = $resolvedAccountId;
                    }
                    if (Schema::hasColumn('payments', 'company_id')) {
                        $paymentPayload['company_id'] = session('current_tenant_id') ?? auth()->user()?->company_id;
                    }
                    if (Schema::hasColumn('payments', 'user_id')) {
                        $paymentPayload['user_id'] = auth()->id();
                    }

                    $openingPayment = Payment::create($paymentPayload);
                    $openingPayment->forceFill([
                        'created_at' => $paymentDate,
                        'updated_at' => $paymentDate,
                    ])->saveQuietly();

                    $customer->update([
                        'balance' => max(0, $openingOutstanding - $openingPaymentAmount),
                    ]);
                    $openingApplied = round($openingPaymentAmount, 2);

                    if ($openingSale) {
                        $openingSale = $this->createOrRefreshOpeningBalanceSale(
                            $customer->fresh(),
                            $openingOutstanding,
                            $activeBranch,
                            $paymentDate
                        );
                        $openingPayment->sale_id = $openingSale?->id;
                        $openingPayment->saveQuietly();
                    }

                    LedgerService::postCustomerPayment($openingPayment->fresh());

	                    $remainingAmount -= $openingPaymentAmount;
	                }

	                $walletAmount = round(max(0, $remainingAmount), 2);
	                if ($walletAmount > 0) {
	                    $walletPayload = [
	                        'customer_id' => $customer->id,
	                        'reference' => $referenceBase !== '' ? $referenceBase : ('ADV-' . $customer->id . '-' . now()->format('YmdHis')),
	                        'amount' => $walletAmount,
	                        'receipt_no' => $this->generatePaymentReceiptNo(),
	                        'method' => $request->input('method') ?: 'Bank Transfer',
	                        'status' => 'Completed',
	                        'note' => $request->input('note') ?: 'Customer advance deposit stored in wallet.',
	                        'created_by' => auth()->id(),
	                    ];

	                    if (Schema::hasColumn('payments', 'wallet_amount')) {
	                        $walletPayload['wallet_amount'] = $walletAmount;
	                    }
	                    if (Schema::hasColumn('payments', 'source')) {
	                        $walletPayload['source'] = 'customer_wallet_deposit';
	                    }
	                    if (Schema::hasColumn('payments', 'branch_id')) {
	                        $walletPayload['branch_id'] = $activeBranch['id'];
	                    }
	                    if (Schema::hasColumn('payments', 'branch_name')) {
	                        $walletPayload['branch_name'] = $activeBranch['name'];
	                    }
	                    if (Schema::hasColumn('payments', 'payment_account_id')) {
	                        $walletPayload['payment_account_id'] = $resolvedAccountId;
	                    } elseif (Schema::hasColumn('payments', 'account_id')) {
	                        $walletPayload['account_id'] = $resolvedAccountId;
	                    }
	                    if (Schema::hasColumn('payments', 'company_id')) {
	                        $walletPayload['company_id'] = session('current_tenant_id') ?? auth()->user()?->company_id;
	                    }
	                    if (Schema::hasColumn('payments', 'user_id')) {
	                        $walletPayload['user_id'] = auth()->id();
	                    }

	                    $walletPayment = Payment::create($walletPayload);
	                    $walletPayment->forceFill([
	                        'created_at' => $paymentDate,
	                        'updated_at' => $paymentDate,
	                    ])->saveQuietly();

	                    app(CustomerWalletService::class)->recordDeposit(
	                        $customer,
	                        $walletAmount,
	                        (string) $walletPayment->reference,
	                        'deposit:payment:' . $walletPayment->id,
	                        [
	                            'branch_id' => $walletPayment->branch_id,
	                            'branch_name' => $walletPayment->branch_name,
	                            'payment_method' => $walletPayment->method,
	                            'payment_account_id' => $resolvedAccountId,
	                            'source_type' => Payment::class,
	                            'source_id' => $walletPayment->id,
	                            'transaction_date' => $walletPayment->created_at,
	                            'created_by' => auth()->id(),
	                            'description' => 'Customer advance deposit received.',
	                        ]
	                    );

	                    LedgerService::postCustomerAdvanceDeposit($walletPayment->fresh());
	                    $remainingAmount = 0;
	                }

                $paymentSummary = [
                    'received_amount' => $receivedAmount,
                    'invoice_applied' => round($invoiceApplied, 2),
                    'opening_balance_applied' => round($openingApplied, 2),
                    'wallet_credit_added' => round($walletAmount, 2),
                ];

	            });
        } catch (\Throwable $exception) {
            Log::error('Customer payment could not be saved.', [
                'customer_id' => $customer->id,
                'user_id' => auth()->id(),
                'exception' => $exception,
            ]);
            return back()->withInput()->with('error', 'Customer payment could not be saved. Please retry. If the problem continues, contact your administrator.');
        }

        if ($alreadyRecorded) {
            return redirect()
                ->route('customers.receive-payment', $customer->id)
                ->with('success', 'This receipt was already recorded. No duplicate payment was added.');
        }

        return redirect()
            ->route('customers.receive-payment', $customer->id)
            ->with('payment_summary', $paymentSummary)
            ->with('success', 'Payment received successfully. Review the updated customer balance below.');
    }

    private function createOrRefreshOpeningBalanceSale(Customer $customer, float $openingOutstanding, array $activeBranch, string $paymentDate): ?Sale
    {
        if (!Schema::hasTable('sales')) {
            return null;
        }

        $companyId = (int) ($customer->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $legacyOpeningReference = 'OPENING-BAL-' . $customer->id;
        $companyOpeningReference = 'OPENING-BAL-' . $companyId . '-' . $customer->id;
        $openingReference = $legacyOpeningReference;
        $query = Sale::withTrashed()
            ->withoutGlobalScope('company_id')
            ->where('customer_id', $customer->id)
            ->whereIn('invoice_no', [$legacyOpeningReference, $companyOpeningReference]);
        $this->applySaleTenantScope($query);
        $existing = $query->orderByRaw('CASE WHEN invoice_no = ? THEN 0 ELSE 1 END', [$companyOpeningReference])
            ->latest('id')
            ->first();
        if (!$existing) {
            $openingReference = $companyOpeningReference;
        } else {
            $openingReference = (string) $existing->invoice_no;
        }

        if ($existing && method_exists($existing, 'trashed') && $existing->trashed()) {
            $existing->restore();
        }

        $existingPaid = (float) ($existing?->paid ?? $existing?->amount_paid ?? 0);
        $openingSaleTotal = $existing
            ? max((float) ($existing->total ?? 0), $openingOutstanding + $existingPaid)
            : $openingOutstanding;

        $payload = [];
        if (Schema::hasColumn('sales', 'company_id')) {
            $payload['company_id'] = $customer->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id;
        }
        if (Schema::hasColumn('sales', 'branch_id')) {
            $payload['branch_id'] = $existing?->branch_id ?? $activeBranch['id'];
        }
        if (Schema::hasColumn('sales', 'branch_name')) {
            $payload['branch_name'] = $existing?->branch_name ?? $activeBranch['name'];
        }
        if (Schema::hasColumn('sales', 'customer_id')) {
            $payload['customer_id'] = $customer->id;
        }
        if (Schema::hasColumn('sales', 'customer_name')) {
            $payload['customer_name'] = $customer->customer_name;
        }
        if (Schema::hasColumn('sales', 'user_id')) {
            $payload['user_id'] = auth()->id();
        }
        if (Schema::hasColumn('sales', 'invoice_no')) {
            $payload['invoice_no'] = $openingReference;
        }
        if (Schema::hasColumn('sales', 'receipt_no')) {
            $payload['receipt_no'] = $this->generateSaleReceiptNo();
        }
        if (Schema::hasColumn('sales', 'order_number')) {
            $payload['order_number'] = 'OPENING-' . $customer->id;
        }
        if (Schema::hasColumn('sales', 'order_date')) {
            $payload['order_date'] = $paymentDate;
        }
        if (Schema::hasColumn('sales', 'subtotal')) {
            $payload['subtotal'] = $openingSaleTotal;
        }
        if (Schema::hasColumn('sales', 'total')) {
            $payload['total'] = $openingSaleTotal;
        }
        if (Schema::hasColumn('sales', 'paid')) {
            $payload['paid'] = max(0, $openingSaleTotal - (float) ($customer->balance ?? 0));
        }
        if (Schema::hasColumn('sales', 'amount_paid')) {
            $payload['amount_paid'] = max(0, $openingSaleTotal - (float) ($customer->balance ?? 0));
        }
        if (Schema::hasColumn('sales', 'balance')) {
            $payload['balance'] = (float) ($customer->balance ?? 0);
        }
        if (Schema::hasColumn('sales', 'payment_method')) {
            $payload['payment_method'] = 'Opening Balance';
        }
        if (Schema::hasColumn('sales', 'payment_status')) {
            $payload['payment_status'] = (float) ($customer->balance ?? 0) <= 0 ? 'paid' : 'partial';
        }
        if (Schema::hasColumn('sales', 'order_status')) {
            $payload['order_status'] = (float) ($customer->balance ?? 0) <= 0 ? 'completed' : 'pending';
        }

        if ($existing) {
            $existing->update($payload);
            return $existing->fresh();
        }

        return Sale::create($payload);
    }

    private function normalizePaymentTimestamp(?string $paymentDate): string
    {
        $now = now();
        $raw = trim((string) $paymentDate);

        if ($raw === '') {
            return $now->toDateTimeString();
        }

        $parsed = \Illuminate\Support\Carbon::parse($raw);

        // When a date-only value is submitted, keep today's real clock time
        // so statement ordering reflects when the entry was actually made.
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            $parsed->setTime($now->hour, $now->minute, $now->second, $now->microsecond);
        }

        return $parsed->toDateTimeString();
    }

    public function activate($id)
    {
        $this->applyTenantScope(Customer::query())->findOrFail($id)->update(['status' => 'active']);
        return back()->with('success', 'Customer activated.');
    }

    public function deactivate($id)
    {
        $this->applyTenantScope(Customer::query())->findOrFail($id)->update(['status' => 'deactive']);
        return back()->with('success', 'Customer deactivated.');
    }

    /**
     * Remove the specified customer from storage.
     */
    public function destroy($id)
    {
        $customer = $this->applyTenantScope(Customer::query())->findOrFail($id);
        
        if ($customer->image) {
            Storage::disk('public')->delete($customer->image);
        }

        // Remove any CUST-OB-* journal entries for this customer so orphaned
        // transactions don't distort the balance sheet or trial balance.
        $this->reverseCustomerOpeningBalanceJournal($customer->id);

        $customer->delete();
        return redirect()->route('customers.index')->with('success', 'Customer deleted successfully.');
    }

    public function export($id)
    {
        $customer = $this->applyTenantScope(Customer::query())->findOrFail($id);

        $filename = 'customer_' . $customer->id . '.csv';
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename={$filename}",
        ];

        $callback = function () use ($customer) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['ID', 'Customer Name', 'Email', 'Phone', 'Status', 'Balance', 'Created At']);
            fputcsv($out, [
                $customer->id,
                $customer->customer_name,
                $customer->email,
                $customer->phone,
                $customer->status,
                $customer->balance,
                optional($customer->created_at)->toDateTimeString(),
            ]);
            fclose($out);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function apiIndex(Request $request)
    {
        $query = Customer::query()->select(['id', 'customer_name', 'email', 'phone', 'status', 'balance']);
        $this->applyTenantScope($query);

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('customer_name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        return response()->json($query->latest()->limit(100)->get());
    }

    public function downloadImportTemplate()
    {
        $headers = ['customer_name', 'email', 'phone', 'address', 'balance', 'credit_limit', 'status', 'notes', 'branch_name'];
        $rows = [
            ['Adebayo Stores', 'accounts@adebayo.example', '08030000000', '12 Market Road', '25000', '100000', 'active', 'Opening credit balance', ''],
            ['Walk-in Customer', '', '', '', '0', '0', 'active', 'General retail customer', ''],
        ];

        $content = implode(',', $headers) . "\n";
        foreach ($rows as $row) {
            $content .= implode(',', array_map(function ($value) {
                $escaped = str_replace('"', '""', (string) $value);
                return '"' . $escaped . '"';
            }, $row)) . "\n";
        }

        return response($content, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename=customers-import-template.csv',
        ]);
    }

    public function import(Request $request)
    {
        \Log::info('Customer import request received.', [
            'user_id' => auth()->id(),
            'has_file' => $request->hasFile('import_file'),
            'filename' => $request->file('import_file')?->getClientOriginalName(),
            'size' => $request->file('import_file')?->getSize(),
        ]);

        $request->validate([
            'import_file' => 'required|file|mimes:csv,txt,xls,xlsx|max:20480',
            'update_existing' => 'nullable|boolean',
        ]);

        try {
            $file = $request->file('import_file');
            $header = null;
            $headerRowNumber = null;

            foreach ($this->spreadsheetRowIterator($file) as $rowNumber => $row) {
                $nonEmpty = array_filter($row, fn ($v) => trim((string) $v) !== '');
                if (empty($nonEmpty)) {
                    continue;
                }

                $normalizedRow = array_map(fn ($value) => $this->normalizeImportHeaderCell($value), $row);
                if ($this->looksLikeCustomerImportHeader($normalizedRow)) {
                    $header = $row;
                    $headerRowNumber = $rowNumber;
                    break;
                }
            }

            if (!$header) {
                return back()->with('error', 'The import file is empty.');
            }

            $header = array_map(fn ($value) => $this->normalizeImportHeaderCell($value), $header);
            foreach (['customer_name'] as $requiredColumn) {
                if (!in_array($requiredColumn, $header, true)) {
                    return back()->with('error', 'Missing required import column: ' . $requiredColumn);
                }
            }

            $created = 0;
            $updated = 0;
            $updatedExisting = 0;
            $skipped = 0;
            $duplicates = 0;
            $missingRequired = 0;
            $rowErrors = [];
            $companyId = (int) (auth()->user()?->company_id ?? 0);
            $userId = (int) (auth()->id() ?? 0);
            $updateExisting = $request->boolean('update_existing');
            $activeBranch = $this->getActiveBranchContext();
            $activeBranchId = trim((string) ($activeBranch['id'] ?? ''));
            $activeBranchName = trim((string) ($activeBranch['name'] ?? ''));

            foreach ($this->spreadsheetRowIterator($file) as $rowNumber => $row) {
                if ($rowNumber <= (int) $headerRowNumber) {
                    continue;
                }

                $rowData = [];
                foreach ($header as $index => $column) {
                    $rowData[$column] = trim((string) ($row[$index] ?? ''));
                }

                if (($rowData['customer_name'] ?? '') === '') {
                    $skipped++;
                    $missingRequired++;
                    if (count($rowErrors) < 10) {
                        $rowErrors[] = 'Row ' . ($rowNumber + 1) . ': missing customer_name';
                    }
                    continue;
                }

                try {
                    $lookupEmail = $rowData['email'] ?? '';
                    $lookupPhone = $rowData['phone'] ?? '';
                    $csvBranchName = trim((string) ($rowData['branch_name'] ?? ''));

                    if ($csvBranchName !== '' && $activeBranchName !== '' && strcasecmp($csvBranchName, $activeBranchName) !== 0) {
                        $skipped++;
                        if (count($rowErrors) < 10) {
                            $rowErrors[] = 'Row ' . ($rowNumber + 1) . ': branch_name does not match the active branch';
                        }
                        continue;
                    }

                    $customerQuery = Customer::query();
                    if ($companyId > 0 && Schema::hasColumn('customers', 'company_id')) {
                        $customerQuery->where('company_id', $companyId);
                    } elseif ($userId > 0 && Schema::hasColumn('customers', 'user_id')) {
                        $customerQuery->where('user_id', $userId);
                    }

                    if ($activeBranchId !== '' || $activeBranchName !== '') {
                        $customerQuery->where(function ($branchQuery) use ($activeBranchId, $activeBranchName) {
                            if ($activeBranchId !== '' && Schema::hasColumn('customers', 'branch_id')) {
                                $branchQuery->where('branch_id', $activeBranchId);
                            }
                            if ($activeBranchName !== '' && Schema::hasColumn('customers', 'branch_name')) {
                                $method = ($activeBranchId !== '' && Schema::hasColumn('customers', 'branch_id')) ? 'orWhere' : 'where';
                                $branchQuery->{$method}('branch_name', $activeBranchName);
                            }
                        });
                    }

                    if ($lookupEmail !== '' && Schema::hasColumn('customers', 'email')) {
                        $customerQuery->where(function ($query) use ($lookupEmail, $lookupPhone) {
                            $query->where('email', $lookupEmail);

                            if ($lookupPhone !== '' && Schema::hasColumn('customers', 'phone')) {
                                $query->orWhere('phone', $lookupPhone);
                            }
                        });
                    } elseif ($lookupPhone !== '' && Schema::hasColumn('customers', 'phone')) {
                        $customerQuery->where('phone', $lookupPhone);
                    } else {
                        $customerQuery->where('customer_name', $rowData['customer_name']);
                    }

                    $customer = $customerQuery->first();
                    $isNew = !$customer;
                    if ($customer && !$updateExisting) {
                        $skipped++;
                        $duplicates++;
                        if (count($rowErrors) < 10) {
                            $rowErrors[] = 'Row ' . ($rowNumber + 1) . ': duplicate customer detected';
                        }
                        continue;
                    }
                    $customer = $customer ?: new Customer();

                    $payload = $this->sanitizeForCustomerColumns([
                        'customer_name' => $rowData['customer_name'],
                        'email' => $lookupEmail !== '' ? $lookupEmail : null,
                        'phone' => $lookupPhone !== '' ? $lookupPhone : null,
                        'address' => $rowData['address'] ?? null,
                        'balance' => is_numeric($rowData['balance'] ?? null) ? (float) $rowData['balance'] : 0,
                        'opening_balance_date' => is_numeric($rowData['balance'] ?? null) && (float) $rowData['balance'] > 0
                            ? ($rowData['opening_balance_date'] ?? now()->toDateString())
                            : null,
                        'credit_limit' => is_numeric($rowData['credit_limit'] ?? null) ? (float) $rowData['credit_limit'] : 0,
                        'status' => in_array(strtolower((string) ($rowData['status'] ?? 'active')), ['active', 'deactive'], true)
                            ? strtolower((string) $rowData['status'])
                            : 'active',
                        'notes' => $rowData['notes'] ?? null,
                        'company_id' => $companyId > 0 ? $companyId : null,
                        'user_id' => $userId > 0 ? $userId : null,
                        'branch_id' => $activeBranchId !== '' ? $activeBranchId : null,
                        'branch_name' => $activeBranchName !== '' ? $activeBranchName : null,
                    ]);

                    $customer->fill($payload);
                    $customer->save();

                    $this->reverseCustomerOpeningBalanceJournal((int) $customer->id);
                    $freshImportedBalance = (float) ($customer->fresh()->balance ?? 0);
                    if ($freshImportedBalance > 0) {
                        $this->postCustomerOpeningBalanceJournal($customer->fresh(), $freshImportedBalance);
                    }

                    if ($isNew) {
                        $created++;
                    } else {
                        $updated++;
                        $updatedExisting++;
                    }
                } catch (\Throwable $rowException) {
                    \Log::warning('Customer import row skipped.', [
                        'row' => $rowNumber + 1,
                        'customer_name' => $rowData['customer_name'] ?? null,
                        'error' => $rowException->getMessage(),
                    ]);
                    $skipped++;
                }
            }

            $summary = "Customer import completed. Created: {$created}, Updated: {$updated}, Skipped: {$skipped}.";
            if ($updatedExisting > 0) {
                $summary .= " Updated existing: {$updatedExisting}.";
            }
            if ($duplicates > 0 || $missingRequired > 0) {
                $summary .= " Duplicates skipped: {$duplicates}, Missing required: {$missingRequired}.";
            }

            $redirect = redirect()->route('customers.index')->with('success', $summary);
            if (!empty($rowErrors)) {
                $redirect->with('warning', 'Some rows were skipped: ' . implode(' | ', $rowErrors));
            }
            return $redirect;
        } catch (\Throwable $exception) {
            \Log::error('Customer import failed.', [
                'user_id' => auth()->id(),
                'error' => $exception->getMessage(),
            ]);

            return back()->withInput()->with(
                'error',
                'The customer import could not be completed. Please confirm the spreadsheet columns and try again.'
            );
        }
    }

    private function sanitizeForCustomerColumns(array $data): array
    {
        $allowed = array_flip(Schema::getColumnListing('customers'));
        return array_intersect_key($data, $allowed);
    }

    /**
     * Post double-entry journal for a customer opening balance.
     * DR Accounts Receivable  (customer owes us → asset increases)
     * CR Opening Balance Equity (balancing equity entry)
     */
    private function postCustomerOpeningBalanceJournal(Customer $customer, float $balance): void
    {
        if ($balance <= 0 || !Schema::hasTable('accounts') || !Schema::hasTable('transactions')) {
            return;
        }

        $companyId   = (int) ($customer->company_id ?? session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $userId      = (int) ($customer->user_id ?? auth()->id() ?? 0);
        $reference   = 'CUST-OB-' . $customer->id;
        $txnDate     = $customer->opening_balance_date
            ? Carbon::parse($customer->opening_balance_date)->toDateString()
            : today()->toDateString();
        $description = 'Opening balance: ' . ($customer->customer_name ?? 'Customer #' . $customer->id);

        $arAccount  = $this->getOrCreateChartAccountForCustomer(
            'Accounts Receivable', '1100', Account::TYPE_ASSET, Account::SUBTYPE_CURRENT_ASSET,
            $companyId, $userId
        );
        $obeAccount = $this->getOrCreateChartAccountForCustomer(
            'Opening Balance Equity', 'OBE-001', Account::TYPE_EQUITY, 'Opening Balance Equity',
            $companyId, $userId
        );

        $txnColumns = Schema::getColumnListing('transactions');
        $base = array_intersect_key([
            'transaction_date' => $txnDate,
            'reference'        => $reference,
            'description'      => $description,
            'transaction_type' => Transaction::TYPE_OPENING_BALANCE,
            'related_id'       => $customer->id,
            'related_type'     => Customer::class,
            'balance'          => 0,
            'company_id'       => $companyId ?: null,
            'user_id'          => $userId ?: null,
            'branch_id'        => $customer->branch_id ?? null,
            'branch_name'      => $customer->branch_name ?? null,
        ], array_flip($txnColumns));

        // DR Accounts Receivable — customer owes us
        Transaction::create(array_merge($base, ['account_id' => $arAccount->id, 'debit' => $balance, 'credit' => 0]));
        // CR Opening Balance Equity — balancing entry
        Transaction::create(array_merge($base, ['account_id' => $obeAccount->id, 'debit' => 0, 'credit' => $balance]));
    }

    /**
     * Delete any existing CUST-OB-* journal entries for a customer.
     * Called before re-posting so balance-sheet figures always stay in sync.
     */
    private function reverseCustomerOpeningBalanceJournal(int $customerId): void
    {
        if (!Schema::hasTable('transactions')) {
            return;
        }

        Transaction::withoutGlobalScopes()
            ->where('reference', 'CUST-OB-' . $customerId)
            ->where('transaction_type', Transaction::TYPE_OPENING_BALANCE)
            ->where('related_id', $customerId)
            ->where('related_type', Customer::class)
            ->delete();
    }

    /**
     * Find or create a Chart of Accounts entry needed for opening-balance journals.
     */
    private function getOrCreateChartAccountForCustomer(
        string $name, string $code, string $type, string $subType,
        int $companyId, int $userId
    ): Account {
        // 1. Look up by company + name + type (semantic match — most reliable)
        $lookup = Account::withoutGlobalScopes()
            ->when($companyId > 0, fn ($q) => $q->where('company_id', $companyId))
            ->where('name', $name)
            ->where('type', $type)
            ->first();

        if ($lookup) {
            return $lookup;
        }

        // 2. Determine a unique code for this company.
        //    accounts.code has a GLOBAL unique index, so we suffix per-company
        //    if the standard code is already taken by another company.
        $finalCode = $code;
        if (Account::withoutGlobalScopes()->where('code', $code)->exists()) {
            $finalCode = $companyId > 0 ? $code . '-C' . $companyId : $code . '-X';
            $attempt = 0;
            while (Account::withoutGlobalScopes()->where('code', $finalCode)->exists()) {
                $finalCode = $code . '-C' . $companyId . '-' . (++$attempt);
            }
        }

        $columns = Schema::getColumnListing('accounts');
        $payload = array_intersect_key([
            'name'            => $name,
            'code'            => $finalCode,
            'type'            => $type,
            'sub_type'        => $subType,
            'company_id'      => $companyId ?: null,
            'user_id'         => $userId ?: null,
            'branch_id'       => null,
            'branch_name'     => null,
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => true,
        ], array_flip($columns));

        return Account::create($payload);
    }

    private function normalizeImportHeaderCell($value): string
    {
        $header = (string) $value;
        // Strip UTF-8 BOM, non-breaking spaces, and control characters
        $header = str_replace("\xEF\xBB\xBF", '', $header);
        $header = str_replace("\xC2\xA0", ' ', $header);
        $header = preg_replace('/[\x00-\x1F\x7F]/', '', $header) ?? $header;
        $header = strtolower(trim($header));
        // Normalise whitespace/dashes to underscore
        $header = preg_replace('/[\s\-]+/', '_', $header) ?? $header;

        // Common column aliases → canonical names
        $aliases = [
            'name'              => 'customer_name',
            'full_name'         => 'customer_name',
            'customer'          => 'customer_name',
            'contact_name'      => 'customer_name',
            'mobile'            => 'phone',
            'mobile_number'     => 'phone',
            'phone_number'      => 'phone',
            'telephone'         => 'phone',
            'tel'               => 'phone',
            'email_address'     => 'email',
            'e_mail'            => 'email',
            'addr'              => 'address',
            'street'            => 'address',
            'opening_bal'       => 'balance',
            'opening_balance'   => 'balance',
            'ob'                => 'balance',
            'credit'            => 'credit_limit',
            'credit_line'       => 'credit_limit',
            'max_credit'        => 'credit_limit',
            'remark'            => 'notes',
            'remarks'           => 'notes',
            'comment'           => 'notes',
            'comments'          => 'notes',
            'description'       => 'notes',
            'branch'            => 'branch_name',
            'branch_id'         => 'branch_name',
        ];

        return $aliases[$header] ?? $header;
    }

    private function looksLikeCustomerImportHeader(array $normalizedRow): bool
    {
        $normalizedRow = collect($normalizedRow)
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->values()
            ->all();

        if (empty($normalizedRow)) {
            return false;
        }

        if (in_array('customer_name', $normalizedRow, true)) {
            return true;
        }

        $knownColumns = [
            'customer_name',
            'email',
            'phone',
            'address',
            'balance',
            'credit_limit',
            'status',
            'notes',
            'branch_name',
        ];

        return count(array_intersect($knownColumns, $normalizedRow)) >= 2;
    }

    private function spreadsheetRowIterator(\Illuminate\Http\UploadedFile $file): \Generator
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
            $sheet = $spreadsheet->getActiveSheet();
            $highestRow = (int) $sheet->getHighestDataRow();
            $highestColumn = $sheet->getHighestDataColumn();

            if ($highestRow <= 0 || $highestColumn === '') {
                return;
            }

            foreach ($sheet->rangeToArray("A1:{$highestColumn}{$highestRow}", null, true, false, false) as $cells) {
                $cells = array_map(fn ($value) => is_scalar($value) ? trim((string) $value) : $value, $cells);
                $hasValue = collect($cells)->contains(fn ($value) => trim((string) $value) !== '');
                if (!$hasValue) {
                    continue;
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
}
