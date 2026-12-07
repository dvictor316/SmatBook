<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\SupplierPayment;
use App\Models\Bank;
use App\Models\Account;
use App\Models\Transaction;
use App\Support\LedgerService;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;

class SupplierController extends Controller
{
    private function purchaseGrossTotal($purchase): float
    {
        return $purchase->payableAmount();
    }

    private function supplierPaymentQueryForSupplier(int $supplierId)
    {
        $query = SupplierPayment::query()->where('supplier_id', $supplierId);
        $this->applyTenantScope($query, 'supplier_payments');
        return $query;
    }

    private function openingBalancePaidTotal(int $supplierId): float
    {
        if (!Schema::hasTable('supplier_payments')) {
            return 0.0;
        }

        return round((float) $this->supplierPaymentQueryForSupplier($supplierId)
            ->whereNull('purchase_id')
            ->sum('amount'), 2);
    }

    private function resolvePurchasePaidAmount($purchase): float
    {
        $paidFromColumn = Schema::hasColumn('purchases', 'paid_amount')
            ? (float) ($purchase->paid_amount ?? 0)
            : 0.0;

        if (!Schema::hasTable('supplier_payments') || empty($purchase->id)) {
            return round(max(0, $paidFromColumn), 2);
        }

        $paidFromPayments = (float) $this->supplierPaymentQueryForSupplier((int) $purchase->supplier_id)
            ->where('purchase_id', $purchase->id)
            ->sum('amount');

        return round(max($paidFromColumn, $paidFromPayments), 2);
    }

    private function resolvePurchaseOutstandingAmount($purchase): float
    {
        $grossTotal = $this->purchaseGrossTotal($purchase);
        $paidAmount = $this->resolvePurchasePaidAmount($purchase);
        return round(max(0, $grossTotal - $paidAmount), 2);
    }

    private function applyTenantScope($query, string $table = 'suppliers')
    {
        $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
        $userId = (int) (auth()->id() ?? 0);
        $activeBranch = $this->getActiveBranchContext();
        $branchId = trim((string) ($activeBranch['id'] ?? ''));
        $branchName = trim((string) ($activeBranch['name'] ?? ''));

        if ($companyId > 0 && Schema::hasColumn($table, 'company_id')) {
            $query->where("{$table}.company_id", $companyId);
        } elseif ($userId > 0 && Schema::hasColumn($table, 'user_id')) {
            $query->where("{$table}.user_id", $userId);
        }

        if ($branchId !== '' || $branchName !== '') {
            $query->where(function ($sub) use ($table, $branchId, $branchName) {
                if ($branchId !== '' && Schema::hasColumn($table, 'branch_id')) {
                    $sub->where("{$table}.branch_id", $branchId);
                }
                if ($branchName !== '' && Schema::hasColumn($table, 'branch_name')) {
                    $sub->orWhere("{$table}.branch_name", $branchName);
                }
            });
        }

        return $query;
    }

    private function resolveNameColumn(): string
    {
        foreach (['name', 'supplier_name', 'company_name'] as $column) {
            if (Schema::hasColumn('suppliers', $column)) {
                return $column;
            }
        }

        return 'name';
    }

    private function getActiveBranchContext(): array
    {
        $branchId = session('active_branch_id') ? (string) session('active_branch_id') : null;
        $branchName = session('active_branch_name') ? (string) session('active_branch_name') : null;

        if (!$branchId && !$branchName && Schema::hasTable('settings')) {
            $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id ?? 0);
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

    private function supplierPaymentSources($banks)
    {
        $sources = collect();

        foreach ($banks as $bank) {
            $sources->push((object) [
                'value' => 'bank:' . $bank->id,
                'type' => 'Bank',
                'label' => (string) ($bank->name ?? ('Bank #' . $bank->id)),
                'balance' => (float) ($bank->balance ?? 0),
            ]);
        }

        if (Schema::hasTable('accounts')) {
            $accountsQuery = Account::query()
                ->where('type', Account::TYPE_ASSET)
                ->where(function ($query) {
                    $query->where('sub_type', 'Cash & Bank')
                        ->orWhere('name', 'like', '%cash%')
                        ->orWhere('name', 'like', '%bank%')
                        ->orWhere('name', 'like', '%wallet%');
                })
                ->orderBy('name');

            $this->applyTenantScope($accountsQuery, 'accounts');

            if (Schema::hasColumn('accounts', 'is_active')) {
                $accountsQuery->where(function ($query) {
                    $query->whereNull('is_active')->orWhere('is_active', true);
                });
            }

            foreach ($accountsQuery->get() as $account) {
                $sources->push((object) [
                    'value' => 'account:' . $account->id,
                    'type' => 'Account',
                    'label' => trim((string) (($account->code ? $account->code . ' - ' : '') . $account->name)),
                    'balance' => (float) ($account->current_balance ?? $account->opening_balance ?? 0),
                ]);
            }
        }

        return $sources->unique('value')->values();
    }

    private function resolveSupplierPaymentSource(Request $request): array
    {
        $value = trim((string) $request->input('payment_source', ''));
        if ($value === '' && $request->filled('bank_id')) {
            $value = 'bank:' . $request->input('bank_id');
        }

        $bank = null;
        $account = null;
        $balance = null;

        if (str_starts_with($value, 'bank:') && Schema::hasTable('banks')) {
            $bankQuery = Bank::query();
            $this->applyTenantScope($bankQuery, 'banks');
            $bank = $bankQuery->find((int) substr($value, 5));
            $balance = $bank && Schema::hasColumn('banks', 'balance') ? (float) $bank->balance : null;
        }

        if (str_starts_with($value, 'account:') && Schema::hasTable('accounts')) {
            $accountQuery = Account::query();
            $this->applyTenantScope($accountQuery, 'accounts');
            $account = $accountQuery->find((int) substr($value, 8));
            $balance = $account ? (float) ($account->current_balance ?? $account->opening_balance ?? 0) : null;
        }

        return compact('bank', 'account', 'balance');
    }

    private function supplierPaymentSourcePayload(?Bank $bank, ?Account $account, ?float &$sourceBalanceCursor, float $amount): array
    {
        $payload = ['bank_id' => $bank?->id];

        if (Schema::hasColumn('supplier_payments', 'account_id')) {
            $payload['account_id'] = $account?->id;
        }

        if ($sourceBalanceCursor !== null && Schema::hasColumn('supplier_payments', 'source_balance_before')) {
            $payload['source_balance_before'] = round($sourceBalanceCursor, 2);
        }

        if ($sourceBalanceCursor !== null && Schema::hasColumn('supplier_payments', 'source_balance_after')) {
            $sourceBalanceCursor = round($sourceBalanceCursor - $amount, 2);
            $payload['source_balance_after'] = $sourceBalanceCursor;
        }

        return $payload;
    }

    public function index(Request $request)
    {
        $query = Supplier::query()->latest();
        $this->applyTenantScope($query);

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $nameColumn = $this->resolveNameColumn();
            $query->where(function ($builder) use ($search, $nameColumn) {
                $builder->where($nameColumn, 'like', "%{$search}%");
                if (Schema::hasColumn('suppliers', 'email')) {
                    $builder->orWhere('email', 'like', "%{$search}%");
                }
                if (Schema::hasColumn('suppliers', 'phone')) {
                    $builder->orWhere('phone', 'like', "%{$search}%");
                }
                if (Schema::hasColumn('suppliers', 'address')) {
                    $builder->orWhere('address', 'like', "%{$search}%");
                }
            });
        }

        $suppliers = $query->paginate(\App\Support\PageSize::resolve())->withQueryString();
        $outstandingBySupplier = $this->supplierOutstandingBalances($suppliers->getCollection()->pluck('id')->all());
        $suppliers->getCollection()->transform(function ($supplier) use ($outstandingBySupplier) {
            $payables = (float) ($outstandingBySupplier[$supplier->id] ?? 0);
            $supplier->outstanding_payables = $payables + (float) ($supplier->opening_balance ?? 0);
            return $supplier;
        });

        $totalPayables = $this->calculateTotalPayables();

        return view('Customers.suppliers', compact('suppliers', 'totalPayables'));
    }

