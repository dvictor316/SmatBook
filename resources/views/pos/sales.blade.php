@extends('layout.mainlayout')

@section('content')
@php
    $posSalesUser = auth()->user();
    $posSalesRole = strtolower((string) ($posSalesUser->role ?? ''));
    $posSalesIsAdmin = in_array($posSalesRole, ['super_admin', 'superadmin', 'administrator', 'admin'], true)
        || ($posSalesUser && method_exists($posSalesUser, 'hasRole') && ($posSalesUser->hasRole('super_admin') || $posSalesUser->hasRole('administrator')));
    $posSalesCan = function (array|string $permissions) use ($posSalesUser, $posSalesIsAdmin): bool {
        if ($posSalesIsAdmin) {
            return true;
        }
        if (!$posSalesUser || !method_exists($posSalesUser, 'hasPermissionTo')) {
            return false;
        }
        foreach ((array) $permissions as $permission) {
            if ($posSalesUser->hasPermissionTo((string) $permission)) {
                return true;
            }
        }
        return false;
    };
    $posCanEditSales = $posSalesCan('sales.sales.edit');
    $posCanDeleteSales = $posSalesCan('sales.sales.delete');
    $posCanReturnSales = $posSalesCan('sales.sales.return');
    $posCanManageSalesLog = $posSalesCan(['sales.sales.edit', 'sales.sales.delete', 'sales.sales.return', 'reports.reports.view', 'sales.sales.view_all']);
    $posCanExportSalesLog = $posSalesCan(['reports.reports.export', 'reports.reports.view', 'sales.sales.view_all']);
    $posReceiptLookupMode = request()->boolean('reprint') && !$posCanManageSalesLog;
    $posReturnBaseUrl = \Illuminate\Support\Facades\Route::has('pos.return.show')
        ? route('pos.return.show')
        : url('/pos/return');
