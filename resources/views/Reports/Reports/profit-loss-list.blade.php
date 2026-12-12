@php
    $page = 'profit-loss-list';
    $reportDate = date('Y-m-d');
    $currencyCode = $geoCurrency ?? \App\Support\GeoCurrency::currentCurrency();
    $currencyLocale = $geoCurrencyLocale ?? \App\Support\GeoCurrency::currentLocale();
    $currencySymbol = $geoCurrencySymbol ?? \App\Support\GeoCurrency::currentSymbol();
    $reportCompany = optional(auth()->user())->company;
    $reportCompanyName = optional($reportCompany)->company_name
        ?? optional($reportCompany)->name
        ?? 'SmartProbook';
    $activeBranchName = trim((string) (session('active_branch_name') ?? ''));
    $fmt = fn ($amount) => \App\Support\GeoCurrency::format((float) $amount, 'NGN', $currencyCode, $currencyLocale);
    $signedCost = fn ($amount) => ((float) $amount > 0 ? '-' : '') . \App\Support\CompactNumber::format(abs((float) $amount), 2);

    // Subdomain parameter detection for all routes
    $currentSubdomain = request()->route('subdomain') ?? 'admin';
    $routeParams = ['subdomain' => $currentSubdomain];

    // Grand Totals for Summary Cards (From Controller)
    $grandIncome = $totals->total_income ?? 0;
    $grandOtherIncome = $totals->total_other_income ?? 0;
    $grandOperatingExpense = $totals->total_operating_expense ?? 0;
    $grandPurchaseExpense = $totals->total_purchase_expense ?? 0;
    $grandExpense = $totals->total_expense ?? ($grandOperatingExpense + $grandPurchaseExpense);
    $grandGrossProfit = $grandIncome - $grandPurchaseExpense;
    $grandNet = $grandIncome + $grandOtherIncome - $grandExpense;

    // Current Page Totals for Table Footer
    $pageIncome = $profitLossData->sum('income');
    $pageOtherIncome = $profitLossData->sum('other_income');
    $pageOperatingExpense = $profitLossData->sum('operating_expense');
    $pagePurchaseExpense = $profitLossData->sum('purchase_expense');
    $pageExpense = $profitLossData->sum('expense');
    $pageNet = $pageIncome + $pageOtherIncome - $pageExpense;

    $currentUser = auth()->user();
    $currentPlanLabel = strtolower((string) (
        optional(optional($currentUser)->subscription)->plan_name
        ?: optional(optional($currentUser)->subscription)->plan
        ?: optional(optional($currentUser)->company)->plan
        ?: 'basic'
    ));
    $currentRole = strtolower((string) (optional($currentUser)->role ?? ''));
    $isProfessionalReportView = str_contains($currentPlanLabel, 'professional')
        || str_contains($currentPlanLabel, 'pro')
        || str_contains($currentPlanLabel, 'enterprise')
        || str_contains($currentPlanLabel, 'custom')
        || in_array($currentRole, ['super_admin', 'superadmin'], true);
@endphp

@extends('layout.mainlayout')