    private function supplierRules(): array
    {
        return [
            'name' => 'required|string|max:191',
            'contact' => 'nullable|string|max:191',
            'email' => 'nullable|email|max:191',
            'phone' => 'nullable|string|max:191',
            'alternate_phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'country' => 'nullable|string|max:100',
            'website' => 'nullable|url|max:255',
            'tax_number' => 'nullable|string|max:100',
            'supply_description' => 'nullable|string|max:1000',
            'payment_terms_days' => 'nullable|integer|min:0|max:3650',
            'bank_name' => 'nullable|string|max:191',
            'account_name' => 'nullable|string|max:191',
            'account_number' => 'nullable|string|max:50',
            'notes' => 'nullable|string|max:3000',
            'opening_balance' => 'nullable|numeric',
            'opening_balance_date' => 'nullable|date',
        ];
    }

    public function create()
    {
        return view('Customers.suppliers-create');
    }

    public function store(Request $request): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $validated = $request->validate($this->supplierRules());
        unset($validated['name']);

        $payload = $this->sanitizeForSupplierColumns(array_merge($validated, [
            'company_id' => auth()->user()?->company_id ?? null,
            'user_id' => auth()->id(),
            'branch_id' => $this->getActiveBranchContext()['id'],
            'branch_name' => $this->getActiveBranchContext()['name'],
        ]));

        if (Schema::hasColumn('suppliers', 'company_id')) {
            $payload['company_id'] = session('current_tenant_id') ?? auth()->user()?->company_id;
        }
        if (Schema::hasColumn('suppliers', 'user_id')) {
            $payload['user_id'] = auth()->id();
        }
        if (Schema::hasColumn('suppliers', 'branch_id')) {
            $payload['branch_id'] = $this->getActiveBranchContext()['id'];
        }
        if (Schema::hasColumn('suppliers', 'branch_name')) {
            $payload['branch_name'] = $this->getActiveBranchContext()['name'];
        }

        $nameColumn = $this->resolveNameColumn();
        $payload[$nameColumn] = $request->input('name');
        $supplier = DB::transaction(function () use ($payload) {
            $supplier = Supplier::create($payload);
            LedgerService::postPayableOpening($supplier, (float) $supplier->opening_balance, $supplier->opening_balance_date ?: $supplier->created_at);

            return $supplier;
        });

        if ($request->expectsJson()) {
            return response()->json(['supplier' => ['id' => $supplier->id, 'name' => $supplier->{$nameColumn}]], 201);
        }