@endphp
<style>
    .pos-content-area {
        padding: 16px;
        min-height: 100vh;
        background: #f6f8fc;
    }

    @media (max-width: 991.98px) {
        .pos-content-area { padding: 12px; }
    }

    .report-header {
        background: linear-gradient(135deg, #ffffff 0%, #f8fbff 100%);
        border: 1px solid #dfe7f3;
        border-radius: 14px;
        padding: 14px 18px;
        margin-bottom: 16px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        box-shadow: 0 10px 30px rgba(15, 23, 42, 0.05);
    }

    .header-search-container {
        position: relative;
        width: 300px;
    }

    .header-search-input {
        height: 40px;
        border-radius: 12px;
        border: 1px solid #d9e2ef;
        padding-left: 35px;
        font-size: 13px;
        background: #fff;
        box-shadow: none;
    }

    .header-search-icon {
        position: absolute;
        left: 12px;
        top: 50%;
        transform: translateY(-50%);
        color: #94a3b8;
        background: transparent;
        border: 0;
        padding: 0;
    }

    .filter-card {
        background: #ffffff;
        border: 1px solid #e3eaf4;
        border-radius: 18px;
        box-shadow: 0 8px 24px rgba(15, 23, 42, 0.04);
    }

    .sales-table-card {
        border: 1px solid #e3eaf4;
        border-radius: 20px;
        overflow: hidden;
        box-shadow: 0 10px 30px rgba(15, 23, 42, 0.05);
    }

    .summary-card {
        background: linear-gradient(135deg, #d9f0ff 0%, #c5e6fb 48%, #acd7f5 100%);
        border: 1px solid #82bee7;
        border-radius: 16px;
        box-shadow: 0 8px 22px rgba(14, 116, 144, 0.12);
        color: #082f49;
    }

    .summary-card .summary-label {
        color: #073b63;
        font-size: 0.68rem;
        font-weight: 800;
        letter-spacing: 0.08em;
        text-transform: uppercase;
    }

.summary-card .summary-value {
   font-size: 1.55rem;
    font-weight: 800;
    line-height: 1.1;
    color: #064f91;
    text-shadow: none;
}

    .summary-card .summary-subtle {
        color: #164e63;
        font-size: 0.76rem;
        font-weight: 600;
    }

    .summary-toolbar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
        margin-bottom: 8px;
    }

    .summary-actions {
        display: flex;
        align-items: center;
        gap: 6px;
        flex-wrap: wrap;
    }

    .summary-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        min-height: 32px;
        background: #ffffff;
        color: #063d6b;
        border: 1px solid #6faed8;
        border-radius: 8px;
        padding: 5px 10px;
        font-size: 0.74rem;
        font-weight: 700;
        line-height: 1.2;
        text-decoration: none;
        box-shadow: 0 2px 6px rgba(8, 47, 73, 0.07);
        white-space: nowrap;
        transition: background-color .15s ease, border-color .15s ease, box-shadow .15s ease;
    }

    .summary-btn:hover,
    .summary-btn:focus-visible {
        color: #022c4a;
        background: #f3fbff;
        border-color: #2f8dc7;
        box-shadow: 0 3px 8px rgba(8, 47, 73, 0.12);
    }

    .summary-btn:focus-visible,
    .summary-filter-grid .btn:focus-visible,
    .sales-table-card .dropdown-toggle:focus-visible {
        outline: 2px solid #1479b8;
        outline-offset: 2px;
    }

    .summary-filter-grid .form-label {
        color: #073b63;
        font-size: 0.65rem;
        font-weight: 800;
        letter-spacing: 0.06em;
        text-transform: uppercase;
    }

    .summary-filter-grid .form-control,
    .summary-filter-grid .input-group-text,
    .summary-filter-grid .btn {
        border-radius: 8px;
        min-height: 34px;
        height: 34px;
        padding-top: 4px;
        padding-bottom: 4px;
    }

    .summary-filter-grid .btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 5px;
        min-width: 104px;
        padding-inline: 10px;
        font-size: 0.76rem;
        font-weight: 700;
        line-height: 1.2;
        white-space: nowrap;
    }

    .summary-filter-grid .input-group-text,
    .summary-filter-grid .form-control {
        border-color: #75b7df;
    }

    .summary-filter-grid .form-control,
    .summary-filter-grid .input-group-text {
        background: #ffffff;
        color: #082f49;
        font-weight: 600;
    }

    .summary-filter-grid .form-control::placeholder {
        color: #64748b;
        opacity: 1;
    }

    .summary-filter-grid .btn-light {
        color: #082f49;
        background: #ffffff;
        border-color: #6faed8;
        font-weight: 800;
    }

    .summary-filter-grid .btn-outline-light {
        color: #063d6b;
        border-color: #2f8dc7;
        background: rgba(255, 255, 255, 0.36);
        font-weight: 800;
    }

    .summary-filter-grid .btn-outline-light:hover {
        color: #022c4a;
        background: #ffffff;
        border-color: #1d6fa5;
    }

    .payment-total-strip {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
        gap: 8px;
        margin-top: 10px;
    }

    .payment-total-card {
        display: block;
        background: rgba(255, 255, 255, 0.88);
        border: 1px solid #75b7df;
        border-radius: 12px;
        padding: 8px 10px;
        box-shadow: 0 8px 18px rgba(8, 47, 73, 0.06);
        color: inherit;
        text-decoration: none;
        transition: border-color 0.18s ease, box-shadow 0.18s ease, transform 0.18s ease;
    }

    a.payment-total-card:hover {
        border-color: #1479b8;
        box-shadow: 0 12px 24px rgba(8, 47, 73, 0.12);
        color: inherit;
        transform: translateY(-1px);
    }

    .payment-total-card.active {
        background: #ffffff;
        border-color: #075985;
        box-shadow: 0 0 0 2px rgba(7, 89, 133, 0.16), 0 12px 24px rgba(8, 47, 73, 0.12);
    }

    .payment-total-card .payment-label {
        color: #073b63;
        font-size: 0.63rem;
        font-weight: 800;
        letter-spacing: 0.06em;
        text-transform: uppercase;
    }

    .payment-total-card .payment-amount {
        color: #064f91;
        font-size: 0.95rem;
        font-weight: 800;
        margin-top: 2px;
        line-height: 1.15;
    }

    .payment-total-card .summary-subtle {
        margin-top: 2px;
        font-size: 0.7rem;
        line-height: 1.2;
    }

    .pos-sales-compact .summary-card .fs-2 {
        font-size: 1.45rem !important;
        line-height: 1.1;
    }

    .pos-sales-compact .summary-card .summary-subtle.mt-2 {
        margin-top: 0.25rem !important;
    }

    .pos-sales-compact .summary-filter-grid {
        --bs-gutter-x: 0.75rem;
        --bs-gutter-y: 0.5rem;
        margin-top: 0.25rem !important;
    }

    .pos-sales-compact .summary-filter-grid .form-label,
    .pos-sales-compact .summary-filter-grid .spb-period-fields label {
        margin-bottom: 3px;
        font-size: 0.62rem;
    }

    .pos-sales-compact .summary-filter-grid > .spb-period-fields {
        gap: 6px;
        margin-top: 4px;
    }

    .pos-sales-compact .summary-filter-grid .form-control,
    .pos-sales-compact .summary-filter-grid .input-group-text,
    .pos-sales-compact .summary-filter-grid .btn,
    .pos-sales-compact .summary-filter-grid .spb-period-fields .form-control,
    .pos-sales-compact .summary-filter-grid .spb-period-fields .form-select {
        min-height: 34px;
        height: 34px;
        padding-top: 4px;
        padding-bottom: 4px;
        border-radius: 8px;
        font-size: 0.82rem;
    }

    .pos-sales-compact .summary-filter-grid .btn {
        min-width: 104px;
        padding-inline: 10px !important;
    }

    .pos-sales-compact .summary-card {
        margin-bottom: 0.75rem !important;
    }

    .sales-table-card .dropdown-toggle {
        min-height: 30px;
        padding: 4px 8px;
        border-radius: 7px;
        font-size: 0.72rem;
        font-weight: 700;
        line-height: 1.2;
    }

    @media (max-width: 991.98px) {
        .summary-btn {
            min-height: 34px;
            padding: 6px 10px;
        }

        .summary-filter-grid .btn {
            min-height: 36px;
            height: 36px;
        }
    }

    @media (max-width: 575.98px) {
        .summary-toolbar {
            align-items: flex-start;
        }

        .summary-actions {
            width: 100%;
        }

        .summary-btn {
            flex: 0 0 auto;
            min-height: 36px;
            padding: 6px 10px;
            font-size: 0.75rem;
        }

        .summary-filter-grid > .d-flex {
            gap: 6px !important;
        }

        .summary-filter-grid .btn {
            min-width: 0;
            min-height: 38px;
            height: 38px;
            padding-inline: 12px;
        }
    }

    .sales-total-row td {
        background: #e8edf5;
        color: #0f172a;
        font-weight: 800;
        border-top: 1px solid #d3dbe8;
    }

    @media print {
        .no-print {
            display: none !important;
        }

        .pos-content-area {
            padding: 0;
            background: #fff;
        }

        .summary-card,
        .sales-table-card {
            box-shadow: none;
            border: 1px solid #d1d5db;
        }
    }

    .table thead th {
        background-color: #f5f8ff;
        color: #5b6b87;
        text-transform: uppercase;
        font-size: 11px;
        padding: 10px;
        border: none;
        letter-spacing: 0.04em;
        font-weight: 800;
    }

    .table tbody td {
        border-color: #edf2f7;
    }

    .table tbody tr:hover {
        background: #fafcff;
    }

    .status-badge {
        font-weight: 700;
        padding: 7px 12px;
        border-radius: 50px;
        font-size: 10px;
    }

    .btn-soft-clear {
        background: #fff;
        color: #475569;
        border: 1px solid #d9e2ef;
    }

    .btn-soft-clear:hover {
        background: #f8fafc;
        color: #334155;
    }

    .badge-soft-branch {
        background: #f8fafc;
        color: #334155;
        border: 1px solid #e2e8f0;
    }

    .sale-avatar {
        width: 28px;
        height: 28px;
        background: #eef4ff;
        color: #3156c8;
        font-size: 11px;
        font-weight: 700;
    }

    .status-paid {
        background: #dcfce7;
        color: #166534;
        border-color: #bbf7d0;
    }

    .status-partial {
        background: #fef3c7;
        color: #92400e;
        border-color: #fde68a;
    }

    .status-unpaid {
        background: #fee2e2;
        color: #b91c1c;
        border-color: #fecaca;
    }
