<?php

namespace App\Http\Controllers;

// 1. Laravel Framework Shorthands
use App\Models\Account;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Transaction;
use App\Services\CustomerWalletService;
use App\Support\AppMailer;
// 2. Third Party Packages
use App\Support\BranchInventoryService;
use App\Support\InventoryQuantity;
// 3. Your Custom Models
use App\Support\LedgerService;
use App\Support\PlanAccess;
use App\Support\SalesPaymentModeFilter;
use App\Support\SalesReportingDate;
use App\Support\SchemaColumnCache;
use App\Support\ScopesFinancialStatements;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    use ScopesFinancialStatements;

    private function normalizeReportPlan(string $plan): string
    {
        return PlanAccess::normalizeTier($plan) ?? 'basic';
    }

    private function resolveReportAccess(): string
    {
        return PlanAccess::resolveTierForUser(Auth::user());
    }

    private function allowedReportTabs(string $reportAccess): array
    {
        switch ($reportAccess) {
            case 'full':
            case 'enterprise':
                return ['standard', 'management', 'custom'];
            case 'pro':
                return ['standard', 'management'];
            case 'starter':
                return ['standard'];
            default:
                return ['standard'];
        }
    }

    private function reportTabSections(array $allowedTabs): array
    {
        if ($this->resolveReportAccess() === 'starter') {
            return [
                'standard' => ['sales', 'inventory', 'profit-loss'],
            ];
        }

        $map = [
            'standard' => ['overview', 'owes', 'sales', 'inventory'],
            'management' => ['financial'],
            'custom' => ['custom'],
        ];

        return collect($map)->only($allowedTabs)->all();
    }

    private function ensureCustomReportAccess(): void
    {
        abort_unless(in_array('custom', $this->allowedReportTabs($this->resolveReportAccess()), true), 403);
    }


    private function normalizeProfitLossAccountType(?string $value): string
    {
        $value = strtolower(trim((string) $value));

        switch ($value) {
            case 'asset':
            case 'assets':
                return 'asset';
            case 'liability':
            case 'liabilities':
            case 'payable':
            case 'payables':
            case 'current liability':
            case 'long term liability':
            case 'long-term liability':
                return 'liability';
            case 'equity':
            case 'capital':
            case 'owner equity':
            case 'owners equity':
            case "owner's equity":
            case 'share capital':
            case 'shareholder equity':
                return 'equity';
            case 'revenue':
            case 'income':
            case 'sales':
            case 'turnover':
                return 'revenue';
            case 'expense':
            case 'expenses':
            case 'cost':
            case 'cogs':
            case 'cost of sales':
            case 'cost of goods sold':
                return 'expense';
            default:
                return $value;
        }
    }

    private function classifyProfitLossEntry(object $entry): ?string
    {
        $type = $this->normalizeProfitLossAccountType($entry->account_type ?? null);
        $subType = $this->normalizeProfitLossAccountType($entry->account_sub_type ?? null);
        $name = strtolower(trim((string) ($entry->account_name ?? '')));

        if ($type === 'revenue' || $subType === 'revenue') {
            return 'income';
        }

        if ($type === 'expense' || $subType === 'expense') {
            if (
                str_contains($name, 'purchase')
                || str_contains($name, 'inventory')
                || str_contains($name, 'cogs')
                || str_contains($name, 'cost of sales')
                || str_contains($name, 'cost of goods sold')
            ) {
                return 'purchase_expense';
            }

            return 'operating_expense';
        }

        return null;
    }

    private function profitLossLedgerEntries(string $from, string $to)
    {
        $query = DB::table('transactions')
            ->join('accounts', 'transactions.account_id', '=', 'accounts.id')
            ->whereNull('transactions.deleted_at')
            ->select([
                'transactions.transaction_date',
                'transactions.reference',
                'transactions.description',
                'transactions.debit',
                'transactions.credit',
                DB::raw('COALESCE(accounts.name, "Unknown Account") as account_name'),
                DB::raw('COALESCE(accounts.type, "") as account_type'),
                DB::raw('COALESCE(accounts.sub_type, "") as account_sub_type'),
            ])
            ->where('transactions.transaction_date', '>=', $from)
            ->where('transactions.transaction_date', '<', Carbon::parse($to)->addDay()->toDateString());

        $this->applyTenantScope($query, 'transactions');
        $this->applyGenericBranchFilter($query, 'transactions');

        return $query->orderBy('transactions.transaction_date')
            ->orderBy('transactions.id')
            ->get()
            ->map(function ($entry) {
                $stream = $this->classifyProfitLossEntry($entry);
                if (! $stream) {
                    return null;
                }

                $amount = $stream === 'income'
                    ? ((float) $entry->credit - (float) $entry->debit)
                    : ((float) $entry->debit - (float) $entry->credit);

                if (abs($amount) < 0.0001) {
                    return null;
                }

                $entry->stream = $stream;
                $entry->amount = $amount;
                $entry->report_date = Carbon::parse($entry->transaction_date)->toDateString();
                $entry->party = $entry->account_name;

                return $entry;
            })
            ->filter()
            ->values();
    }

    public function reportsHub()
    {
        $reportAccess = $this->resolveReportAccess();
        $allowedTabs = $this->allowedReportTabs($reportAccess);
        $currentTab = request('tab', $allowedTabs[0] ?? 'standard');
        if (! in_array($currentTab, $allowedTabs, true)) {
            $currentTab = $allowedTabs[0] ?? 'standard';
        }

        $canUseCustomReports = in_array('custom', $allowedTabs, true);
        $customReportCatalog = $canUseCustomReports ? $this->customReportCatalog() : [];
        $availableBranches = $canUseCustomReports ? $this->availableCustomReportBranches() : collect();
        $customReportTemplates = $canUseCustomReports ? $this->getCustomReportTemplates() : collect();
        $editingTemplate = null;
        $editTemplateId = trim((string) request()->query('edit_template', ''));

        if ($canUseCustomReports && $editTemplateId !== '') {
            $editingTemplate = $customReportTemplates->firstWhere('id', $editTemplateId);
        }

        $tabSections = $this->reportTabSections($allowedTabs);

        return view('Reports.hub', compact(
            'customReportCatalog',
            'customReportTemplates',
            'editingTemplate',
            'availableBranches',
            'reportAccess',
            'allowedTabs',
            'currentTab',
            'tabSections'
        ));
    }

    private function customReportCatalog(): array
    {
        return [
            'profit_loss' => [
                'label' => 'Profit & Loss',
                'route' => 'reports.profit-loss',
                'description' => 'Core profit and loss statement for a selected date range.',
                'filter' => 'date_range',
                'from_param' => 'start_date',
                'to_param' => 'end_date',
            ],
            'profit_loss_detail' => [
                'label' => 'Profit & Loss Detail',
                'route' => 'reports.profit-loss-detail',
                'description' => 'Detailed income and expense lines for a selected period.',
                'filter' => 'date_range',
                'from_param' => 'from_date',
                'to_param' => 'to_date',
            ],
            'cash_flow' => [
                'label' => 'Cash Flow',
                'route' => 'reports.cash-flow',
                'description' => 'Cash inflows and outflows across the selected period.',
                'filter' => 'date_range',
                'from_param' => 'start_date',
                'to_param' => 'end_date',
            ],
            'sales_summary' => [
                'label' => 'Sales Summary',
                'route' => 'reports.sales-summary',
                'description' => 'Sales totals, paid amounts, and outstanding balances.',
                'filter' => 'date_range',
                'from_param' => 'from_date',
                'to_param' => 'to_date',
            ],
            'purchase_summary' => [
                'label' => 'Purchase Summary',
                'route' => 'reports.purchase-summary',
                'description' => 'Purchase totals and average buying activity by period.',
                'filter' => 'date_range',
                'from_param' => 'from_date',
                'to_param' => 'to_date',
            ],
            'expense_by_category' => [
                'label' => 'Expense by Category',
                'route' => 'reports.expense-by-category',
                'description' => 'Spend grouped by category over a selected period.',
                'filter' => 'date_range',
                'from_param' => 'from_date',
                'to_param' => 'to_date',
            ],
            'open_invoices' => [
                'label' => 'Open Invoices',
                'route' => 'reports.open-invoices',
                'description' => 'Outstanding invoices filtered by date range.',
                'filter' => 'date_range',
                'from_param' => 'from_date',
                'to_param' => 'to_date',
            ],
            'tax_summary' => [
                'label' => 'Tax Summary',
                'route' => 'reports.tax-summary',
                'description' => 'Sales tax, purchase tax, and net liability by period.',
                'filter' => 'date_range',
                'from_param' => 'from_date',
                'to_param' => 'to_date',
            ],
            'balance_sheet' => [
                'label' => 'Balance Sheet',
                'route' => 'balance-sheet',
                'description' => 'Balance sheet snapshot as of a chosen date.',
                'filter' => 'as_of',
                'date_param' => 'date',
            ],
            'trial_balance' => [
                'label' => 'Trial Balance',
                'route' => 'trial-balance',
                'description' => 'Trial balance snapshot as of a chosen date.',
                'filter' => 'as_of',
                'date_param' => 'date',
            ],
            'chart_of_accounts' => [
                'label' => 'Chart of Accounts',
                'route' => 'reports.chart-of-accounts',
                'description' => 'Account list with balances, status, and transaction counts.',
                'filter' => 'date_range',
                'from_param' => 'start_date',
                'to_param' => 'end_date',
            ],
            'ar_ageing_detail' => [
                'label' => 'AR Ageing Detail',
                'route' => 'reports.ar-ageing-detail',
                'description' => 'Outstanding receivables bucketed by age.',
                'filter' => 'as_of',
                'date_param' => 'as_of',
            ],
        ];
    }

    private function customReportsSettingKey(): string
    {
        $companyId = (int) (session('current_tenant_id') ?? optional(Auth::user())->company_id ?? 0);

        return $companyId > 0 ? 'custom_reports_company_'.$companyId : 'custom_reports';
    }

    private function availableCustomReportBranches()
    {
        $companyId = (int) (session('current_tenant_id') ?? optional(Auth::user())->company_id ?? 0);
        if ($companyId <= 0) {
            return collect();
        }

        $raw = Setting::where('key', 'branches_json_company_'.$companyId)->value('value');

        return collect(json_decode((string) $raw, true) ?: [])
            ->map(fn ($branch) => [
                'id' => (string) ($branch['id'] ?? ''),
                'name' => (string) ($branch['name'] ?? ''),
            ])
            ->filter(fn ($branch) => $branch['id'] !== '' && $branch['name'] !== '')
            ->values();
    }

    private function getCustomReportTemplates()
    {
        $raw = Setting::where('key', $this->customReportsSettingKey())->value('value');
        $catalog = $this->customReportCatalog();

        return collect(json_decode((string) $raw, true) ?: [])
            ->map(function ($template) use ($catalog) {
                $reportKey = (string) ($template['report_key'] ?? '');
                $definition = $catalog[$reportKey] ?? null;

                return [
                    'id' => (string) ($template['id'] ?? ''),
                    'name' => (string) ($template['name'] ?? ''),
                    'report_key' => $reportKey,
                    'report_label' => (string) ($definition['label'] ?? $reportKey),
                    'report_description' => (string) ($definition['description'] ?? ''),
                    'date_preset' => (string) ($template['date_preset'] ?? 'current_month'),
                    'custom_from_date' => (string) ($template['custom_from_date'] ?? ''),
                    'custom_to_date' => (string) ($template['custom_to_date'] ?? ''),
                    'branch_filter' => (string) ($template['branch_filter'] ?? ($template['branch_scope'] ?? 'current')),
                    'created_at' => (string) ($template['created_at'] ?? ''),
                ];
            })
            ->filter(fn ($template) => $template['id'] !== '' && $template['name'] !== '' && isset($catalog[$template['report_key']]))
            ->values();
    }

    private function persistCustomReportTemplates($templates): void
    {
        $payload = collect($templates)->values()->all();

        Setting::updateOrCreate(
            ['key' => $this->customReportsSettingKey()],
            ['value' => json_encode($payload)]
        );
    }

    private function resolveTemplateDateRange(string $preset, ?string $customFrom = null, ?string $customTo = null): array
    {
        switch ($preset) {
            case 'today':
                return [now()->toDateString(), now()->toDateString()];
            case 'last_7_days':
                return [now()->subDays(6)->toDateString(), now()->toDateString()];
            case 'last_30_days':
                return [now()->subDays(29)->toDateString(), now()->toDateString()];
            case 'last_month':
                return [now()->subMonth()->startOfMonth()->toDateString(), now()->subMonth()->endOfMonth()->toDateString()];
            case 'current_year':
                return [now()->startOfYear()->toDateString(), now()->toDateString()];
            case 'custom':
                return [
                    $customFrom ?: now()->startOfMonth()->toDateString(),
                    $customTo ?: now()->toDateString(),
                ];
            default:
                return [now()->startOfMonth()->toDateString(), now()->toDateString()];
        }
    }

    public function storeCustomReportTemplate(Request $request)
    {
        $this->ensureCustomReportAccess();

        $catalog = $this->customReportCatalog();
        $availableBranches = $this->availableCustomReportBranches();
        $allowedBranchFilters = array_merge(['current', 'all'], $availableBranches->pluck('id')->all());

        $validated = $request->validate([
            'edit_id' => 'nullable|string',
            'name' => 'required|string|max:120',
            'report_key' => ['required', 'string', Rule::in(array_keys($catalog))],
            'date_preset' => ['required', 'string', Rule::in(['today', 'last_7_days', 'last_30_days', 'current_month', 'last_month', 'current_year', 'custom'])],
            'custom_from_date' => 'nullable|date',
            'custom_to_date' => 'nullable|date|after_or_equal:custom_from_date',
            'branch_filter' => ['required', 'string', Rule::in($allowedBranchFilters)],
        ]);

        if ($validated['date_preset'] === 'custom' && (! $request->filled('custom_from_date') || ! $request->filled('custom_to_date'))) {
            return redirect()->back()->withInput()->withErrors([
                'custom_from_date' => 'Choose both custom start and end dates.',
            ]);
        }

        $templates = $this->getCustomReportTemplates();
        $payload = [
            'id' => trim((string) ($validated['edit_id'] ?? '')) !== '' ? trim((string) $validated['edit_id']) : (string) Str::uuid(),
            'name' => trim((string) $validated['name']),
            'report_key' => $validated['report_key'],
            'date_preset' => $validated['date_preset'],
            'custom_from_date' => (string) ($validated['custom_from_date'] ?? ''),
            'custom_to_date' => (string) ($validated['custom_to_date'] ?? ''),
            'branch_filter' => $validated['branch_filter'],
            'created_at' => now()->toDateTimeString(),
        ];

        $editId = trim((string) ($validated['edit_id'] ?? ''));
        if ($editId !== '') {
            $existing = $templates->firstWhere('id', $editId);
            if ($existing) {
                $payload['created_at'] = (string) ($existing['created_at'] ?? $payload['created_at']);
            }

            $templates = $templates
                ->map(fn ($template) => (string) ($template['id'] ?? '') === $editId ? $payload : $template)
                ->values();
        } else {
            $templates->push($payload);
        }

        $this->persistCustomReportTemplates($templates);

        return redirect()->route('reports.hub', ['tab' => 'custom'])->with('success', $editId !== '' ? 'Custom report template updated.' : 'Custom report template saved.');
    }

    public function runCustomReportTemplate(string $templateId)
    {
        $this->ensureCustomReportAccess();

        $catalog = $this->customReportCatalog();
        $template = $this->getCustomReportTemplates()->firstWhere('id', $templateId);

        abort_unless($template, 404);

        $definition = $catalog[$template['report_key']] ?? null;
        abort_unless($definition, 404);

        $params = [];

        if (($definition['filter'] ?? '') === 'date_range') {
            [$from, $to] = $this->resolveTemplateDateRange(
                (string) $template['date_preset'],
                $template['custom_from_date'] ?? null,
                $template['custom_to_date'] ?? null
            );

            $params[$definition['from_param']] = $from;
            $params[$definition['to_param']] = $to;
        }

        if (($definition['filter'] ?? '') === 'as_of') {
            [, $to] = $this->resolveTemplateDateRange(
                (string) $template['date_preset'],
                $template['custom_from_date'] ?? null,
                $template['custom_to_date'] ?? null
            );

            $params[$definition['date_param']] = $to;
        }

        $branchFilter = (string) ($template['branch_filter'] ?? 'current');

        if ($branchFilter === 'all') {
            $params['all_branches'] = 1;
            $params['branch_scope'] = 'all';
        } elseif ($branchFilter !== 'current') {
            $params['branch_id'] = $branchFilter;
        }

        return redirect()->route($definition['route'], $params);
    }

    public function destroyCustomReportTemplate(string $templateId)
    {
        $this->ensureCustomReportAccess();

        $templates = $this->getCustomReportTemplates()
            ->reject(fn ($template) => (string) ($template['id'] ?? '') === $templateId)
            ->values();

        $this->persistCustomReportTemplates($templates);

        return redirect()->route('reports.hub', ['tab' => 'custom'])->with('success', 'Custom report template removed.');
    }

    public function duplicateCustomReportTemplate(string $templateId)
    {
        $this->ensureCustomReportAccess();

        $template = $this->getCustomReportTemplates()->firstWhere('id', $templateId);

        abort_unless($template, 404);

        $templates = $this->getCustomReportTemplates();
        $templates->push([
            'id' => (string) Str::uuid(),
            'name' => $template['name'].' Copy',
            'report_key' => $template['report_key'],
            'date_preset' => $template['date_preset'],
            'custom_from_date' => (string) ($template['custom_from_date'] ?? ''),
            'custom_to_date' => (string) ($template['custom_to_date'] ?? ''),
            'branch_filter' => (string) ($template['branch_filter'] ?? 'current'),
            'created_at' => now()->toDateTimeString(),
        ]);

        $this->persistCustomReportTemplates($templates);

        return redirect()->route('reports.hub', ['tab' => 'custom'])->with('success', 'Custom report template duplicated.');
    }

    private function ignoredAppliedPaymentStatuses(): array
    {
        return [
            'failed',
            'cancelled',
            'canceled',
            'pending approval',
            'rejected',
            'refunded',
            'void',
            'voided',
        ];
    }

    private function resolveAppliedPaymentAmount(Sale $sale): ?float
    {
        if (! Schema::hasTable('payments') || empty($sale->id)) {
            return null;
        }

        $ignoredStatuses = $this->ignoredAppliedPaymentStatuses();
        $paymentQuery = DB::table('payments')->where('sale_id', $sale->id);
        $payments = $sale->relationLoaded('payments')
            ? $sale->payments
            : $this->applyTenantScope($paymentQuery, 'payments')->get();
        $pending = $payments->filter(fn ($payment) => strtolower(trim((string) ($payment->status ?? ''))) === 'pending'
            && !str_starts_with((string) ($payment->note ?? ''), 'Initial POS payment via '));

        $postedPendingIds = collect();
        if ($pending->isNotEmpty() && Schema::hasTable('transactions')) {
            $postedPendingIds = Transaction::withoutGlobalScope('tenant')
                ->where('related_type', Payment::class)
                ->where('transaction_type', Transaction::TYPE_RECEIPT)
                ->whereIn('related_id', $pending->pluck('id')->all())
                ->where('debit', '>', 0)
                ->distinct()->pluck('related_id')->flip();
        }

        $applied = $payments->filter(function ($payment) use ($ignoredStatuses, $postedPendingIds) {
            $status = strtolower(trim((string) ($payment->status ?? '')));
            if ($status === 'pending') {
                return $postedPendingIds->has($payment->id)
                    || str_starts_with((string) ($payment->note ?? ''), 'Initial POS payment via ');
            }

            return !in_array($status, $ignoredStatuses, true);
        });

        $appliedAmount = (float) $applied->sum('amount');
        $storedPaid = (float) ($sale->amount_paid ?? $sale->paid ?? 0);
        if ($storedPaid > $appliedAmount && Schema::hasTable('transactions')) {
            $postedAmount = Transaction::withoutGlobalScope('tenant')
                ->where('transaction_type', Transaction::TYPE_RECEIPT)
                ->where(function ($receipts) use ($sale, $payments) {
                    $receipts->where(fn ($initial) => $initial->where('related_type', Sale::class)->where('related_id', $sale->id))
                        ->orWhere(fn ($followUp) => $followUp->where('related_type', Payment::class)
                            ->whereIn('related_id', $payments->pluck('id')->all()));
                })->sum('credit');
            $appliedAmount = max($appliedAmount, min($storedPaid, (float) $postedAmount));
        }

        return $appliedAmount > 0 ? $appliedAmount : null;
    }

    private function normalizeInvoiceFinancials(Sale $sale): array
    {
        $total = max(0, (float) ($sale->total ?? 0));

        $storedPaid = max(0, (float) ($sale->amount_paid ?? $sale->paid ?? 0));
        $storedBalanceRaw = $sale->balance;
        $hasStoredBalance = $storedBalanceRaw !== null && $storedBalanceRaw !== '';
        $storedBalance = $hasStoredBalance ? max(0, (float) $storedBalanceRaw) : null;
        $storedStatus = strtolower(trim((string) ($sale->payment_status ?? '')));

        // If stored record explicitly shows fully paid, trust it — don't let a
        // stale partial sum from the payments table override it.
        if ($storedStatus === 'paid' || ($hasStoredBalance && $storedBalance <= 0.0001)) {
            return [
                'total' => $total,
                'paid' => $total,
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

            if (! $hasStoredBalance && $storedPaid > 0) {
                $effectivePaid = min($total, $storedPaid);
                $effectiveBalance = max(0, $total - $effectivePaid);
            }
        }

        $effectiveStatus = $effectiveBalance <= 0.0001
            ? 'paid'
            : ($effectivePaid > 0.0001 ? 'partial' : 'unpaid');

        return [
            'total' => $total,
            'paid' => $effectivePaid,
            'balance' => $effectiveBalance,
            'status' => $effectiveStatus,
        ];
    }

    // ... rest of the code
    private function isSuperAdmin(): bool
    {
        $user = Auth::user();

        return $user && $user->isSuperAdmin();
    }

    private function getCurrentPlanTier(): string
    {
        $user = Auth::user();
        if (! $user) {
            return 'basic';
        }
        $companyId = (int) (session('current_tenant_id') ?? $user->company_id ?? 0);
        if ($companyId > 0 && Schema::hasTable('subscriptions')) {
            $sub = DB::table('subscriptions')
                ->where('company_id', $companyId)
                ->orderByDesc('id')
                ->first();
            if ($sub) {
                return Plan::normalizeTier($sub->plan_name ?? $sub->plan ?? null);
            }
        }
        if ($companyId > 0 && Schema::hasTable('companies')) {
            $companyPlan = DB::table('companies')->where('id', $companyId)->value('plan');
            if ($companyPlan) {
                return Plan::normalizeTier((string) $companyPlan);
            }
        }

        return 'basic';
    }

    private function applyTenantScope($query, string $table)
    {
        $schema = app(SchemaColumnCache::class);
        // Every user — including super_admin — is scoped to their own company.
        // No role or plan bypasses this. Data must never leak between tenants.
        $companyId = (int) (session('current_tenant_id') ?? optional(Auth::user())->company_id ?? 0);
        $userId = (int) (Auth::id() ?? 0);

        if ($companyId > 0 && $schema->hasColumn($table, 'company_id')) {
            $query->where("{$table}.company_id", $companyId);
        } elseif ($userId > 0 && $schema->hasColumn($table, 'user_id')) {
            $query->where("{$table}.user_id", $userId);
        } elseif ($userId > 0 && $schema->hasColumn($table, 'created_by')) {
            $query->where("{$table}.created_by", $userId);
        }

        return $query;
    }

    private function applyReportableDocumentScope($query, string $table, array $statusColumns = ['status', 'order_status'])
    {
        $schema = app(SchemaColumnCache::class);
        if ($schema->hasColumn($table, 'deleted_at')) {
            $query->whereNull("{$table}.deleted_at");
        }

        foreach ($statusColumns as $column) {
            if (! $schema->hasColumn($table, $column)) {
                continue;
            }

            $query->where(function ($statusQuery) use ($table, $column) {
                $statusQuery->whereNull("{$table}.{$column}")
                    ->orWhereNotIn(DB::raw("LOWER(TRIM({$table}.{$column}))"),
                        ['draft', 'cancelled', 'canceled', 'void', 'voided', 'rejected', 'failed']);
            });
        }

        return $query;
    }

    private function applyPurchaseDocumentScope($query): void
    {
        $this->applyReportableDocumentScope($query, 'purchases');
        if (Schema::hasColumn('purchases', 'purchase_no')) {
            $query->where(fn ($source) => $source->whereNull('purchases.purchase_no')->orWhere(fn ($reference) =>
                $reference->where('purchases.purchase_no', 'not like', 'AUTO-STK-%')
                    ->where('purchases.purchase_no', 'not like', 'HIST-INV-%')));
        }
    }

    private function applyReportDateRange($query, string $column, ?string $from, ?string $to)
    {
        if ($from) {
            $query->where($column, '>=', Carbon::parse($from)->toDateString());
        }
        if ($to) {
            $query->where($column, '<', Carbon::parse($to)->addDay()->toDateString());
        }

        return $query;
    }

    private function getActiveBranchContext(): array
    {
        // Branch isolation is enforced for ALL roles and ALL plans.
        // Every branch only sees its own data. No super_admin or plan tier
        // bypasses this. The only way to get cross-branch data is an explicit
        // all_branches=1 or branch_scope=all query parameter.

        $branchScope = (string) request()->get('branch_scope', '');
        $requestBranchId = (string) request()->get('branch_id', '');
        $allBranches = request()->boolean('all_branches')
            || strtolower($branchScope) === 'all'
            || strtolower($requestBranchId) === 'all'
            || ($branchScope === '' && $requestBranchId === '' && session('active_branch_scope') === 'all');

        if ($allBranches) {
            request()->session()->put('active_branch_scope', 'all');

            return [
                'id' => null,
                'name' => 'All Branches',
                'scope' => 'all',
            ];
        }

        $branchId = session('active_branch_id') ? (string) session('active_branch_id') : null;
        $branchName = session('active_branch_name') ? (string) session('active_branch_name') : null;

        if ($requestBranchId !== '') {
            $branchId = $requestBranchId;
            $branchName = null;
        }

        if ((! $branchId || ! $branchName) && Schema::hasTable('settings')) {
            $companyId = (int) (session('current_tenant_id') ?? optional(Auth::user())->company_id ?? 0);
            if ($companyId > 0) {
                $key = 'branches_json_company_'.$companyId;
                $raw = (string) (DB::table('settings')->where('key', $key)->value('value') ?? '');
                $branches = json_decode($raw, true) ?: [];

                if ($branchId) {
                    $match = collect($branches)->firstWhere('id', $branchId);
                    $branchName = $branchName ?: ($match['name'] ?? null);
                } else {
                    $first = collect($branches)->first();
                    if ($first) {
                        $branchId = $branchId ?: ($first['id'] ?? null);
                        $branchName = $branchName ?: ($first['name'] ?? null);
                    }
                }
            }
        }

        if ($branchId !== null && $branchId !== '') {
            request()->session()->put('active_branch_id', $branchId);
        }
        if ($branchName !== null && $branchName !== '') {
            request()->session()->put('active_branch_name', $branchName);
        }
        request()->session()->put('active_branch_scope', 'branch');

        return [
            'id' => $branchId,
            'name' => $branchName,
            'scope' => 'branch',
        ];
    }

    private function applySalesScope($query, string $salesTable = 'sales')
    {
        $this->applyTenantScope($query, $salesTable);
        $this->applySaleBranchFilter($query, $salesTable);

        return $query;
    }

    private function applySaleBranchFilter($query, string $salesTable = 'sales')
    {
        $branch = $this->getActiveBranchContext();
        $id = trim((string) ($branch['id'] ?? ''));
        $name = trim((string) ($branch['name'] ?? ''));
        if ($branch['scope'] === 'all' || ($id === '' && $name === '')) {
            return $query;
        }

        $hasId = Schema::hasColumn('sales', 'branch_id');
        $hasName = Schema::hasColumn('sales', 'branch_name');
        $hasExactMatch = ($hasId && $id !== '') || ($hasName && $name !== '');
        $hasLegacyName = $name !== '' && Schema::hasColumn('sales', 'payment_details');
        if (!$hasExactMatch && !$hasLegacyName) {
            return $query;
        }

        return $query->where(function ($branchMatch) use ($salesTable, $id, $name, $hasId, $hasName, $hasExactMatch, $hasLegacyName) {
            if ($hasExactMatch) {
                $this->applyExactBranchScope($branchMatch, $hasId ? $id : '', $hasName ? $name : '',
                    "{$salesTable}.branch_id", "{$salesTable}.branch_name");
            }
            if ($hasLegacyName) {
                $branchMatch->orWhere(function ($legacy) use ($salesTable, $name, $hasId, $hasName) {
                    $this->applyUnassignedBranchScope($legacy, $salesTable, $hasId, $hasName);
                    $legacy->where(fn ($details) => $details->where("{$salesTable}.payment_details->branch_name", $name)
                        ->orWhere("{$salesTable}.payment_details->branch->name", $name));
                });
            }
        });
    }

    private function applyPaymentBranchFilter($query, string $paymentsTable = 'payments')
    {
        $branch = $this->getActiveBranchContext();
        $id = trim((string) ($branch['id'] ?? ''));
        $name = trim((string) ($branch['name'] ?? ''));
        if ($branch['scope'] === 'all' || ($id === '' && $name === '')) {
            return $query;
        }

        $hasId = Schema::hasColumn('payments', 'branch_id');
        $hasName = Schema::hasColumn('payments', 'branch_name');
        $hasExactMatch = ($hasId && $id !== '') || ($hasName && $name !== '');
        $canMatchSale = Schema::hasTable('sales') && Schema::hasColumn('payments', 'sale_id');
        if (!$hasExactMatch && !$canMatchSale) {
            return $query;
        }

        return $query->where(function ($branchMatch) use ($paymentsTable, $id, $name, $hasId, $hasName, $hasExactMatch, $canMatchSale) {
            if ($hasExactMatch) {
                $this->applyExactBranchScope($branchMatch, $hasId ? $id : '', $hasName ? $name : '',
                    "{$paymentsTable}.branch_id", "{$paymentsTable}.branch_name");
            }
            if ($canMatchSale) {
                $sales = DB::table('sales')->select('sales.id');
                $this->applySalesScope($sales);

                $branchMatch->orWhere(function ($legacy) use ($paymentsTable, $hasId, $hasName, $sales) {
                    $this->applyUnassignedBranchScope($legacy, $paymentsTable, $hasId, $hasName);
                    $legacy->whereIn("{$paymentsTable}.sale_id", $sales);
                });
            }
        });
    }

    private function applyUnassignedBranchScope($query, string $table, bool $hasId, bool $hasName): void
    {
        if ($hasId) {
            $query->whereRaw("COALESCE({$table}.branch_id, '') = ''");
        }
        if ($hasName) {
            $query->whereRaw("COALESCE({$table}.branch_name, '') = ''");
        }
    }

    private function applyInventoryHistoryBranchFilter($query, string $historyTable = 'inventory_history')
    {
        $branchName = trim((string) ($this->getActiveBranchContext()['name'] ?? ''));

        if ($branchName === '') {
            return $query;
        }

        return $query->where(function ($sub) use ($historyTable, $branchName) {
            if (Schema::hasColumn('inventory_history', 'branch_name')) {
                $sub->where("{$historyTable}.branch_name", $branchName);
            }

            $sub->orWhere("{$historyTable}.reference", 'like', '%'.$branchName.'%');
        });
    }

    private function applyGenericBranchFilter($query, string $table, bool $includeUnassigned = true)
    {
        $activeBranch = $this->getActiveBranchContext();
        if (($activeBranch['scope'] ?? 'branch') === 'all') {
            return $query;
        }

        $branchId = trim((string) ($activeBranch['id'] ?? ''));
        $branchName = trim((string) ($activeBranch['name'] ?? ''));

        if ($branchId === '' && $branchName === '') {
            return $query;
        }

        $hasId = Schema::hasColumn($table, 'branch_id');
        $hasName = Schema::hasColumn($table, 'branch_name');
        $query->where(function ($sub) use ($table, $branchId, $branchName, $includeUnassigned, $hasId, $hasName) {
            $this->applyExactBranchScope($sub, $hasId ? $branchId : '', $hasName ? $branchName : '', "{$table}.branch_id", "{$table}.branch_name");
            if ($includeUnassigned && ($hasId || $hasName)) {
                $sub->orWhere(function ($legacy) use ($table, $hasId, $hasName) {
                    if ($hasId) {
                        $legacy->whereRaw("COALESCE({$table}.branch_id, '') = ''");
                    }
                    if ($hasName) {
                        $legacy->whereRaw("COALESCE({$table}.branch_name, '') = ''");
                    }
                });
            }
        });

        return $query;
    }

    private function scopedTable(string $table)
    {
        $query = DB::table($table);
        $this->applyTenantScope($query, $table);

        return match ($table) {
            'sales' => $this->applySaleBranchFilter($query),
            'payments' => $this->applyPaymentBranchFilter($query),
            default => $this->applyGenericBranchFilter($query, $table),
        };
    }

    private function purchaseItemTotalSubquery()
    {
        if (! Schema::hasTable('purchase_items') || ! Schema::hasColumn('purchase_items', 'purchase_id')) {
            return null;
        }

        $hasUnitDiscount = Schema::hasColumn('purchase_items', 'unit_discount');
        $fallbacks = [];
        if (Schema::hasColumn('purchase_items', 'line_total')) {
            $fallbacks[] = $hasUnitDiscount
                ? 'CASE WHEN purchase_items.unit_discount IS NOT NULL THEN purchase_items.line_total ELSE NULLIF(purchase_items.line_total, 0) END'
                : 'NULLIF(purchase_items.line_total, 0)';
        }
        if (Schema::hasColumn('purchase_items', 'amount')) {
            $fallbacks[] = 'NULLIF(purchase_items.amount, 0)';
        }
        if (Schema::hasColumn('purchase_items', 'subtotal')) {
            $fallbacks[] = 'NULLIF(purchase_items.subtotal, 0)';
        }
        if (Schema::hasColumn('purchase_items', 'total')) {
            $fallbacks[] = 'NULLIF(purchase_items.total, 0)';
        }
        if (Schema::hasColumn('purchase_items', 'qty') && Schema::hasColumn('purchase_items', 'unit_price')) {
            $fallbacks[] = '(COALESCE(purchase_items.qty, 0) * COALESCE(purchase_items.unit_price, 0))';
        }
        if (Schema::hasColumn('purchase_items', 'quantity') && Schema::hasColumn('purchase_items', 'rate')) {
            $fallbacks[] = '(COALESCE(purchase_items.quantity, 0) * COALESCE(purchase_items.rate, 0))';
        }

        if (empty($fallbacks)) {
            return null;
        }

        $itemAmountExpression = 'ABS(COALESCE('.implode(', ', $fallbacks).', 0))';

        $totals = DB::table('purchase_items')
            ->selectRaw("purchase_items.purchase_id, SUM({$itemAmountExpression}) as item_total")
            ->groupBy('purchase_items.purchase_id');

        if ($hasUnitDiscount) {
            $totals->selectRaw('COUNT(purchase_items.unit_discount) as priced_line_count');
        }

        return $totals;
    }

    private function attachPurchaseItemTotals($query): string
    {
        $itemTotals = $this->purchaseItemTotalSubquery();
        if ($itemTotals) {
            $query->leftJoinSub($itemTotals, 'purchase_item_totals', function ($join) {
                $join->on('purchase_item_totals.purchase_id', '=', 'purchases.id');
            });
        }

        $fallbacks = [];
        if (Schema::hasColumn('purchases', 'total_amount')) {
            $fallbacks[] = $itemTotals && Schema::hasColumn('purchase_items', 'unit_discount')
                ? 'CASE WHEN purchase_item_totals.priced_line_count > 0 THEN purchases.total_amount ELSE NULLIF(purchases.total_amount, 0) END'
                : 'NULLIF(purchases.total_amount, 0)';
        }
        if (Schema::hasColumn('purchases', 'amount')) {
            $fallbacks[] = 'NULLIF(purchases.amount, 0)';
        }
        if ($itemTotals) {
            $fallbacks[] = 'purchase_item_totals.item_total';
        }

        if (empty($fallbacks)) {
            return '0';
        }

        return 'ABS(COALESCE('.implode(', ', $fallbacks).', 0))';
    }

    private function prefixedIdExpression(string $prefix, string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'pgsql' => "'{$prefix}' || CAST({$column} AS TEXT)",
            'sqlite' => "'{$prefix}' || {$column}",
            default => "CONCAT('{$prefix}', {$column})",
        };
    }

    private function productStockColumn(string $table = 'products'): ?string
    {
        foreach (['stock', 'stock_quantity', 'quantity'] as $column) {
            if (Schema::hasColumn('products', $column)) {
                return "{$table}.{$column}";
            }
        }

        return null;
    }

    private function productCostExpression(string $table = 'products'): string
    {
        $columns = [];
        foreach (['purchase_price', 'cost_price', 'product_price', 'price'] as $column) {
            if (Schema::hasColumn('products', $column)) {
                $columns[] = "NULLIF({$table}.{$column}, 0)";
            }
        }

        return 'COALESCE('.implode(', ', $columns ?: ['0']).', 0)';
    }

    public function index(Request $request)
    {
        return app(TrialBalanceController::class)->index($request);
    }

    /**
     * Helper to apply Date, Search filters and Paginate (10 per page)
     */
    private function process_report($query, Request $request, $dateColumn = 'created_at', $searchColumns = [])
    {
        $this->applyReportDateRange(
            $query,
            $dateColumn,
            $request->input('start_date'),
            $request->input('end_date')
        );

        if ($request->filled('search') && ! empty($searchColumns)) {
            $query->where(function ($q) use ($searchColumns, $request) {
                foreach ($searchColumns as $column) {
                    $q->orWhere($column, 'like', '%'.$request->search.'%');
                }
            });
        }

        return (clone $query)->orderBy($dateColumn, 'desc')->paginate(\App\Support\PageSize::resolve())->withQueryString();
    }

    /**
     * Helper to return views with 'Reports.Reports' prefix
     */
    private function renderReportView($viewName, $data = [])
    {
        // Always inject activeBranch so context-strip can show the branch switcher
        if (! array_key_exists('activeBranch', $data)) {
            $data['activeBranch'] = $this->getActiveBranchContext();
        }

        $fullView = 'Reports.Reports.'.trim((string) $viewName, '.');
        if (view()->exists($fullView)) {
            return view($fullView, $data);
        }

        Log::warning('Missing report view fallback used', [
            'requested_view' => $viewName,
            'resolved_view' => $fullView,
        ]);

        return view('Reports.Reports.profit-loss-list', $data);
    }

    private function paginateCollection($items, int $perPage, string $pageName, Request $request): LengthAwarePaginator
    {
        $perPage = \App\Support\PageSize::resolve();
        $items = collect($items)->values();
        $page = max(1, (int) $request->query($pageName, 1));

        return new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'pageName' => $pageName,
                'query' => $request->query(),
            ]
        );
    }

    public function chartOfAccountsReport(Request $request)
    {
        $dates = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', ...($request->filled('start_date') ? ['after_or_equal:start_date'] : [])],
        ]);
        $start = $dates['start_date'] ?? null;
        $activeBranch = $this->resolveActiveBranch($request);
        $reportEnd = isset($dates['end_date']) ? Carbon::parse($dates['end_date']) : now();
        $unpostedOpeningAccounts = collect();
        $postings = Transaction::withoutGlobalScopes()->whereNull('transactions.deleted_at');
        $this->applyTransactionScope($postings, $request);
        $this->applyLegacyOpeningBalanceBranchScope($postings, $activeBranch);
        $endExclusive = $reportEnd->copy()->addDay()->toDateString();

        $accountsQuery = Account::withoutGlobalScopes()
            ->orderByRaw("CASE LOWER(type)
                    WHEN 'asset' THEN 1
                    WHEN 'liability' THEN 2
                    WHEN 'equity' THEN 3
                    WHEN 'revenue' THEN 4
                    WHEN 'expense' THEN 5
                    ELSE 6 END")
            ->orderBy('code');

        $this->applyAccountScope($accountsQuery, $request);
        $this->applyReportAccountVisibility(
            $accountsQuery,
            (clone $postings)->where('transaction_date', '<', $endExclusive),
            $activeBranch
        );

        if ($request->filled('type')) {
            $accountsQuery->where('type', $request->input('type'));
        }

        if ($request->filled('status') && Schema::hasColumn('accounts', 'is_active')) {
            if ($request->input('status') === 'active') {
                $accountsQuery->where('is_active', 1)->whereNull('accounts.deleted_at');
            } elseif ($request->input('status') === 'inactive') {
                $accountsQuery->where(fn ($inactive) => $inactive->where('is_active', 0)->orWhereNotNull('accounts.deleted_at'));
            }
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $accountsQuery->where(function ($query) use ($search) {
                $query->where('name', 'like', '%'.$search.'%');
                if (Schema::hasColumn('accounts', 'code')) {
                    $query->orWhere('code', 'like', '%'.$search.'%');
                }
                if (Schema::hasColumn('accounts', 'sub_type')) {
                    $query->orWhere('sub_type', 'like', '%'.$search.'%');
                }
                if (Schema::hasColumn('accounts', 'description')) {
                    $query->orWhere('description', 'like', '%'.$search.'%');
                }
            });
        }

        $accounts = $accountsQuery->get();

        if (Schema::hasTable('transactions') && $accounts->isNotEmpty()) {
            $ledger = $postings->whereIn('account_id', $accounts->modelKeys());
            $unpostedOpeningAccounts = $this->unpostedAccountOpenings($request, $reportEnd, $activeBranch)
                ->whereIn('id', $accounts->modelKeys());

            $transactionTotals = $ledger
                ->where('transaction_date', '<', $endExclusive)
                ->selectRaw('account_id, SUM(debit - credit) as closing_movement')
                ->when($start,
                    fn ($query) => $query->selectRaw(
                        'SUM(CASE WHEN transaction_date < ? THEN debit - credit ELSE 0 END) as prior_movement,
                         SUM(CASE WHEN transaction_date >= ? THEN 1 ELSE 0 END) as transaction_count',
                        [$start, $start]
                    ),
                    fn ($query) => $query->selectRaw('COUNT(*) as transaction_count, SUM(CASE WHEN transaction_type = ? THEN debit - credit ELSE 0 END) as prior_movement', [Transaction::TYPE_OPENING_BALANCE])
                )
                ->groupBy('account_id')->toBase()->get()->keyBy('account_id');

            foreach ($accounts as $account) {
                $totals = $transactionTotals->get($account->id);
                $type = $this->normalizeAccountType($account->type);
                $sign = in_array($type, ['asset', 'expense', 'other'], true) ? 1 : -1;
                $account->opening_balance = $sign * (float) ($totals->prior_movement ?? 0);
                $account->current_balance = $sign * (float) ($totals->closing_movement ?? 0);
                $account->transactions_count = (int) ($totals->transaction_count ?? 0);
            }
        }

        $accountTypes = Account::typeOptions();
        $activeAccounts = $accounts->filter(fn (Account $account) => !$account->trashed() && ($account->is_active ?? true))->count();
        $summary = [
            'total_accounts' => $accounts->count(),
            'active_accounts' => $activeAccounts,
            'inactive_accounts' => $accounts->count() - $activeAccounts,
            'cash_balance' => $accounts->filter(fn (Account $account) => $account->cashOrBankType() === 'Cash')->sum('current_balance'),
            'bank_balance' => $accounts->filter(fn (Account $account) => in_array($account->cashOrBankType(), ['Bank', 'Cash & Bank'], true))->sum('current_balance'),
        ];

        return $this->renderReportView('chart-of-accounts-report', compact('accounts', 'accountTypes', 'summary', 'activeBranch', 'unpostedOpeningAccounts'));
    }

    public function purchaseReport(Request $request)
    {
        return $this->purchase_report($request);
    }

    public function purchase_report(Request $request)
    {
        $activeBranch = $this->getActiveBranchContext();
        $currentSubdomain = request()->route('subdomain') ?? 'admin';
        $routeParams = ['subdomain' => $currentSubdomain];

        $purchases = collect();
        $totalSum = 0;

        if (Schema::hasTable('purchases')) {
            $purchaseRefColumn = Schema::hasColumn('purchases', 'purchase_no') ? 'purchase_no' : 'id';
            $purchaseDateColumn = Schema::hasColumn('purchases', 'purchase_date') ? 'purchase_date' : (Schema::hasColumn('purchases', 'date') ? 'date' : 'created_at');
            $purchaseStatusColumn = Schema::hasColumn('purchases', 'status') ? 'status' : null;

            $supplierNameExpression = DB::raw("'N/A' as CompanyName");
            $supplierSearchColumn = null;

            if (
                Schema::hasTable('suppliers') &&
                Schema::hasColumn('purchases', 'supplier_id') &&
                Schema::hasColumn('suppliers', 'id')
            ) {
                if (Schema::hasColumn('suppliers', 'name')) {
                    $supplierNameExpression = DB::raw("COALESCE(suppliers.name, 'N/A') as CompanyName");
                    $supplierSearchColumn = 'suppliers.name';
                } elseif (Schema::hasColumn('suppliers', 'supplier_name')) {
                    $supplierNameExpression = DB::raw("COALESCE(suppliers.supplier_name, 'N/A') as CompanyName");
                    $supplierSearchColumn = 'suppliers.supplier_name';
                } elseif (Schema::hasColumn('suppliers', 'company_name')) {
                    $supplierNameExpression = DB::raw("COALESCE(suppliers.company_name, 'N/A') as CompanyName");
                    $supplierSearchColumn = 'suppliers.company_name';
                }
            }

            if (Schema::hasColumn('purchases', 'total_amount') || Schema::hasColumn('purchases', 'amount') || Schema::hasTable('purchase_items')) {
                $query = \App\Models\Purchase::query();
                $this->applyTenantScope($query, 'purchases');
                $this->applyPurchaseDocumentScope($query);

                if (
                    Schema::hasTable('suppliers') &&
                    Schema::hasColumn('purchases', 'supplier_id') &&
                    Schema::hasColumn('suppliers', 'id')
                ) {
                    $query->leftJoin('suppliers', 'purchases.supplier_id', '=', 'suppliers.id');
                }

                $purchaseAmountExpression = $this->attachPurchaseItemTotals($query);
                $purchaseReferenceExpression = $this->prefixedIdExpression('PUR-', 'purchases.id');

                $query->select([
                    DB::raw("COALESCE(purchases.{$purchaseRefColumn}, {$purchaseReferenceExpression}) as Reference"),
                    $supplierNameExpression,
                    Schema::hasColumn('purchases', 'branch_name')
                        ? DB::raw("COALESCE(purchases.branch_name, 'Workspace Default') as BranchName")
                        : DB::raw("'Workspace Default' as BranchName"),
                    DB::raw("{$purchaseAmountExpression} as Amount"),
                    DB::raw("purchases.{$purchaseDateColumn} as Date"),
                    $purchaseStatusColumn
                        ? DB::raw("COALESCE(purchases.{$purchaseStatusColumn}, 'received') as Type")
                        : DB::raw("'received' as Type"),
                    'purchases.id',
                ]);

                $this->applyReportDateRange(
                    $query,
                    "purchases.{$purchaseDateColumn}",
                    $request->input('start_date'),
                    $request->input('end_date')
                );

                if ($request->filled('search')) {
                    $search = trim((string) $request->search);
                    $query->where(function ($q) use ($search, $purchaseRefColumn, $supplierSearchColumn) {
                        $q->where("purchases.{$purchaseRefColumn}", 'like', '%'.$search.'%');
                        if ($supplierSearchColumn) {
                            $q->orWhere($supplierSearchColumn, 'like', '%'.$search.'%');
                        }
                    });
                }

                $this->applyGenericBranchFilter($query, 'purchases', false);
                $totalSum = (float) ((clone $query)->sum(DB::raw($purchaseAmountExpression)) ?? 0);
                $purchases = $query->orderByDesc("purchases.{$purchaseDateColumn}")
                    ->paginate(\App\Support\PageSize::resolve())->withQueryString();
            }
        }

        if (!$purchases instanceof LengthAwarePaginator) {
            $purchases = new LengthAwarePaginator([], 0, \App\Support\PageSize::resolve(), 1, [
                'path' => $request->url(),
                'query' => $request->query(),
            ]);
        }

        // 6. Return View
        return view('Reports.Reports.purchase-report', compact(
            'purchases',
            'totalSum',
            'routeParams',
            'activeBranch'
        ));
    }

    public function showProfitLossReport()
    {
        return $this->profit_loss_list(request());
    }

    /** 1. Expense Report **/
    public function expense_report(Request $request)
    {
        $query = $this->scopedTable('expenses')
            ->leftJoin('users', 'expenses.created_by', '=', 'users.id')
            ->select(
                'expenses.*',
                DB::raw("COALESCE(expenses.category, 'General') as category_name"),
                DB::raw("COALESCE(users.name, 'System') as user_name")
            );
        $this->applyReportableDocumentScope($query, 'expenses');

        if ($request->filled('status')) {
            $status = strtolower((string) $request->status);
            $query->where(function ($q) use ($status) {
                $q->whereRaw('LOWER(expenses.status) = ?', [$status])
                    ->orWhereRaw('LOWER(expenses.payment_status) = ?', [$status]);
            });
        }

        $expenses = $this->process_report(
            $query,
            $request,
            'expenses.created_at',
            ['expenses.company_name', 'expenses.reference', 'expenses.notes', 'expenses.category', 'users.name']
        );

        $totalExpense = (float) (clone $query)->sum('expenses.amount');

        return $this->renderReportView('expense-report', compact('expenses', 'totalExpense'));
    }

    public function income_report(Request $request)
    {
        $fromDate = $request->input('from_date') ?: now()->startOfMonth()->toDateString();
        $toDate = $request->input('to_date') ?: now()->toDateString();
        $prevFrom = \Carbon\Carbon::parse($fromDate)->subYear()->toDateString();
        $prevTo = \Carbon\Carbon::parse($toDate)->subYear()->toDateString();

        $fetchData = function ($start, $end) {
            $salesDateColumn = Schema::hasColumn('sales', 'order_date')
                ? 'order_date'
                : (Schema::hasColumn('sales', 'date') ? 'date' : 'created_at');

            $sales = $this->scopedTable('sales')->select([
                DB::raw("DATE({$salesDateColumn}) as log_date"),
                DB::raw('total as amount'),
                DB::raw("'Inflow' as type"),
                DB::raw("'Sales' as label"),
            ]);
            $this->applyReportDateRange($sales, $salesDateColumn, $start, $end);
            $this->applySalesScope($sales, 'sales');
            $this->applyReportableDocumentScope($sales, 'sales');

            $other = $this->scopedTable('payments')->select([
                DB::raw('DATE(created_at) as log_date'),
                DB::raw('amount as amount'),
                DB::raw("'Inflow' as type"),
                DB::raw("'Misc' as label"),
            ])->whereNull('sale_id');
            if (Schema::hasColumn('payments', 'source')) {
                $other->whereNotIn('source', ['customer_wallet_deposit', 'customer_wallet_refund', 'customer_wallet_application']);
            }
            $this->applyReportDateRange($other, 'created_at', $start, $end);
            $this->applyReportableDocumentScope($other, 'payments');

            $exp = $this->scopedTable('expenses')->select([
                DB::raw('DATE(created_at) as log_date'),
                DB::raw('amount as amount'),
                DB::raw("'Outflow' as type"),
                DB::raw("COALESCE(category, 'Expense') as label"),
            ]);
            $this->applyReportDateRange($exp, 'created_at', $start, $end);
            $this->applyTenantScope($exp, 'expenses');
            $this->applyGenericBranchFilter($exp, 'expenses');
            $this->applyReportableDocumentScope($exp, 'expenses');

            return $sales->unionAll($other)->unionAll($exp);
        };

        $currentUnion = $fetchData($fromDate, $toDate);
        $labelAggregate = match (DB::connection()->getDriverName()) {
            'pgsql' => "STRING_AGG(DISTINCT label, ', ')",
            'sqlite' => 'GROUP_CONCAT(DISTINCT label)',
            default => 'GROUP_CONCAT(DISTINCT label SEPARATOR ", ")',
        };
        $results = DB::table(DB::query()->fromSub($currentUnion, 'cf'))
            ->select(['log_date',
                DB::raw("SUM(CASE WHEN type='Inflow' THEN amount ELSE 0 END) as total_in"),
                DB::raw("SUM(CASE WHEN type='Outflow' THEN amount ELSE 0 END) as total_out"),
                DB::raw("{$labelAggregate} as labels"),
            ])->groupBy('log_date')->orderBy('log_date', 'desc')->get();

        $prevIn = DB::table(DB::query()->fromSub($fetchData($prevFrom, $prevTo), 'pv'))
            ->where('type', 'Inflow')->sum('amount');

        $tIn = $results->sum('total_in');
        $tOut = $results->sum('total_out');
        $growth = ($prevIn > 0) ? (($tIn - $prevIn) / $prevIn) * 100 : 0;

        $incomereports = collect($results)->map(function ($item) {
            $in = (float) $item->total_in;
            $out = (float) $item->total_out;

            return [
                'Date' => \Carbon\Carbon::parse($item->log_date)->format('d M y'),
                'TypeLabel' => $item->labels,
                'IncomeAmount' => $in,
                'OutflowAmount' => $out,
                'NetProfit' => $in - $out,
                'Margin' => ($in > 0) ? round((($in - $out) / $in) * 100, 1) : 0,
            ];
        });

        return $this->renderReportView('income-report', compact('incomereports', 'fromDate', 'toDate', 'tIn', 'tOut', 'growth'));
    }

    /** 3. Low Stock Report **/
    public function low_stock_report(Request $request)
    {
        $threshold = $request->get('min_qty', 15);
        $target = $request->get('target_qty', 100);
        $activeBranch = $this->getActiveBranchContext();
        $stockColumn = Schema::hasColumn('products', 'stock')
            ? 'products.stock'
            : (Schema::hasColumn('products', 'stock_quantity') ? 'products.stock_quantity' : '0');
        $reorderColumn = Schema::hasColumn('products', 'reorder_level')
            ? 'products.reorder_level'
            : '0';

        $productsQuery = $this->scopedTable('products')
            ->select(['products.id', 'products.name', 'products.sku', 'products.purchase_price', 'products.unit_type', 'products.reorder_level', 'products.reorder_quantity']);

        if (! empty($activeBranch['id']) && Schema::hasTable('product_branch_stocks')) {
            $productsQuery->leftJoin('product_branch_stocks', function ($join) use ($activeBranch) {
                $join->on('product_branch_stocks.product_id', '=', 'products.id')
                    ->where('product_branch_stocks.branch_id', (string) $activeBranch['id']);
            });

            $productsQuery->addSelect(DB::raw("COALESCE(product_branch_stocks.quantity, {$stockColumn}, 0) as stock"));
            $productsQuery->whereRaw("COALESCE(product_branch_stocks.quantity, {$stockColumn}, 0) <= COALESCE(NULLIF({$reorderColumn}, 0), ?)", [$threshold]);
            $productsQuery->orderByRaw("COALESCE(product_branch_stocks.quantity, {$stockColumn}, 0) asc");
        } else {
            $productsQuery->addSelect(DB::raw("COALESCE({$stockColumn}, 0) as stock"));
            $productsQuery->whereRaw("COALESCE({$stockColumn}, 0) <= COALESCE(NULLIF({$reorderColumn}, 0), ?)", [$threshold]);
            $productsQuery->orderByRaw("COALESCE({$stockColumn}, 0) asc");
        }

        $products = $productsQuery->get();

        return view('Reports.Reports.low-stock-report', compact('products', 'threshold', 'target'));
    }

    /**
     * Expiry Date Report — shows expired and expiring products
     */
    public function expiry_report(Request $request)
    {
        if (! Schema::hasColumn('products', 'expiry_date')) {
            return view('Reports.Reports.expiry-report', [
                'expired' => collect(),
                'expiring_soon' => collect(),
                'daysAhead' => 30,
            ]);
        }

        $daysAhead = (int) $request->get('days_ahead', 30);
        $stockColumn = Schema::hasColumn('products', 'stock') ? 'stock' : (Schema::hasColumn('products', 'stock_quantity') ? 'stock_quantity' : null);
        $selectCols = ['id', 'name', 'sku', 'expiry_date'];
        if ($stockColumn) {
            $selectCols[] = DB::raw("{$stockColumn} as stock");
        } else {
            $selectCols[] = DB::raw('0 as stock');
        }

        $expired = $this->scopedTable('products')
            ->select($selectCols)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', now()->toDateString())
            ->orderBy('expiry_date')
            ->get();

        $expiring_soon = $this->scopedTable('products')
            ->select($selectCols)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', now()->toDateString())
            ->whereDate('expiry_date', '<=', now()->addDays($daysAhead)->toDateString())
            ->orderBy('expiry_date')
            ->get();

        return view('Reports.Reports.expiry-report', compact('expired', 'expiring_soon', 'daysAhead'));
    }

    // Email AJAX Logic
    public function send_low_stock_email(Request $request)
    {
        $threshold = $request->get('min_qty', 15);
        $activeBranch = $this->getActiveBranchContext();
        $stockColumn = Schema::hasColumn('products', 'stock')
            ? 'products.stock'
            : (Schema::hasColumn('products', 'stock_quantity') ? 'products.stock_quantity' : '0');
        $reorderColumn = Schema::hasColumn('products', 'reorder_level')
            ? 'products.reorder_level'
            : '0';

        $productsQuery = $this->scopedTable('products')
            ->select(['products.id', 'products.name', 'products.sku', 'products.purchase_price', 'products.unit_type', 'products.reorder_level', 'products.reorder_quantity']);

        if (! empty($activeBranch['id']) && Schema::hasTable('product_branch_stocks')) {
            $productsQuery->leftJoin('product_branch_stocks', function ($join) use ($activeBranch) {
                $join->on('product_branch_stocks.product_id', '=', 'products.id')
                    ->where('product_branch_stocks.branch_id', (string) $activeBranch['id']);
            });

            $productsQuery->addSelect(DB::raw("COALESCE(product_branch_stocks.quantity, {$stockColumn}, 0) as stock"));
            $productsQuery->whereRaw("COALESCE(product_branch_stocks.quantity, {$stockColumn}, 0) <= COALESCE(NULLIF({$reorderColumn}, 0), ?)", [$threshold]);
            $productsQuery->orderByRaw("COALESCE(product_branch_stocks.quantity, {$stockColumn}, 0) asc");
        } else {
            $productsQuery->addSelect(DB::raw("COALESCE({$stockColumn}, 0) as stock"));
            $productsQuery->whereRaw("COALESCE({$stockColumn}, 0) <= COALESCE(NULLIF({$reorderColumn}, 0), ?)", [$threshold]);
            $productsQuery->orderByRaw("COALESCE({$stockColumn}, 0) asc");
        }

        $products = $productsQuery->get();

        if ($products->isEmpty()) {
            return response()->json(['status' => 'error', 'message' => 'No low stock items found to report.'], 400);
        }

        try {
            AppMailer::bootCurrentSettings();
            $recipient = auth()->user()?->email ?: config('mail.admin_inbox');
            $sent = \App\Support\SystemEventMailer::sendMessage($recipient, 'Low Stock Alert', 'Low Stock Alert', 'These products need restocking.', [
                'Products' => $products->map(fn ($product) => $product->name.': '.$product->stock)->implode("\n"),
                'Branch' => $activeBranch['name'] ?? 'Active workspace',
            ], (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0));
            if (!$sent) {
                throw new \RuntimeException('The mail service could not send the stock alert.');
            }

            return response()->json(['status' => 'success', 'message' => 'Email sent successfully!']);
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => 'Mail Error: '.$e->getMessage()], 500);
        }
    }

    public function payment_report(Request $request)
    {
        if (! Schema::hasTable('payments')) {
            $payments = new LengthAwarePaginator([], 0, \App\Support\PageSize::resolve(), 1, [
                'path' => request()->url(),
                'query' => request()->query(),
            ]);
            $totalAmount = 0;
            $activeBranch = $this->getActiveBranchContext();
            $methodOptions = collect();
            $statusOptions = collect();

            return view('Reports.Reports.payment-report', compact('payments', 'totalAmount', 'activeBranch', 'methodOptions', 'statusOptions'));
        }

        $query = Payment::withoutGlobalScope('tenant')->with($this->paymentReportRelations());
        $activeBranch = $this->getActiveBranchContext();

        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }
        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }

        if ($request->filled('method')) {
            $query->where('method', $request->method);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $this->scopePaymentsForActor($query);
        $this->applyPaymentBranchFilter($query, 'payments');

        $methodOptions = (clone $query)
            ->select('method')
            ->whereNotNull('method')
            ->distinct()
            ->orderBy('method')
            ->pluck('method');
        $statusOptions = (clone $query)
            ->select('status')
            ->whereNotNull('status')
            ->distinct()
            ->orderBy('status')
            ->pluck('status');

        $totalAmount = (clone $query)->sum('amount');

        // Increased to 25 for better report viewing, preserved filters
        $payments = $query->orderBy('created_at', 'asc')->paginate(\App\Support\PageSize::resolve())->withQueryString();
        $payments->getCollection()->transform(function ($payment) {
            $payment->resolved_status = $this->resolvePaymentStatus($payment);
            $payment->resolved_channel = $this->resolvePaymentChannel($payment);

            return $payment;
        });

        return view('Reports.Reports.payment-report', compact('payments', 'totalAmount', 'activeBranch', 'methodOptions', 'statusOptions'));
    }

    public function process_report_data(Request $request)
    {
        return $this->process_report($this->scopedTable('payments'), $request, 'created_at', ['reference_no', 'payment_method']);
    }

    public function paymentSummary(Request $request)
    {
        $activeBranch = $this->getActiveBranchContext();
        if (! Schema::hasTable('payments')) {
            $payments = new LengthAwarePaginator([], 0, \App\Support\PageSize::resolve(), 1, [
                'path' => request()->url(),
                'query' => request()->query(),
            ]);
            $totalRevenue = 0;
            $summary = [
                'total_transactions' => 0,
                'completed_count' => 0,
                'pending_count' => 0,
                'partial_count' => 0,
                'failed_count' => 0,
                'completed_amount' => 0,
                'pending_amount' => 0,
                'partial_amount' => 0,
                'average_payment' => 0,
                'largest_payment' => 0,
                'top_method' => 'N/A',
                'top_channel' => 'N/A',
            ];
            $methodOptions = collect();
            $statusOptions = collect(['Completed', 'Pending', 'Partial', 'Failed', 'Cancelled']);

            return view('Reports.payment-summary', compact('payments', 'totalRevenue', 'summary', 'methodOptions', 'statusOptions', 'activeBranch'));
        }

        $paymentColumns = $this->paymentReportColumns();
        $baseQuery = Payment::withoutGlobalScope('tenant')->with($this->paymentReportRelations());
        $this->scopePaymentsForActor($baseQuery);

        $query = clone $baseQuery;
        $this->applyPaymentBranchFilter($query, 'payments');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search, $paymentColumns) {
                $hasPaymentSearch = false;

                foreach (['payment_id', 'reference', 'note', 'method', 'status'] as $column) {
                    if (! empty($paymentColumns[$column])) {
                        if (! $hasPaymentSearch) {
                            $q->where($column, 'like', "%$search%");
                            $hasPaymentSearch = true;
                        } else {
                            $q->orWhere($column, 'like', "%$search%");
                        }
                    }
                }

                if (Schema::hasTable('sales')) {
                    if ($hasPaymentSearch) {
                        $q->orWhereHas('sale', function ($saleQuery) use ($search) {
                            if (Schema::hasColumn('sales', 'invoice_no')) {
                                $saleQuery->where('invoice_no', 'like', "%$search%");
                            }
                            if (Schema::hasColumn('sales', 'order_number')) {
                                $saleQuery->orWhere('order_number', 'like', "%$search%");
                            }
                            if (Schema::hasColumn('sales', 'customer_name')) {
                                $saleQuery->orWhere('customer_name', 'like', "%$search%");
                            }
                        });
                    } else {
                        $q->whereHas('sale', function ($saleQuery) use ($search) {
                            if (Schema::hasColumn('sales', 'invoice_no')) {
                                $saleQuery->where('invoice_no', 'like', "%$search%");
                            }
                            if (Schema::hasColumn('sales', 'order_number')) {
                                $saleQuery->orWhere('order_number', 'like', "%$search%");
                            }
                            if (Schema::hasColumn('sales', 'customer_name')) {
                                $saleQuery->orWhere('customer_name', 'like', "%$search%");
                            }
                        });
                    }
                }
            });
        }

        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->to);
        }
        if ($request->filled('method') && ! empty($paymentColumns['method'])) {
            $query->where('method', $request->method);
        }
        if ($request->filled('status')) {
            $status = strtolower(trim((string) $request->status));
            $query->where(function ($q) use ($status) {
                $hasStatusClause = false;

                if (Schema::hasColumn('payments', 'status')) {
                    $q->whereRaw("LOWER(COALESCE(status, '')) = ?", [$status]);
                    $hasStatusClause = true;
                }

                if (Schema::hasTable('sales') && Schema::hasColumn('sales', 'payment_status')) {
                    if ($hasStatusClause) {
                        $q->orWhereHas('sale', function ($saleQuery) use ($status) {
                            $saleQuery->whereRaw("LOWER(COALESCE(payment_status, '')) = ?", [$status]);
                        });
                    } else {
                        $q->whereHas('sale', function ($saleQuery) use ($status) {
                            $saleQuery->whereRaw("LOWER(COALESCE(payment_status, '')) = ?", [$status]);
                        });
                    }
                }
            });
        }

        $filteredPayments = (clone $query)->orderBy('created_at', 'desc')->get();
        $filteredPayments->transform(function ($payment) {
            $payment->resolved_status = $this->resolvePaymentStatus($payment);
            $payment->resolved_channel = $this->resolvePaymentChannel($payment);

            return $payment;
        });

        $collectedPayments = $filteredPayments->whereIn('resolved_status', ['Completed', 'Partial']);
        $walletApplications = $collectedPayments->filter(fn ($payment) => ($payment->source ?? null) === 'customer_wallet_application');
        $walletDeposits = $collectedPayments->filter(fn ($payment) => ($payment->source ?? null) === 'customer_wallet_deposit');
        $walletRefunds = $collectedPayments->filter(fn ($payment) => ($payment->source ?? null) === 'customer_wallet_refund');
        $actualReceipts = $collectedPayments->reject(fn ($payment) => in_array(
            ($payment->source ?? null), ['customer_wallet_application', 'customer_wallet_refund'], true
        ));
        $totalRevenue = round((float) $actualReceipts->sum('amount') - (float) $walletRefunds->sum('amount'), 2);
        $summary = [
            'total_transactions' => $filteredPayments->count(),
            'completed_count' => $filteredPayments->where('resolved_status', 'Completed')->count(),
            'pending_count' => $filteredPayments->where('resolved_status', 'Pending')->count(),
            'partial_count' => $filteredPayments->where('resolved_status', 'Partial')->count(),
            'failed_count' => $filteredPayments->whereIn('resolved_status', ['Failed', 'Cancelled'])->count(),
            'completed_amount' => (float) $filteredPayments->where('resolved_status', 'Completed')
                ->reject(fn ($payment) => in_array(($payment->source ?? null), ['customer_wallet_application', 'customer_wallet_refund'], true))->sum('amount'),
            'pending_amount' => (float) $filteredPayments->where('resolved_status', 'Pending')->sum('amount'),
            'partial_amount' => (float) $filteredPayments->where('resolved_status', 'Partial')->sum('amount'),
            'average_payment' => $collectedPayments->count() > 0 ? ((float) $collectedPayments->sum('amount') / $collectedPayments->count()) : 0,
            'largest_payment' => (float) ($collectedPayments->max('amount') ?? 0),
            'wallet_deposits' => (float) $walletDeposits->sum('amount'),
            'wallet_utilisation' => (float) $walletApplications->sum('amount'),
            'wallet_refunds' => (float) $walletRefunds->sum('amount'),
            'top_method' => (string) ($filteredPayments->groupBy(fn ($payment) => $payment->method ?: 'Unknown')->sortByDesc->count()->keys()->first() ?? 'N/A'),
            'top_channel' => (string) ($filteredPayments->groupBy(fn ($payment) => $payment->resolved_channel ?: 'Not specified')->sortByDesc->count()->keys()->first() ?? 'N/A'),
        ];

        $methodOptions = ! empty($paymentColumns['method'])
            ? (clone $baseQuery)
                ->get()
                ->pluck('method')
                ->filter()
                ->unique()
                ->sort()
                ->values()
            : collect();

        $statusOptions = collect(['Completed', 'Pending', 'Partial', 'Failed', 'Cancelled']);

        $payments = $query->orderBy('created_at', 'desc')->paginate(\App\Support\PageSize::resolve())->withQueryString();
        $payments->getCollection()->transform(function ($payment) {
            $payment->resolved_status = $this->resolvePaymentStatus($payment);
            $payment->resolved_channel = $this->resolvePaymentChannel($payment);

            return $payment;
        });

        return view('Reports.payment-summary', compact('payments', 'totalRevenue', 'summary', 'methodOptions', 'statusOptions', 'activeBranch'));
    }

    public function show($id)
    {
        $paymentQuery = \App\Models\Payment::with($this->paymentReportRelations())->whereKey($id);
        $this->scopePaymentsForActor($paymentQuery);
        $this->applyPaymentBranchFilter($paymentQuery, 'payments');
        $payment = $paymentQuery->firstOrFail();
        $payment->resolved_status = $this->resolvePaymentStatus($payment);
        $payment->resolved_channel = $this->resolvePaymentChannel($payment);

        return response()->json($payment);
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'method' => 'required',
            'amount' => 'required|numeric',
            'status' => 'required',
            'reference' => 'nullable|string|max:255',
        ]);

        $paymentQuery = \App\Models\Payment::query()->whereKey($id);
        $this->scopePaymentsForActor($paymentQuery);
        $this->applyPaymentBranchFilter($paymentQuery, 'payments');
        $payment = $paymentQuery->firstOrFail();
        $payment->update([
            'method' => $request->method,
            'amount' => $request->amount,
            'status' => $request->status,
            'reference' => $request->reference,
            'note' => $request->reference,
        ]);

        return response()->json(['success' => true, 'message' => 'Payment updated!']);
    }

    private function resolvePaymentStatus(Payment $payment): string
    {
        $raw = strtolower(trim((string) ($payment->status ?? '')));
        $sale = $payment->sale;

        if (in_array($raw, ['completed', 'paid', 'success', 'successful'], true)) {
            return 'Completed';
        }
        if (in_array($raw, ['pending', 'deposit'], true)) {
            return 'Pending';
        }
        if (in_array($raw, ['partial', 'partially paid'], true)) {
            return 'Partial';
        }
        if (in_array($raw, ['cancelled', 'canceled'], true)) {
            return 'Cancelled';
        }
        if (in_array($raw, ['failed', 'error'], true)) {
            return 'Failed';
        }

        if ($sale) {
            $salePaymentStatus = strtolower(trim((string) ($sale->payment_status ?? '')));
            $saleBalance = (float) ($sale->balance ?? 0);
            $saleTotal = (float) ($sale->total ?? 0);
            $salePaid = (float) ($sale->paid ?? ($sale->amount_paid ?? 0));

            if (in_array($salePaymentStatus, ['paid', 'completed', 'success', 'successful'], true) || $saleBalance <= 0 || ($saleTotal > 0 && $salePaid >= $saleTotal)) {
                return 'Completed';
            }

            if (in_array($salePaymentStatus, ['partial', 'partially paid'], true) || ($salePaid > 0 && $saleBalance > 0)) {
                return 'Partial';
            }
        }

        return 'Pending';
    }

    private function resolvePaymentChannel(Payment $payment): string
    {
        if (! empty(optional($payment->account)->name)) {
            return (string) optional($payment->account)->name;
        }

        $details = optional($payment->sale)->payment_details;
        if (is_string($details)) {
            $decoded = json_decode($details, true);
            $details = is_array($decoded) ? $decoded : [];
        }

        if (is_array($details)) {
            $directChannel = trim((string) ($details['payment_account_name'] ?? ''));
            if ($directChannel !== '') {
                return $directChannel;
            }

            $splitParts = [];
            $cardChannel = trim((string) ($details['card_account_name'] ?? ''));
            $transferChannel = trim((string) ($details['transfer_account_name'] ?? ''));

            if ($cardChannel !== '') {
                $splitParts[] = 'Card: '.$cardChannel;
            }
            if ($transferChannel !== '') {
                $splitParts[] = 'Transfer: '.$transferChannel;
            }

            if ($splitParts !== []) {
                return implode(' | ', $splitParts);
            }
        }

        return 'Not specified';
    }

    private function paymentReportColumns(): array
    {
        if (! Schema::hasTable('payments')) {
            return [];
        }

        return [
            'payment_id' => Schema::hasColumn('payments', 'payment_id'),
            'reference' => Schema::hasColumn('payments', 'reference'),
            'note' => Schema::hasColumn('payments', 'note'),
            'method' => Schema::hasColumn('payments', 'method'),
            'status' => Schema::hasColumn('payments', 'status'),
            'payment_account_id' => Schema::hasColumn('payments', 'payment_account_id')
                || Schema::hasColumn('payments', 'account_id'),
        ];
    }

    private function paymentReportRelations(): array
    {
        $relations = ['creator'];

        if (Schema::hasTable('sales')) {
            $relations[] = 'sale.customer';
        }

        if (
            Schema::hasTable('accounts')
            && (Schema::hasColumn('payments', 'payment_account_id') || Schema::hasColumn('payments', 'account_id'))
        ) {
            $relations[] = 'account';
        }

        return $relations;
    }

    private function scopePaymentsForActor($query): void
    {
        $user = Auth::user();
        if (! $user) {
            return;
        }

        if (
            $user->company_id
            && ! Schema::hasColumn('payments', 'company_id')
        ) {
            $query->where(function ($sub) use ($user) {
                if (Schema::hasTable('sales') && Schema::hasColumn('payments', 'sale_id') && Schema::hasColumn('sales', 'company_id')) {
                    $sub->whereHas('sale', function ($saleQuery) use ($user) {
                        $saleQuery->where('company_id', $user->company_id);
                    });
                }

                if (Schema::hasTable('users') && Schema::hasColumn('payments', 'created_by') && Schema::hasColumn('users', 'company_id')) {
                    $sub->orWhereHas('creator', function ($creatorQuery) use ($user) {
                        $creatorQuery->where('company_id', $user->company_id);
                    });
                }
            });

            return;
        }

        $this->applyTenantScope($query, 'payments');
    }

    public function accountsReceivable(Request $request)
    {
        if (! Schema::hasTable('sales') || ! Schema::hasColumn('sales', 'customer_id')) {
            return view('Reports.Reports.accounts-receivable', [
                'receivables' => collect(),
                'totalDue' => 0,
                'activeBranch' => $this->getActiveBranchContext(),
                'filters' => [
                    'start_date' => $request->input('start_date'),
                    'end_date' => $request->input('end_date'),
                    'type' => $request->input('type', 'all'),
                ],
            ]);
        }

        $filters = $request->validate([
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
        ]);
        $from = $filters['start_date'] ?? null;
        $asOf = $filters['end_date'] ?? null;
        $salesSummary = collect();
        $invoiceQuery = $this->receivableSales($from, $asOf)
            ->whereNotNull('customer_id')
            ->where(fn ($query) => $query->whereNull('invoice_no')->orWhere('invoice_no', 'not like', 'OPENING-BAL-%'))
            ->when(!$asOf, fn ($query) => $query->where(fn ($balance) => $balance->where('balance', '>', 0)->orWhereNull('balance')));

        $invoiceQuery->chunkById(500, function ($sales) use ($salesSummary, $asOf) {
            $payments = $this->receivablePayments($sales, $asOf);
            foreach ($sales as $sale) {
                $amounts = $this->receivableInvoiceAmounts($sale, $payments->get($sale->id));
                if ($amounts['balance'] < 0.005) {
                    continue;
                }

                $row = $salesSummary->get($sale->customer_id) ?? (object) [
                    'customer_id' => $sale->customer_id, 'total_invoiced' => 0.0, 'total_paid' => 0.0,
                    'total_due' => 0.0, 'invoice_count' => 0, 'first_activity_at' => $sale->report_date,
                ];
                $row->total_invoiced += $amounts['total'];
                $row->total_paid += $amounts['paid'];
                $row->total_due += $amounts['balance'];
                $row->invoice_count++;
                $row->first_activity_at = min($row->first_activity_at, $sale->report_date);
                $salesSummary->put($sale->customer_id, $row);
            }
        });

        $openingSales = Sale::withoutGlobalScopes()->where('invoice_no', 'like', 'OPENING-BAL-%');
        $this->applyTenantScope($openingSales, 'sales');
        $this->applyReportableDocumentScope($openingSales, 'sales');
        $openingSales = $openingSales->orderBy('id')->get()->keyBy('customer_id');
        $openingPayments = $openingSales->chunk(500)->reduce(
            fn ($payments, $sales) => $payments->union($this->receivablePayments($sales, $asOf)), collect()
        );
        $customers = Customer::withoutGlobalScope('tenant')
            ->where(fn ($query) => $query->where('balance', '>', 0)
                ->orWhereIntegerInRaw('id', $salesSummary->keys()->merge($openingSales->keys())->filter()->unique()));
        $this->applyTenantScope($customers, 'customers');
        $customerMap = $customers->get()->keyBy('id');
        $branch = $this->getActiveBranchContext();
        $openingCustomers = $customerMap->filter(function ($customer) use ($asOf, $branch, $openingSales) {
            $openingSale = $openingSales->get($customer->id);
            $date = $openingSale?->order_date ?? $openingSale?->created_at ?? $customer->created_at;
            if ($asOf && $date && Carbon::parse($date)->toDateString() > $asOf) {
                return false;
            }

            $id = trim((string) ($openingSale?->branch_id ?? $customer->branch_id));
            $name = trim((string) ($openingSale?->branch_name ?? $customer->branch_name));

            return $branch['scope'] === 'all' || ($id === '' && $name === '')
                || ($id !== '' ? $id === $branch['id'] : strcasecmp($name, (string) $branch['name']) === 0);
        });
        foreach ($openingSales as $customerId => $openingSale) {
            $openingCustomer = $openingCustomers->get($customerId);
            if (!$openingCustomer) {
                $openingSales->forget($customerId);
                continue;
            }

            $payments = $openingPayments->get($openingSale->id);
            $openingSale->opening_original_amount = max(
                (float) $openingSale->total,
                (float) ($openingSale->amount_paid ?? $openingSale->paid) + (float) $openingSale->balance,
                (float) $openingCustomer->balance + (float) ($payments->total_paid ?? 0)
            );
            $openingSale->balance = max(0, round($openingSale->opening_original_amount - (float) ($payments->paid_as_of ?? 0), 2));
        }

        $receivableMap = [];
        foreach ($salesSummary as $row) {
            $customer = $customerMap->get($row->customer_id);
            $openingSale = $openingSales->get($row->customer_id);
            $openingDue = (float) ($openingSale->balance ?? $openingCustomers->get($row->customer_id)?->balance ?? 0);
            $openingOriginal = (float) ($openingSale->opening_original_amount ?? $openingDue);
            $actualPaid = (float) $row->total_paid;
            $totalDue = (float) $row->total_due;

            // Skip customers fully settled (balance+opening both zero)
            if ($totalDue < 0.01 && $openingDue < 0.01) {
                continue;
            }

            $receivableMap[$row->customer_id] = [
                'customer_id' => $row->customer_id,
                'customer_name' => optional($customer)->customer_name ?? optional($customer)->name ?? 'Walk-in Customer',
                'email' => optional($customer)->email,
                'phone' => optional($customer)->phone,
                'total_invoiced' => (float) $row->total_invoiced,
                'total_paid' => $actualPaid,
                'total_due' => $totalDue,
                'invoice_count' => (int) $row->invoice_count,
                'opening_balance' => $openingOriginal,
                'opening_due' => $openingDue,
                'sort_at' => $row->first_activity_at ?: optional($customer)->created_at,
                'sort_id' => (int) (optional($customer)->id ?? $row->customer_id ?? 0),
            ];
        }

        foreach ($openingCustomers as $customer) {
            if (! isset($receivableMap[$customer->id])) {
                $openingSaleForThis = $openingSales->get($customer->id);
                $openingDue = $openingSaleForThis
                    ? (float) ($openingSaleForThis->balance ?? 0)
                    : (float) ($customer->balance ?? 0);
                $openingOriginal = $openingSaleForThis
                    ? (float) ($openingSaleForThis->opening_original_amount ?? 0)
                    : $openingDue;
                if ($openingDue < 0.005) {
                    continue;
                }
                $receivableMap[$customer->id] = [
                    'customer_id' => $customer->id,
                    'customer_name' => $customer->customer_name ?? $customer->name ?? 'Walk-in Customer',
                    'email' => $customer->email,
                    'phone' => $customer->phone,
                    'total_invoiced' => 0.0,
                    'total_paid' => 0.0,
                    'total_due' => 0.0,
                    'invoice_count' => 0,
                    'opening_balance' => $openingOriginal,
                    'opening_due' => $openingDue,
                    'sort_at' => $customer->created_at,
                    'sort_id' => (int) $customer->id,
                ];
            }
        }

        $receivables = collect(array_values($receivableMap))
            ->sortBy(function ($row) {
                $sortAt = $row['sort_at'] ?? null;
                $sortId = (int) ($row['sort_id'] ?? 0);

                return ($sortAt ? Carbon::parse($sortAt)->format('Y-m-d H:i:s.u') : '9999-12-31 23:59:59.999999')
                    .'|'
                    .str_pad((string) $sortId, 12, '0', STR_PAD_LEFT)
                    .'|'
                    .($row['customer_name'] ?? '');
            })
            ->map(fn ($row) => (object) $row)
            ->values();

        $typeFilter = strtolower(trim((string) $request->input('type', 'all')));
        if ($typeFilter === 'invoices') {
            $receivables = $receivables->filter(fn ($row) => $row->invoice_count > 0)->values();
        } elseif ($typeFilter === 'opening') {
            $receivables = $receivables->filter(fn ($row) => $row->invoice_count === 0)->values();
        }

        $customerSearch = trim((string) $request->input('customer_name', ''));
        if ($customerSearch !== '') {
            $receivables = $receivables->filter(
                fn ($row) => str_contains(strtolower($row->customer_name ?? ''), strtolower($customerSearch))
            )->values();
        }

        $totalDue = (float) $receivables->sum('total_due') + (float) $receivables->sum('opening_due');

        return view('Reports.Reports.accounts-receivable', [
            'receivables' => $receivables,
            'totalDue' => $totalDue,
            'activeBranch' => $this->getActiveBranchContext(),
            'filters' => [
                'start_date' => $request->input('start_date'),
                'end_date' => $request->input('end_date'),
                'type' => $typeFilter ?: 'all',
                'customer_name' => $customerSearch,
            ],
        ]);
    }

    public function customerStatement(Request $request, $id)
    {
        // Resolve the customer by tenant only so branch switching can update
        // the statement scope without 404ing on the base customer record.
        $customer = Customer::withoutGlobalScope('tenant')
            ->newQuery()
            ->tap(fn ($query) => $this->applyTenantScope($query, 'customers'))
            ->findOrFail($id);

        $salesQuery = Sale::query()
            ->withoutGlobalScope('company_id')
            ->where('customer_id', $customer->id);
        $this->applyTenantScope($salesQuery, 'sales');

        $sales = $salesQuery->orderBy('created_at')->orderBy('id')->get();
        $salesIds = $sales->pluck('id')->all();
        $openingSale = $sales->first(function ($sale) {
            return str_starts_with((string) ($sale->invoice_no ?? ''), 'OPENING-BAL-');
        });
        $regularSales = $sales->reject(function ($sale) {
            return str_starts_with((string) ($sale->invoice_no ?? ''), 'OPENING-BAL-');
        })->values();

        $payments = collect();
        if (Schema::hasTable('payments')) {
            $paymentQuery = Payment::query()->withoutGlobalScope('tenant')->where(function ($query) use ($customer, $salesIds) {
                $query->where('customer_id', $customer->id);
                if (! empty($salesIds)) {
                    $query->orWhereIn('sale_id', $salesIds);
                }
            });
            $this->applyTenantScope($paymentQuery, 'payments');
            $payments = $paymentQuery->orderBy('created_at')->get();
        }

        $ignoredStatuses = $this->ignoredAppliedPaymentStatuses();
        $payments = $payments->filter(function ($payment) use ($ignoredStatuses) {
            $status = strtolower(trim((string) ($payment->status ?? '')));

            return ! in_array($status, $ignoredStatuses, true);
        })->unique(function ($payment) {
            $reference = trim((string) ($payment->reference ?? ''));
            if ($reference === '') {
                return 'payment:' . $payment->id;
            }

            $date = $payment->created_at
                ? Carbon::parse($payment->created_at)->format('Y-m-d')
                : 'undated';
            return implode('|', [
                'receipt:' . $reference,
                $date,
                (string) ($payment->customer_id ?? ''),
                (string) ($payment->sale_id ?? 'wallet'),
                number_format((float) ($payment->amount ?? 0), 2, '.', ''),
                strtolower(trim((string) ($payment->method ?? ''))),
                strtolower(trim((string) ($payment->status ?? ''))),
                (string) ($payment->created_by ?? ''),
            ]);
        })->values();

        // The wallet subledger is the source of truth for posted advance
        // movements. Keep it alongside receivables; an advance is a liability,
        // not an automatic reduction of a customer's invoice debt.
        $walletTransactions = collect();
        if (Schema::hasTable('customer_wallet_transactions')) {
            $walletQuery = DB::table('customer_wallet_transactions')
                ->where('customer_id', $customer->id)
                ->whereRaw("LOWER(COALESCE(status, '')) = 'posted'");
            if (Schema::hasColumn('customer_wallet_transactions', 'company_id') && $customer->company_id) {
                $walletQuery->where('company_id', $customer->company_id);
            }
            $walletTransactions = $walletQuery->orderBy('transaction_date')->orderBy('id')->get();
        }

        $openingPayments = $openingSale
            ? $payments->where('sale_id', $openingSale->id)->values()
            : collect();
        $openingPaid = (float) $openingPayments->sum('amount');
        $openingOriginal = $openingSale
            ? max(
                (float) ($openingSale->total ?? 0),
                (float) ($openingSale->paid ?? $openingSale->amount_paid ?? 0) + (float) ($openingSale->balance ?? 0),
                (float) ($customer->balance ?? 0) + $openingPaid
            )
            : max(0, (float) ($customer->balance ?? 0) + $openingPaid);
        $openingBusinessDate = $customer->opening_balance_date
            ?: (optional($openingSale)->order_date ?: optional($openingSale)->created_at ?: $customer->created_at ?: now());
        $openingSortAt = Carbon::parse($openingBusinessDate)->startOfDay();

        $entries = collect();
        if ($openingOriginal > 0) {
            // Opening balance is the first ledger event even when an imported
            // payment has an earlier or malformed timestamp.
            $openingEventAt = $openingSortAt->copy();

            $entries->push([
                'date' => $customer->opening_balance_date
                    ?: (optional($openingSale)->order_date ?: (optional($openingSale)->created_at ?: ($customer->created_at ? $customer->created_at->copy()->startOfDay()->subSecond() : now()->copy()->startOfDay()->subSecond()))),
                'sort_at' => $openingEventAt,
                'sort_id' => 0,
                'sort_type' => 0,
                'visible' => true,
                'reference' => 'OPENING',
                'type' => 'Opening Balance',
                'description' => 'Opening balance on customer account',
                'debit' => $openingOriginal,
                'credit' => 0.0,
                'advance_in' => 0.0,
                'advance_out' => 0.0,
            ]);
        }

        $openingPayments
            ->values()
            ->each(function ($payment) use (&$entries, $openingSale) {
                $paymentEventAt = $payment->created_at ?: now();

                $entries->push([
                    'date' => $payment->created_at,
                    'sort_at' => $paymentEventAt,
                    'sort_id' => (int) ($payment->id ?? 0),
                    'sort_type' => 2,
                    'visible' => true,
                    'reference' => $payment->payment_id ?: ('PAY-'.$payment->id),
                    'type' => 'Payment',
                    'description' => $payment->note
                        ?: (($openingSale && (int) $payment->sale_id === (int) $openingSale->id)
                            ? 'Opening balance payment received'
                            : 'Payment received'),
                    'debit' => 0.0,
                    'credit' => (float) ($payment->amount ?? 0),
                    'advance_in' => 0.0,
                    'advance_out' => 0.0,
                    'payment_id' => (int) $payment->id,
                    'sale_id' => (int) $openingSale->id,
                ]);
            });

        foreach ($regularSales as $sale) {
            $salePayments = $payments->where('sale_id', $sale->id)->values();
            $sale->setRelation('payments', $salePayments);
            $financials = $this->normalizeInvoiceFinancials($sale);
            $saleEventAt = $this->statementEntryTime(
                $sale->created_at,
                $sale->order_date
            ) ?: now();

            $entries->push([
                'date' => $sale->created_at ?: $sale->order_date,
                'sort_at' => $saleEventAt,
                'sort_id' => (int) ($sale->id ?? 0),
                'sort_type' => 1,
                'visible' => true,
                'reference' => $sale->invoice_no ?: ('SALE-'.$sale->id),
                'type' => 'Invoice',
                'description' => 'Invoice issued',
                'debit' => (float) ($financials['total'] ?? 0),
                'credit' => 0.0,
                'advance_in' => 0.0,
                'advance_out' => 0.0,
                'sale_id' => (int) $sale->id,
            ]);

            $salePayments
                ->values()
                ->each(function ($payment) use (&$entries, $sale) {
                    $paymentEventAt = $payment->created_at ?: now();

                    $entries->push([
                        'date' => $payment->created_at,
                        'sort_at' => $paymentEventAt,
                        'sort_id' => (int) ($payment->id ?? 0),
                        'sort_type' => 2,
                        'visible' => true,
                        'reference' => $payment->payment_id ?: ('PAY-'.$payment->id),
                        'type' => 'Payment',
                        'description' => $payment->note ?: 'Customer payment received.',
                        'debit' => 0.0,
                        'credit' => (float) ($payment->amount ?? 0),
                        'advance_in' => 0.0,
                        'advance_out' => 0.0,
                        'payment_id' => (int) $payment->id,
                        'sale_id' => (int) $sale->id,
                    ]);
                });

            $storedSalePaid = max(
                (float) ($sale->paid ?? 0),
                (float) ($sale->amount_paid ?? 0)
            );
            $untrackedPaid = max(0, round($storedSalePaid - (float) $salePayments->sum('amount'), 2));
            if ($untrackedPaid > 0) {
                $entries->push([
                    'date' => $sale->created_at ?: $sale->order_date,
                    'sort_at' => $this->statementSyntheticEntryTime($sale),
                    'sort_id' => (int) ($sale->id ?? 0),
                    'sort_type' => 2,
                    'visible' => true,
                    'reference' => ($sale->invoice_no ?: ('SALE-'.$sale->id)).'-APPLIED',
                    'type' => 'Payment',
                    'description' => 'Applied payment recorded on invoice',
                    'debit' => 0.0,
                    'credit' => $untrackedPaid,
                    'advance_in' => 0.0,
                    'advance_out' => 0.0,
                    'sale_id' => (int) $sale->id,
                ]);
            }

        }

        // Payments that are not tied to an invoice still belong on the
        // customer statement (for example, an overpayment credited to wallet).
        $linkedPaymentIds = $payments
            ->whereIn('sale_id', $salesIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $payments
            ->where('customer_id', $customer->id)
            ->reject(fn ($payment) => in_array((int) $payment->id, $linkedPaymentIds, true))
            ->each(function ($payment) use (&$entries) {
                $paymentEventAt = $payment->created_at ?: now();
                $isWalletCredit = ($payment->source ?? null) === 'customer_wallet_deposit';
                $isWalletRefund = ($payment->source ?? null) === 'customer_wallet_refund';
                $isWalletOnly = $isWalletCredit || $isWalletRefund;
                $amount = (float) ($payment->wallet_amount ?? $payment->amount ?? 0);

                $entries->push([
                    'date' => $payment->created_at,
                    'sort_at' => $paymentEventAt,
                    'sort_id' => (int) ($payment->id ?? 0),
                    'sort_type' => 2,
                    'visible' => true,
                    'reference' => $payment->payment_id ?: ('PAY-'.$payment->id),
                    'type' => $isWalletCredit ? 'Wallet Deposit' : ($isWalletRefund ? 'Wallet Refund' : 'Payment'),
                    'description' => $payment->note ?: ($isWalletCredit
                        ? 'Customer advance credited to wallet'
                        : ($isWalletRefund ? 'Customer wallet refund' : 'Customer payment received')),
                    'debit' => 0.0,
                    'credit' => !$isWalletOnly ? (float) ($payment->amount ?? 0) : 0.0,
                    'affects_receivable' => !$isWalletOnly,
                    'advance_in' => $isWalletCredit ? $amount : 0.0,
                    'advance_out' => $isWalletRefund ? $amount : 0.0,
                    'payment_id' => (int) $payment->id,
                ]);
            });

        // Attach the posted wallet movement to the matching customer payment
        // or invoice settlement. Unlinked movements (such as return credits)
        // become their own rows so no wallet activity disappears from view.
        foreach ($walletTransactions as $walletTransaction) {
            $sourceType = ltrim((string) ($walletTransaction->source_type ?? ''), '\\');
            $sourceId = (int) ($walletTransaction->source_id ?? 0);
            $direction = strtolower((string) ($walletTransaction->direction ?? ''));
            $amount = (float) ($walletTransaction->amount ?? 0);
            if ($amount <= 0) continue;

            $entryIndex = $entries->search(function ($entry) use ($sourceType, $sourceId) {
                if ($sourceId <= 0) return false;
                if ($sourceType === Payment::class && (int) ($entry['payment_id'] ?? 0) === $sourceId) return true;
                return $sourceType === Sale::class && (int) ($entry['sale_id'] ?? 0) === $sourceId
                    && in_array($entry['type'] ?? '', ['Payment', 'Opening Balance'], true);
            });

            if ($entryIndex !== false) {
                $entry = $entries->get($entryIndex);
                $alreadyHasWalletTransactions = !empty($entry['wallet_transaction_ids']);
                if (!$alreadyHasWalletTransactions) {
                    // Replace any legacy payment-derived estimate with the
                    // exact posted subledger amount for this event.
                    $entry['advance_in'] = 0.0;
                    $entry['advance_out'] = 0.0;
                    $entry['wallet_transaction_ids'] = [];
                }
                $entry['advance_in'] += $direction === 'credit' ? $amount : 0.0;
                $entry['advance_out'] += $direction === 'debit' ? $amount : 0.0;
                $entry['wallet_transaction_ids'][] = (int) $walletTransaction->id;
                $entries->put($entryIndex, $entry);
                continue;
            }

            $entries->push([
                'date' => $walletTransaction->transaction_date,
                'sort_at' => $walletTransaction->transaction_date,
                'sort_id' => (int) $walletTransaction->id,
                'sort_type' => 2,
                'visible' => true,
                'reference' => $walletTransaction->transaction_reference ?: ('WALLET-'.$walletTransaction->id),
                'type' => $direction === 'credit' ? 'Advance Credit' : 'Wallet Refund',
                'description' => $walletTransaction->description ?: $walletTransaction->transaction_type,
                'debit' => 0.0,
                'credit' => 0.0,
                'advance_in' => $direction === 'credit' ? $amount : 0.0,
                'advance_out' => $direction === 'debit' ? $amount : 0.0,
                'affects_receivable' => false,
                'wallet_transaction_ids' => [(int) $walletTransaction->id],
            ]);
        }

        $entries = $entries
            ->sortBy(function ($entry) {
                $sortAt = $entry['sort_at'] ?? $entry['date'];
                $sortType = $entry['sort_type'] ?? 1; // 0=opening, 1=invoice, 2=payment
                $sortId = (int) ($entry['sort_id'] ?? 0);

                // Primary: chronological date; Secondary: type (invoice before payment same day);
                // Tertiary: ID; Quaternary: reference
                return Carbon::parse($sortAt)->format('Y-m-d H:i:s.u')
                    .'|'
                    .$sortType
                    .'|'
                    .str_pad((string) $sortId, 12, '0', STR_PAD_LEFT)
                    .'|'
                    .$entry['reference'];
            })
            ->values();

        $runningBalance = 0.0;
        $advanceBalance = 0.0;
        $entries = $entries->map(function ($entry) use (&$runningBalance, &$advanceBalance) {
            if ($entry['affects_receivable'] ?? true) {
                $runningBalance += (float) $entry['debit'] - (float) $entry['credit'];
            }
            $advanceBalance += (float) ($entry['advance_in'] ?? 0) - (float) ($entry['advance_out'] ?? 0);
            $entry['balance'] = $runningBalance;
            $entry['advance_balance'] = $advanceBalance;
            $entry['entry_at'] = $entry['sort_at'] ?? $entry['date'];
            unset($entry['sort_at'], $entry['sort_rank'], $entry['sort_sequence'], $entry['sort_id'], $entry['payment_id'], $entry['sale_id'], $entry['wallet_transaction_ids']);

            return $entry;
        });
        $totalInvoiced = (float) $entries->sum(fn ($entry) => in_array($entry['type'], ['Opening Balance', 'Invoice'], true) ? (float) ($entry['debit'] ?? 0) : 0.0);
        $totalPaid = (float) $entries->sum(fn ($entry) => $entry['type'] === 'Payment' ? (float) ($entry['credit'] ?? 0) : 0.0);
        $balanceDue = (float) round($runningBalance, 2);
        $advanceBalanceDue = (float) round($advanceBalance, 2);

        // Filters affect the displayed rows only. Keep the lifetime totals and
        // each row's running balance based on the complete customer ledger.
        $typeFilter = strtolower(trim((string) $request->input('type', 'all')));
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        if ($typeFilter !== '' && $typeFilter !== 'all') {
            $entries = $entries->filter(fn ($entry) => strtolower((string) $entry['type']) === $typeFilter)->values();
        }
        if ($startDate || $endDate) {
            $entries = $entries->filter(function ($entry) use ($startDate, $endDate) {
                $entryDate = \Carbon\Carbon::parse($entry['entry_at'] ?? $entry['date']);
                if ($startDate && $entryDate->lt(\Carbon\Carbon::parse($startDate)->startOfDay())) return false;
                if ($endDate && $entryDate->gt(\Carbon\Carbon::parse($endDate)->endOfDay())) return false;
                return true;
            })->values();
        }

        return view('Reports.Reports.customer-statement', [
            'customer' => $customer,
            'entries' => $entries,
            'totalInvoiced' => $totalInvoiced,
            'totalPaid' => $totalPaid,
            'balanceDue' => $balanceDue,
            'advanceBalanceDue' => $advanceBalanceDue,
            'activeBranch' => $this->getActiveBranchContext(),
            'filters' => [
                'type' => $typeFilter ?: 'all',
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
        ]);
    }

    private function statementEntryTime(mixed $createdAt, mixed $businessDate = null, bool $preferEarlierBusinessDate = false): ?Carbon
    {
        $created = $createdAt ? Carbon::parse($createdAt) : null;
        $business = $businessDate ? Carbon::parse($businessDate)->startOfDay() : null;

        if ($created && $business && $preferEarlierBusinessDate) {
            return $business->lt($created) ? $business : $created;
        }

        return $created ?: $business;
    }

    private function statementSyntheticEntryTime(Sale $sale): Carbon
    {
        $created = $sale->created_at ? Carbon::parse($sale->created_at) : null;
        $updated = $sale->updated_at ? Carbon::parse($sale->updated_at) : null;
        $business = $sale->order_date ? Carbon::parse($sale->order_date)->startOfDay() : null;

        if ($updated && $created && $updated->greaterThan($created)) {
            return $updated;
        }

        return $created ?: ($updated ?: ($business ?: now()));
    }

    public function bulkUpdate(Request $request)
    {
        // 1. Validate the incoming request
        $request->validate([
            'ids' => 'required|array',
            'status' => 'required|string',
        ]);

        $ids = $request->ids;
        $status = $request->status;

        try {
            // 2. Check if the action is a permanent deletion
            if ($status === 'DELETE_ACTION') {
                $deleteQuery = \App\Models\Payment::query()->whereIn('id', $ids);
                $this->scopePaymentsForActor($deleteQuery);
                $this->applyPaymentBranchFilter($deleteQuery, 'payments');
                $deleteQuery->delete();

                return response()->json([
                    'success' => true,
                    'message' => count($ids).' records deleted permanently.',
                ]);
            }

            // 3. Otherwise, perform a standard status update
            $updateQuery = \App\Models\Payment::query()->whereIn('id', $ids);
            $this->scopePaymentsForActor($updateQuery);
            $this->applyPaymentBranchFilter($updateQuery, 'payments');
            $updateQuery->update([
                'status' => $status,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Status updated to '.$status.' for '.count($ids).' records.',
            ]);

        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'The payment update could not be completed. Please try again.',
            ], 500);
        }
    }

    public function destroy($id)
    {
        $paymentQuery = \App\Models\Payment::query()->whereKey($id);
        $this->scopePaymentsForActor($paymentQuery);
        $this->applyPaymentBranchFilter($paymentQuery, 'payments');
        $payment = $paymentQuery->firstOrFail();
        app(\App\Support\PaymentDeletion::class)->delete($payment);

        return response()->json([
            'success' => true,
            'message' => 'Payment deleted successfully.',
        ]);
    }

    /** 5. Purchase Report **/
    public function purchase_return(Request $request)
    {
        $query = $this->scopedTable('purchase_transactions')
            ->leftJoin('companies', 'purchase_transactions.company_id', '=', 'companies.id')
            ->where('purchase_transactions.transaction_type', 'purchase')
            ->select([
                'purchase_transactions.id as Id',
                'purchase_transactions.reference as Reference',
                'companies.name as CompanyName',
                'purchase_transactions.amount as Amount',
                'purchase_transactions.transaction_type as Type',
                'purchase_transactions.date as Date',
            ]);

        $purchases = $this->process_report($query, $request, 'purchase_transactions.date', ['purchase_transactions.reference', 'companies.name']);

        return $this->renderReportView('purchase-return', compact('purchases'));
    }

    public function quotation_report(Request $request)
    {
        $query = \App\Models\Quotation::with('customer');
        $this->applyTenantScope($query, 'quotations');
        $this->applyGenericBranchFilter($query, 'quotations');
        $this->applyReportableDocumentScope($query, 'quotations');

        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }
        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }

        // Get results with query string preserved for pagination
        $quotationreports = $query->latest()->paginate(\App\Support\PageSize::resolve())->withQueryString();

        return view('Reports.Reports.quotation-report', compact('quotationreports'));
    }

    /** 7. Sales Report **/
    public function sales_report(Request $request)
    {
        $request->validate([
            'search' => 'nullable|string|max:200',
            'customer' => 'nullable|string|max:120',
            'start_date' => 'nullable|date_format:Y-m-d', 'end_date' => 'nullable|date_format:Y-m-d',
            'from_date' => 'nullable|date_format:Y-m-d', 'to_date' => 'nullable|date_format:Y-m-d',
            'payment_method' => 'nullable|string|max:50',
            'source' => 'nullable|in:web,pos,other',
        ]);
        $saleDateExpression = Schema::hasColumn('sales', 'order_date')
            ? 'COALESCE(sales.order_date, sales.created_at)' : 'sales.created_at';
        $activeBranch = $this->getActiveBranchContext();
        $baseStockExpression = Schema::hasColumn('products', 'stock')
            ? 'COALESCE(products.stock, 0)'
            : (Schema::hasColumn('products', 'stock_quantity') ? 'COALESCE(products.stock_quantity, 0)' : '0');
        $saleQtyExpression = InventoryQuantity::saleStockUnitsExpression('sale_items', 'products');
        $saleRawQtyExpression = InventoryQuantity::saleItemQuantityColumn('sale_items');
        $saleLineTotalExpression = Schema::hasColumn('sale_items', 'total_price')
            ? 'COALESCE(sale_items.total_price, 0)'
            : (Schema::hasColumn('sale_items', 'subtotal')
                ? 'COALESCE(sale_items.subtotal, 0)'
                : '('.$saleRawQtyExpression.' * COALESCE(sale_items.unit_price, 0))');
        $branchId = trim((string) ($activeBranch['id'] ?? ''));
        $branchName = trim((string) ($activeBranch['name'] ?? ''));
        $hasBranchStocks = Schema::hasTable('product_branch_stocks');
        $hasBranchId = $hasBranchStocks && Schema::hasColumn('product_branch_stocks', 'branch_id');
        $hasBranchName = $hasBranchStocks && Schema::hasColumn('product_branch_stocks', 'branch_name');
        $stockExpression = ($hasBranchStocks && ($branchId !== '' || $branchName !== ''))
            ? "COALESCE(product_branch_stocks.quantity, {$baseStockExpression}, 0)"
            : $baseStockExpression;

        $query = \App\Models\Product::query()
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->when($hasBranchStocks && ($branchId !== '' || $branchName !== ''), function ($query) use ($branchId, $branchName, $hasBranchId, $hasBranchName) {
                $query->leftJoin('product_branch_stocks', function ($join) use ($branchId, $branchName, $hasBranchId, $hasBranchName) {
                    $join->on('product_branch_stocks.product_id', '=', 'products.id');

                    if ($branchId !== '' && $hasBranchId) {
                        $join->where('product_branch_stocks.branch_id', '=', $branchId);
                    } elseif ($branchName !== '' && $hasBranchName) {
                        $join->where('product_branch_stocks.branch_name', '=', $branchName);
                    }
                });
            })
            ->leftJoin('sale_items', 'products.id', '=', 'sale_items.product_id')
            ->leftJoin('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->selectRaw('
                    products.id as Id,
                    products.name as Product,
                    products.sku as SKU,
                    COALESCE(categories.name, "Uncategorized") as Category,
                    COALESCE(SUM('.$saleLineTotalExpression.'), 0) as SoldAmount,
                    COALESCE(SUM('.$saleQtyExpression.'), 0) as SoldQty,
                    '.$stockExpression.' as InstockQty,
                    MAX('.$saleDateExpression.') as DueDate
                ')
            ->groupBy('products.id', 'products.name', 'products.sku', 'categories.name', DB::raw($stockExpression));
        $this->applyTenantScope($query, 'products');
        $this->applySalesScope($query, 'sales');
        $this->applyReportableDocumentScope($query, 'sales');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($builder) use ($search) {
                $builder->where('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "%{$search}%")
                    ->orWhere('categories.name', 'like', "%{$search}%");
            });
        }

        if ($request->filled('customer')) {
            $customerSearch = '%'.mb_strtolower(trim((string) $request->input('customer'))).'%';
            $query->where(function ($customerQuery) use ($customerSearch) {
                if (Schema::hasColumn('sales', 'customer_name')) {
                    $customerQuery->whereRaw("LOWER(COALESCE(sales.customer_name, '')) LIKE ?", [$customerSearch]);
                } else {
                    $customerQuery->whereRaw('1 = 0');
                }

                if (Schema::hasColumn('sales', 'customer_id') && Schema::hasTable('customers')) {
                    $customerNameColumn = Schema::hasColumn('customers', 'customer_name')
                        ? 'customer_name'
                        : (Schema::hasColumn('customers', 'name') ? 'name' : null);
                    $customerIds = DB::table('customers')->select('id');
                    $this->applyTenantScope($customerIds, 'customers');
                    $customerIds->where(function ($customerDetails) use ($customerSearch, $customerNameColumn) {
                        if ($customerNameColumn) {
                            $customerDetails->whereRaw("LOWER({$customerNameColumn}) LIKE ?", [$customerSearch]);
                        }
                        if (Schema::hasColumn('customers', 'phone')) {
                            $customerDetails->orWhereRaw("LOWER(COALESCE(phone, '')) LIKE ?", [$customerSearch]);
                        }
                    });
                    $customerQuery->orWhereIn('sales.customer_id', $customerIds);
                }
            });
        }

        $startDate = $request->input('start_date') ?: $request->input('from_date');
        $endDate = $request->input('end_date') ?: $request->input('to_date');

        if ($startDate) {
            $query->where(function ($builder) use ($startDate, $saleDateExpression) {
                $builder->whereNull('sales.created_at')
                    ->orWhereDate(DB::raw($saleDateExpression), '>=', $startDate);
            });
        }

        if ($endDate) {
            $query->where(function ($builder) use ($endDate, $saleDateExpression) {
                $builder->whereNull('sales.created_at')
                    ->orWhereDate(DB::raw($saleDateExpression), '<=', $endDate);
            });
        }

        if ($request->filled('payment_method')) {
            SalesPaymentModeFilter::apply($query, (string) $request->input('payment_method'));
        }

        if ($request->filled('source')) {
            $source = (string) $request->input('source');
            $hasPaymentDetails = Schema::hasColumn('sales', 'payment_details');
            $hasTerminalId = Schema::hasColumn('sales', 'terminal_id');

            $query->where(function ($channelQuery) use ($source, $hasPaymentDetails, $hasTerminalId) {
                if ($source === 'web') {
                    if ($hasPaymentDetails) {
                        $channelQuery->where('sales.payment_details->source', 'web');
                        if ($hasTerminalId) {
                            $channelQuery->orWhere(function ($legacyQuery) {
                                $legacyQuery->whereNull('sales.payment_details->source')
                                    ->where('sales.terminal_id', 'WEB');
                            });
                        }
                    } elseif ($hasTerminalId) {
                        $channelQuery->where('sales.terminal_id', 'WEB');
                    }
                } elseif ($source === 'pos') {
                    if ($hasPaymentDetails) {
                        $channelQuery->where('sales.payment_details->source', 'pos');
                        if ($hasTerminalId) {
                            $channelQuery->orWhere(function ($legacyQuery) {
                                $legacyQuery->whereNull('sales.payment_details->source')
                                    ->where('sales.terminal_id', 'POS1');
                            });
                        }
                    } elseif ($hasTerminalId) {
                        $channelQuery->where('sales.terminal_id', 'POS1');
                    }
                } else {
                    if ($hasPaymentDetails) {
                        $channelQuery->where(function ($knownSourceQuery) {
                            $knownSourceQuery->whereNotNull('sales.payment_details->source')
                                ->whereNotIn('sales.payment_details->source', ['web', 'pos']);
                        });
                        $channelQuery->orWhere(function ($legacyQuery) use ($hasTerminalId) {
                            $legacyQuery->whereNull('sales.payment_details->source');
                            if ($hasTerminalId) {
                                $legacyQuery->where(function ($terminalQuery) {
                                    $terminalQuery->whereNull('sales.terminal_id')
                                        ->orWhereNotIn('sales.terminal_id', ['WEB', 'POS1']);
                                });
                            }
                        });
                    } elseif ($hasTerminalId) {
                        $channelQuery->where(function ($legacyQuery) {
                            $legacyQuery->whereNull('sales.terminal_id')
                                ->orWhereNotIn('sales.terminal_id', ['WEB', 'POS1']);
                        });
                    }
                }
            });
        }

        if ($startDate && $endDate && $startDate > $endDate) {
            throw \Illuminate\Validation\ValidationException::withMessages(['end_date' => 'The end date must be on or after the start date.']);
        }
        $reportSummary = DB::query()->fromSub(clone $query, 'filtered_sales')
            ->selectRaw('COALESCE(SUM(SoldQty), 0) as quantity, COALESCE(SUM(SoldAmount), 0) as revenue, COUNT(*) as products')
            ->first();

        $salesreports = $query
            ->orderBy('DueDate', 'asc')
            ->orderBy('products.name')->orderBy('products.id')
            ->paginate(\App\Support\PageSize::resolve())->withQueryString();

        $precedingCount = max(0, ($salesreports->currentPage() - 1) * $salesreports->perPage());
        $reportRunningTotal = $precedingCount > 0
            ? DB::query()->fromSub((clone $query)->reorder()->orderBy('DueDate')->orderBy('products.name')->orderBy('products.id')
                ->offset(0)->limit($precedingCount), 'preceding_sales')->sum('SoldAmount') : 0;

        return $this->renderReportView('sales-report', compact('salesreports', 'activeBranch', 'reportSummary', 'reportRunningTotal'));
    }

    /** 8. Sales Return Report **/
    public function sales_return_report(Request $request)
    {
        // Join products to get meaningful report data
        $query = $this->scopedTable('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->join('products', 'sale_items.product_id', '=', 'products.id')
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->where('sales.payment_status', 'returned') // Filter for returns
            ->select([
                'sales.id as Id',
                'products.name as Product',
                'products.sku as SKU',
                'products.image as Image',
                'categories.name as Category',
                'sales.total as SoldAmount',
                DB::raw(InventoryQuantity::saleStockUnitsExpression('sale_items', 'products').' as SoldQty'),
                'products.stock as InstockQty',
                'sales.created_at as DueDate',
            ]);
        $this->applyTenantScope($query, 'products');
        $this->applySalesScope($query, 'sales');
        $this->applyReportableDocumentScope($query, 'sales');

        // Use your helper function for date filtering and search
        // We add withQueryString() to keep filters alive during pagination
        $salesreturnreports = $this->process_report($query, $request, 'sales.created_at', ['products.name', 'products.sku'])
            ->withQueryString();

        // Calculate Total Refunded Amount specifically for the filtered results
        $totalRefunded = (clone $query)->sum('sales.total');

        return $this->renderReportView('sales-return-report', compact('salesreturnreports', 'totalRefunded'));
    }

    public function stockMovementReport(Request $request, ?string $format = null)
    {
        $validated = $request->validate([
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date|after_or_equal:from_date',
            'product_id' => 'nullable|integer',
            'movement_type' => 'nullable|in:all,in,out,damage,status',
            'search' => 'nullable|string|max:100',
        ]);
        $fromDate = $validated['from_date'] ?? now()->startOfMonth()->toDateString();
        $toDate = $validated['to_date'] ?? now()->toDateString();
        $productId = $validated['product_id'] ?? null;
        $movementType = $validated['movement_type'] ?? 'all';
        $search = trim((string) ($validated['search'] ?? ''));
        $activeBranch = $this->getActiveBranchContext();
        $products = DB::table('products')
            ->select('id', 'name', 'base_unit_name', 'unit_type')
            ->tap(fn ($productsQuery) => $this->applyTenantScope($productsQuery, 'products'))
            ->orderBy('name')
            ->get();

        abort_unless(Schema::hasTable('inventory_history'), 503, 'Inventory movement history is not available.');

        $query = DB::table('inventory_history')
            ->join('products', 'inventory_history.product_id', '=', 'products.id')
            ->select([
                'inventory_history.id',
                'inventory_history.created_at',
                'inventory_history.type',
                'inventory_history.reference',
                'inventory_history.remarks',
                'inventory_history.quantity',
                'inventory_history.branch_id',
                'inventory_history.branch_name',
                'products.id as product_id',
                'products.name as product_name',
                'products.sku',
                'products.base_unit_name',
                'products.unit_type',
                'products.units_per_carton',
            ]);
        $this->applyTenantScope($query, 'products');

        if (Schema::hasColumn('inventory_history', 'company_id')) {
            $companyId = (int) (session('current_tenant_id') ?? Auth::user()?->company_id ?? 0);
            if ($companyId > 0) {
                $query->where(function ($tenant) use ($companyId) {
                    $tenant->whereNull('inventory_history.company_id')
                        ->orWhere('inventory_history.company_id', $companyId);
                });
            }
        }

        $branchId = trim((string) ($activeBranch['id'] ?? ''));
        $branchName = trim((string) ($activeBranch['name'] ?? ''));
        if (($activeBranch['scope'] ?? 'branch') !== 'all' && ($branchId !== '' || $branchName !== '')) {
            $query->where(function ($branch) use ($branchId, $branchName) {
                $this->applyExactBranchScope($branch, $branchId, $branchName,
                    'inventory_history.branch_id', 'inventory_history.branch_name');
                $branch->orWhere(function ($legacy) use ($branchId, $branchName) {
                    $this->applyUnassignedBranchScope($legacy, 'inventory_history', true, true);
                    $this->applyExactBranchScope($legacy, $branchId, $branchName, 'products.branch_id', 'products.branch_name');
                });
            });
        }

        $query->whereBetween('inventory_history.created_at', [
            Carbon::parse($fromDate)->startOfDay(),
            Carbon::parse($toDate)->endOfDay(),
        ]);
        if ($productId) {
            $query->where('products.id', $productId);
        }
        if ($search !== '') {
            $query->where(function ($matches) use ($search) {
                $matches->where('products.name', 'like', '%' . $search . '%')
                    ->orWhere('products.sku', 'like', '%' . $search . '%')
                    ->orWhere('inventory_history.reference', 'like', '%' . $search . '%')
                    ->orWhere('inventory_history.remarks', 'like', '%' . $search . '%');
            });
        }

        $inTypes = ['in', 'stock in'];
        $outTypes = ['out', 'stock out'];
        $damageTypes = ['damage', 'damaged', 'waste', 'spoilage', 'write_off'];
        if ($movementType === 'in') {
            $query->whereIn(DB::raw('LOWER(inventory_history.type)'), $inTypes);
        } elseif ($movementType === 'out') {
            $query->whereIn(DB::raw('LOWER(inventory_history.type)'), $outTypes);
        } elseif ($movementType === 'damage') {
            $query->whereIn(DB::raw('LOWER(inventory_history.type)'), $damageTypes);
        } elseif ($movementType === 'status') {
            $query->whereRaw("LOWER(COALESCE(inventory_history.type, '')) = 'status'");
        }

        $summary = (clone $query)
            ->select([])
            ->selectRaw("
                COUNT(*) AS movement_count,
                COUNT(DISTINCT products.id) AS product_count,
                SUM(CASE WHEN LOWER(inventory_history.type) IN ('in', 'stock in') THEN COALESCE(inventory_history.quantity, 0) ELSE 0 END) AS total_in,
                SUM(CASE WHEN LOWER(inventory_history.type) IN ('out', 'stock out') THEN COALESCE(inventory_history.quantity, 0) ELSE 0 END) AS total_out,
                SUM(CASE WHEN LOWER(inventory_history.type) IN ('damage', 'damaged', 'waste', 'spoilage', 'write_off') THEN COALESCE(inventory_history.quantity, 0) ELSE 0 END) AS total_damaged
            ")
            ->first();

        if ($format === 'csv') {
            $exportQuery = (clone $query)->orderBy('inventory_history.created_at')->orderBy('inventory_history.id');

            return response()->streamDownload(function () use ($exportQuery) {
                $output = fopen('php://output', 'w');
                fputcsv($output, ['Date', 'Product', 'SKU', 'Branch', 'Type', 'Reference', 'Quantity', 'Unit', 'Remarks']);
                foreach ($exportQuery->cursor() as $movement) {
                    $type = strtolower((string) $movement->type);
                    $quantity = (float) $movement->quantity;
                    if (in_array($type, ['out', 'stock out', 'damage', 'damaged', 'waste', 'spoilage', 'write_off'], true)) {
                        $quantity *= -1;
                    }
                    fputcsv($output, [
                        $movement->created_at,
                        $movement->product_name,
                        $movement->sku,
                        $movement->branch_name,
                        $movement->type,
                        $movement->reference,
                        $quantity,
                        $movement->base_unit_name ?: $movement->unit_type ?: 'pcs',
                        $movement->remarks,
                    ]);
                }
                fclose($output);
            }, 'stock-movements-' . now()->format('Ymd-His') . '.csv', [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]);
        }

        $movements = $query
            ->orderByDesc('inventory_history.created_at')
            ->orderByDesc('inventory_history.id')
            ->paginate(\App\Support\PageSize::resolve())
            ->withQueryString();

        return view('Reports.Reports.stock-movements', compact(
            'movements',
            'summary',
            'fromDate',
            'toDate',
            'productId',
            'movementType',
            'search',
            'products',
            'activeBranch'
        ));
    }

    public function stock_report(Request $request)
    {
        $activeBranch = $this->getActiveBranchContext();
        $toDate = now()->toDateString();
        $productId = $request->input('product_id');
        $stockUnitView = in_array($request->input('stock_unit_view'), ['base', 'carton', 'both'], true)
            ? $request->input('stock_unit_view')
            : 'base';

        $user = Auth::user();
        $companyId = (int) (optional($user)->company_id ?? 0);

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

        $products = $this->scopedTable('products')
            ->select('id', 'name')
            ->orderBy('name')
            ->tap(fn ($q) => $applyTenantScope($q, 'products'))
            ->get();

        $stockColumn = Schema::hasColumn('products', 'stock')
            ? 'stock'
            : (Schema::hasColumn('products', 'stock_quantity') ? 'stock_quantity' : null);
        $purchasePriceColumn = Schema::hasColumn('products', 'purchase_price')
            ? 'purchase_price'
            : (Schema::hasColumn('products', 'cost_price') ? 'cost_price' : null);
        $salesPriceColumn = Schema::hasColumn('products', 'retail_price')
            ? 'retail_price'
            : (Schema::hasColumn('products', 'price') ? 'price' : null);
        $reorderColumn = Schema::hasColumn('products', 'reorder_level')
            ? 'reorder_level'
            : (Schema::hasColumn('products', 'min_stock_level') ? 'min_stock_level' : null);
        $baseUnitColumn = Schema::hasColumn('products', 'base_unit_name') ? 'base_unit_name' : null;
        $unitTypeColumn = Schema::hasColumn('products', 'unit_type') ? 'unit_type' : null;
        $unitsPerCartonColumn = Schema::hasColumn('products', 'units_per_carton') ? 'units_per_carton' : null;
        $hasBranchStocks = Schema::hasTable('product_branch_stocks');
        $hasBranchId = $hasBranchStocks && Schema::hasColumn('product_branch_stocks', 'branch_id');
        $hasBranchName = $hasBranchStocks && Schema::hasColumn('product_branch_stocks', 'branch_name');
        $branchId = (string) ($activeBranch['id'] ?? '');
        $branchName = (string) ($activeBranch['name'] ?? '');

        $purchaseExpr = $purchasePriceColumn ? "products.{$purchasePriceColumn}" : '0';
        $salesExpr = $salesPriceColumn ? "products.{$salesPriceColumn}" : $purchaseExpr;
        $reorderExpr = $reorderColumn ? "products.{$reorderColumn}" : '0';
        $stockExpr = $stockColumn ? "products.{$stockColumn}" : '0';

        $productsQuery = $this->scopedTable('products')
            ->select([
                'products.id',
                'products.name',
                'products.sku',
                DB::raw($baseUnitColumn ? "NULLIF(products.{$baseUnitColumn}, '') as base_unit_name" : "'' as base_unit_name"),
                DB::raw($unitTypeColumn ? "NULLIF(products.{$unitTypeColumn}, '') as unit_type" : "'' as unit_type"),
                DB::raw($unitsPerCartonColumn ? "COALESCE(products.{$unitsPerCartonColumn}, 0) as units_per_carton" : '0 as units_per_carton'),
                DB::raw("COALESCE({$purchaseExpr}, 0) as purchase_price"),
                DB::raw("COALESCE({$salesExpr}, 0) as sales_price"),
                DB::raw("COALESCE({$reorderExpr}, 0) as reorder_level"),
            ])
            ->tap(fn ($q) => $applyTenantScope($q, 'products'))
            ->when(! empty($productId), fn ($q) => $q->where('products.id', $productId));

        if ($hasBranchStocks && ($branchId !== '' || $branchName !== '')) {
            $productsQuery->leftJoin('product_branch_stocks', function ($join) use ($branchId, $branchName, $hasBranchId, $hasBranchName) {
                $join->on('product_branch_stocks.product_id', '=', 'products.id');

                if ($branchId !== '' && $hasBranchId) {
                    $join->where('product_branch_stocks.branch_id', '=', $branchId);
                } elseif ($branchName !== '' && $hasBranchName) {
                    $join->where('product_branch_stocks.branch_name', '=', $branchName);
                }
            });

            $productsQuery->addSelect(DB::raw("COALESCE(product_branch_stocks.quantity, {$stockExpr}, 0) as stock_on_hand"));
        } else {
            $productsQuery->addSelect(DB::raw("COALESCE({$stockExpr}, 0) as stock_on_hand"));
        }

        $stockreports = $productsQuery
            ->orderBy('products.name')
            ->get()
            ->map(function ($product) {
                $qty = max(0, (float) ($product->stock_on_hand ?? 0));
                $purchasePrice = max(0, (float) ($product->purchase_price ?? 0));
                $salesPrice = max(0, (float) ($product->sales_price ?? 0));
                $reorderLevel = max(0, (float) ($product->reorder_level ?? 0));
                $unitsPerCarton = max(0, (float) ($product->units_per_carton ?? 0));
                $cartonsOnHand = $unitsPerCarton > 0 ? floor($qty / $unitsPerCarton) : 0;
                $looseUnits = $unitsPerCarton > 0 ? fmod($qty, $unitsPerCarton) : $qty;
                $cartonEquivalent = $unitsPerCarton > 0 ? ($qty / $unitsPerCarton) : null;
                $costValue = $qty * $purchasePrice;
                $salesValue = $qty * $salesPrice;

                return [
                    'Product' => (string) ($product->name ?? 'Unnamed Product'),
                    'Sku' => (string) ($product->sku ?? ''),
                    'Unit' => trim((string) ($product->base_unit_name ?: $product->unit_type ?: 'pcs')),
                    'QtyOnHand' => $qty,
                    'UnitsPerCarton' => $unitsPerCarton,
                    'CartonsOnHand' => $cartonsOnHand,
                    'LooseUnits' => $looseUnits,
                    'CartonEquivalent' => $cartonEquivalent,
                    'PurchasePrice' => $purchasePrice,
                    'SalesPrice' => $salesPrice,
                    'CostValue' => $costValue,
                    'SalesValue' => $salesValue,
                    'ReorderLevel' => $reorderLevel,
                    'Status' => $qty <= 0
                        ? 'Out of Stock'
                        : ($reorderLevel > 0 && $qty <= $reorderLevel ? 'Low Stock' : 'In Stock'),
                ];
            });

        return view('Reports.Reports.stock-report', compact('stockreports', 'toDate', 'products', 'productId', 'activeBranch', 'stockUnitView'));
    }

    public function email_low_stock_report(Request $request)
    {
        // 1. Get the same data used in the report view
        $reports = $this->getLowStockData(); // Assuming you have a private method for this logic

        // 2. Generate PDF in memory
        $pdf = Pdf::loadView('reports.low-stock-pdf', compact('reports'));

        // 3. Send Email
        try {
            $recipient = $request->input('recipient')
                ?: optional(auth()->user())->email
                ?: Setting::mailFromAddress();

            if (! filter_var((string) $recipient, FILTER_VALIDATE_EMAIL)) {
                return response()->json(['success' => false, 'message' => 'No valid recipient email found. Please update your profile email or mail settings.'], 422);
            }

            AppMailer::sendMailable($recipient, new LowStockReportMail($pdf->output()));

            return response()->json(['success' => true, 'message' => "Report sent to {$recipient} successfully!"]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to send email: '.$e->getMessage()]);
        }
    }

    public function email_report(Request $request)
    {
        $data = $request->validate([
            'subject' => 'required|string|max:255',
            'body' => 'required|string',
            'recipient' => 'nullable|email',
            'report_html' => 'nullable|string',
        ]);

        $recipient = $data['recipient']
            ?? optional(auth()->user())->email
            ?? Setting::mailFromAddress();

        if (! filter_var((string) $recipient, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['success' => false, 'message' => 'No valid recipient email found. Please update your profile email or mail settings.'], 422);
        }

        try {
            [$attachmentContent, $attachmentName, $attachmentMime] = $this->buildReportEmailAttachment(
                $data['subject'],
                $data['body'],
                $data['report_html'] ?? null
            );

            AppMailer::sendView('emails.system-event', [
                'title' => 'Report Delivery',
                'intro' => 'Your requested report summary is ready.',
                'details' => [
                    'Report' => $data['subject'],
                    'Generated By' => optional(auth()->user())->email ?? 'System',
                    'Generated At' => now()->toDateTimeString(),
                    'Summary' => $data['body'],
                ],
            ], function ($message) use ($recipient, $data, $attachmentContent, $attachmentName, $attachmentMime) {
                $message->from(Setting::mailFromAddress(), Setting::mailFromName())
                    ->to($recipient)
                    ->subject($data['subject']);

                if ($attachmentContent !== '') {
                    $message->attachData($attachmentContent, $attachmentName, [
                        'mime' => $attachmentMime,
                    ]);
                }
            });

            return response()->json(['success' => true, 'message' => "Report emailed to {$recipient} successfully with attachment."]);
        } catch (\Throwable $e) {
            Log::error('Report email failed', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => $this->friendlyMailErrorMessage($e),
            ], 500);
        }
    }

    public function email_summary_report(Request $request)
    {
        $validated = $request->validate([
            'subject' => 'required|string|max:255',
            'body' => 'nullable|string',
            'lines' => 'nullable|array',
            'lines.*' => 'nullable|string|max:500',
            'recipient' => 'nullable|email',
        ]);

        $body = trim((string) ($validated['body'] ?? ''));

        if ($body === '') {
            $body = collect($validated['lines'] ?? [])
                ->filter(fn ($line) => filled($line))
                ->implode("\n");
        }

        $request->merge([
            'subject' => $validated['subject'],
            'body' => $body !== '' ? $body : 'Your requested report summary is ready.',
            'recipient' => $validated['recipient'] ?? null,
        ]);

        return $this->email_report($request);
    }

    private function friendlyMailErrorMessage(\Throwable $e): string
    {
        $message = $e->getMessage();

        if (Str::contains($message, [
            'Username and Password not accepted',
            'BadCredentials',
            'Failed to authenticate on SMTP server',
            'Expected response code "235" but got code "535"',
        ])) {
            return 'Email failed: SMTP login was rejected. Update the Gmail address and App Password in mail settings or .env, then try again.';
        }

        return 'Email failed: '.$message;
    }

    private function buildReportEmailAttachment(string $subject, string $body, ?string $reportHtml = null): array
    {
        $safeBaseName = Str::slug($subject !== '' ? $subject : 'report');
        if ($safeBaseName === '') {
            $safeBaseName = 'report';
        }

        $generatedAt = now();
        $generatedBy = optional(auth()->user())->email ?? 'System';

        try {
            $pdf = Pdf::loadView('emails.report-attachment', [
                'subject' => $subject,
                'body' => $body,
                'reportHtml' => $this->sanitizeReportHtml($reportHtml),
                'generatedAt' => $generatedAt,
                'generatedBy' => $generatedBy,
            ]);

            return [
                $pdf->output(),
                $safeBaseName.'-'.$generatedAt->format('Y-m-d-His').'.pdf',
                'application/pdf',
            ];
        } catch (\Throwable $e) {
            Log::warning('Report PDF attachment generation failed, falling back to text attachment', [
                'error' => $e->getMessage(),
                'subject' => $subject,
            ]);

            $textAttachment = trim(
                "Report: {$subject}\n"
                ."Generated By: {$generatedBy}\n"
                ."Generated At: {$generatedAt->toDateTimeString()}\n\n"
                .$body
            );

            return [
                $textAttachment,
                $safeBaseName.'-'.$generatedAt->format('Y-m-d-His').'.txt',
                'text/plain',
            ];
        }
    }

    private function sanitizeReportHtml(?string $html): string
    {
        if (! is_string($html) || trim($html) === '') {
            return '';
        }

        $clean = preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $html) ?? '';
        $clean = preg_replace('/<style\b[^>]*>(.*?)<\/style>/is', '', $clean) ?? $clean;
        $clean = preg_replace('/ on[a-z]+="[^"]*"/i', '', $clean) ?? $clean;
        $clean = preg_replace("/ on[a-z]+='[^']*'/i", '', $clean) ?? $clean;

        return trim($clean);
    }

    /*
        |--------------------------------------------------------------------------
        | 1. PURCHASE RETURNS (Debit Notes)
        |--------------------------------------------------------------------------
        */

    /**
     * Display the Purchase Return Report
     */
    public function purchase_return_report(Request $request)
    {
        if (! Schema::hasTable('purchase_return_items') || ! Schema::hasTable('purchase_returns')) {
            return view('Reports.Reports.purchase-return', [
                'purchasereturns' => new \Illuminate\Pagination\LengthAwarePaginator([], 0, \App\Support\PageSize::resolve()),
                'totalRefunded' => 0,
            ]);
        }

        $query = $this->scopedTable('purchase_return_items')
            ->join('purchase_returns', 'purchase_return_items.purchase_return_id', '=', 'purchase_returns.id')
            ->join('products', 'purchase_return_items.product_id', '=', 'products.id')
            ->leftJoin('vendors', 'purchase_returns.vendor_id', '=', 'vendors.id')
            ->select([
                'purchase_returns.id as Id',
                'purchase_returns.return_no as PurchaseNo',
                'products.name as Product',
                DB::raw("COALESCE(vendors.name, 'N/A') as VendorName"),
                'purchase_return_items.unit_price as ReturnAmount',
                'purchase_return_items.qty as ReturnQty',
                'purchase_returns.return_date as ReturnDate',
            ]);

        $purchasereturns = $this->process_report($query, $request, 'purchase_returns.return_date', ['products.name', 'vendors.name'])
            ->withQueryString();

        $totalRefunded = (clone $query)->sum(DB::raw('purchase_return_items.qty * purchase_return_items.unit_price'));

        return view('Reports.Reports.purchase-return', compact('purchasereturns', 'totalRefunded'));
    }

    /**
     * Show form to create a Purchase Return
     */
    public function create_purchase_return()
    {
        $purchases = $this->scopedTable('purchases')
            ->leftJoin('suppliers', 'purchases.supplier_id', '=', 'suppliers.id')
            ->select(
                'purchases.id',
                'purchases.purchase_no',
                DB::raw("COALESCE(suppliers.name, 'N/A') as vendor_name")
            )
            ->orderBy('purchases.created_at', 'desc')
            ->get();

        return view('Reports.Reports.create-purchase-return', compact('purchases'));
    }

    /**
     * Store the Purchase Return data
     */
    public function store_purchase_return(Request $request)
    {
        $request->validate([
            'purchase_id' => 'required|exists:purchases,id',
            'return_date' => 'required|date',
            'items' => 'required|array',
            'items.*.qty' => 'nullable|numeric|min:0',
        ]);

        DB::beginTransaction();
        try {
            $companyId = (int) (session('current_tenant_id') ?? optional(Auth::user())->company_id ?? 0);
            $userId = (int) (Auth::id() ?? 0);

            $purchaseQuery = $this->scopedTable('purchases')->where('purchases.id', $request->purchase_id);
            $purchase = $purchaseQuery->first();
            if (! $purchase) {
                throw new \RuntimeException('The selected purchase could not be found for this tenant or branch.');
            }

            $sourceItems = DB::table('purchase_items')
                ->where('purchase_id', $purchase->id)
                ->get()
                ->groupBy(fn ($item) => (string) $item->product_id);

            $returnInsert = [
                'purchase_id' => $purchase->id,
                'vendor_id' => null,
                'return_no' => 'RET-'.time(),
                'return_date' => $request->return_date,
                'reason' => $request->reason,
                'total_amount' => 0,
                'created_at' => now(),
            ];
            if ($companyId > 0 && Schema::hasColumn('purchase_returns', 'company_id')) {
                $returnInsert['company_id'] = $companyId;
            }
            if ($userId > 0 && Schema::hasColumn('purchase_returns', 'user_id')) {
                $returnInsert['user_id'] = $userId;
            }
            $returnId = DB::table('purchase_returns')->insertGetId($returnInsert);

            $totalAmount = 0;
            foreach ($request->items as $productId => $data) {
                $quantity = (float) ($data['qty'] ?? 0);
                if ($quantity > 0) {
                    $sourceLines = $sourceItems->get((string) $productId, collect());
                    $purchasedQuantity = (float) $sourceLines->sum('qty');
                    $sourceLine = $sourceLines->first();
                    if (! $sourceLine || $quantity > $purchasedQuantity) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            "items.{$productId}.qty" => 'Return quantity cannot exceed the quantity on the selected purchase.',
                        ]);
                    }

                    $unitPrice = (float) $sourceLine->unit_price;
                    $subtotal = $quantity * $unitPrice;
                    $totalAmount += $subtotal;

                    $itemInsert = [
                        'purchase_return_id' => $returnId,
                        'product_id' => $productId,
                        'qty' => $quantity,
                        'unit_price' => $unitPrice,
                        'subtotal' => $subtotal,
                    ];
                    if ($companyId > 0 && Schema::hasColumn('purchase_return_items', 'company_id')) {
                        $itemInsert['company_id'] = $companyId;
                    }
                    if ($userId > 0 && Schema::hasColumn('purchase_return_items', 'user_id')) {
                        $itemInsert['user_id'] = $userId;
                    }
                    DB::table('purchase_return_items')->insert($itemInsert);
                }
            }

            DB::table('purchase_returns')->where('id', $returnId)->update(['total_amount' => $totalAmount]);

            if ($totalAmount > 0) {
                LedgerService::postPurchaseReturn(
                    (int) $returnId,
                    (float) $totalAmount,
                    'RET-'.$returnId,
                    $request->return_date,
                    Auth::id(),
                    PurchaseReturn::class
                );
            }

            DB::commit();

            return redirect()->route('reports.purchase')->with('success', 'Purchase Return processed successfully!');
        } catch (\Exception $e) {
            DB::rollback();

            throw $e;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 2. CREDIT NOTES (Sales Returns)
    |--------------------------------------------------------------------------
    */
    public function credit_notes(Request $request)
    {
        if (! Schema::hasTable('credit_notes') || ! Schema::hasTable('credit_note_items')) {
            $salesreturnreports = new LengthAwarePaginator([], 0, \App\Support\PageSize::resolve(), 1, [
                'path' => $request->url(),
                'query' => $request->query(),
            ]);

            return $this->renderReportView('sales-return-report', [
                'salesreturnreports' => $salesreturnreports,
                'totalRefunded' => 0,
            ])->with('warning', 'Sales return item records are not available on this workspace yet.');
        }

        $customerNameColumns = array_values(array_filter([
            Schema::hasColumn('customers', 'customer_name') ? 'customers.customer_name' : null,
            Schema::hasColumn('customers', 'name') ? 'customers.name' : null,
        ]));
        $customerNameExpression = $customerNameColumns
            ? 'COALESCE('.implode(', ', array_merge($customerNameColumns, ["'Walk-in Customer'"])).')'
            : "'Walk-in Customer'";

        $query = DB::table('credit_note_items')
            ->join('credit_notes', 'credit_note_items.credit_note_id', '=', 'credit_notes.id')
            ->leftJoin('products', 'credit_note_items.product_id', '=', 'products.id')
            ->leftJoin('customers', 'credit_notes.customer_id', '=', 'customers.id')
            ->select([
                'credit_notes.id as Id',
                'credit_notes.credit_note_no as ReferenceNo',
                DB::raw("COALESCE(products.name, 'Returned item') as Product"),
                DB::raw("COALESCE(products.sku, '') as SKU"),
                DB::raw("COALESCE(products.image, 'default.png') as Image"),
                DB::raw("'N/A' as Category"),
                DB::raw('COALESCE(products.stock, products.stock_quantity, 0) as InstockQty'),
                DB::raw("COALESCE({$customerNameExpression}, 'Walk-in Customer') as CustomerName"),
                DB::raw('COALESCE(credit_note_items.subtotal, credit_note_items.qty * credit_note_items.unit_price, 0) as SoldAmount'),
                DB::raw('COALESCE(credit_note_items.qty, 0) as SoldQty'),
                'credit_notes.credit_date as DueDate',
            ]);

        if (Schema::hasColumn('credit_notes', 'deleted_at')) {
            $query->whereNull('credit_notes.deleted_at');
        }

        $this->applyTenantScope($query, 'credit_notes');
        $this->applyTenantScope($query, 'credit_note_items');

        $activeBranch = $this->getActiveBranchContext();
        $branchId = trim((string) ($activeBranch['id'] ?? ''));
        $branchName = trim((string) ($activeBranch['name'] ?? ''));
        if (($activeBranch['scope'] ?? 'branch') !== 'all' && ($branchId !== '' || $branchName !== '')) {
            $query->where(function ($sub) use ($branchId, $branchName) {
                if ($branchId !== '' && Schema::hasColumn('credit_notes', 'branch_id')) {
                    $sub->where('credit_notes.branch_id', $branchId);
                }
                if ($branchName !== '' && Schema::hasColumn('credit_notes', 'branch_name')) {
                    $sub->orWhere('credit_notes.branch_name', $branchName);
                }
                if (Schema::hasColumn('credit_notes', 'branch_id')) {
                    $sub->orWhereNull('credit_notes.branch_id');
                }
            });
        }

        $salesReturnSearchColumns = [
            'credit_notes.credit_note_no',
            'products.name',
            'products.sku',
        ];
        $salesReturnSearchColumns = array_merge($salesReturnSearchColumns, $customerNameColumns);

        $salesreturnreports = $this->process_report($query, $request, 'credit_notes.credit_date', $salesReturnSearchColumns)->withQueryString();

        $totalRefunded = (clone $query)->sum(DB::raw('COALESCE(credit_note_items.subtotal, credit_note_items.qty * credit_note_items.unit_price, 0)'));

        return $this->renderReportView('sales-return-report', compact('salesreturnreports', 'totalRefunded', 'activeBranch'));
    }

    /**
     * Show form to create a Sales Return
     */
    public function create_credit_note(Request $request)
    {
        // Pointing to 'sales' where your 9 records actually are
        $invoices = $this->scopedTable('sales')
            ->leftJoin('customers', 'sales.customer_id', '=', 'customers.id')
            ->select(
                'sales.id',
                'sales.id as display_name',
                'customers.customer_name'
            )
            ->orderBy('sales.id', 'desc');
        $this->applySalesScope($invoices, 'sales');
        $invoices = $invoices->get();
        $selectedInvoiceId = (int) $request->input('invoice_id', 0);

        return view('Reports.Reports.create-sales-return', compact('invoices', 'selectedInvoiceId'));
    }

    /**
     * Store the Sales Return (Credit Note) data
     */
    public function store_credit_note(Request $request)
    {
        $request->validate([
            'invoice_id' => 'required|exists:sales,id',
            'credit_date' => 'required|date',
            'items' => 'required|array',
            'items.*.qty' => 'nullable|numeric|min:0',
        ]);

        DB::beginTransaction();
        try {
            $companyId = (int) (session('current_tenant_id') ?? optional(Auth::user())->company_id ?? 0);
            $userId = (int) (Auth::id() ?? 0);

            $invoiceQuery = DB::table('sales')->where('id', $request->invoice_id);
            $this->applySalesScope($invoiceQuery, 'sales');
            $invoice = $invoiceQuery->lockForUpdate()->first();
            if (! $invoice) {
                throw new \RuntimeException('The selected sale could not be found for this tenant or branch.');
            }
            $activeBranch = $this->getActiveBranchContext();
            $saleQuantityColumn = Schema::hasColumn('sale_items', 'qty') ? 'qty' : 'quantity';
            $sourceItems = DB::table('sale_items')
                ->where('sale_id', $invoice->id)
                ->orderBy('id')
                ->get()
                ->groupBy(fn ($item) => (string) $item->product_id);

            // 1. Create the Credit Note Header
            $cnInsert = [
                'sale_id' => $invoice->id,
                'customer_id' => $invoice->customer_id ?? null,
                'credit_note_no' => 'CN-'.strtoupper(Str::random(8)),
                'credit_date' => $request->credit_date,
                'status' => 'approved',
                'total_amount' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if ($companyId > 0 && Schema::hasColumn('credit_notes', 'company_id')) {
                $cnInsert['company_id'] = $companyId;
            }
            if ($userId > 0 && Schema::hasColumn('credit_notes', 'user_id')) {
                $cnInsert['user_id'] = $userId;
            }
            $creditBranchId = ($activeBranch['scope'] ?? 'branch') === 'all'
                ? ($invoice->branch_id ?? null)
                : ($activeBranch['id'] ?? ($invoice->branch_id ?? null));
            $creditBranchName = ($activeBranch['scope'] ?? 'branch') === 'all'
                ? ($invoice->branch_name ?? null)
                : ($activeBranch['name'] ?? ($invoice->branch_name ?? null));
            if (Schema::hasColumn('credit_notes', 'branch_id')) {
                $cnInsert['branch_id'] = $creditBranchId;
            }
            if (Schema::hasColumn('credit_notes', 'branch_name')) {
                $cnInsert['branch_name'] = $creditBranchName;
            }
            $creditNoteId = DB::table('credit_notes')->insertGetId($cnInsert);

            $totalAmount = 0;
            $stockCost = 0.0;

            // 2. Process each returned item
            foreach ($request->items as $productId => $data) {
                $quantity = (float) ($data['qty'] ?? 0);
                if ($quantity > 0) {
                    $sourceLines = $sourceItems->get((string) $productId, collect());
                    $soldQuantity = (float) $sourceLines->sum($saleQuantityColumn);
                    $sourceLine = $sourceLines->first();
                    $previouslyReturned = DB::table('credit_note_items')
                        ->join('credit_notes', 'credit_note_items.credit_note_id', '=', 'credit_notes.id')
                        ->where('credit_notes.sale_id', $invoice->id)
                        ->where('credit_note_items.product_id', $productId)
                        ->when(Schema::hasColumn('credit_notes', 'deleted_at'), fn ($query) => $query->whereNull('credit_notes.deleted_at'))
                        ->when(Schema::hasColumn('credit_note_items', 'deleted_at'), fn ($query) => $query->whereNull('credit_note_items.deleted_at'))
                        ->sum('credit_note_items.' . (Schema::hasColumn('credit_note_items', 'qty') ? 'qty' : 'quantity'));
                    $remainingQuantity = max(0, $soldQuantity - (float) $previouslyReturned);
                    if (! $sourceLine || $quantity > $remainingQuantity + 0.0001) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            "items.{$productId}.qty" => 'Return quantity cannot exceed the remaining quantity on the selected sale.',
                        ]);
                    }

                    $unitPrice = (float) $sourceLine->unit_price;
                    $subtotal = $quantity * $unitPrice;
                    $totalAmount += $subtotal;

                    // Save item details
                    $ciInsert = [
                        'credit_note_id' => $creditNoteId,
                        'product_id' => $productId,
                        'qty' => $quantity,
                        'unit_price' => $unitPrice,
                        'subtotal' => $subtotal,
                    ];
                    if ($companyId > 0 && Schema::hasColumn('credit_note_items', 'company_id')) {
                        $ciInsert['company_id'] = $companyId;
                    }
                    if ($userId > 0 && Schema::hasColumn('credit_note_items', 'user_id')) {
                        $ciInsert['user_id'] = $userId;
                    }
                    if (Schema::hasColumn('credit_note_items', 'unit_type')) {
                        $ciInsert['unit_type'] = $data['unit_type'] ?? null;
                    }
                    if (Schema::hasColumn('credit_note_items', 'stock_units')) {
                        $ciInsert['stock_units'] = $data['stock_units'] ?? null;
                    }
                    DB::table('credit_note_items')->insert($ciInsert);

                    // 3. Update Inventory: returned goods come back into sellable stock for the active branch.
                    $product = Product::query()->lockForUpdate()->find($productId);
                    if ($product) {
                        $stockCost += LedgerService::returnedStockCost($sourceLines, $quantity);
                        $stockUnits = InventoryQuantity::resolveSaleStockUnits(
                            $product,
                            $quantity,
                            $data['unit_type'] ?? null,
                            isset($data['stock_units']) ? (float) $data['stock_units'] : null
                        );
                        Product::setInventoryContext('Stock Return');
                        $product->increment('stock', $stockUnits);
                        app(BranchInventoryService::class)->adjustBranchStock(
                            $product,
                            $stockUnits,
                            $activeBranch,
                            $companyId > 0 ? $companyId : (int) ($product->company_id ?? 0)
                        );
                    }
                }
            }

            // 4. Finalize the total amount
            DB::table('credit_notes')->where('id', $creditNoteId)->update(['total_amount' => $totalAmount]);

            $invoiceStatus = strtolower((string) ($invoice->payment_status ?? ''));
            $invoiceBalance = round((float) ($invoice->balance ?? 0), 2);
            if ($totalAmount > 0 && ! empty($invoice->customer_id) && Schema::hasColumn('customers', 'wallet_balance') && ($invoiceStatus === 'paid' || $invoiceBalance <= 0)) {
                $returnCustomer = Customer::query()->whereKey((int) $invoice->customer_id)->lockForUpdate()->first();
                if ($returnCustomer) {
                    app(CustomerWalletService::class)->creditSalesReturn(
                        $returnCustomer,
                        $totalAmount,
                        'CN-'.$creditNoteId,
                        (int) $creditNoteId,
                        [
                            'branch_id' => $creditBranchId,
                            'branch_name' => $creditBranchName,
                            'transaction_date' => $request->credit_date,
                            'created_by' => Auth::id(),
                            'description' => 'Approved sales return credited to customer wallet.',
                        ]
                    );
                }
            }

            if ($totalAmount > 0) {
                LedgerService::postSalesReturn(
                    (int) $creditNoteId,
                    (float) $totalAmount,
                    'CN-'.$creditNoteId,
                    $request->credit_date,
                    Auth::id(),
                    'credit_note'
                );
            }

            LedgerService::postReturnedStockCost((int) $creditNoteId, (int) $invoice->id, $companyId, $stockCost, $request->credit_date, [
                'id' => $creditBranchId,
                'name' => $creditBranchName,
            ]);

            DB::commit();

            return redirect()->route('reports.sales-return')->with('success', 'Sales Return processed and stock updated successfully!');

        } catch (\Exception $e) {
            DB::rollback();

            throw $e;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 3. AJAX HELPERS
    |--------------------------------------------------------------------------
    */

    public function get_purchase_items($id)
    {
        $purchase = $this->scopedTable('purchases')->where('purchases.id', $id);
        abort_unless($purchase->exists(), 404);

        $items = $this->scopedTable('purchase_items')
            ->join('products', 'purchase_items.product_id', '=', 'products.id')
            ->where('purchase_id', $id)
            ->select('products.id as product_id', 'products.name', 'purchase_items.qty', 'purchase_items.unit_price')
            ->get();

        return response()->json($items);
    }

    public function get_invoice_items($id)
    {
        $saleQuery = DB::table('sales')->where('sales.id', $id);
        $this->applySalesScope($saleQuery, 'sales');
        abort_unless($saleQuery->exists(), 404);

        $qtyColumn = Schema::hasColumn('sale_items', 'qty') ? 'qty' : 'quantity';
        $nameExpression = Schema::hasColumn('sale_items', 'product_name')
            ? 'COALESCE(products.name, sale_items.product_name, "Returned item")'
            : 'COALESCE(products.name, "Returned item")';

        $selects = [
            'sale_items.product_id',
            DB::raw($nameExpression.' as name'),
            "sale_items.{$qtyColumn} as qty",
            'sale_items.unit_price',
        ];

        if (Schema::hasColumn('sale_items', 'unit_type')) {
            $selects[] = 'sale_items.unit_type';
        }
        if (Schema::hasColumn('sale_items', 'stock_units')) {
            $selects[] = 'sale_items.stock_units';
        }

        $items = DB::table('sale_items')
            ->leftJoin('products', 'sale_items.product_id', '=', 'products.id')
            ->where('sale_items.sale_id', $id)
            ->select($selects)
            ->get();

        return response()->json($items);
    }

    /**
     * Private helper to keep the Database Query logic in one place
     */
    private function getReturnBaseQuery()
    {
        return $this->scopedTable('purchase_items')
            ->join('purchases', 'purchase_items.purchase_id', '=', 'purchases.id')
            ->join('products', 'purchase_items.product_id', '=', 'products.id')
            ->leftJoin('suppliers', 'purchases.supplier_id', '=', 'suppliers.id')
            ->where('purchases.status', 'returned')
            ->select([
                'purchases.id as Id',
                'purchases.purchase_no as PurchaseNo',
                'products.name as Product',
                DB::raw("COALESCE(suppliers.name, 'N/A') as VendorName"),
                'purchases.total_amount as ReturnAmount',
                'purchase_items.qty as ReturnQty',
                'purchases.created_at as ReturnDate',
            ]);
    }

    /**
     * Shared logic to prevent "Undefined Variable" errors
     */
    private function handleReturnReport($request, $viewPath)
    {
        $query = $this->scopedTable('purchase_items')
            ->join('purchases', 'purchase_items.purchase_id', '=', 'purchases.id')
            ->join('products', 'purchase_items.product_id', '=', 'products.id')
            ->leftJoin('suppliers', 'purchases.supplier_id', '=', 'suppliers.id')
            ->where('purchases.status', 'returned')
            ->select([
                'purchases.id as Id',
                'purchases.purchase_no as PurchaseNo',
                'products.name as Product',
                DB::raw("COALESCE(suppliers.name, 'N/A') as VendorName"),
                'purchases.total_amount as ReturnAmount',
                'purchase_items.qty as ReturnQty',
                'purchases.created_at as ReturnDate',
            ]);

        // This variable name MUST be 'purchasereturns' to match the view
        $purchasereturns = $this->process_report($query, $request, 'purchases.created_at', ['products.name', 'suppliers.name'])
            ->withQueryString();

        $totalRefunded = (clone $query)->sum('purchases.total_amount');

        return view($viewPath, compact('purchasereturns', 'totalRefunded'));
    }

    /** 11. Profit & Loss List — queries source tables directly (purchases are an Asset/Inventory debit, not an Expense ledger entry) **/
    public function profit_loss_list(Request $request)
    {
        $activeBranch = $this->getActiveBranchContext();
        $companyId = (int) (session('current_tenant_id') ?? optional(Auth::user())->company_id ?? 0);
        $salesHasDeletedAt = Schema::hasColumn('sales', 'deleted_at');
        $salesHasOrderStatus = Schema::hasColumn('sales', 'order_status');
        $salesAmountExpr = Schema::hasColumn('sales', 'total')
            ? 'COALESCE(NULLIF(sales.total, 0), sales.total_amount, sales.amount_paid, 0)'
            : (Schema::hasColumn('sales', 'total_amount')
                ? 'COALESCE(NULLIF(sales.total_amount, 0), sales.amount_paid, 0)'
                : 'COALESCE(sales.amount_paid, 0)');
        $salesTaxExpr = Schema::hasColumn('sales', 'tax')
            ? 'COALESCE(sales.tax, 0)'
            : (Schema::hasColumn('sales', 'tax_amount') ? 'COALESCE(sales.tax_amount, 0)' : '0');
        // POS sale totals already include item and invoice discounts. Revenue
        // reports remove tax only, so the discount is neither hidden nor doubled.
        $salesAmountExpr = "({$salesAmountExpr} - {$salesTaxExpr})";
        $expensesHasStatus = Schema::hasTable('expenses') && Schema::hasColumn('expenses', 'status');
        $expenseStatusExpr = $expensesHasStatus
            ? "LOWER(COALESCE(expenses.status, 'pending'))"
            : null;
        $canQueryDepreciation = Schema::hasTable('fixed_assets')
            && Schema::hasTable('transactions')
            && Schema::hasTable('accounts')
            && Schema::hasColumn('transactions', 'transaction_date')
            && Schema::hasColumn('transactions', 'account_id')
            && Schema::hasColumn('transactions', 'debit')
            && Schema::hasColumn('transactions', 'credit')
            && Schema::hasColumn('accounts', 'id')
            && Schema::hasColumn('accounts', 'name')
            && Schema::hasColumn('accounts', 'type')
            && Schema::hasColumn('accounts', 'sub_type');
        $transactionsHasDeletedAt = $canQueryDepreciation && Schema::hasColumn('transactions', 'deleted_at');
        $accountsHasDeletedAt = $canQueryDepreciation && Schema::hasColumn('accounts', 'deleted_at');

        // ── Date presets ──────────────────────────────────────────────────────
        $now = Carbon::now();
        $presets = [
            'today' => ['label' => 'Today',      'from' => $now->toDateString(),                                                       'to' => $now->toDateString()],
            'this_week' => ['label' => 'This Week',  'from' => $now->copy()->startOfWeek()->toDateString(),                                 'to' => $now->toDateString()],
            'this_month' => ['label' => 'This Month', 'from' => $now->copy()->startOfMonth()->toDateString(),                                'to' => $now->toDateString()],
            'last_month' => ['label' => 'Last Month', 'from' => $now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(),          'to' => $now->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'this_year' => ['label' => 'This Year',  'from' => $now->copy()->startOfYear()->toDateString(),                                 'to' => $now->toDateString()],
            'custom' => ['label' => 'Custom',     'from' => $request->get('start_date', $now->copy()->startOfMonth()->toDateString()),   'to' => $request->get('end_date', $now->toDateString())],
        ];

        $activePreset = $request->get('preset', 'this_month');
        if (! array_key_exists($activePreset, $presets)) {
            $activePreset = 'this_month';
        }
        if ($request->filled('start_date') || $request->filled('end_date')) {
            $activePreset = 'custom';
        }

        $startDate = $presets[$activePreset]['from'];
        $endDate = $presets[$activePreset]['to'];

        $applyBranch = function ($query, string $table): void {
            if ($table === 'sales') {
                $this->applySaleBranchFilter($query);

                return;
            }

            $this->applyGenericBranchFilter($query, $table, includeUnassigned: false);
        };

        // ── Revenue: query sales table directly ───────────────────────────────
        // order_date is nullable (added later), so fall back to created_at for records that don't have it set
        $salesDateExpr = Schema::hasColumn('sales', 'order_date')
            ? 'COALESCE(DATE(sales.order_date), DATE(sales.created_at))'
            : 'DATE(sales.created_at)';

        $salesQuery = DB::table('sales')
            ->when($companyId > 0 && Schema::hasColumn('sales', 'company_id'),
                fn ($q) => $q->where('sales.company_id', $companyId))
            ->whereBetween(DB::raw($salesDateExpr), [$startDate, $endDate]);
        if (Schema::hasColumn('sales', 'invoice_no')) {
            $salesQuery->where(fn ($query) => $query->whereNull('sales.invoice_no')
                ->orWhere('sales.invoice_no', 'not like', 'OPENING-BAL-%'));
        }
        if ($salesHasDeletedAt) {
            $salesQuery->whereNull('sales.deleted_at');
        }
        if ($salesHasOrderStatus) {
            $salesQuery->where(function ($query) {
                $query->whereNull('sales.order_status')
                    ->orWhereRaw("LOWER(sales.order_status) NOT IN ('draft', 'cancelled', 'canceled', 'void')");
            });
        }
        if (Schema::hasColumn('sales', 'status')) {
            $salesQuery->where(function ($query) {
                $query->whereNull('sales.status')
                    ->orWhereRaw("LOWER(sales.status) NOT IN ('draft', 'cancelled', 'canceled', 'void')");
            });
        }
        $applyBranch($salesQuery, 'sales');

        $salesByDate = $salesQuery
            ->selectRaw("{$salesDateExpr} as txn_date, SUM({$salesAmountExpr}) as total")
            ->groupByRaw($salesDateExpr)
            ->get()->keyBy('txn_date');

        // ── Sales Returns: credit notes reduce revenue for the return period ──
        $salesReturnsByDate = collect();
        if (Schema::hasTable('credit_notes') && Schema::hasTable('credit_note_items')) {
            $creditDateExpr = Schema::hasColumn('credit_notes', 'credit_date')
                ? 'DATE(credit_notes.credit_date)'
                : 'DATE(credit_notes.created_at)';

            $salesReturnQuery = DB::table('credit_note_items')
                ->join('credit_notes', 'credit_note_items.credit_note_id', '=', 'credit_notes.id')
                ->when($companyId > 0 && Schema::hasColumn('credit_notes', 'company_id'),
                    fn ($q) => $q->where('credit_notes.company_id', $companyId))
                ->whereBetween(DB::raw($creditDateExpr), [$startDate, $endDate]);

            if (Schema::hasColumn('credit_notes', 'deleted_at')) {
                $salesReturnQuery->whereNull('credit_notes.deleted_at');
            }
            if (Schema::hasColumn('credit_note_items', 'deleted_at')) {
                $salesReturnQuery->whereNull('credit_note_items.deleted_at');
            }
            if (Schema::hasColumn('credit_notes', 'status')) {
                $salesReturnQuery->where(function ($query) {
                    $query->whereNull('credit_notes.status')
                        ->orWhereRaw('LOWER(credit_notes.status) <> ?', ['void']);
                });
            }
            $applyBranch($salesReturnQuery, 'credit_notes');

            $salesReturnsByDate = $salesReturnQuery
                ->selectRaw("{$creditDateExpr} as txn_date, SUM(COALESCE(credit_note_items.subtotal, credit_note_items.qty * credit_note_items.unit_price, 0)) as total")
                ->groupByRaw($creditDateExpr)
                ->get()
                ->keyBy('txn_date');
        }

        // ── Cost of Goods Sold: cost only the inventory units actually sold ───
        $cogsByDate = collect();
        if (
            Schema::hasTable('sale_items')
            && Schema::hasTable('products')
            && Schema::hasColumn('sale_items', 'sale_id')
            && Schema::hasColumn('sale_items', 'product_id')
            && Schema::hasColumn('products', 'purchase_price')
        ) {
            $soldUnitsExpr = InventoryQuantity::saleStockUnitsExpression('sale_items', 'products');

            $cogsQuery = DB::table('sale_items')
                ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
                ->join('products', 'sale_items.product_id', '=', 'products.id')
                ->when($companyId > 0 && Schema::hasColumn('sales', 'company_id'),
                    fn ($q) => $q->where('sales.company_id', $companyId))
                ->whereBetween(DB::raw($salesDateExpr), [$startDate, $endDate]);

            if (Schema::hasColumn('sales', 'invoice_no')) {
                $cogsQuery->where(fn ($query) => $query->whereNull('sales.invoice_no')
                    ->orWhere('sales.invoice_no', 'not like', 'OPENING-BAL-%'));
            }

            if ($salesHasDeletedAt) {
                $cogsQuery->whereNull('sales.deleted_at');
            }
            if (Schema::hasColumn('sale_items', 'deleted_at')) {
                $cogsQuery->whereNull('sale_items.deleted_at');
            }
            if ($salesHasOrderStatus) {
                $cogsQuery->where(function ($query) {
                    $query->whereNull('sales.order_status')
                        ->orWhereRaw("LOWER(sales.order_status) NOT IN ('draft', 'cancelled', 'canceled', 'void')");
                });
            }
            if (Schema::hasColumn('sales', 'status')) {
                $cogsQuery->where(function ($query) {
                    $query->whereNull('sales.status')
                        ->orWhereRaw("LOWER(sales.status) NOT IN ('draft', 'cancelled', 'canceled', 'void')");
                });
            }
            $applyBranch($cogsQuery, 'sales');

            $cogsByDate = $cogsQuery
                ->selectRaw("{$salesDateExpr} as txn_date, SUM(CASE
                    WHEN ".(Schema::hasColumn('sale_items', 'unit_cost')
                        ? 'COALESCE(sale_items.unit_cost, 0) > 0'
                        : '0 = 1')."
                    THEN ".(Schema::hasColumn('sale_items', 'unit_cost')
                        ? 'COALESCE('.InventoryQuantity::saleItemQuantityColumn('sale_items').', 0) * sale_items.unit_cost'
                        : '0')."
                    ELSE ({$soldUnitsExpr}) * COALESCE(products.purchase_price, 0)
                END) as total")
                ->groupByRaw($salesDateExpr)
                ->get()
                ->keyBy('txn_date');
        }

        // Returned goods come back into stock, so reverse their original item cost.
        $returnedCogsByDate = collect();
        if (
            Schema::hasTable('credit_notes')
            && Schema::hasTable('credit_note_items')
            && Schema::hasTable('products')
            && Schema::hasColumn('credit_note_items', 'product_id')
            && Schema::hasColumn('products', 'purchase_price')
        ) {
            $creditDateExpr = Schema::hasColumn('credit_notes', 'credit_date')
                ? 'DATE(credit_notes.credit_date)'
                : 'DATE(credit_notes.created_at)';
            $postedReturnCogs = collect();
            if (
                Schema::hasTable('transactions')
                && Schema::hasTable('accounts')
                && Schema::hasColumn('transactions', 'related_id')
                && Schema::hasColumn('transactions', 'related_type')
                && Schema::hasColumn('transactions', 'account_id')
                && Schema::hasColumn('transactions', 'credit')
                && Schema::hasColumn('transactions', 'debit')
                && Schema::hasColumn('accounts', 'type')
            ) {
                $postedReturnQuery = DB::table('transactions')
                    ->join('accounts', 'transactions.account_id', '=', 'accounts.id')
                    ->join('credit_notes', 'transactions.related_id', '=', 'credit_notes.id')
                    ->where('transactions.related_type', 'credit_note')
                    ->where('transactions.reference', 'like', 'CN-%-COGS')
                    ->whereRaw('LOWER(COALESCE(accounts.type, "")) = ?', ['expense'])
                    ->where(function ($query) {
                        $query->whereRaw("LOWER(TRIM(COALESCE(accounts.name, ''))) LIKE ?", ['%cost of goods sold%'])
                            ->orWhereRaw("LOWER(TRIM(COALESCE(accounts.name, ''))) LIKE ?", ['%cost of sales%'])
                            ->orWhereRaw("LOWER(TRIM(COALESCE(accounts.name, ''))) LIKE ?", ['%cogs%']);

                        if (Schema::hasColumn('accounts', 'sub_type')) {
                            $query->orWhereRaw("LOWER(TRIM(COALESCE(accounts.sub_type, ''))) LIKE ?", ['%cost of goods sold%'])
                                ->orWhereRaw("LOWER(TRIM(COALESCE(accounts.sub_type, ''))) LIKE ?", ['%cost of sales%'])
                                ->orWhereRaw("LOWER(TRIM(COALESCE(accounts.sub_type, ''))) LIKE ?", ['%cogs%']);
                        }
                    })
                    ->whereBetween(DB::raw($creditDateExpr), [$startDate, $endDate]);

                if (Schema::hasColumn('transactions', 'deleted_at')) {
                    $postedReturnQuery->whereNull('transactions.deleted_at');
                }
                if (Schema::hasColumn('credit_notes', 'deleted_at')) {
                    $postedReturnQuery->whereNull('credit_notes.deleted_at');
                }
                if (Schema::hasColumn('accounts', 'deleted_at')) {
                    $postedReturnQuery->whereNull('accounts.deleted_at');
                }
                if ($companyId > 0 && Schema::hasColumn('transactions', 'company_id')) {
                    $postedReturnQuery->where('transactions.company_id', $companyId);
                }
                $applyBranch($postedReturnQuery, 'transactions');

                $postedReturnCogs = $postedReturnQuery
                    ->selectRaw("credit_notes.id as credit_note_id, {$creditDateExpr} as txn_date, SUM(COALESCE(transactions.credit, 0) - COALESCE(transactions.debit, 0)) as total")
                    ->groupBy('credit_notes.id')
                    ->groupByRaw($creditDateExpr)
                    ->get();
            }
            $returnedQtyExpression = Schema::hasColumn('credit_note_items', 'stock_units')
                ? 'COALESCE(NULLIF(credit_note_items.stock_units, 0), credit_note_items.qty, 0)'
                : 'COALESCE(credit_note_items.qty, 0)';

            $returnedCogsQuery = DB::table('credit_note_items')
                ->join('credit_notes', 'credit_note_items.credit_note_id', '=', 'credit_notes.id')
                ->join('products', 'credit_note_items.product_id', '=', 'products.id')
                ->when($companyId > 0 && Schema::hasColumn('credit_notes', 'company_id'),
                    fn ($q) => $q->where('credit_notes.company_id', $companyId))
                ->whereBetween(DB::raw($creditDateExpr), [$startDate, $endDate]);

            if (Schema::hasColumn('credit_notes', 'deleted_at')) {
                $returnedCogsQuery->whereNull('credit_notes.deleted_at');
            }
            if (Schema::hasColumn('credit_note_items', 'deleted_at')) {
                $returnedCogsQuery->whereNull('credit_note_items.deleted_at');
            }
            if (Schema::hasColumn('credit_notes', 'status')) {
                $returnedCogsQuery->where(function ($query) {
                    $query->whereNull('credit_notes.status')
                        ->orWhereRaw('LOWER(credit_notes.status) <> ?', ['void']);
                });
            }
            if ($postedReturnCogs->isNotEmpty()) {
                $returnedCogsQuery->whereNotIn('credit_notes.id', $postedReturnCogs->pluck('credit_note_id')->unique());
            }
            $applyBranch($returnedCogsQuery, 'credit_notes');

            $fallbackReturnedCogsByDate = $returnedCogsQuery
                ->selectRaw("{$creditDateExpr} as txn_date, SUM(({$returnedQtyExpression}) * COALESCE(products.purchase_price, 0)) as total")
                ->groupByRaw($creditDateExpr)
                ->get()
                ->keyBy('txn_date');
            $postedReturnedCogsByDate = $postedReturnCogs
                ->groupBy('txn_date')
                ->map(fn ($rows) => (object) ['total' => (float) $rows->sum(fn ($row) => (float) $row->total)]);
            $returnedCogsByDate = $fallbackReturnedCogsByDate->keys()
                ->merge($postedReturnedCogsByDate->keys())
                ->unique()
                ->mapWithKeys(fn ($date) => [
                    $date => (object) [
                        'total' => (float) ($fallbackReturnedCogsByDate[$date]->total ?? 0)
                            + (float) ($postedReturnedCogsByDate[$date]->total ?? 0),
                    ],
                ]);
        }

        // ── Operating Expenses: query expenses table directly ─────────────────
        $expensesByDate = collect();
        $operatingExpenseBreakdown = collect();
        if (Schema::hasTable('expenses') && Schema::hasColumn('expenses', 'amount')) {
            // expense_date may not exist or be null; fall back to created_at
            $expDateExpr = Schema::hasColumn('expenses', 'expense_date')
                ? 'COALESCE(DATE(expenses.expense_date), DATE(expenses.created_at))'
                : 'DATE(expenses.created_at)';
            $expenseNameExpression = "COALESCE(NULLIF(TRIM(expenses.category), ''), NULLIF(TRIM(expenses.reference), ''), NULLIF(TRIM(expenses.notes), ''), 'Other Operating Expense')";
            $excludeCostOfSalesExpenses = function ($query) use ($expenseNameExpression): void {
                $query->whereRaw("LOWER(TRIM({$expenseNameExpression})) NOT LIKE ?", ['%cost of goods sold%'])
                    ->whereRaw("LOWER(TRIM({$expenseNameExpression})) NOT LIKE ?", ['%cost of sales%'])
                    ->whereRaw("LOWER(TRIM({$expenseNameExpression})) NOT LIKE ?", ['%cogs%']);
            };

            $expQuery = DB::table('expenses')
                ->when($companyId > 0 && Schema::hasColumn('expenses', 'company_id'),
                    fn ($q) => $q->where('expenses.company_id', $companyId))
                ->whereBetween(DB::raw($expDateExpr), [$startDate, $endDate]);
            if ($expenseStatusExpr !== null) {
                $expQuery->where(DB::raw($expenseStatusExpr), '!=', 'rejected');
            }
            $applyBranch($expQuery, 'expenses');
            $excludeCostOfSalesExpenses($expQuery);

            $expensesByDate = $expQuery
                ->selectRaw("{$expDateExpr} as txn_date, SUM(COALESCE(expenses.amount, 0)) as total")
                ->groupByRaw($expDateExpr)
                ->get()->keyBy('txn_date');

            $expenseBreakdownQuery = DB::table('expenses')
                ->when($companyId > 0 && Schema::hasColumn('expenses', 'company_id'),
                    fn ($q) => $q->where('expenses.company_id', $companyId))
                ->whereBetween(DB::raw($expDateExpr), [$startDate, $endDate]);
            if ($expenseStatusExpr !== null) {
                $expenseBreakdownQuery->where(DB::raw($expenseStatusExpr), '!=', 'rejected');
            }
            $applyBranch($expenseBreakdownQuery, 'expenses');
            $excludeCostOfSalesExpenses($expenseBreakdownQuery);

            $operatingExpenseBreakdown = $expenseBreakdownQuery
                ->selectRaw("{$expenseNameExpression} as name, SUM(COALESCE(expenses.amount, 0)) as total")
                ->groupByRaw($expenseNameExpression)
                ->orderBy('name')
                ->get();
        }

        $depreciationByDate = collect();
        if ($canQueryDepreciation) {
            $depQuery = DB::table('transactions')
                ->join('accounts', 'transactions.account_id', '=', 'accounts.id')
                ->whereBetween('transactions.transaction_date', [$startDate, $endDate])
                ->whereRaw('LOWER(accounts.type) = ?', ['expense'])
                ->where(function ($query) {
                    $query->whereRaw('LOWER(accounts.sub_type) = ?', ['depreciation expense'])
                        ->orWhereRaw('LOWER(accounts.name) like ?', ['%depreciation%']);
                });
            if ($transactionsHasDeletedAt) {
                $depQuery->whereNull('transactions.deleted_at');
            }
            if ($accountsHasDeletedAt) {
                $depQuery->whereNull('accounts.deleted_at');
            }

            if ($companyId > 0 && Schema::hasColumn('transactions', 'company_id')) {
                $depQuery->where('transactions.company_id', $companyId);
            }
            $applyBranch($depQuery, 'transactions');

            $depreciationByDate = $depQuery
                ->selectRaw('transactions.transaction_date as txn_date, SUM(COALESCE(transactions.debit, 0) - COALESCE(transactions.credit, 0)) as total')
                ->groupBy('transactions.transaction_date')
                ->get()
                ->keyBy('txn_date');
        }

        // Damaged/spoiled stock is an operating loss, especially for perishables.
        $stockDamageByDate = collect();
        $stockDamageTotal = 0.0;
        if (
            Schema::hasTable('inventory_history')
            && Schema::hasTable('products')
            && Schema::hasColumn('inventory_history', 'product_id')
            && Schema::hasColumn('inventory_history', 'quantity')
        ) {
            $damageQuery = DB::table('inventory_history')
                ->join('products', 'inventory_history.product_id', '=', 'products.id')
                ->when($companyId > 0 && Schema::hasColumn('inventory_history', 'company_id'),
                    fn ($q) => $q->where('inventory_history.company_id', $companyId))
                ->whereBetween(DB::raw('DATE(inventory_history.created_at)'), [$startDate, $endDate])
                ->whereRaw("LOWER(COALESCE(inventory_history.type, '')) IN ('damage', 'damaged', 'waste', 'spoilage', 'write_off')");
            $applyBranch($damageQuery, 'inventory_history');

            $stockDamageByDate = $damageQuery
                ->selectRaw('DATE(inventory_history.created_at) as txn_date, SUM(COALESCE(inventory_history.quantity, 0) * COALESCE(products.purchase_price, products.price, 0)) as total')
                ->groupByRaw('DATE(inventory_history.created_at)')
                ->get()
                ->keyBy('txn_date');
            $stockDamageTotal = (float) $stockDamageByDate->sum(fn ($row) => (float) ($row->total ?? 0));
        }

        // ── Manual Journal Adjustments: include revenue/expense journals ─────
        $journalIncomeByDate = collect();
        $journalExpenseByDate = collect();
        $journalCostOfSalesByDate = collect();
        $inventoryAdjustmentGainByDate = collect();
        $inventoryAdjustmentLossByDate = collect();
        $manualExpenseBreakdown = collect();
        $revenueAccountTypes = ['revenue', 'revenues', 'income', 'sales', 'turnover'];
        $expenseAccountTypes = [
            'expense', 'expenses', 'cost', 'costs', 'cogs', 'cost of sales',
            'cost of goods sold', 'direct cost', 'direct costs', 'operating expense',
            'operating expenses', 'administration', 'administrative expense',
            'selling expense', 'selling expenses', 'overhead', 'overheads',
        ];
        $costOfSalesAccounts = function ($query): void {
            $query->where(function ($classification) {
                $classification->whereRaw("LOWER(TRIM(COALESCE(accounts.name, ''))) LIKE ?", ['%cost of goods sold%'])
                    ->orWhereRaw("LOWER(TRIM(COALESCE(accounts.name, ''))) LIKE ?", ['%cost of sales%'])
                    ->orWhereRaw("LOWER(TRIM(COALESCE(accounts.name, ''))) LIKE ?", ['%cogs%']);

                if (Schema::hasColumn('accounts', 'sub_type')) {
                    $classification->orWhereRaw("LOWER(TRIM(COALESCE(accounts.sub_type, ''))) LIKE ?", ['%cost of goods sold%'])
                        ->orWhereRaw("LOWER(TRIM(COALESCE(accounts.sub_type, ''))) LIKE ?", ['%cost of sales%'])
                        ->orWhereRaw("LOWER(TRIM(COALESCE(accounts.sub_type, ''))) LIKE ?", ['%cogs%']);
                }
            });
        };
        $excludeCostOfSalesAccounts = function ($query): void {
            $query->whereRaw("LOWER(TRIM(COALESCE(accounts.name, ''))) NOT LIKE ?", ['%cost of goods sold%'])
                ->whereRaw("LOWER(TRIM(COALESCE(accounts.name, ''))) NOT LIKE ?", ['%cost of sales%'])
                ->whereRaw("LOWER(TRIM(COALESCE(accounts.name, ''))) NOT LIKE ?", ['%cogs%']);

            if (Schema::hasColumn('accounts', 'sub_type')) {
                $query->whereRaw("LOWER(TRIM(COALESCE(accounts.sub_type, ''))) NOT LIKE ?", ['%cost of goods sold%'])
                    ->whereRaw("LOWER(TRIM(COALESCE(accounts.sub_type, ''))) NOT LIKE ?", ['%cost of sales%'])
                    ->whereRaw("LOWER(TRIM(COALESCE(accounts.sub_type, ''))) NOT LIKE ?", ['%cogs%']);
            }
        };
        if (Schema::hasTable('transactions') && Schema::hasTable('accounts')) {
            $journalBaseQuery = DB::table('transactions')
                ->join('accounts', 'transactions.account_id', '=', 'accounts.id')
                ->where(function ($journal) {
                    $journal->where('transactions.transaction_type', Transaction::TYPE_JOURNAL)
                        ->orWhere(fn ($adjustment) => $adjustment->where('transactions.transaction_type', Transaction::TYPE_ADJUSTMENT)
                            ->where('transactions.related_type', Product::class)
                            ->where('transactions.reference', 'like', 'STK-ADJ-%'))
                        ->orWhere(fn ($reversal) => $reversal->where('transactions.transaction_type', Transaction::TYPE_ADJUSTMENT)
                            ->where('transactions.related_type', Transaction::class)
                            ->where('transactions.reference', 'like', 'REV-GL-%'));
                })
                ->where('transactions.transaction_date', '>=', $startDate)
                ->where('transactions.transaction_date', '<', Carbon::parse($endDate)->addDay()->toDateString())
                ->whereIn(DB::raw("LOWER(TRIM(COALESCE(accounts.type, '')))") , array_merge($revenueAccountTypes, $expenseAccountTypes));

            if (Schema::hasColumn('transactions', 'deleted_at')) {
                $journalBaseQuery->whereNull('transactions.deleted_at');
            }
            if (Schema::hasColumn('accounts', 'deleted_at')) {
                $journalBaseQuery->whereNull('accounts.deleted_at');
            }
            if ($companyId > 0 && Schema::hasColumn('transactions', 'company_id')) {
                $journalBaseQuery->where('transactions.company_id', $companyId);
            }
            $applyBranch($journalBaseQuery, 'transactions');

            // Show stock count gains and losses separately. Netting these
            // postings makes stock gains appear as negative operating expense.
            $inventoryAdjustmentRows = function ($query): void {
                $query->where('transactions.transaction_type', Transaction::TYPE_ADJUSTMENT)
                    ->where('transactions.related_type', Product::class)
                    ->where('transactions.reference', 'like', 'STK-ADJ-%')
                    ->where(function ($account) {
                        $account->whereRaw("LOWER(TRIM(COALESCE(accounts.name, ''))) = ?", ['inventory adjustments']);
                        if (Schema::hasColumn('accounts', 'code')) {
                            $account->orWhere('accounts.code', 'like', 'AUTO-EXP-INV-ADJ%');
                        }
                    });
            };

            $inventoryAdjustmentGainQuery = clone $journalBaseQuery;
            $inventoryAdjustmentRows($inventoryAdjustmentGainQuery);
            $inventoryAdjustmentGainByDate = $inventoryAdjustmentGainQuery
                ->selectRaw('DATE(transactions.transaction_date) as txn_date, SUM(COALESCE(transactions.credit, 0)) as total')
                ->groupByRaw('DATE(transactions.transaction_date)')
                ->get()
                ->keyBy('txn_date');

            $inventoryAdjustmentLossQuery = clone $journalBaseQuery;
            $inventoryAdjustmentRows($inventoryAdjustmentLossQuery);
            $inventoryAdjustmentLossByDate = $inventoryAdjustmentLossQuery
                ->selectRaw('DATE(transactions.transaction_date) as txn_date, SUM(COALESCE(transactions.debit, 0)) as total')
                ->groupByRaw('DATE(transactions.transaction_date)')
                ->get()
                ->keyBy('txn_date');

            $excludeInventoryAdjustmentRows = function ($query): void {
                $accountCondition = "LOWER(TRIM(COALESCE(accounts.name, ''))) = ?";
                $bindings = [Transaction::TYPE_ADJUSTMENT, Product::class, 'STK-ADJ-%', 'inventory adjustments'];
                if (Schema::hasColumn('accounts', 'code')) {
                    $accountCondition .= " OR COALESCE(accounts.code, '') LIKE ?";
                    $bindings[] = 'AUTO-EXP-INV-ADJ%';
                }
                $query->whereRaw(
                    "NOT (COALESCE(transactions.transaction_type, '') = ? AND COALESCE(transactions.related_type, '') = ? AND COALESCE(transactions.reference, '') LIKE ? AND ({$accountCondition}))",
                    $bindings
                );
            };

            $journalIncomeByDate = (clone $journalBaseQuery)
                ->whereIn(DB::raw("LOWER(TRIM(COALESCE(accounts.type, '')))") , $revenueAccountTypes)
                ->selectRaw('DATE(transactions.transaction_date) as txn_date, SUM(COALESCE(transactions.credit, 0) - COALESCE(transactions.debit, 0)) as total')
                ->groupByRaw('DATE(transactions.transaction_date)')
                ->get()
                ->keyBy('txn_date');

            $journalExpenseQuery = (clone $journalBaseQuery)
                ->whereIn(DB::raw("LOWER(TRIM(COALESCE(accounts.type, '')))") , $expenseAccountTypes);
            $excludeCostOfSalesAccounts($journalExpenseQuery);
            $excludeInventoryAdjustmentRows($journalExpenseQuery);
            $journalExpenseByDate = $journalExpenseQuery
                ->selectRaw('DATE(transactions.transaction_date) as txn_date, SUM(COALESCE(transactions.debit, 0) - COALESCE(transactions.credit, 0)) as total')
                ->groupByRaw('DATE(transactions.transaction_date)')
                ->get()
                ->keyBy('txn_date');

            $manualExpenseQuery = (clone $journalBaseQuery)
                ->whereIn(DB::raw("LOWER(TRIM(COALESCE(accounts.type, '')))") , $expenseAccountTypes);
            $excludeCostOfSalesAccounts($manualExpenseQuery);
            $excludeInventoryAdjustmentRows($manualExpenseQuery);
            $manualExpenseBreakdown = $manualExpenseQuery
                ->selectRaw('COALESCE(NULLIF(TRIM(accounts.name), ""), "Manual Journal Expense") as name, SUM(COALESCE(transactions.debit, 0) - COALESCE(transactions.credit, 0)) as total')
                ->groupByRaw('COALESCE(NULLIF(TRIM(accounts.name), ""), "Manual Journal Expense")')
                ->havingRaw('ABS(SUM(COALESCE(transactions.debit, 0) - COALESCE(transactions.credit, 0))) > 0.0001')
                ->orderBy('name')
                ->get();

            $journalCostOfSalesQuery = (clone $journalBaseQuery)
                ->where(function ($posting) {
                    $posting->where(fn ($journal) => $journal
                        ->where('transactions.transaction_type', Transaction::TYPE_JOURNAL)
                        ->where('transactions.related_type', Transaction::class))
                        ->orWhere(fn ($reversal) => $reversal
                            ->where('transactions.transaction_type', Transaction::TYPE_ADJUSTMENT)
                            ->where('transactions.related_type', Transaction::class)
                            ->where('transactions.reference', 'like', 'REV-GL-%'));
                })
                ->whereIn(DB::raw("LOWER(TRIM(COALESCE(accounts.type, '')))") , $expenseAccountTypes);
            $costOfSalesAccounts($journalCostOfSalesQuery);
            $journalCostOfSalesByDate = $journalCostOfSalesQuery
                ->selectRaw('DATE(transactions.transaction_date) as txn_date, SUM(COALESCE(transactions.debit, 0) - COALESCE(transactions.credit, 0)) as total')
                ->groupByRaw('DATE(transactions.transaction_date)')
                ->get()
                ->keyBy('txn_date');
        }

        if ($manualExpenseBreakdown->isNotEmpty()) {
            $operatingExpenseBreakdown = $operatingExpenseBreakdown
                ->concat($manualExpenseBreakdown)
                ->groupBy('name')
                ->map(function ($group, $name) {
                    return (object) [
                        'name' => $name,
                        'total' => (float) collect($group)->sum(fn ($row) => (float) ($row->total ?? 0)),
                    ];
                })
                ->sortBy('name')
                ->values();
        }
        $inventoryAdjustmentLossTotal = (float) $inventoryAdjustmentLossByDate->sum(fn ($row) => (float) ($row->total ?? 0));
        if ($inventoryAdjustmentLossTotal > 0.0001) {
            $operatingExpenseBreakdown = $operatingExpenseBreakdown
                ->push((object) ['name' => 'Inventory Adjustment Losses', 'total' => $inventoryAdjustmentLossTotal])
                ->groupBy('name')
                ->map(function ($group, $name) {
                    return (object) [
                        'name' => $name,
                        'total' => (float) collect($group)->sum(fn ($row) => (float) ($row->total ?? 0)),
                    ];
                })
                ->sortBy('name')
                ->values();
        }
        if ($stockDamageTotal > 0.0001) {
            $operatingExpenseBreakdown = $operatingExpenseBreakdown
                ->push((object) ['name' => 'Stock Damage / Spoilage Loss', 'total' => $stockDamageTotal])
                ->groupBy('name')
                ->map(function ($group, $name) {
                    return (object) [
                        'name' => $name,
                        'total' => (float) collect($group)->sum(fn ($row) => (float) ($row->total ?? 0)),
                    ];
                })
                ->sortBy('name')
                ->values();
        }

        // ── Merge all dates and build daily rows ──────────────────────────────
        $allDates = collect($salesByDate->keys())
            ->merge($salesReturnsByDate->keys())
            ->merge($cogsByDate->keys())
            ->merge($returnedCogsByDate->keys())
            ->merge($expensesByDate->keys())
            ->merge($depreciationByDate->keys())
            ->merge($stockDamageByDate->keys())
            ->merge($journalIncomeByDate->keys())
            ->merge($journalExpenseByDate->keys())
            ->merge($journalCostOfSalesByDate->keys())
            ->merge($inventoryAdjustmentGainByDate->keys())
            ->merge($inventoryAdjustmentLossByDate->keys())
            ->unique()->sort()->values();

        $dailyRows = $allDates->map(function ($date) use ($salesByDate, $salesReturnsByDate, $cogsByDate, $returnedCogsByDate, $expensesByDate, $depreciationByDate, $stockDamageByDate, $journalIncomeByDate, $journalExpenseByDate, $journalCostOfSalesByDate, $inventoryAdjustmentGainByDate, $inventoryAdjustmentLossByDate) {
            $income = (float) ($salesByDate[$date]->total ?? 0)
                - (float) ($salesReturnsByDate[$date]->total ?? 0)
                + (float) ($journalIncomeByDate[$date]->total ?? 0);
            $purchases = max(0, (float) ($cogsByDate[$date]->total ?? 0)
                - (float) ($returnedCogsByDate[$date]->total ?? 0)
                + (float) ($journalCostOfSalesByDate[$date]->total ?? 0));
            $opex = (float) ($expensesByDate[$date]->total ?? 0)
                + (float) ($depreciationByDate[$date]->total ?? 0)
                + (float) ($stockDamageByDate[$date]->total ?? 0)
                + (float) ($inventoryAdjustmentLossByDate[$date]->total ?? 0)
                + (float) ($journalExpenseByDate[$date]->total ?? 0);
            $otherIncome = (float) ($inventoryAdjustmentGainByDate[$date]->total ?? 0);

            return (object) [
                'report_date' => $date,
                'income' => $income,
                'other_income' => $otherIncome,
                'purchase_expense' => $purchases,
                'operating_expense' => $opex,
                'expense' => $purchases + $opex,
            ];
        })->sortByDesc('report_date')->values();

        $totals = (object) [
            'total_income' => (float) $dailyRows->sum('income'),
            'total_other_income' => (float) $dailyRows->sum('other_income'),
            'total_purchase_expense' => (float) $dailyRows->sum('purchase_expense'),
            'total_operating_expense' => (float) $dailyRows->sum('operating_expense'),
            'total_expense' => (float) $dailyRows->sum('expense'),
        ];

        // ── Load branches for the branch selector ─────────────────────────────
        $allBranches = collect();
        if ($companyId > 0 && Schema::hasTable('settings')) {
            $raw = (string) (DB::table('settings')
                ->where('key', 'branches_json_company_'.$companyId)
                ->value('value') ?? '');
            $allBranches = collect(json_decode($raw, true) ?: []);
        }

        // ── Paginate ──────────────────────────────────────────────────────────
        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        $perPage = \App\Support\PageSize::resolve();
        $pageItems = $dailyRows->forPage($currentPage, $perPage)->values();
        $profitLossData = new LengthAwarePaginator(
            $pageItems,
            $dailyRows->count(),
            $perPage,
            $currentPage,
            ['path' => request()->url(), 'query' => request()->query()]
        );

        return $this->renderReportView('profit-loss-list', compact(
            'profitLossData', 'totals', 'presets', 'activePreset',
            'activeBranch', 'allBranches', 'startDate', 'endDate',
            'operatingExpenseBreakdown'
        ));
    }

    /** 12. Tax Purchase **/
    public function tax_purchase(Request $request)
    {
        $query = $this->applyTenantScope(DB::table('purchases'), 'purchases')->where('purchases.tax_amount', '>', 0);
        $this->applyGenericBranchFilter($query, 'purchases', false);
        $this->applyPurchaseDocumentScope($query);
        $purchaseDateExpression = Schema::hasColumn('purchases', 'purchase_date')
            ? 'purchases.purchase_date'
            : (Schema::hasColumn('purchases', 'date') ? 'purchases.date' : 'purchases.created_at');

        $supplierSelect = DB::raw("'N/A' as Supplier");
        $supplierSearchColumn = null;

        // Prefer vendor relation if available in current schema.
        if (
            Schema::hasColumn('purchases', 'vendor_id') &&
            Schema::hasTable('vendors') &&
            Schema::hasColumn('vendors', 'id') &&
            Schema::hasColumn('vendors', 'name')
        ) {
            $query->leftJoin('vendors', 'purchases.vendor_id', '=', 'vendors.id');
            $supplierSelect = DB::raw("COALESCE(vendors.name, 'N/A') as Supplier");
            $supplierSearchColumn = 'vendors.name';
        } elseif (
            Schema::hasColumn('purchases', 'supplier_id') &&
            Schema::hasTable('suppliers') &&
            Schema::hasColumn('suppliers', 'id')
        ) {
            $query->leftJoin('suppliers', 'purchases.supplier_id', '=', 'suppliers.id');

            if (Schema::hasColumn('suppliers', 'name')) {
                $supplierSelect = DB::raw("COALESCE(suppliers.name, 'N/A') as Supplier");
                $supplierSearchColumn = 'suppliers.name';
            } elseif (Schema::hasColumn('suppliers', 'supplier_name')) {
                $supplierSelect = DB::raw("COALESCE(suppliers.supplier_name, 'N/A') as Supplier");
                $supplierSearchColumn = 'suppliers.supplier_name';
            } elseif (Schema::hasColumn('suppliers', 'company_name')) {
                $supplierSelect = DB::raw("COALESCE(suppliers.company_name, 'N/A') as Supplier");
                $supplierSearchColumn = 'suppliers.company_name';
            }
        }

        $purchaseAmountExpression = $this->attachPurchaseItemTotals($query);
        $purchaseReferenceExpression = $this->prefixedIdExpression('PUR-', 'purchases.id');
        $query->select([
            'purchases.id as Id',
            $supplierSelect,
            DB::raw("{$purchaseDateExpression} as Date"),
            DB::raw("COALESCE(purchases.purchase_no, {$purchaseReferenceExpression}) as RefNo"),
            DB::raw("{$purchaseAmountExpression} as TotalAmount"),
            DB::raw("'N/A' as PaymentMethod"),
            DB::raw('0 as Discount'),
            'purchases.tax_amount as TaxAmount',
        ]);

        $this->applyReportDateRange(
            $query,
            $purchaseDateExpression,
            $request->input('start_date'),
            $request->input('end_date')
        );

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search, $supplierSearchColumn) {
                if ($supplierSearchColumn) {
                    $q->where($supplierSearchColumn, 'like', '%'.$search.'%');
                }
                $q->orWhere('purchases.purchase_no', 'like', '%'.$search.'%');
            });
        }

        $taxpurchases = $query->orderByDesc(DB::raw($purchaseDateExpression))
            ->get()
            ->map(fn ($item) => (array) $item);

        return $this->renderReportView('tax-purchase', compact('taxpurchases'));
    }

    public function tax_sales(Request $request)
    {
        $start_date = $request->input('start_date');
        $end_date = $request->input('end_date');
        $salesDateExpression = Schema::hasColumn('sales', 'order_date')
            ? 'sales.order_date'
            : (Schema::hasColumn('sales', 'date') ? 'sales.date' : 'sales.created_at');

        if (! $start_date || ! $end_date) {
            $latestTaxDate = $this->scopedTable('sales')
                ->where('sales.tax', '>', 0)
                ->tap(fn ($q) => $this->applyTenantScope($q, 'sales'))
                ->tap(fn ($q) => $this->applyReportableDocumentScope($q, 'sales'))
                ->max(str_replace('sales.', '', $salesDateExpression));

            $effectiveEnd = $latestTaxDate
                ? \Carbon\Carbon::parse($latestTaxDate)->endOfDay()
                : now()->endOfDay();

            $end_date = $end_date ?: $effectiveEnd->toDateString();
            $start_date = $start_date ?: $effectiveEnd->copy()->startOfMonth()->toDateString();
        }

        $query = $this->scopedTable('sales')
            ->leftJoin('customers', 'sales.customer_id', '=', 'customers.id')
            ->select([
                'sales.id as Id',
                DB::raw("COALESCE(customers.customer_name, sales.customer_name, 'Walk-in Customer') as Customer"),
                DB::raw("{$salesDateExpression} as Date"),
                'sales.invoice_no as InvoiceNo',
                'sales.total as TotalAmount',
                DB::raw("COALESCE(sales.payment_method, 'N/A') as PaymentMethod"),
                'sales.discount as Discount',
                'sales.tax as TaxAmount',
            ])
            ->where('sales.tax', '>', 0)
            ->tap(fn ($q) => $this->applyTenantScope($q, 'sales'));
        $this->applyReportableDocumentScope($query, 'sales');

        $this->applyReportDateRange($query, $salesDateExpression, $start_date, $end_date);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('sales.invoice_no', 'like', '%'.$search.'%')
                    ->orWhere('sales.customer_name', 'like', '%'.$search.'%')
                    ->orWhere('customers.customer_name', 'like', '%'.$search.'%');
            });
        }

        $taxsales = $query->orderByDesc(DB::raw($salesDateExpression))
            ->limit(2000)
            ->get()
            ->map(function ($item) {
                $row = (array) $item;
                $row['Image'] = 'avatar-01.jpg';

                return $row;
            });

        return $this->renderReportView('tax-sales', compact('taxsales'));
    }

    // ─── SUB-REPORT METHODS ──────────────────────────────────────────────

    /** P&L: Comparison (two periods) */
    public function profitLossComparison(Request $request)
    {
        $fromA = $request->input('from_a') ?: now()->startOfYear()->toDateString();
        $toA = $request->input('to_a') ?: now()->toDateString();
        $fromB = $request->input('from_b') ?: now()->subYear()->startOfYear()->toDateString();
        $toB = $request->input('to_b') ?: now()->subYear()->toDateString();

        $fetch = function (string $start, string $end) {
            $entries = $this->profitLossLedgerEntries($start, $end);
            $income = (float) $entries->where('stream', 'income')->sum('amount');
            $expense = (float) $entries->whereIn('stream', ['operating_expense', 'purchase_expense'])->sum('amount');

            return ['income' => $income, 'expense' => $expense, 'net' => $income - $expense];
        };

        $periodA = $fetch($fromA, $toA);
        $periodB = $fetch($fromB, $toB);

        return view('Reports.Reports.profit-loss-comparison', compact('periodA', 'periodB', 'fromA', 'toA', 'fromB', 'toB'));
    }

    /** P&L: Monthly Breakdown */
    public function profitLossByMonth(Request $request)
    {
        $year = (int) ($request->input('year') ?: now()->year);
        $entries = $this->profitLossLedgerEntries(
            sprintf('%04d-01-01', $year),
            sprintf('%04d-12-31', $year)
        );

        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $monthRows = $entries->filter(fn ($entry) => (int) Carbon::parse($entry->transaction_date)->month === $m);
            $income = (float) $monthRows->where('stream', 'income')->sum('amount');
            $expense = (float) $monthRows->whereIn('stream', ['operating_expense', 'purchase_expense'])->sum('amount');
            $months[$m] = ['income' => $income, 'expense' => $expense, 'net' => $income - $expense];
        }

        return view('Reports.Reports.profit-loss-by-month', compact('months', 'year'));
    }

    /** P&L: Detail (line-by-line transactions) */
    public function profitLossDetail(Request $request)
    {
        $from = $request->input('from_date') ?: now()->startOfMonth()->toDateString();
        $to = $request->input('to_date') ?: now()->toDateString();
        $entries = $this->profitLossLedgerEntries($from, $to);

        $salesRows = $entries->where('stream', 'income')
            ->map(function ($entry) {
                return (object) [
                    'party' => $entry->party ?? 'Revenue',
                    'amount' => (float) $entry->amount,
                    'txn_date' => $entry->transaction_date,
                    'reference' => $entry->reference ?: '—',
                ];
            })
            ->sortByDesc('txn_date')
            ->values();

        $expenseRows = $entries->whereIn('stream', ['operating_expense', 'purchase_expense'])
            ->map(function ($entry) {
                return (object) [
                    'party' => $entry->party ?? 'Expense',
                    'amount' => (float) $entry->amount,
                    'txn_date' => $entry->transaction_date,
                    'reference' => $entry->reference ?: '—',
                ];
            })
            ->sortByDesc('txn_date')
            ->values();

        $totalIncome = (float) $salesRows->sum('amount');
        $totalExpense = (float) $expenseRows->sum('amount');
        $netProfit = $totalIncome - $totalExpense;

        return view('Reports.Reports.profit-loss-detail', compact('salesRows', 'expenseRows', 'totalIncome', 'totalExpense', 'netProfit', 'from', 'to'));
    }

    private function receivableSales(?string $from, ?string $asOf)
    {
        $date = SalesReportingDate::expression();
        $query = Sale::withoutGlobalScopes()->select('sales.*')->selectRaw("{$date} as report_date");
        $this->applySalesScope($query, 'sales');
        $this->applyReportableDocumentScope($query, 'sales');
        if ($from) {
            $query->whereRaw("{$date} >= ?", [$from]);
        }
        if ($asOf) {
            $query->whereRaw("{$date} <= ?", [$asOf]);
        }

        return $query;
    }

    private function receivablePayments($sales, ?string $asOf)
    {
        $schema = app(SchemaColumnCache::class);
        if ($sales->isEmpty() || !$schema->hasColumn('payments', 'sale_id')) {
            return collect();
        }

        $query = DB::table('payments')->whereIntegerInRaw('sale_id', $sales->pluck('id'));
        $this->applyTenantScope($query, 'payments');
        if ($schema->hasColumn('payments', 'deleted_at')) {
            $query->whereNull('payments.deleted_at');
        }

        if ($schema->hasColumn('payments', 'status')) {
            $status = "LOWER(TRIM(COALESCE(payments.status, '')))";
            $query->whereNotIn(DB::raw($status), $this->ignoredAppliedPaymentStatuses())
                ->where(function ($applied) use ($schema, $status) {
                    $applied->whereRaw("{$status} <> 'pending'");
                    if ($schema->hasColumn('payments', 'note')) {
                        $applied->orWhere('payments.note', 'like', 'Initial POS payment via %');
                    }
                    if ($schema->hasTable('transactions')) {
                        $receipt = DB::table('transactions')->whereColumn('related_id', 'payments.id')
                            ->where('related_type', Payment::class)->where('transaction_type', Transaction::TYPE_RECEIPT)
                            ->whereNull('transactions.deleted_at')->where('debit', '>', 0);
                        $this->applyTenantScope($receipt, 'transactions');
                        $applied->orWhereExists($receipt);
                    }
                });
        }

        $date = SalesReportingDate::timestampExpression('payments.created_at');
        $query->select('sale_id')->selectRaw('SUM(amount) as total_paid')->groupBy('sale_id');
        if ($asOf) {
            $query->selectRaw("SUM(CASE WHEN {$date} <= ? THEN amount ELSE 0 END) as paid_as_of", [$asOf]);
        } else {
            $query->selectRaw('SUM(amount) as paid_as_of');
        }

        return $query->get()->keyBy('sale_id');
    }

    private function receivableInvoiceAmounts(Sale $sale, ?object $payments): array
    {
        $total = round(max(0, (float) $sale->total), 2);
        $storedBalance = (float) ($sale->balance ?? ($total - (float) ($sale->amount_paid ?? $sale->paid)));
        $currentBalance = strtolower((string) $sale->payment_status) === 'paid'
            ? 0.0
            : min($storedBalance, $total - (float) ($payments->total_paid ?? 0));
        $balance = round(min($total, max(0, $currentBalance + (float) ($payments->total_paid ?? 0)
            - (float) ($payments->paid_as_of ?? 0))), 2);

        return ['total' => $total, 'paid' => round($total - $balance, 2), 'balance' => $balance];
    }

    /** AR: Ageing Detail (per invoice with bucket) */
    public function accountsReceivableAgeingDetail(Request $request)
    {
        $filters = $request->validate(['as_of' => 'nullable|date_format:Y-m-d']);
        $asOf = $filters['as_of'] ?? now()->toDateString();
        $date = Carbon::parse($asOf);
        $rows = collect();

        $this->receivableSales(null, $asOf)->chunkById(500, function ($sales) use ($asOf, $date, $rows) {
            $payments = $this->receivablePayments($sales, $asOf);
            foreach ($sales as $sale) {
                $financials = $this->receivableInvoiceAmounts($sale, $payments->get($sale->id));
                if ($financials['balance'] < 0.005) {
                    continue;
                }

                $saleDate = $sale->report_date;
                $ageDays = max(0, (int) Carbon::parse($sale->due_date ?? $sale->delivery_date ?? $saleDate)->diffInDays($date, false));
                $bucket = match (true) {
                    $ageDays === 0 => 'Current',
                    $ageDays <= 30 => '1–30',
                    $ageDays <= 60 => '31–60',
                    $ageDays <= 90 => '61–90',
                    default => '91+',
                };
                $rows->push((object) ([
                    'invoice_no' => $sale->invoice_no, 'customer' => $sale->customer_name ?? 'Walk-in',
                    'sale_date' => $saleDate, 'age_days' => $ageDays, 'bucket' => $bucket,
                ] + $financials));
            }
        });
        $rows = $rows->sortByDesc('sale_date')->values();
        $buckets = ['Current' => 0.0, '1–30' => 0.0, '31–60' => 0.0, '61–90' => 0.0, '91+' => 0.0];
        foreach ($rows as $row) {
            $buckets[$row->bucket] += $row->balance;
        }
        $totalDue = (float) $rows->sum('balance');

        return view('Reports.Reports.accounts-receivable-ageing-detail', compact('rows', 'buckets', 'totalDue', 'asOf'));
    }

    /** Open Invoices Report */
    public function openInvoicesReport(Request $request)
    {
        $filters = $request->validate([
            'from_date' => 'nullable|date_format:Y-m-d',
            'to_date' => 'nullable|date_format:Y-m-d|after_or_equal:from_date',
        ]);
        $from = $filters['from_date'] ?? now()->startOfMonth()->toDateString();
        $to = $filters['to_date'] ?? now()->toDateString();
        $openInvoices = collect();

        $this->receivableSales($from, $to)->chunkById(500, function ($sales) use ($to, $openInvoices) {
            $payments = $this->receivablePayments($sales, $to);
            foreach ($sales as $sale) {
                $financials = $this->receivableInvoiceAmounts($sale, $payments->get($sale->id));
                if ($financials['balance'] < 0.005) {
                    continue;
                }
                $sale->setAttribute('total', $financials['total']);
                $sale->setAttribute('amount_paid', $financials['paid']);
                $sale->setAttribute('balance', $financials['balance']);
                $sale->setAttribute('payment_status', $financials['paid'] > 0 ? 'partial' : 'unpaid');
                $sale->setAttribute('sale_date', $sale->report_date);
                $openInvoices->push($sale);
            }
        });

        $totalOpen = (float) $openInvoices->sum('balance');
        $totalCount = $openInvoices->count();
        $invoices = $this->paginateCollection($openInvoices->sortByDesc('sale_date')->values(), 25, 'page', $request);

        return view('Reports.Reports.open-invoices-report', compact('invoices', 'totalOpen', 'totalCount', 'from', 'to'));
    }

    /** Sales by Customer */
    public function salesByCustomer(Request $request)
    {
        $filters = $request->validate([
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date|after_or_equal:from_date',
            'customer' => 'nullable|string|max:120',
        ]);
        $from = $filters['from_date'] ?? now()->startOfMonth()->toDateString();
        $to = $filters['to_date'] ?? now()->toDateString();
        $customerSearch = trim($filters['customer'] ?? '');
        $salesDateExpression = SalesReportingDate::expression('sales');
        $query = Sale::with(['payments', 'customer']);
        if (Schema::hasTable('sale_items')) {
            $query->with('items.product.category');
        }
        $query
            ->whereRaw("{$salesDateExpression} >= ?", [$from])
            ->whereRaw("{$salesDateExpression} <= ?", [$to]);
        $this->applySalesScope($query, 'sales');
        $this->applyReportableDocumentScope($query, 'sales');

        if ($customerSearch !== '') {
            $search = '%'.mb_strtolower($customerSearch).'%';
            $query->where(function ($customerQuery) use ($search) {
                $customerQuery->whereRaw('1 = 0');

                if (Schema::hasColumn('sales', 'customer_name')) {
                    $customerQuery->orWhereRaw("LOWER(COALESCE(sales.customer_name, '')) LIKE ?", [$search]);
                }

                if (Schema::hasColumn('sales', 'customer_id') && Schema::hasTable('customers')) {
                    $customerNameColumn = Schema::hasColumn('customers', 'customer_name')
                        ? 'customer_name'
                        : (Schema::hasColumn('customers', 'name') ? 'name' : null);
                    $customerIds = DB::table('customers')->select('id');
                    $this->applyTenantScope($customerIds, 'customers');
                    $customerIds->where(function ($customerDetails) use ($search, $customerNameColumn) {
                        if ($customerNameColumn) {
                            $customerDetails->whereRaw("LOWER({$customerNameColumn}) LIKE ?", [$search]);
                        }
                        if (Schema::hasColumn('customers', 'phone')) {
                            $customerDetails->orWhereRaw("LOWER(COALESCE(phone, '')) LIKE ?", [$search]);
                        }
                    });
                    $customerQuery->orWhereIn('sales.customer_id', $customerIds);
                }
            });
        }

        $sales = $query->get();
        $profitBySaleId = $this->productSalesProfitBySaleIds($sales->pluck('id')->map(fn ($id) => (int) $id)->all());
        $rows = $sales
            ->groupBy(fn (Sale $sale) => (int) ($sale->customer_id ?? 0) > 0
                ? 'customer:'.$sale->customer_id
                : 'name:'.trim((string) ($sale->customer_name ?: 'Walk-in')))
            ->map(function ($customerSales) use ($profitBySaleId) {
                $financials = $customerSales->map(fn (Sale $sale) => $this->normalizeInvoiceFinancials($sale));
                $itemProfit = $customerSales->map(fn (Sale $sale) => $profitBySaleId->get((int) $sale->id));
                $invoices = $customerSales
                    ->map(function (Sale $sale) {
                        $financials = $this->normalizeInvoiceFinancials($sale);
                        $items = $sale->relationLoaded('items')
                            ? $sale->items->map(function ($item) {
                                $quantity = (float) ($item->getRawOriginal('qty') ?? $item->getRawOriginal('quantity') ?? 0);
                                $unitPrice = (float) ($item->getRawOriginal('unit_price') ?? 0);
                                $lineTotal = $item->getRawOriginal('total_price')
                                    ?? $item->getRawOriginal('subtotal')
                                    ?? ($quantity * $unitPrice);

                                return [
                                    'category_name' => trim((string) ($item->product?->category?->name ?: 'Uncategorized')),
                                    'product_name' => trim((string) ($item->product?->name ?: $item->product_name ?: 'Removed product')),
                                    'sku' => trim((string) ($item->product?->sku ?? '')),
                                    'quantity' => $quantity,
                                    'unit_type' => trim((string) ($item->unit_type ?? '')),
                                    'unit_price' => $unitPrice,
                                    'line_total' => (float) $lineTotal,
                                ];
                            })->values()
                            : collect();

                        return [
                            'id' => (int) $sale->id,
                            'date' => $sale->order_date ?? $sale->created_at,
                            'invoice_no' => trim((string) ($sale->invoice_no ?: $sale->order_number)),
                            'receipt_no' => trim((string) ($sale->receipt_no ?? '')),
                            'total' => $financials['total'],
                            'items_total' => (float) $items->sum('line_total'),
                            'paid' => $financials['paid'],
                            'balance' => $financials['balance'],
                            'status' => $financials['status'],
                            'items' => $items,
                        ];
                    })
                    ->sortByDesc('date')
                    ->values();

                return (object) [
                    'customer' => trim((string) (
                        $customerSales->last()->customer_name
                        ?: $customerSales->last()->customer?->customer_name
                        ?: $customerSales->last()->customer?->name
                        ?: 'Walk-in'
                    )),
                    'invoice_count' => $customerSales->count(),
                    'items_total' => (float) $invoices->sum('items_total'),
                    'phone' => trim((string) ($customerSales->last()->customer?->phone ?? '')),
                    'invoices' => $invoices,
                    'total_amount' => (float) $financials->sum('total'),
                    'total_paid' => (float) $financials->sum('paid'),
                    'total_balance' => (float) $financials->sum('balance'),
                    'gross_profit' => (float) $itemProfit->sum(fn ($row) => (float) ($row->gross_profit ?? 0)),
                    'estimated_cost_lines' => (int) $itemProfit->sum(fn ($row) => (int) ($row->estimated_cost_lines ?? 0)),
                    'missing_cost_lines' => (int) $itemProfit->sum(fn ($row) => (int) ($row->missing_cost_lines ?? 0)),
                ];
            })
            ->sortByDesc('total_amount')
            ->values();
        $grandTotal = (float) $rows->sum('total_amount');
        $grandProfit = (float) $rows->sum('gross_profit');
        $estimatedCostLines = (int) $rows->sum('estimated_cost_lines');
        $missingCostLines = (int) $rows->sum('missing_cost_lines');

        return view('Reports.Reports.sales-by-customer', compact(
            'rows',
            'grandTotal',
            'grandProfit',
            'estimatedCostLines',
            'missingCostLines',
            'customerSearch',
            'from',
            'to'
        ));
    }

    /** Sales by Product */
    public function salesByProduct(Request $request)
    {
        $filters = $request->validate([
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date|after_or_equal:from_date',
            'sales_rep' => 'nullable|string|max:120',
            'customer' => 'nullable|string|max:120',
            'product' => 'nullable|string|max:120',
            'group_by' => 'nullable|in:product,sales_rep,customer',
        ]);
        $from = $filters['from_date'] ?? now()->startOfMonth()->toDateString();
        $to = $filters['to_date'] ?? now()->toDateString();
        $salesDateExpression = SalesReportingDate::expression('sales');

        $salesRepSearch = trim($filters['sales_rep'] ?? '');
        $customerSearch = trim($filters['customer'] ?? '');
        $productSearch = trim($filters['product'] ?? '');
        $groupBy = $filters['group_by'] ?? ($salesRepSearch !== '' ? 'sales_rep' : ($customerSearch !== '' ? 'customer' : 'product'));
        $filterByPerson = $salesRepSearch !== '' || $customerSearch !== '';
        $rows = collect();
        if (Schema::hasTable('sale_items') || Schema::hasTable('order_items') || Schema::hasTable('invoice_items')) {
            $itemsTable = Schema::hasTable('sale_items') ? 'sale_items' : (Schema::hasTable('order_items') ? 'order_items' : 'invoice_items');
            $salesJoinCol = Schema::hasColumn($itemsTable, 'sale_id') ? 'sale_id' : 'order_id';

            // Resolve optional product name and quantity columns without assuming one schema.
            $nameCol = Schema::hasColumn($itemsTable, 'product_name')
                ? "{$itemsTable}.product_name"
                : (Schema::hasColumn($itemsTable, 'name')
                    ? "{$itemsTable}.name"
                    : (Schema::hasColumn($itemsTable, 'item_name')
                        ? "{$itemsTable}.item_name"
                        : null));

            $qtyCol = Schema::hasColumn($itemsTable, 'qty')
                ? "{$itemsTable}.qty"
                : (Schema::hasColumn($itemsTable, 'quantity') ? "{$itemsTable}.quantity" : null);

            if (! $qtyCol) {
                $rows = collect();
            } else {
                $productExpr = $nameCol ? "COALESCE({$nameCol}, 'Unknown')" : "'Unknown'";
                $productIdCol = Schema::hasColumn($itemsTable, 'product_id')
                    ? "{$itemsTable}.product_id"
                    : null;
                $hasProductCatalog = $productIdCol && Schema::hasTable('products');
                $profitExpressions = $this->saleItemProfitExpressions($itemsTable);
                $revenueExpr = "SUM({$profitExpressions['revenue']})";
                $costExpr = "SUM(CASE WHEN {$profitExpressions['known_cost']} THEN {$profitExpressions['cost']} ELSE 0 END)";
                $profitExpr = "SUM(CASE WHEN {$profitExpressions['known_cost']} THEN {$profitExpressions['revenue']} - {$profitExpressions['cost']} ELSE 0 END)";

                $selects = [];
                if ($productIdCol) {
                    $selects[] = DB::raw("{$productIdCol} as product_id");
                }
                if (!$hasProductCatalog || $filterByPerson || $productSearch !== '' || $groupBy !== 'product') {
                    $displayName = $hasProductCatalog ? "COALESCE(products.name, {$productExpr})" : $productExpr;
                    $selects[] = DB::raw($productIdCol ? "MAX({$displayName}) as product" : "{$displayName} as product");
                }
                $selects = array_merge($selects, [
                    DB::raw("SUM(COALESCE({$qtyCol}, 0)) as qty_sold"),
                    DB::raw("{$revenueExpr} as revenue"),
                    DB::raw("{$costExpr} as cost"),
                    DB::raw("{$profitExpr} as gross_profit"),
                    DB::raw("SUM(CASE WHEN {$profitExpressions['estimated_cost']} THEN 1 ELSE 0 END) as estimated_cost_lines"),
                    DB::raw("SUM(CASE WHEN {$profitExpressions['missing_cost']} THEN 1 ELSE 0 END) as missing_cost_lines"),
                ]);

                $query = DB::table($itemsTable)
                    ->join('sales', "{$itemsTable}.{$salesJoinCol}", '=', 'sales.id')
                    ->select($selects)
                    ->whereRaw("{$salesDateExpression} >= ?", [$from])
                    ->whereRaw("{$salesDateExpression} <= ?", [$to])
                    ->orderByDesc(DB::raw($revenueExpr));
                if ($hasProductCatalog) {
                    $query->leftJoin('products', "{$itemsTable}.product_id", '=', 'products.id');
                }
                if ($productIdCol) {
                    $query->groupBy($productIdCol);
                } else {
                    $query->groupBy(DB::raw($productExpr));
                }

                $this->groupProductSalesByPerson($query, $groupBy);

                // Scope via the sales table to prevent cross-tenant or cross-branch data leakage.
                $this->applySalesScope($query, 'sales');
                $this->applyReportableDocumentScope($query, 'sales');

                if ($salesRepSearch !== '') {
                    if (Schema::hasColumn('sales', 'user_id') && Schema::hasTable('users')) {
                        $query->whereIn('sales.user_id', DB::table('users')->select('id')
                            ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($salesRepSearch).'%']));
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                }
                if ($customerSearch !== '') {
                    $match = '%'.mb_strtolower($customerSearch).'%';
                    $query->where(function ($customer) use ($match) {
                        $customer->whereRaw('1 = 0');
                        if (Schema::hasColumn('sales', 'customer_name')) {
                            $customer->orWhereRaw('LOWER(sales.customer_name) LIKE ?', [$match]);
                        }
                        if (Schema::hasColumn('sales', 'customer_id') && Schema::hasColumn('customers', 'customer_name')) {
                            $customers = DB::table('customers')->select('id')->whereRaw('LOWER(customer_name) LIKE ?', [$match]);
                            $this->applyTenantScope($customers, 'customers');
                            $customer->orWhereIn('sales.customer_id', $customers);
                        }
                    });
                }
                if ($productSearch !== '') {
                    $match = '%'.mb_strtolower($productSearch).'%';
                    $query->where(function ($product) use ($match, $productExpr, $hasProductCatalog) {
                        $product->whereRaw("LOWER({$productExpr}) LIKE ?", [$match]);
                        if ($hasProductCatalog) {
                            $product->orWhereRaw('LOWER(products.name) LIKE ?', [$match]);
                            if (Schema::hasColumn('products', 'sku')) {
                                $product->orWhereRaw('LOWER(products.sku) LIKE ?', [$match]);
                            }
                        }
                    });
                }

                $salesRows = $query->get();
                if ($hasProductCatalog && !$filterByPerson && $productSearch === '' && $groupBy === 'product') {
                    $salesByProductId = $salesRows->keyBy(fn ($row) => (string) $row->product_id);
                    $productsQuery = DB::table('products')->select('id', 'name');
                    $this->applyTenantScope($productsQuery, 'products');
                    if (Schema::hasColumn('products', 'deleted_at')) {
                        $productsQuery->whereNull('deleted_at');
                    }

                    $rows = $productsQuery->get()
                        ->map(function ($product) use ($salesByProductId) {
                            $sale = $salesByProductId->get((string) $product->id);

                            return (object) [
                                'product_id' => $product->id,
                                'product' => $product->name ?? 'Unknown',
                                'qty_sold' => (float) ($sale->qty_sold ?? 0),
                                'revenue' => (float) ($sale->revenue ?? 0),
                                'cost' => (float) ($sale->cost ?? 0),
                                'gross_profit' => (float) ($sale->gross_profit ?? 0),
                                'estimated_cost_lines' => (int) ($sale->estimated_cost_lines ?? 0),
                                'missing_cost_lines' => (int) ($sale->missing_cost_lines ?? 0),
                            ];
                        })
                        ->sortByDesc('revenue')
                        ->values();
                } else {
                    $rows = $salesRows;
                }
            }
        }
        $grandTotal = (float) $rows->sum('revenue');
        $grandCost = (float) $rows->sum('cost');
        $grandProfit = (float) $rows->sum('gross_profit');
        $estimatedCostLines = (int) $rows->sum('estimated_cost_lines');
        $missingCostLines = (int) $rows->sum('missing_cost_lines');

        return view('Reports.Reports.sales-by-product', compact(
            'rows',
            'grandTotal',
            'grandCost',
            'grandProfit',
            'estimatedCostLines',
            'missingCostLines',
            'from',
            'to',
            'salesRepSearch',
            'customerSearch',
            'productSearch',
            'groupBy'
        ));
    }

    public function salesByProductTrace(Request $request, int $product)
    {
        $filters = $request->validate([
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date|after_or_equal:from_date',
            'customer' => 'nullable|string|max:120',
            'invoice' => 'nullable|string|max:120',
        ]);
        $from = $filters['from_date'] ?? now()->startOfMonth()->toDateString();
        $to = $filters['to_date'] ?? now()->toDateString();

        $productQuery = DB::table('products')->where('id', $product);
        $this->applyTenantScope($productQuery, 'products');
        $productRecord = $productQuery->first();
        abort_if(! $productRecord, 404);

        $quantityColumn = Schema::hasColumn('sale_items', 'qty')
            ? 'sale_items.qty'
            : 'sale_items.quantity';
        $salesDateExpression = SalesReportingDate::expression('sales');
        $query = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->leftJoin('users as sales_rep', 'sales.user_id', '=', 'sales_rep.id')
            ->where('sale_items.product_id', $product)
            ->whereRaw("{$salesDateExpression} >= ?", [$from])
            ->whereRaw("{$salesDateExpression} <= ?", [$to])
            ->select([
                'sale_items.id as line_id',
                'sale_items.sale_id',
                'sales.invoice_no',
                'sales.receipt_no',
                'sales.customer_name',
                'sales_rep.name as sales_rep',
                'sale_items.unit_price',
            ])
            ->selectRaw("COALESCE({$quantityColumn}, 0) as quantity")
            ->selectRaw("{$salesDateExpression} as sale_date")
            ->orderByDesc(DB::raw($salesDateExpression))
            ->orderByDesc('sales.id')
            ->orderByDesc('sale_items.id');

        $this->applySalesScope($query, 'sales');
        $this->applyReportableDocumentScope($query, 'sales');

        $customerSearch = trim($filters['customer'] ?? '');
        if ($customerSearch !== '') {
            $query->whereRaw('LOWER(COALESCE(sales.customer_name, ?)) LIKE ?', [
                'Walk-in Customer',
                '%'.mb_strtolower($customerSearch).'%',
            ]);
        }

        $invoiceSearch = trim($filters['invoice'] ?? '');
        if ($invoiceSearch !== '') {
            $query->where(function ($reference) use ($invoiceSearch) {
                $match = '%'.mb_strtolower($invoiceSearch).'%';
                $reference->whereRaw('LOWER(sales.invoice_no) LIKE ?', [$match])
                    ->orWhereRaw('LOWER(COALESCE(sales.receipt_no, \'\')) LIKE ?', [$match]);
            });
        }

        $totalQuantity = (float) (clone $query)->sum(DB::raw("COALESCE({$quantityColumn}, 0)"));
        $rows = $query->paginate(50)->withQueryString();

        return view('Reports.Reports.sales-by-product-trace', [
            'product' => $productRecord,
            'rows' => $rows,
            'totalQuantity' => $totalQuantity,
            'from' => $from,
            'to' => $to,
            'customerSearch' => $customerSearch,
            'invoiceSearch' => $invoiceSearch,
        ]);
    }

    private function groupProductSalesByPerson($query, string $groupBy): void
    {
        if ($groupBy === 'sales_rep') {
            if (Schema::hasColumn('sales', 'user_id') && Schema::hasTable('users')) {
                $query->leftJoin('users as sales_rep', 'sales.user_id', '=', 'sales_rep.id')
                    ->groupBy('sales.user_id')
                    ->selectRaw("MAX(COALESCE(sales_rep.name, 'Unassigned')) as report_person");
            } else {
                $query->selectRaw("'Unassigned' as report_person");
            }
        }

        if ($groupBy === 'customer') {
            $saleName = Schema::hasColumn('sales', 'customer_name') ? "NULLIF(TRIM(sales.customer_name), '')" : 'NULL';
            $names = [$saleName, "'Walk-in'"];
            if (Schema::hasColumn('sales', 'customer_id')) {
                $query->groupBy('sales.customer_id')
                    ->groupByRaw("CASE WHEN COALESCE(sales.customer_id, 0) = 0 THEN LOWER({$saleName}) ELSE NULL END");

                if (Schema::hasColumn('customers', 'customer_name')) {
                    $query->leftJoin('customers as report_customer', function ($join) {
                        $join->on('sales.customer_id', '=', 'report_customer.id');
                        if (Schema::hasColumn('customers', 'company_id') && Schema::hasColumn('sales', 'company_id')) {
                            $join->on('sales.company_id', '=', 'report_customer.company_id');
                        }
                    });
                    array_unshift($names, "NULLIF(TRIM(report_customer.customer_name), '')");
                }
            } elseif ($saleName !== 'NULL') {
                $query->groupByRaw("LOWER({$saleName})");
            }

            $query->selectRaw('MAX(COALESCE('.implode(', ', $names).')) as report_person');
        }
    }

    private function productSalesProfitBySaleIds(array $saleIds)
    {
        if (
            $saleIds === []
            || !Schema::hasTable('sale_items')
            || !Schema::hasColumn('sale_items', 'sale_id')
            || !Schema::hasColumn('sale_items', 'product_id')
        ) {
            return collect();
        }

        $expressions = $this->saleItemProfitExpressions('sale_items');
        if ($expressions['quantity'] === '0') {
            return collect();
        }

        $query = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->whereIn('sales.id', $saleIds)
            ->whereNotNull('sale_items.product_id')
            ->select('sale_items.sale_id')
            ->selectRaw(
                'SUM(CASE WHEN '.$expressions['known_cost'].' THEN '.$expressions['revenue'].' - '.$expressions['cost'].' ELSE 0 END) as gross_profit'
            )
            ->selectRaw(
                'SUM(CASE WHEN '.$expressions['estimated_cost'].' THEN 1 ELSE 0 END) as estimated_cost_lines'
            )
            ->selectRaw(
                'SUM(CASE WHEN '.$expressions['missing_cost'].' THEN 1 ELSE 0 END) as missing_cost_lines'
            )
            ->groupBy('sale_items.sale_id');
        if (Schema::hasTable('products')) {
            $query->leftJoin('products', 'sale_items.product_id', '=', 'products.id');
        }
        $this->applySalesScope($query, 'sales');
        $this->applyReportableDocumentScope($query, 'sales');

        return $query->get()->keyBy(fn ($row) => (int) $row->sale_id);
    }

    private function saleItemProfitExpressions(string $itemsTable): array
    {
        $qtyColumn = Schema::hasColumn($itemsTable, 'qty')
            ? 'qty'
            : (Schema::hasColumn($itemsTable, 'quantity') ? 'quantity' : null);
        $quantity = $qtyColumn ? "COALESCE({$itemsTable}.{$qtyColumn}, 0)" : '0';
        $unitPrice = Schema::hasColumn($itemsTable, 'unit_price')
            ? "COALESCE({$itemsTable}.unit_price, 0)"
            : '0';
        $base = Schema::hasColumn($itemsTable, 'subtotal')
            ? "COALESCE(NULLIF({$itemsTable}.subtotal, 0), ({$quantity} * {$unitPrice}), 0)"
            : "({$quantity} * {$unitPrice})";

        if (Schema::hasColumn($itemsTable, 'discount_type') && Schema::hasColumn($itemsTable, 'discount_value')) {
            $discount = "CASE
                WHEN LOWER(COALESCE({$itemsTable}.discount_type, '')) = 'fixed'
                    THEN CASE WHEN COALESCE({$itemsTable}.discount_value, 0) > {$base} THEN {$base} ELSE COALESCE({$itemsTable}.discount_value, 0) END
                ELSE {$base} * COALESCE({$itemsTable}.discount, 0) / 100
            END";
        } elseif (Schema::hasColumn($itemsTable, 'discount')) {
            $discount = "{$base} * COALESCE({$itemsTable}.discount, 0) / 100";
        } else {
            $discount = '0';
        }
        $revenue = "CASE WHEN ({$base} - {$discount}) > 0 THEN ({$base} - {$discount}) ELSE 0 END";
        $hasProductReference = Schema::hasColumn($itemsTable, 'product_id');
        $productCostColumn = $hasProductReference && Schema::hasTable('products') && Schema::hasColumn('products', 'purchase_price')
            ? 'purchase_price'
            : ($hasProductReference && Schema::hasTable('products') && Schema::hasColumn('products', 'cost_price') ? 'cost_price' : null);
        $fallbackCost = '0';
        $legacyCostKnown = '0 = 1';
        $legacyCostEstimated = '0 = 1';
        if ($productCostColumn) {
            $stockUnits = InventoryQuantity::saleStockUnitsExpression($itemsTable, 'products');
            $saleUnitRatio = "CASE WHEN {$quantity} > 0 THEN ({$stockUnits}) / {$quantity} ELSE 0 END";
            $fallbackCost = "COALESCE(products.{$productCostColumn}, 0) * ({$saleUnitRatio})";
            $legacyCostKnown = "COALESCE(products.{$productCostColumn}, 0) > 0";
            $legacyCostEstimated = $legacyCostKnown;
        }

        $hasCostSnapshot = Schema::hasColumn($itemsTable, 'unit_cost');
        $unitCost = $hasCostSnapshot
            ? "CASE WHEN {$itemsTable}.unit_cost IS NOT NULL THEN {$itemsTable}.unit_cost ELSE {$fallbackCost} END"
            : $fallbackCost;
        $cost = "({$unitCost} * {$quantity})";
        $snapshotCostKnown = $hasCostSnapshot ? "{$itemsTable}.unit_cost IS NOT NULL" : '0 = 1';
        $knownCost = "({$snapshotCostKnown} OR {$legacyCostKnown})";
        $estimatedCost = $hasCostSnapshot
            ? "({$itemsTable}.unit_cost IS NULL AND {$legacyCostEstimated})"
            : $legacyCostEstimated;
        $missingCost = "NOT {$knownCost}";

        return [
            'quantity' => $quantity,
            'revenue' => $revenue,
            'cost' => $cost,
            'known_cost' => $knownCost,
            'estimated_cost' => $estimatedCost,
            'missing_cost' => $missingCost,
        ];
    }

    /** Sales Summary */
    public function salesSummary(Request $request)
    {
        $from = $request->input('from_date') ?: now()->startOfMonth()->toDateString();
        $to = $request->input('to_date') ?: now()->toDateString();
        $salesDateExpression = SalesReportingDate::expression('sales');

        $query = Sale::with('payments')
            ->whereRaw("{$salesDateExpression} >= ?", [$from])
            ->whereRaw("{$salesDateExpression} <= ?", [$to]);
        $this->applySalesScope($query, 'sales');
        $this->applyReportableDocumentScope($query, 'sales');

        $sales = $query->get();
        $financials = $sales->map(fn (Sale $sale) => $this->normalizeInvoiceFinancials($sale));
        $totalSales = (float) $financials->sum('total');
        $totalPaid = (float) $financials->sum('paid');
        $totalBalance = (float) $financials->sum('balance');
        $totalCount = $financials->count();
        $avgSale = $totalCount > 0 ? $totalSales / $totalCount : 0;

        $byStatus = $financials
            ->groupBy('status')
            ->map(fn ($rows) => [
                'count' => $rows->count(),
                'total' => (float) $rows->sum('total'),
            ]);

        return view('Reports.Reports.sales-summary', compact('totalSales', 'totalPaid', 'totalBalance', 'totalCount', 'avgSale', 'byStatus', 'from', 'to'));
    }

    /** Purchase by Supplier */
    public function purchaseBySupplier(Request $request)
    {
        $from = $request->input('from_date') ?: now()->startOfMonth()->toDateString();
        $to = $request->input('to_date') ?: now()->toDateString();

        $rows = collect();
        if (Schema::hasTable('purchases')) {
            $dateCol = Schema::hasColumn('purchases', 'purchase_date') ? 'purchase_date'
                : (Schema::hasColumn('purchases', 'date') ? 'date' : 'created_at');
            if (Schema::hasColumn('purchases', 'total_amount') || Schema::hasColumn('purchases', 'amount') || Schema::hasTable('purchase_items')) {
                $query = DB::table('purchases');
                $amountExpression = $this->attachPurchaseItemTotals($query);
                if (Schema::hasTable('suppliers') && Schema::hasColumn('purchases', 'supplier_id')) {
                    $sNameCol = Schema::hasColumn('suppliers', 'name') ? 'name' : (Schema::hasColumn('suppliers', 'supplier_name') ? 'supplier_name' : 'company_name');
                    $query->leftJoin('suppliers', 'purchases.supplier_id', '=', 'suppliers.id')
                        ->select(DB::raw("COALESCE(suppliers.{$sNameCol},'Unknown') as supplier"), DB::raw('COUNT(*) as order_count'), DB::raw("SUM({$amountExpression}) as total_amount"))
                        ->groupBy(DB::raw("COALESCE(suppliers.{$sNameCol},'Unknown')"));
                } else {
                    $query->select(DB::raw("'Unknown' as supplier"), DB::raw('COUNT(*) as order_count'), DB::raw("SUM({$amountExpression}) as total_amount"));
                }
                $this->applyTenantScope($query, 'purchases');
                $this->applyGenericBranchFilter($query, 'purchases', false);
                $this->applyPurchaseDocumentScope($query);
                $this->applyReportDateRange($query, "purchases.{$dateCol}", $from, $to);
                $rows = $query->orderByDesc(DB::raw("SUM({$amountExpression})"))->get();
            }
        }
        $grandTotal = (float) $rows->sum('total_amount');

        return view('Reports.Reports.purchase-by-supplier', compact('rows', 'grandTotal', 'from', 'to'));
    }

    /** Purchase Summary */
    public function purchaseSummary(Request $request)
    {
        $from = $request->input('from_date') ?: now()->startOfMonth()->toDateString();
        $to = $request->input('to_date') ?: now()->toDateString();

        $totalAmount = 0.0;
        $totalCount = 0;
        if (Schema::hasTable('purchases')) {
            $dateCol = Schema::hasColumn('purchases', 'purchase_date') ? 'purchase_date'
                : (Schema::hasColumn('purchases', 'date') ? 'date' : 'created_at');
            if (Schema::hasColumn('purchases', 'total_amount') || Schema::hasColumn('purchases', 'amount') || Schema::hasTable('purchase_items')) {
                $query = $this->applyTenantScope(DB::table('purchases'), 'purchases');
                $this->applyGenericBranchFilter($query, 'purchases', false);
                $this->applyPurchaseDocumentScope($query);
                $this->applyReportDateRange($query, "purchases.{$dateCol}", $from, $to);
                $amountExpression = $this->attachPurchaseItemTotals($query);
                $totalAmount = (float) (clone $query)->sum(DB::raw($amountExpression));
                $totalCount = (int) (clone $query)->count('purchases.id');
            }
        }
        $avgPurchase = $totalCount > 0 ? $totalAmount / $totalCount : 0;

        return view('Reports.Reports.purchase-summary', compact('totalAmount', 'totalCount', 'avgPurchase', 'from', 'to'));
    }

    /** Expense by Category */
    public function expenseByCategory(Request $request)
    {
        $from = $request->input('from_date') ?: now()->startOfMonth()->toDateString();
        $to = $request->input('to_date') ?: now()->toDateString();

        $rows = $this->scopedTable('expenses')
            ->select(DB::raw("COALESCE(category,'General') as category"), DB::raw('COUNT(*) as cnt'), DB::raw('SUM(amount) as total'))
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->groupBy(DB::raw("COALESCE(category,'General')"))
            ->orderByDesc(DB::raw('SUM(amount)'))
            ->tap(fn ($query) => $this->applyReportableDocumentScope($query, 'expenses'))
            ->get();

        $grandTotal = (float) $rows->sum('total');

        return view('Reports.Reports.expense-by-category', compact('rows', 'grandTotal', 'from', 'to'));
    }

    /** Expense Trend (monthly) */
    public function expenseTrend(Request $request)
    {
        $year = (int) ($request->input('year') ?: now()->year);
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $start = sprintf('%04d-%02d-01 00:00:00', $year, $m);
            $end = sprintf('%04d-%02d-%02d 23:59:59', $year, $m, cal_days_in_month(CAL_GREGORIAN, $m, $year));
            $total = Schema::hasTable('expenses')
                ? (float) $this->scopedTable('expenses')
                    ->whereBetween('created_at', [$start, $end])
                    ->tap(fn ($query) => $this->applyReportableDocumentScope($query, 'expenses'))
                    ->sum('amount')
                : 0.0;
            $months[$m] = $total;
        }
        $grandTotal = array_sum($months);

        return view('Reports.Reports.expense-trend', compact('months', 'year', 'grandTotal'));
    }

    /** Stock Valuation */
    public function stockValuation(Request $request)
    {
        $activeBranch = $this->getActiveBranchContext();
        $valuation = app(\App\Support\StockValuation::class);
        $query = $valuation->rowsQuery(
            (int) (session('current_tenant_id') ?? Auth::user()?->company_id ?? 0),
            (int) (Auth::id() ?? 0),
            $activeBranch
        );
        $rows = collect();
        $summary = $valuation->summary($query ? clone $query : null);
        if ($query) {
            $hasCategories = Schema::hasTable('categories') && Schema::hasColumn('products', 'category_id');
            $category = $hasCategories
                ? "COALESCE(categories.name, 'Uncategorized')"
                : (Schema::hasColumn('products', 'category') ? "COALESCE(products.category, 'Uncategorized')" : "'Uncategorized'");
            if ($hasCategories) {
                $query->leftJoin('categories', 'products.category_id', '=', 'categories.id');
            }
            $rows = $query->addSelect(DB::raw("{$category} as category"))
                ->orderByDesc('total_value')
                ->get();
        }
        $totalValue = $summary['value'];
        $totalQty = $summary['quantity'];

        return view('Reports.Reports.stock-valuation', compact('rows', 'totalValue', 'totalQty'));
    }

    /** Expected gross profit on stock currently on hand at retail price. */
    public function expectedStockProfit(Request $request)
    {
        $query = app(\App\Support\StockValuation::class)->rowsQuery(
            (int) (session('current_tenant_id') ?? Auth::user()?->company_id ?? 0),
            (int) (Auth::id() ?? 0),
            $this->getActiveBranchContext()
        );

        $rows = $query ? $query->orderBy('products.name')->get() : collect();
        $summary = [
            'quantity' => 0.0,
            'cost' => 0.0,
            'revenue' => 0.0,
            'profit' => 0.0,
            'incomplete_products' => 0,
        ];

        foreach ($rows as $row) {
            $row->selling_price = (float) (($row->retail_price ?? 0) ?: ($row->price ?? 0));
            $row->unit_cost = (float) $row->unit_cost;
            $row->qty = (float) $row->qty;
            $row->has_complete_pricing = $row->unit_cost > 0 && $row->selling_price > 0;
            $row->expected_revenue = $row->has_complete_pricing ? $row->qty * $row->selling_price : null;
            $row->expected_profit = $row->has_complete_pricing ? $row->qty * ($row->selling_price - $row->unit_cost) : null;

            $summary['quantity'] += $row->qty;
            if ($row->has_complete_pricing) {
                $summary['cost'] += $row->qty * $row->unit_cost;
                $summary['revenue'] += $row->expected_revenue;
                $summary['profit'] += $row->expected_profit;
            } else {
                $summary['incomplete_products']++;
            }
        }

        return view('Reports.Reports.expected-stock-profit', compact('rows', 'summary'));
    }

    /** Stock by Category */
    public function stockByCategory(Request $request)
    {
        $activeBranch = $this->getActiveBranchContext();
        $rows = collect();
        if (Schema::hasTable('products')) {
            $qtyCol = $this->productStockColumn('products');
            $costExpr = $this->productCostExpression('products');
            if ($qtyCol) {
                $hasCategories = Schema::hasTable('categories') && Schema::hasColumn('products', 'category_id');
                $catExpr = $hasCategories
                    ? "COALESCE(categories.name, 'Uncategorized')"
                    : (Schema::hasColumn('products', 'category') ? "COALESCE(products.category,'Uncategorized')" : "'Uncategorized'");
                $qtyExpr = "COALESCE({$qtyCol}, 0)";
                $query = DB::table('products')
                    ->select(DB::raw("{$catExpr} as category"));
                if ($hasCategories) {
                    $query->leftJoin('categories', 'products.category_id', '=', 'categories.id');
                }
                $this->applyTenantScope($query, 'products');

                if (
                    (! empty($activeBranch['id']) || ! empty($activeBranch['name']))
                    && Schema::hasTable('product_branch_stocks')
                    && Schema::hasColumn('product_branch_stocks', 'quantity')
                ) {
                    $query->leftJoin('product_branch_stocks', function ($join) use ($activeBranch) {
                        $join->on('product_branch_stocks.product_id', '=', 'products.id')
                            ->where(function ($branchJoin) use ($activeBranch) {
                                if (! empty($activeBranch['id']) && Schema::hasColumn('product_branch_stocks', 'branch_id')) {
                                    $branchJoin->where('product_branch_stocks.branch_id', (string) $activeBranch['id']);
                                }

                                if (! empty($activeBranch['name']) && Schema::hasColumn('product_branch_stocks', 'branch_name')) {
                                    $method = ! empty($activeBranch['id']) && Schema::hasColumn('product_branch_stocks', 'branch_id') ? 'orWhere' : 'where';
                                    $branchJoin->{$method}('product_branch_stocks.branch_name', (string) $activeBranch['name']);
                                }
                            });
                    });
                    $qtyExpr = "COALESCE(product_branch_stocks.quantity, {$qtyCol}, 0)";
                }

                $query->addSelect(
                    DB::raw('COUNT(*) as product_count'),
                    DB::raw("SUM({$qtyExpr}) as total_qty"),
                    DB::raw("SUM({$qtyExpr} * {$costExpr}) as total_value")
                )
                    ->groupBy(DB::raw($catExpr))
                    ->orderByDesc(DB::raw("SUM({$qtyExpr} * {$costExpr})"));

                $rows = $query->get();
            }
        }
        $grandValue = (float) $rows->sum('total_value');

        return view('Reports.Reports.stock-by-category', compact('rows', 'grandValue'));
    }

    /** Tax Summary (combined) */
    public function taxSummary(Request $request)
    {
        $from = $request->input('from_date') ?: now()->startOfMonth()->toDateString();
        $to = $request->input('to_date') ?: now()->toDateString();

        $salesDateExpression = 'created_at';
        if (Schema::hasTable('sales')) {
            $salesDateExpression = Schema::hasColumn('sales', 'order_date') ? 'order_date'
                : (Schema::hasColumn('sales', 'date') ? 'date' : 'created_at');
        }

        $taxOnSales = 0.0;
        $taxOnPurchases = 0.0;
        if (Schema::hasTable('sales') && Schema::hasColumn('sales', 'tax')) {
            $q = $this->scopedTable('sales');
            $this->applyReportDateRange($q, "sales.{$salesDateExpression}", $from, $to);
            $this->applySalesScope($q, 'sales');
            $this->applyReportableDocumentScope($q, 'sales');
            $taxOnSales = (float) $q->sum('tax');
        }
        if (Schema::hasTable('purchases')) {
            $dateC = Schema::hasColumn('purchases', 'purchase_date')
                ? 'purchase_date'
                : (Schema::hasColumn('purchases', 'date') ? 'date' : 'created_at');
            $purchaseTaxColumn = Schema::hasColumn('purchases', 'tax_amount')
                ? 'tax_amount'
                : (Schema::hasColumn('purchases', 'tax') ? 'tax' : null);

            if ($purchaseTaxColumn) {
                $q = $this->applyTenantScope(DB::table('purchases'), 'purchases');
                $this->applyGenericBranchFilter($q, 'purchases', false);
                $this->applyPurchaseDocumentScope($q);
                $this->applyReportDateRange($q, "purchases.{$dateC}", $from, $to);
                $taxOnPurchases = (float) $q->sum($purchaseTaxColumn);
            }
        }
        $netTaxLiability = $taxOnSales - $taxOnPurchases;

        return view('Reports.Reports.tax-summary', compact('taxOnSales', 'taxOnPurchases', 'netTaxLiability', 'from', 'to'));
    }
}