@section('style')
<style>
    .pl-page {
        max-width: 980px;
        margin: 0 auto 24px;
    }
    .pl-toolbar {
        display: flex;
        justify-content: flex-end;
        gap: 8px;
        margin-bottom: 12px;
    }
    .pl-btn {
        border: 1px solid #cbd5e1;
        background: #fff;
        color: #0f172a;
        border-radius: 999px;
        padding: 10px 16px;
        font-size: 0.74rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
    }
    .pl-sheet {
        background: #fff;
        border: 1px solid #dbe2ea;
        padding: 30px 34px 26px;
        box-shadow: 0 16px 38px rgba(15, 23, 42, 0.06);
    }
    .pl-header {
        text-align: center;
        margin-bottom: 18px;
    }
    .pl-title {
        font-size: 1.55rem;
        font-weight: 500;
        color: #111827;
        margin: 0 0 10px;
    }
    .pl-company {
        font-size: 1.15rem;
        font-weight: 500;
        text-transform: uppercase;
        color: #111827;
        margin: 0;
    }
    .pl-date,
    .pl-branch {
        margin-top: 6px;
        color: #475569;
        font-size: 0.92rem;
    }
    .pl-statement {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.92rem;
        color: #111827;
    }
    .pl-statement col:first-child { width: 74%; }
    .pl-statement col:last-child { width: 26%; }
    .pl-statement td {
        padding: 4px 0;
        vertical-align: top;
    }
    .pl-head-row td {
        border-top: 2px solid #111827;
        border-bottom: 1px solid #111827;
        padding-top: 6px;
        padding-bottom: 6px;
        font-size: 0.76rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.05em;
    }
    .pl-head-row td:last-child,
    .pl-amount {
        text-align: right;
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }
    .pl-section td {
        padding-top: 12px;
        font-weight: 500;
    }
    .pl-line td:first-child {
        padding-left: 32px;
    }
    .pl-total td {
        font-weight: 700;
        border-top: 1px solid #cbd5e1;
        padding-top: 4px;
    }
    .pl-grand td {
        font-weight: 700;
        border-top: 3px double #111827;
        padding-top: 5px;
    }
    .pl-note {
        margin-top: 16px;
        padding: 10px 14px;
        border: 1px solid #e2e8f0;
        background: #f8fafc;
        color: #475569;
        font-size: 0.82rem;
    }
    .pl-breakdown {
        margin-top: 22px;
        border-top: 1px solid #e2e8f0;
        padding-top: 18px;
    }
    .pl-breakdown h3 {
        margin: 0 0 12px;
        font-size: 0.95rem;
        font-weight: 700;
        color: #111827;
        text-transform: uppercase;
        letter-spacing: 0.04em;
    }
    #profitLossTable {
        font-size: 12.5px !important;
    }
    #profitLossTable thead th {
        font-size: 0.75rem !important;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        background-color: #f8fafc;
        color: #334155;
        border-bottom: 1px solid #dbe7f5;
    }
    #profitLossTable tbody td,
    #profitLossTable tfoot td {
        vertical-align: middle;
    }
    .dt-buttons { margin-bottom: 15px; gap: 5px; display: flex; }
    .dt-button {
        border: 1px solid #d1d5db !important;
        background: #fff !important;
        font-size: 0.76rem !important;
        font-weight: 600 !important;
        border-radius: 999px !important;
        padding: 0.5rem 0.9rem !important;
        color: #374151 !important;
    }
    @media (max-width: 767.98px) {
        .pl-sheet {
            padding: 20px 16px;
        }
        .pl-title {
            font-size: 1.3rem;
        }
        .pl-company {
            font-size: 1rem;
        }
    }
    /* ── P&L Filter Bar ───────────────────────────────────── */
    .pl-filter-bar {
        display: flex;
        flex-wrap: wrap;
        align-items: flex-end;
        gap: 10px 14px;
        background: #fff;
        border: 1px solid #dbe2ea;
        border-radius: 10px;
        padding: 14px 18px;
        margin-bottom: 18px;
        box-shadow: 0 2px 8px rgba(15,23,42,0.04);
    }
    .pl-filter-group {
        display: flex;
        flex-direction: column;
        gap: 4px;
        min-width: 130px;
    }
    .pl-filter-label {
        font-size: 0.67rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: #64748b;
    }
    .pl-filter-bar select,
    .pl-filter-bar input[type="date"] {
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        padding: 6px 10px;
        font-size: 0.84rem;
        color: #1e293b;
        background: #f8fafc;
        height: 36px;
        outline: none;
    }
    .pl-filter-bar select:focus,
    .pl-filter-bar input[type="date"]:focus {
        border-color: #6366f1;
        background: #fff;
    }
    .pl-filter-actions {
        display: flex;
        align-items: flex-end;
        gap: 8px;
        padding-bottom: 0;
    }
    .pl-btn-run {
        height: 36px;
        padding: 0 18px;
        border-radius: 6px;
        background: #4f46e5;
        color: #fff;
        border: none;
        font-size: 0.84rem;
        font-weight: 600;
        cursor: pointer;
        transition: background .15s;
    }
    .pl-btn-run:hover { background: #4338ca; }
    @media print {
        .no-print, .pl-filter-bar, .dataTables_filter, .dt-buttons, .pagination-wrapper { display: none !important; }
        .page-wrapper { margin: 0; padding: 0; background: white; }
        .pl-page {
            max-width: none;
            margin: 0;
        }
        .pl-sheet {
            box-shadow: none;
            border: none;
            padding: 0;
        }
    }
</style>
@endsection

@section('content')
<div class="page-wrapper">
    <div class="content container-fluid">

        <div class="page-header mb-3">
            <div class="row align-items-center">
                <div class="col">
                    @component('components.page-header')
                        @slot('title') {{ __('Financial Statement (P&L)') }} @endslot
                    @endcomponent
                </div>
                <div class="col-auto d-flex gap-2 no-print">
                    <button onclick="window.print()" class="btn btn-white btn-sm border shadow-sm">
                        <i class="feather-printer"></i> {{ __('Print Report') }}
                    </button>
                    <button id="emailReportBtn" class="btn btn-primary btn-sm shadow-sm">
                        <i class="feather-mail"></i> {{ __('Email Summary') }}
                    </button>
                </div>
            </div>
        </div>
        @include('Reports.partials.context-strip', [
            'reportLabel' => 'Profit and Loss Report',
            'periodLabel' => request('start_date') || request('end_date')
                ? 'Filtered Financial Window'
                : 'Current Business Performance',
        ])

        <form method="GET" action="{{ route('reports.profit-loss', $routeParams) }}" class="pl-filter-bar no-print" id="plFilterForm">
            {{-- Period preset --}}
            <div class="pl-filter-group">
                <span class="pl-filter-label">Report Period</span>
                <select id="plPreset" name="preset" onchange="plApplyPreset(this.value)">
                    @foreach($presets as $key => $p)
                        <option value="{{ $key }}"
                            data-from="{{ $p['from'] }}"
                            data-to="{{ $p['to'] }}"
                            {{ ($activePreset ?? 'this_month') === $key ? 'selected' : '' }}>
                            {{ $p['label'] }}
                        </option>
                    @endforeach
                </select>
            </div>
            {{-- From date --}}
            <div class="pl-filter-group">
                <span class="pl-filter-label">From</span>
                <input type="date" name="start_date" id="plFrom" value="{{ $startDate ?? '' }}">
            </div>
            {{-- To date --}}
            <div class="pl-filter-group">
                <span class="pl-filter-label">To</span>
                <input type="date" name="end_date" id="plTo" value="{{ $endDate ?? '' }}">
            </div>
            {{-- Branch selector (only shown when company has multiple branches) --}}
            @if(isset($allBranches) && $allBranches->count() > 1)
            <div class="pl-filter-group">
                <span class="pl-filter-label">Branch</span>
                <select name="branch_id" onchange="this.form.submit()">
                    <option value="all" {{ ($activeBranch['scope'] ?? '') === 'all' ? 'selected' : '' }}>All Branches</option>
                    @foreach($allBranches as $br)
                        <option value="{{ $br['id'] }}" {{ ($activeBranch['id'] ?? '') == $br['id'] ? 'selected' : '' }}>
                            {{ $br['name'] }}
                        </option>
                    @endforeach
                </select>
            </div>
            @endif
            <div class="pl-filter-actions">
                <button type="submit" class="pl-btn-run">Run Report</button>
            </div>
        </form>

        <div class="pl-page mb-4">
            <div class="pl-toolbar no-print">
                <button type="button" onclick="window.print()" class="pl-btn">Print</button>
                <button type="button" onclick="$('#profitLossTable').DataTable().button('.buttons-excel').trigger()" class="pl-btn">Excel</button>
            </div>

            <div class="pl-sheet">
                <div class="pl-header">
                    <h1 class="pl-title">Profit and Loss Statement</h1>
                    <div class="pl-company">{{ $reportCompanyName }}</div>
                    <div class="pl-date">
                        For the period {{ \Carbon\Carbon::parse($startDate)->format('d M Y') }} to {{ \Carbon\Carbon::parse($endDate)->format('d M Y') }}
                    </div>
                    @if(($activeBranch['scope'] ?? 'branch') !== 'all' && !empty($activeBranch['name']))
                        <div class="pl-branch">Branch: {{ $activeBranch['name'] }}</div>
                    @elseif(($activeBranch['scope'] ?? '') === 'all')
                        <div class="pl-branch">All Branches</div>
                    @endif
                </div>

                <table class="pl-statement">
                    <colgroup>
                        <col>
                        <col>
                    </colgroup>
                    <tbody>
                        <tr class="pl-head-row">
                            <td></td>
                            <td>Total</td>
                        </tr>
                        <tr class="pl-section">
                            <td>Income</td>
                            <td></td>
                        </tr>
                        <tr class="pl-line">
                            <td>Sales / Revenue</td>
                            <td class="pl-amount">{{ $fmt($grandIncome) }}</td>
                        </tr>
                        <tr class="pl-total">
                            <td>Total Income</td>
                            <td class="pl-amount">{{ $fmt($grandIncome) }}</td>
                        </tr>
                        <tr class="pl-section">
                            <td>Cost of Sales</td>
                            <td></td>
                        </tr>
                        <tr class="pl-line">
                            <td>Cost of Goods Sold</td>
                            <td class="pl-amount">{{ $fmt($grandPurchaseExpense) }}</td>
                        </tr>
                        <tr class="pl-total" style="font-weight:700;">
                            <td>Gross Profit</td>
                            <td class="pl-amount">{{ $fmt($grandGrossProfit) }}</td>
                        </tr>
                        @if(abs((float) $grandOtherIncome) > 0.0001)
                            <tr class="pl-section">
                                <td>Other Income</td>
                                <td></td>
                            </tr>
                            <tr class="pl-line">
                                <td>Inventory Adjustment Gains</td>
                                <td class="pl-amount">{{ $fmt($grandOtherIncome) }}</td>
                            </tr>
                        @endif
                        <tr class="pl-section">
                            <td>Operating Expenses</td>
                            <td></td>
                        </tr>
                        @forelse(($operatingExpenseBreakdown ?? collect()) as $expenseLine)
                            <tr class="pl-line">
                                <td>{{ $expenseLine->name ?? 'Other Operating Expense' }}</td>
                                <td class="pl-amount">{{ $fmt((float) ($expenseLine->total ?? 0)) }}</td>
                            </tr>
                        @empty
                            <tr class="pl-line">
                                <td>Operating Expenses</td>
                                <td class="pl-amount">{{ $fmt($grandOperatingExpense) }}</td>
                            </tr>
                        @endforelse
                        <tr class="pl-total">
                            <td>Total Operating Expenses</td>
                            <td class="pl-amount">{{ $fmt($grandOperatingExpense) }}</td>
                        </tr>
                        <tr class="pl-grand">
                            <td>Net Profit / Loss</td>
                            <td class="pl-amount">{{ $fmt($grandNet) }}</td>
                        </tr>
                    </tbody>
                </table>

                <div class="pl-note">
                    Inventory purchases remain stock assets until items are sold. Stock count increases appear as inventory adjustment gains, while decreases appear as operating losses; reconcile count increases to physical stock and receipt records.
                </div>

                <div class="pl-breakdown">
                    <h3>{{ __('Period Breakdown') }}</h3>
                    <div class="table-responsive">
                        <table id="profitLossTable" class="table table-hover">
                        <thead>
                            <tr>
                                <th>{{ __('Transaction Date') }}</th>
                                <th>{{ __('Income (₦)') }}</th>
                                <th>{{ __('Other Income (₦)') }}</th>
                                <th>{{ __('COGS (₦)') }}</th>
                                <th>{{ __('OpEx (₦)') }}</th>
                                <th>{{ __('Total Costs (₦)') }}</th>
                                <th>{{ __('Net (₦)') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($profitLossData as $item)
                                @php $dailyProfit = $item->income + ($item->other_income ?? 0) - $item->expense; @endphp
                                <tr>
                                    <td class="fw-semibold" data-order="{{ $item->report_date }}">{{ \Carbon\Carbon::parse($item->report_date)->format('D, d M Y') }}</td>
                                    <td class="text-success">+{{ \App\Support\CompactNumber::format($item->income, 2) }}</td>
                                    <td class="text-success">{{ (float) ($item->other_income ?? 0) > 0 ? '+' : '' }}{{ \App\Support\CompactNumber::format($item->other_income ?? 0, 2) }}</td>
                                    <td class="text-muted">{{ $signedCost($item->purchase_expense ?? 0) }}</td>
                                    <td class="text-muted">{{ $signedCost($item->operating_expense ?? 0) }}</td>
                                    <td class="text-danger">{{ $signedCost($item->expense) }}</td>
                                    <td class="fw-semibold {{ $dailyProfit >= 0 ? 'text-success' : 'text-danger' }}">
                                        {{ \App\Support\CompactNumber::format($dailyProfit, 2) }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-light fw-bold">
                            <tr>
                                <td>PAGE TOTALS</td>
                                <td class="text-success">₦{{ \App\Support\CompactNumber::format($pageIncome, 2) }}</td>
                                <td class="text-success">₦{{ \App\Support\CompactNumber::format($pageOtherIncome, 2) }}</td>
                                <td class="text-muted">₦{{ \App\Support\CompactNumber::format($pagePurchaseExpense, 2) }}</td>
                                <td class="text-muted">₦{{ \App\Support\CompactNumber::format($pageOperatingExpense, 2) }}</td>
                                <td class="text-danger">₦{{ \App\Support\CompactNumber::format($pageExpense, 2) }}</td>
                                <td class="{{ $pageNet >= 0 ? 'text-success' : 'text-danger' }}">
                                    ₦{{ \App\Support\CompactNumber::format($pageNet, 2) }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                </div>
                <div class="mt-3 pagination-wrapper no-print">
                    {{ $profitLossData->appends(request()->query())->links() }}
                </div>
            </div>
        </div>

    </div>
</div>
@endsection

@section('script')
<script>
$(document).ready(function() {
    if ($('#profitLossTable').length > 0) {
        $('#profitLossTable').DataTable({
            "bFilter": true,
            "bInfo": true,
            "paging": false,
            "autoWidth": false,
            "order": [[0, "desc"]],
            "language": {
                search: ' ',
                searchPlaceholder: "Search report date or amount..."
            },
            dom: 'Bfrtip',
            buttons: [
                {
                    extend: 'excelHtml5',
                    className: 'dt-button',
                    text: '<i class="fas fa-table me-1"></i> Excel',
                    title: 'Profit_Loss_Statement_{{ $reportDate }}',
                    footer: true
                },
                {
                    extend: 'pdfHtml5',
                    className: 'dt-button',
                    text: '<i class="fas fa-file-pdf me-1"></i> PDF',
                    title: 'Profit and Loss Statement',
                    footer: true,
                    orientation: 'portrait',
                    pageSize: 'A4',
                    customize: function(doc) {
                        doc.defaultStyle.fontSize = 9;
                        doc.styles.tableHeader.fontSize = 10;
                    }
                }
            ]
        });
    }

    // Email Logic using Grand Totals
    $('#emailReportBtn').on('click', function() {
        const subject = "Business P&L Summary: {{ $reportDate }}";
        const body =
            "Hello,\n\nHere is the financial summary for the selected period:\n\n" +
            "Grand Total Revenue: ₦{{ \App\Support\CompactNumber::format($grandIncome, 2) }}\n" +
            "Inventory Adjustment Gains: ₦{{ \App\Support\CompactNumber::format($grandOtherIncome, 2) }}\n" +
            "Purchase Cost: ₦{{ \App\Support\CompactNumber::format($grandPurchaseExpense, 2) }}\n" +
            "Operating Expenses: ₦{{ \App\Support\CompactNumber::format($grandOperatingExpense, 2) }}\n" +
            "Grand Total Expenses: ₦{{ \App\Support\CompactNumber::format($grandExpense, 2) }}\n" +
            "Net Profit/Loss: ₦{{ \App\Support\CompactNumber::format($grandNet, 2) }}\n\n" +
            "Generated via SmartProbook.";
        const token = '{{ csrf_token() }}';
        const recipient = prompt('Send report to email (leave blank to use your account email):') ?? null;
        if (recipient === null) return;
        $('#emailReportBtn').prop('disabled', true).text('Sending...');
        fetch("{{ route('reports.email-report') }}", {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': token
            },
            body: JSON.stringify({
                subject,
                body,
                recipient: recipient.trim() || null,
                report_html: window.captureReportEmailHtml ? window.captureReportEmailHtml() : ''
            })
        })
        .then(res => res.json())
        .then(data => alert(data.message || 'Email request sent.'))
        .catch(() => alert('Email failed. Please check mail settings.'))
        .finally(() => $('#emailReportBtn').prop('disabled', false).html('<i class="fas fa-envelope"></i> {{ __('Email Summary') }}'));
    });
});

/** P&L Preset Switcher **/
function plApplyPreset(preset) {
    const sel = document.getElementById('plPreset');
    const opt = sel ? sel.querySelector('option[value="' + preset + '"]') : null;
    if (opt && preset !== 'custom') {
        document.getElementById('plFrom').value = opt.dataset.from || '';
        document.getElementById('plTo').value   = opt.dataset.to   || '';
        document.getElementById('plFilterForm').submit();
    }
    // custom: user sets dates manually and clicks Run Report
}

/** Shared Printing Script **/
function printPage() {
    window.print();
}
</script>
@endsection