</style>

@php
    $selectedSaleDate = request('sale_date');
    $dateFrom = request('date_from');
    $dateTo = request('date_to');
    $filterDateLabel = $reportingPeriod->label() . ' · ' . $reportingPeriod->dates();
    $paymentStatusOptions = [
        '' => 'All payment statuses',
        'paid' => 'Paid',
        'partial' => 'Partial',
        'unpaid' => 'Unpaid',
    ];
    $paymentMethodOptions = [
        '' => 'All payment modes',
        'cash' => 'Cash',
        'credit' => 'Credit / Unpaid',
        'transfer' => 'Bank Transfer',
        'card' => 'POS / Card',
        'wallet' => 'Customer Wallet',
        'charge_to_room' => 'Charge to Room',
        'web' => 'Online / Web',
    ];
    foreach (($paymentAccountOptions ?? collect()) as $account) {
        $paymentMethodOptions['account:'.$account->id] = $account->name;
    }
    $paymentFilterBase = request()->except(['page', 'payment_method', 'export']);
    $selectedPaymentMethod = (string) request('payment_method');

@endphp

<div class="pos-content-area pos-sales-compact">
    <div class="report-header">
        <div>
                <h3 class="fw-bold mb-0" style="color: #0f172a;">Sales Register</h3>
                <p class="text-muted small mb-0">Review sales totals, transactions, receipts, and payment status.</p>
                <div class="mt-2">
                    <span class="badge badge-soft-branch px-3 py-2">
                        <i class="fas fa-code-branch me-2 text-primary"></i>
                        Active Branch: {{ $activeBranch['name'] ?? 'All Business Activity' }}
                    </span>
                    @if(\App\Support\PlanAccess::resolveTierForUser($posSalesUser) !== 'starter' && $posSalesCan(['sales.invoices.view_all', 'sales.invoices.view_own', 'sales.invoices.view']))
                        <a class="btn btn-sm btn-outline-primary ms-2" href="{{ route('invoices.index', ['search' => ltrim(trim((string) request('invoice_no')), '# ')]) }}">Find Invoice</a>
                    @endif
                </div>
        </div>
        <div class="d-none d-md-flex gap-3 align-items-center">
            <span class="badge bg-white text-dark border p-2 shadow-sm">
                <i class="fas fa-calendar-alt text-primary me-2"></i>
                {{ $selectedSaleDate ? \Illuminate\Support\Carbon::parse($selectedSaleDate)->format('D, M d, Y') : date('D, M d, Y') }}
            </span>
            <form action="{{ route('pos.sales') }}" method="GET" class="header-search-container" role="search">
                @if(request()->boolean('reprint'))
                    <input type="hidden" name="reprint" value="1">
                @endif
                <button type="submit" class="header-search-icon" aria-label="Search invoices"><i class="fas fa-search" aria-hidden="true"></i></button>
                <input type="search" name="invoice_no" class="form-control header-search-input" aria-label="Search by invoice or receipt number"
                       placeholder="Search invoice or receipt number" value="{{ request('invoice_no') }}">
            </form>
        </div>
    </div>

    <div class="card summary-card mb-3">
        <div class="card-body p-2 p-lg-3">
            <div class="summary-toolbar no-print">
                <div class="summary-label mb-0">{{ $posReceiptLookupMode ? 'Receipt Lookup' : 'Sales Summary & Filters' }}</div>
                <div class="summary-actions">
                    <button type="button" class="summary-btn" onclick="window.print()">
                        <i class="fas fa-print"></i>
                        <span>Print</span>
                    </button>
                    @if($posCanExportSalesLog)
                        <a href="{{ request()->fullUrlWithQuery(['export' => 'xlsx']) }}" class="summary-btn">
                            <i class="fas fa-file-excel"></i>
                            <span>Excel</span>
                        </a>
                    @endif
                </div>
            </div>

            <div class="row g-2 align-items-center">
                <div class="col-lg-8">
                    <div class="summary-label">{{ $posReceiptLookupMode ? 'Receipt Search' : 'Gross POS Sales Amount' }}</div>
                    @if($posReceiptLookupMode)
                        <div class="summary-value" style="font-size: 1.35rem;">Find and reprint receipts only</div>
                        <div class="summary-subtle mt-2">Use invoice number, customer, or date to locate a receipt.</div>
                    @else
                        <div class="summary-value">₦{{ \App\Support\CompactNumber::format((float) ($totalRevenue ?? 0), 2) }}</div>
                        <div class="summary-subtle mt-2">{{ $filterDateLabel }} • Gross sales before Balance Sheet profit adjustments</div>
                    @endif
                </div>
                <div class="col-lg-4 text-lg-end">
                    <div class="summary-label">{{ $posReceiptLookupMode ? 'Matches' : ($selectedPaymentAccount ? 'Paid Into '.$selectedPaymentAccount->name : 'Total Paid') }}</div>
                    @if($posReceiptLookupMode)
                    <div class="fs-2 fw-bold">{{ number_format((int) ($totalSalesCount ?? 0)) }}</div>
                    @else
                    <div class="fs-2 fw-bold">₦{{ \App\Support\CompactNumber::format((float) ($selectedAccountTotal ?? $totalAmountPaid ?? 0), 2) }}</div>
                    @endif
                    <div class="summary-subtle mt-2">{{ $posReceiptLookupMode ? 'Receipt records found' : number_format((int) ($totalSalesCount ?? 0)) . ' filtered POS transactions' }}</div>
                </div>
            </div>

            <form action="{{ route('pos.sales') }}" method="GET" data-reporting-period class="row g-2 align-items-end mt-1 summary-filter-grid no-print">
                <div class="col-lg-3 col-md-6">
                    <label class="form-label">Business Location</label>
                    <select name="branch_id" class="form-control form-control-sm">
                        <option value="">All visible locations</option>
                        @foreach(($branchOptions ?? []) as $branchId => $branchName)
                            <option value="{{ $branchId }}" @selected((string) request('branch_id') === (string) $branchId)>{{ $branchName }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-lg-3 col-md-6">
                    <label class="form-label">Invoice No</label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text"><i class="fas fa-hashtag text-muted"></i></span>
                        <input type="text" name="invoice_no" class="form-control" placeholder="e.g. INV-100" value="{{ request('invoice_no') }}">
                    </div>
                </div>
                <div class="col-lg-3 col-md-6">
                    <label class="form-label">Customer</label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text"><i class="fas fa-user text-muted"></i></span>
                        <input type="text" name="customer_name" class="form-control" placeholder="Customer name" value="{{ request('customer_name') }}">
                    </div>
                </div>
                <div class="col-lg-3 col-md-6">
                    <label class="form-label">Cashier / User</label>
                    <select name="user_id" class="form-control form-control-sm">
                        <option value="">All users</option>
                        @foreach(($staffOptions ?? []) as $staffId => $staffName)
                            <option value="{{ $staffId }}" @selected((string) request('user_id') === (string) $staffId)>{{ $staffName }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-lg-3 col-md-6">
                    <label class="form-label">Payment Status</label>
                    <select name="payment_status" class="form-control form-control-sm">
                        @foreach($paymentStatusOptions as $value => $label)
                            <option value="{{ $value }}" @selected((string) request('payment_status') === (string) $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-lg-3 col-md-6">
                    <label class="form-label">Payment Mode</label>
                    <select name="payment_method" class="form-control form-control-sm" onchange="this.form.submit()">
                        @foreach($paymentMethodOptions as $value => $label)
                            <option value="{{ $value }}" @selected($selectedPaymentMethod === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @include('components.reporting-period-fields', ['periodFieldId' => 'pos-sales'])
                <div class="col-lg-12 d-flex gap-2 flex-wrap">
                    <button type="submit" class="btn btn-light btn-sm px-4">
                        <i class="fas fa-filter me-1"></i> Apply Filter
                    </button>
                    <a href="{{ route('pos.sales') }}" class="btn btn-outline-light btn-sm px-4">
                        <i class="fas fa-sync me-1"></i> Reset
                    </a>
                </div>
            </form>

            @if(!$posReceiptLookupMode)
                <div class="payment-total-strip">
                    @foreach(($paymentBreakdown ?? []) as $methodKey => $paymentTotal)
                        @continue($methodKey === 'charge_to_room' && !($showChargeToRoomSummary ?? false))
                        @php
                            $isActivePaymentMode = $selectedPaymentMethod === (string) $methodKey;
                            $paymentModeUrl = route('pos.sales', $isActivePaymentMode
                                ? $paymentFilterBase
                                : array_merge($paymentFilterBase, ['payment_method' => $methodKey]));
                        @endphp
                        <a class="payment-total-card {{ $isActivePaymentMode ? 'active' : '' }}" href="{{ $paymentModeUrl }}">
                            <div class="payment-label">{{ $paymentTotal['label'] }}</div>
                            <div class="payment-amount">₦{{ \App\Support\CompactNumber::format((float) ($paymentTotal['amount'] ?? 0), 2) }}</div>
                            <div class="summary-subtle">{{ number_format((int) ($paymentTotal['count'] ?? 0)) }} sale(s){{ $isActivePaymentMode ? ' selected' : '' }}</div>
                        </a>
                    @endforeach
                    <div class="payment-total-card">
                        <div class="payment-label">Balance Due</div>
                        <div class="payment-amount">₦{{ \App\Support\CompactNumber::format((float) ($totalBalance ?? 0), 2) }}</div>
                        <div class="summary-subtle">After paid amount</div>
                    </div>
                </div>
            @endif
        </div>
    </div>

    <div class="card sales-table-card">
        <div class="card-body p-0">
            @if($sales->count())
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="ps-4">Date / Time</th>
                            <th>Invoice Info</th>
                            <th>Customer</th>
                            <th>Items</th>
                            <th class="text-end">Total Amount</th>
                            <th class="text-end">{{ $selectedPaymentAccount ? 'Paid Into '.$selectedPaymentAccount->name : 'Paid' }}</th>
                            <th>Payment Mode</th>
                            <th class="text-center">Status</th>
                            <th class="text-center pe-4">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($sales as $sale)
                        @php
                            $itemsCount = $sale->items?->count() ?? 0;
                            $itemsQty = $sale->items?->sum('qty') ?? 0;
                            $paymentDetails = is_array($sale->payment_details) ? $sale->payment_details : [];
                            $splitPayments = is_array($paymentDetails['split'] ?? null) ? $paymentDetails['split'] : [];
                            $activeChannels = collect([
                                'cash' => 'Cash',
                                'transfer' => 'Bank Transfer',
                                'card' => 'POS / Card',
                            ])->filter(fn ($label, $channel) => (float) ($splitPayments[$channel] ?? 0) > 0)->values();
                            $paymentModeLabel = $activeChannels->count() === 1
                                ? $activeChannels->first()
                                : match (strtolower((string) $sale->payment_method)) {
                                    'transfer', 'bank_transfer' => 'Bank Transfer',
                                    'card', 'pos' => 'POS / Card',
                                    'split' => 'Split Payment',
                                    'charge_to_room' => 'Charge to Room',
                                    default => 'Cash',
                                };
                            $badgeStyle = match($sale->payment_status) {
                                'paid' => 'status-paid',
                                'partial' => 'status-partial',
                                'unpaid' => 'status-unpaid',
                                default => 'bg-light text-secondary border'
                            };
                        @endphp
                        <tr>
                            <td class="ps-4">
                                <div class="text-dark small fw-bold">{{ $sale->reporting_sale_date ? \Carbon\CarbonImmutable::parse($sale->reporting_sale_date)->format('d M Y') : '—' }}</div>
                                <div class="text-muted" style="font-size: 10px;">{{ $sale->created_at?->copy()->setTimezone(config('reporting.timezone'))->format('h:i A') ?? '—' }}</div>
                            </td>
                            <td>
                                <a class="fw-bold" href="{{ route('sales.invoice.show', $sale->id) }}">#{{ $sale->invoice_no }}</a>
                                <small class="text-muted" style="font-size: 10px;">ID: {{ $sale->id }}</small>
                                @if(($sale->source_type ?? null) === 'quotation')
                                    <div class="small mt-1">
                                        <span class="badge bg-info-light text-info border">
                                            From quotation {{ $sale->source_reference ?? ('#' . $sale->source_id) }}
                                        </span>
                                    </div>
                                @elseif(data_get($sale->payment_details, 'converted_from.type') === 'quotation')
                                    <div class="small mt-1">
                                        <span class="badge bg-info-light text-info border">
                                            From quotation {{ data_get($sale->payment_details, 'converted_from.reference') }}
                                        </span>
                                    </div>
                                @endif
                            </td>
                            <td>
                                <div class="d-flex align-items-center">
                                    <div class="rounded-circle d-flex align-items-center justify-content-center me-2 sale-avatar">
                                        {{ substr($sale->customer_name ?? 'W', 0, 1) }}
                                    </div>
                                    <span class="fw-medium text-dark">{{ $sale->customer_name ?? 'Walk-in Customer' }}</span>
                                </div>
                            </td>
                            <td>
                                <div class="fw-bold text-dark">{{ $itemsCount }} item(s)</div>
                                <small class="text-muted" style="font-size: 10px;">Qty: {{ \App\Support\CompactNumber::format($itemsQty, 2) }}</small>
                            </td>
                            <td class="text-end fw-bold text-dark" style="font-size: 15px;">
                                ₦{{ \App\Support\CompactNumber::format($sale->total, 2) }}
                            </td>
                            <td class="text-end fw-bold text-dark" style="font-size: 15px;">
                                ₦{{ \App\Support\CompactNumber::format($selectedPaymentAccount ? \App\Support\PosSalesAccountFilter::amount($sale, (int) $selectedPaymentAccount->id) : (float) ($sale->amount_paid ?? $sale->paid ?? 0), 2) }}
                            </td>
                            <td>
                                <span class="badge bg-white text-dark border">
                                    {{ $sale->payment_report_label }}
                                </span>
                            </td>
                            <td class="text-center">
                                <span class="badge border status-badge {{ $badgeStyle }}">
                                    {{ strtoupper($sale->payment_status) }}
                                </span>
                            </td>
                            <td class="text-center pe-4">
                                <div class="dropdown">
                                    <button class="btn btn-sm btn-white border dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                        Action
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end">
                                        <li><a class="dropdown-item" href="{{ route('sales.show', $sale->id) }}"><i class="fas fa-eye me-1"></i> View Items</a></li>
                                        @php($receiptPrintUrl = \Illuminate\Support\Facades\Route::has('sales.invoice.print') ? route('sales.invoice.print', $sale->id) : url('/sales/invoice/' . $sale->id . '/print'))
                                        <li><a class="dropdown-item" href="{{ $receiptPrintUrl }}" target="_blank" rel="noopener"><i class="fas fa-file-invoice me-1"></i> Standard Receipt</a></li>
                                        <li><a class="dropdown-item" href="{{ $receiptPrintUrl }}?format=thermal&amp;paper=80" target="_blank" rel="noopener"><i class="fas fa-receipt me-1"></i> Thermal Receipt (80mm)</a></li>
                                        <li><a class="dropdown-item" href="{{ $receiptPrintUrl }}?format=thermal&amp;paper=58" target="_blank" rel="noopener"><i class="fas fa-receipt me-1"></i> Thermal Receipt (58mm)</a></li>
                                        @if($posCanReturnSales || $posCanEditSales || $posCanDeleteSales)
                                            <li><hr class="dropdown-divider"></li>
                                        @endif
                                        @if($posCanReturnSales)
                                            <li><a class="dropdown-item text-warning" href="{{ $posReturnBaseUrl }}?sale_id={{ urlencode((string) $sale->id) }}"><i class="fas fa-undo me-1"></i> Process Return</a></li>
                                        @endif
                                        @if($posCanEditSales)
                                            <li><a class="dropdown-item" href="{{ route('sales.edit', $sale->id) }}">Edit Sale</a></li>
                                        @endif
                                        @if($posCanDeleteSales)
                                            <li>
                                                <form method="POST" action="{{ route('sales.destroy', $sale->id) }}" onsubmit="return confirm('Move this sale to Deleted Invoices?');">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="dropdown-item text-danger">Move to Deleted Invoices</button>
                                                </form>
                                            </li>
                                        @endif
                                    </ul>
                                </div>
                            </td>
                        </tr>
                        @endforeach
                        <tr class="sales-total-row">
                            <td class="ps-4" colspan="3">Total</td>
                            <td class="text-end">₦{{ \App\Support\CompactNumber::format((float) ($totalRevenue ?? 0), 2) }}</td>
                            <td class="text-end">₦{{ \App\Support\CompactNumber::format((float) ($selectedAccountTotal ?? $totalAmountPaid ?? 0), 2) }}</td>
                            <td colspan="4">
                                @foreach(($paymentStatusSummary ?? []) as $statusTotal)
                                    <span class="me-3">{{ $statusTotal['label'] }} - {{ number_format((int) $statusTotal['count']) }}</span>
                                @endforeach
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="p-3 border-top bg-light">
                <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap">
                    <p class="text-muted small mb-0">Record {{ $sales->firstItem() }} to {{ $sales->lastItem() }} of {{ $sales->total() }}</p>
                    <div>
                        {{ $sales->appends(request()->query())->links('pagination::bootstrap-5') }}
                    </div>
                </div>
            </div>
            @else
            <div class="text-center py-5">
                <i class="fas fa-receipt fa-4x text-light mb-3"></i>
                <h5 class="text-muted">No POS sales found.</h5>
                <a href="{{ route('pos.sales') }}" class="btn btn-soft-clear btn-sm mt-2">Clear All Filters</a>
            </div>
            @endif
        </div>
    </div>
</div>

@endsection