        return redirect()->route('suppliers.index')->with('success', 'Supplier added successfully.');
    }

    public function edit($id)
    {
        $supplier = $this->applyTenantScope(Supplier::query())->findOrFail($id);
        return view('Customers.suppliers-edit', compact('supplier'));
    }

    public function show($id)
    {
        $supplier = $this->applyTenantScope(Supplier::query())->findOrFail($id);

        $hasPurchases = Schema::hasTable('purchases');
        $purchaseDateColumn = $hasPurchases && Schema::hasColumn('purchases', 'purchase_date')
            ? 'purchase_date'
            : ($hasPurchases && Schema::hasColumn('purchases', 'date') ? 'date' : 'created_at');
        $totalColumn = $hasPurchases && Schema::hasColumn('purchases', 'total_amount')
            ? 'total_amount'
            : ($hasPurchases && Schema::hasColumn('purchases', 'total') ? 'total' : 'grand_total');
        $receivedColumn = $hasPurchases && Schema::hasColumn('purchases', 'received_status')
            ? 'received_status'
            : ($hasPurchases && Schema::hasColumn('purchases', 'status') ? 'status' : null);

        $purchases = $hasPurchases
            ? tap(Purchase::query()->where('supplier_id', $supplier->id), function ($query) {
                $this->applyTenantScope($query, 'purchases');
                $this->applyBranchScopeToPurchases($query);
            })
                ->orderByDesc($purchaseDateColumn)
                ->limit(25)
                ->get()
                ->map(function ($purchase) {
                    $purchase->resolved_total_amount = $this->purchaseGrossTotal($purchase);
                    $purchase->resolved_paid_amount = $this->resolvePurchasePaidAmount($purchase);
                    $purchase->resolved_outstanding_amount = $this->resolvePurchaseOutstandingAmount($purchase);
                    return $purchase;
                })
            : collect();

        $summary = [
            'total_purchases' => 0,
            'total_spend' => 0,
            'received_items' => 0,
            'pending_items' => 0,
        ];

        if ($hasPurchases) {
            $summaryQuery = Purchase::query()->where('supplier_id', $supplier->id);
            $this->applyTenantScope($summaryQuery, 'purchases');
            $this->applyBranchScopeToPurchases($summaryQuery);
            $summary['total_purchases'] = (clone $summaryQuery)->count();
            if ($totalColumn) {
                $summary['total_spend'] = round((float) $purchases->sum('resolved_total_amount'), 2);
            }
        }

        $summary['outstanding_payables'] = $this->calculateSupplierOutstandingBalance($supplier->id);
        $summary['total_paid'] = 0;
        $summary['opening_balance_paid'] = $this->openingBalancePaidTotal($supplier->id);
        $summary['opening_balance_original'] = round((float) ($supplier->opening_balance ?? 0) + $summary['opening_balance_paid'], 2);

        $purchaseItemsByPurchase = collect();
        if ($hasPurchases && Schema::hasTable('purchase_items')) {
            $purchaseIdsQuery = Purchase::query()->where('supplier_id', $supplier->id);
            $this->applyTenantScope($purchaseIdsQuery, 'purchases');
            $this->applyBranchScopeToPurchases($purchaseIdsQuery);
            $purchaseIds = $purchaseIdsQuery->pluck('id');
            $hasProductNameColumn = Schema::hasColumn('purchase_items', 'product_name');
            $qtyColumn = Schema::hasColumn('purchase_items', 'qty')
                ? 'qty'
                : (Schema::hasColumn('purchase_items', 'quantity') ? 'quantity' : null);
            $receivedQtyColumn = Schema::hasColumn('purchase_items', 'received_qty')
                ? 'received_qty'
                : (Schema::hasColumn('purchase_items', 'received_quantity') ? 'received_quantity' : null);
            $rateColumn = Schema::hasColumn('purchase_items', 'unit_price')
                ? 'unit_price'
                : (Schema::hasColumn('purchase_items', 'rate') ? 'rate' : null);
            $totalItemColumn = Schema::hasColumn('purchase_items', 'total_price')
                ? 'total_price'
                : (Schema::hasColumn('purchase_items', 'subtotal') ? 'subtotal' : null);

            if ($qtyColumn) {
                $summary['pending_items'] = (float) (PurchaseItem::whereIn('purchase_id', $purchaseIds)->sum($qtyColumn) ?? 0);
            }
            if ($receivedQtyColumn) {
                $summary['received_items'] = (float) (PurchaseItem::whereIn('purchase_id', $purchaseIds)->sum($receivedQtyColumn) ?? 0);
                if ($summary['pending_items'] > 0) {
                    $summary['pending_items'] = max(0, $summary['pending_items'] - $summary['received_items']);
                }
            }

            $productNameExpression = $hasProductNameColumn
                ? "COALESCE(products.name, purchase_items.product_name, 'Item')"
                : "COALESCE(products.name, 'Item')";

            $itemQuery = PurchaseItem::query()
                ->whereIn('purchase_id', $purchaseIds)
                ->leftJoin('products', 'products.id', '=', 'purchase_items.product_id')
                ->select(
                    'purchase_items.purchase_id',
                    'purchase_items.product_id',
                    DB::raw($productNameExpression . ' as product_name'),
                    DB::raw("COALESCE(products.base_unit_name, 'unit') as unit_name"),
                    $qtyColumn ? "purchase_items.{$qtyColumn} as qty" : DB::raw('0 as qty'),
                    $receivedQtyColumn ? "purchase_items.{$receivedQtyColumn} as received_qty" : DB::raw('0 as received_qty'),
                    $rateColumn ? "purchase_items.{$rateColumn} as unit_price" : DB::raw('0 as unit_price'),
                    $totalItemColumn ? "purchase_items.{$totalItemColumn} as line_total" : DB::raw('0 as line_total')
                );

            $purchaseItemsByPurchase = $itemQuery->get()->groupBy('purchase_id');
        }

        $supplierPayments = collect();
        if (Schema::hasTable('supplier_payments')) {
            $supplierPaymentsQuery = SupplierPayment::with(['purchase', 'bank', 'account'])
                ->where('supplier_id', $supplier->id)
                ->latest('payment_date')
                ->latest('id');
            $this->applyTenantScope($supplierPaymentsQuery, 'supplier_payments');
            $supplierPayments = $supplierPaymentsQuery->limit(50)->get();
            $summary['total_paid'] = (float) $supplierPayments->sum('amount');
        }

        return view('Customers.suppliers-show', compact(
            'supplier',
            'purchases',
            'summary',
            'purchaseDateColumn',
            'totalColumn',
            'receivedColumn',
            'purchaseItemsByPurchase',
            'supplierPayments'
        ));
    }

    public function pay($id)
    {
        $supplier = $this->applyTenantScope(Supplier::query())->findOrFail($id);
        $purchaseDateColumn = Schema::hasColumn('purchases', 'purchase_date')
            ? 'purchase_date'
            : (Schema::hasColumn('purchases', 'date') ? 'date' : 'created_at');

        $purchasesQuery = Purchase::query()
            ->where('supplier_id', $supplier->id)
            ->orderBy($purchaseDateColumn)
            ->orderBy('id');
        $this->applyTenantScope($purchasesQuery, 'purchases');
        $this->applyBranchScopeToPurchases($purchasesQuery);
        $outstandingPurchases = $purchasesQuery->get()->map(function ($purchase) {
            $purchase->resolved_total_amount = $this->purchaseGrossTotal($purchase);
            $purchase->resolved_paid_amount = $this->resolvePurchasePaidAmount($purchase);
            $purchase->outstanding_balance = $this->resolvePurchaseOutstandingAmount($purchase);
            return $purchase;
        })->filter(fn ($purchase) => $purchase->outstanding_balance > 0)->values();

        $banks = collect();
        if (Schema::hasTable('banks')) {
            $banksQuery = Bank::query()->orderBy('name');
            $this->applyTenantScope($banksQuery, 'banks');
            if (Schema::hasColumn('banks', 'branch_id') || Schema::hasColumn('banks', 'branch_name')) {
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
            }
            $banks = $banksQuery->get();
        }

        $paymentSources = $this->supplierPaymentSources($banks);
        $supplierPayments = collect();
        if (Schema::hasTable('supplier_payments')) {
            $supplierPaymentsQuery = SupplierPayment::with(['purchase', 'bank', 'account'])
                ->where('supplier_id', $supplier->id)
                ->latest('payment_date')
                ->latest('id');
            $this->applyTenantScope($supplierPaymentsQuery, 'supplier_payments');
            $supplierPayments = $supplierPaymentsQuery->limit(50)->get();
        }

        $openingBalancePaid = $this->openingBalancePaidTotal($supplier->id);
        $openingBalanceDue = round((float) ($supplier->opening_balance ?? 0), 2);
        $openBills = (int) $outstandingPurchases->count();
        $summary = [
            'outstanding_payables' => round((float) $outstandingPurchases->sum('outstanding_balance') + $openingBalanceDue, 2),
            'total_paid' => (float) $supplierPayments->sum('amount'),
            'open_bills' => $openBills,
            'opening_balance_due' => $openingBalanceDue,
            'opening_balance_paid' => $openingBalancePaid,
            'opening_balance_original' => round($openingBalanceDue + $openingBalancePaid, 2),
            'open_obligations' => $openBills + ($openingBalanceDue > 0 ? 1 : 0),
        ];

        return view('Customers.supplier-payments', compact(
            'supplier',
            'outstandingPurchases',
            'banks',
            'paymentSources',
            'supplierPayments',
            'summary'
        ));
    }

    public function statement(Request $request, $id)
    {
        $supplier = $this->applyTenantScope(Supplier::query())->findOrFail($id);
        $purchaseDateColumn = Schema::hasColumn('purchases', 'purchase_date')
            ? 'purchase_date'
            : (Schema::hasColumn('purchases', 'date') ? 'date' : 'created_at');

        $purchasesQuery = Purchase::query()->where('supplier_id', $supplier->id);
        $this->applyTenantScope($purchasesQuery, 'purchases');
        $this->applyBranchScopeToPurchases($purchasesQuery);
        $purchases = $purchasesQuery->get();

        $payments = collect();
        if (Schema::hasTable('supplier_payments')) {
            $paymentsQuery = SupplierPayment::query()->with(['bank', 'account'])->where('supplier_id', $supplier->id);
            $this->applyTenantScope($paymentsQuery, 'supplier_payments');
            $payments = $paymentsQuery->get();
        }

        $entries = collect();

        if ((float) ($supplier->opening_balance ?? 0) > 0) {
            $entries->push([
                'date' => $supplier->opening_balance_date ?: optional($supplier->created_at)->toDateString() ?: now()->toDateString(),
                'type' => 'opening_balance',
                'reference' => 'SUP-OPEN-' . $supplier->id,
                'description' => 'Supplier opening balance',
                'debit' => 0,
                'credit' => (float) $supplier->opening_balance,
            ]);
        }

        $entries = $entries
            ->merge($purchases->map(function ($purchase) use ($purchaseDateColumn) {
                return [
                    'date' => optional($purchase->{$purchaseDateColumn} ?? $purchase->created_at)->toDateString() ?: optional($purchase->created_at)->toDateString() ?: now()->toDateString(),
                    'type' => 'purchase',
                    'reference' => $purchase->purchase_no ?: ('PUR-' . $purchase->id),
                    'description' => 'Purchase raised',
                    'debit' => 0,
                    'credit' => (float) ($purchase->total_amount ?? 0),
                ];
            }))
            ->merge($payments->map(function ($payment) {
                return [
                    'date' => optional($payment->payment_date ?? $payment->created_at)->toDateString() ?: optional($payment->created_at)->toDateString() ?: now()->toDateString(),
                    'type' => 'payment',
                    'reference' => $payment->reference ?: ($payment->payment_group ?: ('PAY-' . $payment->id)),
                    'description' => 'Supplier payment' . (($payment->bank?->name || $payment->account?->name) ? ' via ' . ($payment->bank?->name ?: $payment->account?->name) : ''),
                    'debit' => (float) ($payment->amount ?? 0),
                    'credit' => 0,
                ];
            }))
            ->sortBy([
                ['date', 'asc'],
                ['reference', 'asc'],
            ])
            ->values();

        $runningBalance = 0.0;
        $entries = $entries->map(function ($entry) use (&$runningBalance) {
            $runningBalance += (float) $entry['credit'] - (float) $entry['debit'];
            $entry['balance'] = round($runningBalance, 2);
            return $entry;
        });

        $summary = [
            'total_billed' => round((float) $purchases->sum('total_amount') + (float) ($supplier->opening_balance ?? 0), 2),
            'total_paid' => round((float) $payments->sum('amount'), 2),
            'balance_due' => round(max(0, $runningBalance), 2),
        ];

        return view('Customers.supplier-statement', compact('supplier', 'entries', 'summary'));
    }

    public function storePayment(Request $request, $id): RedirectResponse
    {
        $supplier = $this->applyTenantScope(Supplier::query())->findOrFail($id);

        $request->validate([
            'payment_date' => 'required|date',
            'bank_id' => Schema::hasTable('banks') ? 'nullable|exists:banks,id' : 'nullable',
            'payment_source' => 'nullable|string|max:100',
            'reference' => 'nullable|string|max:191',
            'method' => 'nullable|string|max:100',
            'note' => 'nullable|string|max:1000',
            'payment_amount' => 'nullable|numeric|min:0',
            'allocations' => 'nullable|array',
            'opening_balance_amount' => 'nullable|numeric|min:0',
        ]);

        $allocations = collect($request->input('allocations', []))
            ->mapWithKeys(fn ($value, $purchaseId) => [(int) $purchaseId => round(max(0, (float) $value), 2)])
            ->filter(fn ($value) => $value > 0);
        $openingBalancePayment = round(max(0, (float) $request->input('opening_balance_amount', 0)), 2);
        $paymentAmount = round(max(0, (float) $request->input('payment_amount', 0)), 2);

        $paymentDate = $request->input('payment_date');
        $paymentGroup = trim((string) $request->input('reference', '')) ?: ('SUPPAY-' . now()->format('YmdHis'));
        $resolvedPaymentSource = $this->resolveSupplierPaymentSource($request);
        $bank = $resolvedPaymentSource['bank'];
        $account = $resolvedPaymentSource['account'];
        $sourceBalanceCursor = $resolvedPaymentSource['balance'];

        if ($paymentAmount > 0 && $allocations->isEmpty() && $openingBalancePayment <= 0) {
            $purchasesQuery = Purchase::query()
                ->where('supplier_id', $supplier->id)
                ->orderBy(
                    Schema::hasColumn('purchases', 'purchase_date')
                        ? 'purchase_date'
                        : (Schema::hasColumn('purchases', 'date') ? 'date' : 'created_at')
                )
                ->orderBy('id');
            $this->applyTenantScope($purchasesQuery, 'purchases');
            $this->applyBranchScopeToPurchases($purchasesQuery);
            $candidatePurchases = $purchasesQuery->get();
            if ($candidatePurchases->isEmpty()) {
                $fallbackPurchasesQuery = Purchase::query()
                    ->where('supplier_id', $supplier->id)
                    ->orderBy(
                        Schema::hasColumn('purchases', 'purchase_date')
                            ? 'purchase_date'
                            : (Schema::hasColumn('purchases', 'date') ? 'date' : 'created_at')
                    )
                    ->orderBy('id');
                $this->applyTenantScope($fallbackPurchasesQuery, 'purchases');
                $candidatePurchases = $fallbackPurchasesQuery->get();
            }

            $remainingPaymentAmount = $paymentAmount;
            foreach ($candidatePurchases as $purchase) {
                if ($remainingPaymentAmount <= 0) {
                    break;
                }

                $outstandingBalance = $this->resolvePurchaseOutstandingAmount($purchase);
                if ($outstandingBalance <= 0) {
                    continue;
                }

                $allocated = min($outstandingBalance, $remainingPaymentAmount);
                $allocations->put((int) $purchase->id, round($allocated, 2));
                $remainingPaymentAmount = round($remainingPaymentAmount - $allocated, 2);
            }

            if ($remainingPaymentAmount > 0) {
                $openingBalancePayment = min((float) ($supplier->opening_balance ?? 0), $remainingPaymentAmount);
            }
        }

        if ($allocations->isEmpty() && $openingBalancePayment <= 0) {
            return back()->withInput()->with('error', 'Enter at least one supplier payment amount before saving.');
        }

        $totalPayment = round($paymentAmount > 0 ? $paymentAmount : ($allocations->sum() + $openingBalancePayment), 2);
        if ($sourceBalanceCursor !== null) {
            if ($totalPayment > $sourceBalanceCursor) {
                return back()->withInput()->with('error', 'Selected payment source does not have enough funds to cover the payment total of ₦' . \App\Support\CompactNumber::format($totalPayment, 2) . '.');
            }
        }

        try {
            DB::transaction(function () use ($supplier, $allocations, $openingBalancePayment, $request, $paymentDate, $paymentGroup, $bank, $account, &$sourceBalanceCursor) {
                $purchasesQuery = Purchase::query()
                    ->where('supplier_id', $supplier->id)
                    ->whereIn('id', $allocations->keys())
                    ->lockForUpdate();
                $this->applyTenantScope($purchasesQuery, 'purchases');
                $this->applyBranchScopeToPurchases($purchasesQuery);
                $purchases = $purchasesQuery->get()->keyBy('id');
                if ($purchases->isEmpty() && $allocations->isNotEmpty()) {
                    $fallbackPurchasesQuery = Purchase::query()
                        ->where('supplier_id', $supplier->id)
                        ->whereIn('id', $allocations->keys())
                        ->lockForUpdate();
                    $this->applyTenantScope($fallbackPurchasesQuery, 'purchases');
                    $purchases = $fallbackPurchasesQuery->get()->keyBy('id');
                }
                $activeBranch = $this->getActiveBranchContext();

                foreach ($allocations as $purchaseId => $amountRequested) {
                    /** @var \App\Models\Purchase|null $purchase */
                    $purchase = $purchases->get($purchaseId);
                    if (!$purchase) {
                        continue;
                    }

                    $remaining = $this->resolvePurchaseOutstandingAmount($purchase);
                    $amount = min($remaining, max(0, (float) $amountRequested));
                    if ($amount <= 0) {
                        continue;
                    }

                    $newPaid = round($this->resolvePurchasePaidAmount($purchase) + $amount, 2);
                    if (Schema::hasColumn('purchases', 'paid_amount')) {
                        $purchase->paid_amount = $newPaid;
                    }
                    if (Schema::hasColumn('purchases', 'paid_at')) {
                        $purchase->paid_at = $paymentDate;
                    }
                    if (Schema::hasColumn('purchases', 'bank_id') && $bank) {
                        $purchase->bank_id = $bank->id;
                    }
                    $newBalance = max(0, $this->purchaseGrossTotal($purchase) - $newPaid);
                    $purchase->status = $newBalance <= 0 ? 'paid' : 'partial';
                    $purchase->save();

                    if (Schema::hasTable('supplier_payments')) {
                        SupplierPayment::create(array_merge([
                            'supplier_id' => $supplier->id,
                            'purchase_id' => $purchase->id,
                            'company_id' => session('current_tenant_id') ?? auth()->user()?->company_id,
                            'user_id' => auth()->id(),
                            'branch_id' => $purchase->branch_id ?? $activeBranch['id'],
                            'branch_name' => $purchase->branch_name ?? $activeBranch['name'],
                            'payment_group' => $paymentGroup,
                            'reference' => $paymentGroup,
                            'amount' => $amount,
                            'method' => $request->input('method') ?: 'Bank Transfer',
                            'note' => $request->input('note'),
                            'payment_date' => $paymentDate,
                            'created_by' => auth()->id(),
                        ], $this->supplierPaymentSourcePayload($bank, $account, $sourceBalanceCursor, $amount)));
                    }

                    LedgerService::postPurchasePayment(
                        $purchase->fresh(),
                        $amount,
                        $request->input('method') ?: ($bank?->name ?: 'Bank Transfer'),
                        $paymentGroup,
                        (int) ($account?->id ?? $bank?->account_id) ?: null,
                        $paymentDate
                    );
                }

                if ($openingBalancePayment > 0) {
                    $supplier = $this->applyTenantScope(Supplier::query())->whereKey($supplier->id)->lockForUpdate()->firstOrFail();
                    $currentOpeningBalance = (float) ($supplier->opening_balance ?? 0);
                    $amount = min($currentOpeningBalance, $openingBalancePayment);

                    if ($amount > 0) {
                        $supplier->opening_balance = max(0, $currentOpeningBalance - $amount);
                        $supplier->save();

                        if (Schema::hasTable('supplier_payments')) {
                            SupplierPayment::create(array_merge([
                                'supplier_id' => $supplier->id,
                                'purchase_id' => null,
                                'company_id' => session('current_tenant_id') ?? auth()->user()?->company_id,
                                'user_id' => auth()->id(),
                                'branch_id' => $this->getActiveBranchContext()['id'],
                                'branch_name' => $this->getActiveBranchContext()['name'],
                                'payment_group' => $paymentGroup,
                                'reference' => $paymentGroup,
                                'amount' => $amount,
                                'method' => $request->input('method') ?: 'Bank Transfer',
                                'note' => $request->input('note') ?: 'Supplier opening balance payment.',
                                'payment_date' => $paymentDate,
                                'created_by' => auth()->id(),
                            ], $this->supplierPaymentSourcePayload($bank, $account, $sourceBalanceCursor, $amount)));
                        }
                        LedgerService::postSupplierOpeningBalancePayment(
                            (int) $supplier->id, $amount, $request->input('method') ?: $bank?->name,
                            $paymentGroup, (int) ($account?->id ?? $bank?->account_id) ?: null, $paymentDate,
                            auth()->id(), $activeBranch['id'], $activeBranch['name']
                        );
                    }
                }
            });
        } catch (\Throwable $exception) {
            return back()->withInput()->with('error', 'Supplier payment could not be saved. ' . $exception->getMessage());
        }

        return redirect()
            ->route('suppliers.pay', $supplier->id)
            ->with('success', 'Supplier payment recorded successfully.');
    }

    public function update(Request $request, $id): RedirectResponse
    {
        $supplier = $this->applyTenantScope(Supplier::query())->findOrFail($id);
        $validated = $request->validate($this->supplierRules());
        unset($validated['name']);
        $payload = $this->sanitizeForSupplierColumns($validated);
        $nameColumn = $this->resolveNameColumn();
        $payload[$nameColumn] = $request->input('name');

        DB::transaction(function () use ($supplier, $payload) {
            $supplier = $supplier->newQuery()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();
            $supplier->fill($payload);
            $amountChanged = round((float) $supplier->opening_balance, 2) !== round((float) $supplier->getRawOriginal('opening_balance'), 2);
            $dateChanged = $supplier->isDirty('opening_balance_date') && (float) $supplier->opening_balance !== 0.0;
            if ($amountChanged || $dateChanged) {
                $hasOpening = Schema::hasTable('transactions') && Transaction::withoutGlobalScope('tenant')
                    ->where('company_id', $supplier->company_id)
                    ->where('related_type', Supplier::class)->where('related_id', $supplier->id)
                    ->where('transaction_type', Transaction::TYPE_OPENING_BALANCE)->exists();
                if ($hasOpening || $this->openingBalancePaidTotal($supplier->id) > 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'opening_balance' => 'This opening balance has ledger activity. Review its postings in General Ledger before making a correction.',
                    ]);
                }
                $supplier->save();
                LedgerService::postPayableOpening($supplier, (float) $supplier->opening_balance, $supplier->opening_balance_date ?: $supplier->created_at);

                return;
            }
            $supplier->save();
        });
        return redirect()->route('suppliers.index')->with('success', 'Supplier updated successfully.');
    }

    public function destroy($id): RedirectResponse
    {
        $supplier = $this->applyTenantScope(Supplier::query())->findOrFail($id);
        $supplier->delete();
        return redirect()->route('suppliers.index')->with('success', 'Supplier deleted.');
    }

    public function downloadImportTemplate()
    {
        $content = implode(',', [
            'name',
            'email',
            'phone',
            'address',
            'contact',
        ]) . PHP_EOL;

        return response($content, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="supplier-import-template.csv"',
        ]);
    }

    public function import(Request $request): RedirectResponse
    {
        Log::info('Supplier import request received.', [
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
            if (!Schema::hasTable('suppliers')) {
                return back()->with('error', 'Suppliers table is not available in this workspace.');
            }

            $file = $request->file('import_file');
            $header = null;
            foreach ($this->spreadsheetRowIterator($file) as $row) {
                $header = $row;
                break;
            }

            if (!$header) {
                return back()->with('error', 'The import file is empty.');
            }

            $header = array_map(fn ($value) => $this->normalizeImportHeaderCell($value), $header);
            foreach (['name'] as $requiredColumn) {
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

            foreach ($this->spreadsheetRowIterator($file) as $rowNumber => $row) {
                if ($rowNumber === 0) {
                    continue;
                }

                $rowData = [];
                foreach ($header as $index => $column) {
                    $rowData[$column] = trim((string) ($row[$index] ?? ''));
                }

                if (($rowData['name'] ?? '') === '') {
                    $skipped++;
                    $missingRequired++;
                    if (count($rowErrors) < 10) {
                        $rowErrors[] = 'Row ' . ($rowNumber + 1) . ': missing name';
                    }
                    continue;
                }

                try {
                    $lookupEmail = $rowData['email'] ?? '';
                    $lookupPhone = $rowData['phone'] ?? '';

                    $supplierQuery = Supplier::query();
                    if ($companyId > 0 && Schema::hasColumn('suppliers', 'company_id')) {
                        $supplierQuery->where('company_id', $companyId);
                    } elseif ($userId > 0 && Schema::hasColumn('suppliers', 'user_id')) {
                        $supplierQuery->where('user_id', $userId);
                    }

                    if ($lookupEmail !== '' && Schema::hasColumn('suppliers', 'email')) {
                        $supplierQuery->where(function ($query) use ($lookupEmail, $lookupPhone) {
                            $query->where('email', $lookupEmail);

                            if ($lookupPhone !== '' && Schema::hasColumn('suppliers', 'phone')) {
                                $query->orWhere('phone', $lookupPhone);
                            }
                        });
                    } elseif ($lookupPhone !== '' && Schema::hasColumn('suppliers', 'phone')) {
                        $supplierQuery->where('phone', $lookupPhone);
                    } else {
                        $nameColumn = $this->resolveNameColumn();
                        $supplierQuery->where($nameColumn, $rowData['name']);
                    }

                    $supplier = $supplierQuery->first();
                    $isNew = !$supplier;
                    if ($supplier && !$updateExisting) {
                        $skipped++;
                        $duplicates++;
                        if (count($rowErrors) < 10) {
                            $rowErrors[] = 'Row ' . ($rowNumber + 1) . ': duplicate supplier detected';
                        }
                        continue;
                    }

                    $nameColumn = $this->resolveNameColumn();
                    $payload = $this->sanitizeForSupplierColumns([
                        'contact' => $rowData['contact'] ?? null,
                        'email' => $lookupEmail !== '' ? $lookupEmail : null,
                        'phone' => $lookupPhone !== '' ? $lookupPhone : null,
                        'address' => $rowData['address'] ?? null,
                        'company_id' => $companyId > 0 ? $companyId : null,
                        'user_id' => $userId > 0 ? $userId : null,
                    ]);
                    $payload[$nameColumn] = $rowData['name'];

                    $supplier = $supplier ?: new Supplier();
                    $supplier->fill($payload);
                    $supplier->save();

                    if ($isNew) {
                        $created++;
                    } else {
                        $updated++;
                        $updatedExisting++;
                    }
                } catch (\Throwable $rowException) {
                    Log::warning('Supplier import row skipped.', [
                        'row' => $rowNumber + 1,
                        'supplier' => $rowData['name'] ?? null,
                        'error' => $rowException->getMessage(),
                    ]);
                    $skipped++;
                }
            }

            $summary = "Supplier import completed. Created: {$created}, Updated: {$updated}, Skipped: {$skipped}.";
            if ($updatedExisting > 0) {
                $summary .= " Updated existing: {$updatedExisting}.";
            }
            if ($duplicates > 0 || $missingRequired > 0) {
                $summary .= " Duplicates skipped: {$duplicates}, Missing required: {$missingRequired}.";
            }

            $redirect = redirect()->route('suppliers.index')->with('success', $summary);
            if (!empty($rowErrors)) {
                $redirect->with('warning', 'Some rows were skipped: ' . implode(' | ', $rowErrors));
            }
            return $redirect;
        } catch (\Throwable $exception) {
            Log::error('Supplier import failed.', [
                'user_id' => auth()->id(),
                'error' => $exception->getMessage(),
            ]);

            return back()->withInput()->with(
                'error',
                'The supplier import could not be completed. Please confirm the spreadsheet columns and try again.'
            );
        }
    }

    private function sanitizeForSupplierColumns(array $data): array
    {
        $allowed = array_flip(Schema::getColumnListing('suppliers'));
        return array_intersect_key($data, $allowed);
    }

    private function applyBranchScopeToPurchases($query)
    {
        $activeBranch = $this->getActiveBranchContext();
        $branchId = trim((string) ($activeBranch['id'] ?? ''));
        $branchName = trim((string) ($activeBranch['name'] ?? ''));

        if ($branchId === '' && $branchName === '') {
            return $query;
        }

        return $query->where(function ($sub) use ($branchId, $branchName) {
            if ($branchId !== '' && Schema::hasColumn('purchases', 'branch_id')) {
                $sub->where('purchases.branch_id', $branchId);
            }
            if ($branchName !== '' && Schema::hasColumn('purchases', 'branch_name')) {
                $sub->orWhere('purchases.branch_name', $branchName);
            }
        });
    }

    private function calculateSupplierOutstandingBalance(int $supplierId): float
    {
        if (!Schema::hasTable('purchases')) {
            return 0.0;
        }

        $purchaseColumns = array_filter([
            'id', 'supplier_id', 'company_id', 'total_amount',
            Schema::hasColumn('purchases', 'is_purchase_order') ? 'is_purchase_order' : null,
        ]);
        if (Schema::hasColumn('purchases', 'paid_amount')) {
            $purchaseColumns[] = 'paid_amount';
        }

        $query = Purchase::query()->where('supplier_id', $supplierId);
        $this->applyTenantScope($query, 'purchases');
        $this->applyBranchScopeToPurchases($query);
        $purchases = $query->select($purchaseColumns)->withPostedPayable()->get();

        return round((float) $purchases->sum(fn ($purchase) => $this->resolvePurchaseOutstandingAmount($purchase)), 2);
    }

    private function supplierOutstandingBalances(array $supplierIds): array
    {
        $supplierIds = collect($supplierIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->values();

        if ($supplierIds->isEmpty() || !Schema::hasTable('purchases')) {
            return [];
        }

        $query = Purchase::query()
            ->whereIn('supplier_id', $supplierIds->all())
            ->select(array_values(array_filter([
                'id',
                'supplier_id',
                'company_id',
                'total_amount',
                Schema::hasColumn('purchases', 'is_purchase_order') ? 'is_purchase_order' : null,
                Schema::hasColumn('purchases', 'paid_amount') ? 'paid_amount' : null,
            ])));

        $this->applyTenantScope($query, 'purchases');
        $this->applyBranchScopeToPurchases($query);

        return $query->withPostedPayable()->get()
            ->groupBy('supplier_id')
            ->map(fn ($purchases) => round((float) collect($purchases)->sum(fn ($purchase) => $this->resolvePurchaseOutstandingAmount($purchase)), 2))
            ->all();
    }

    private function calculateTotalPayables(): float
    {
        $openingBalances = 0.0;
        $purchaseBalances = 0.0;

        $supplierQuery = Supplier::query();
        $this->applyTenantScope($supplierQuery);
        if (Schema::hasColumn('suppliers', 'opening_balance')) {
            $openingBalances = (float) $supplierQuery->sum('opening_balance');
        }

        if (Schema::hasTable('purchases')) {
            $query = Purchase::query()->select(array_values(array_filter([
                'id',
                'supplier_id',
                'company_id',
                'total_amount',
                Schema::hasColumn('purchases', 'is_purchase_order') ? 'is_purchase_order' : null,
                Schema::hasColumn('purchases', 'paid_amount') ? 'paid_amount' : null,
            ])));
            $this->applyTenantScope($query, 'purchases');
            $this->applyBranchScopeToPurchases($query);
            $purchaseBalances = round((float) $query->withPostedPayable()->get()->sum(fn ($purchase) => $this->resolvePurchaseOutstandingAmount($purchase)), 2);
        }

        return $openingBalances + $purchaseBalances;
    }

    private function normalizeImportHeaderCell($value): string
    {
        $header = strtolower(trim((string) $value));
        return preg_replace('/^\x{FEFF}/u', '', $header) ?? $header;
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
            foreach ($spreadsheet->getActiveSheet()->getRowIterator() as $row) {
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
        $default = ',';
        $candidates = [',', ';', "\t", '|'];
        $firstLine = fgets($handle);
        if ($firstLine === false) {
            rewind($handle);
            return $default;
        }

        $firstLine = $this->normalizeCsvLine($firstLine);
        $bestDelimiter = $default;
        $bestCount = 0;
        foreach ($candidates as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $bestCount) {
                $bestDelimiter = $candidate;
                $bestCount = $count;
            }
        }

        rewind($handle);
        return $bestDelimiter;
    }

    private function normalizeCsvLine(string $line): string
    {
        if ($line === '') {
            return '';
        }

        if (str_starts_with($line, "\xEF\xBB\xBF")) {
            $line = substr($line, 3);
        }

        if (!mb_check_encoding($line, 'UTF-8')) {
            $line = mb_convert_encoding($line, 'UTF-8', 'UTF-16LE,UTF-16BE,Windows-1252,ISO-8859-1');
        }

        return trim($line);
    }

    private function expandEmbeddedDelimitedRow($row): array
    {
        if (!is_array($row)) {
            return [];
        }

        if (count($row) !== 1) {
            return $row;
        }

        $cell = (string) ($row[0] ?? '');
        if ($cell === '') {
            return $row;
        }

        $delimiterCandidates = [',', ';', "\t", '|'];
        foreach ($delimiterCandidates as $delimiter) {
            if (strpos($cell, $delimiter) !== false) {
                return str_getcsv($cell, $delimiter);
            }
        }

        return $row;
    }
}
