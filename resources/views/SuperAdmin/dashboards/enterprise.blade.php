@extends('layout.mainlayout')

@section('dashboard_variant', 'enterprise')

@section('content')

<link rel="stylesheet" href="{{ asset('assets/css/enterprise-business-overview.css') }}?v={{ filemtime(public_path('assets/css/enterprise-business-overview.css')) }}">

<style> 
    :root { 
        --deep-sapphire: #061a44; 
        --smat-gold: #d7a928; 
        --crystal-blue: #f7faff; 
        --glass-bg: rgba(255, 255, 255, 0.9); 
        --bubble-accent: rgba(6, 26, 68, 0.05); 
    }

    /* Page Container with Bubble Background */
    .pos-content-area {
        margin-left: 0;
        width: 100%;
        max-width: 100%;
        padding: 40px;
        background-color: var(--crystal-blue);
        min-height: 100vh;
        position: relative;
        overflow-x: clip;
    }

    /* Aesthetic Bubbles */
    .pos-content-area::before, .pos-content-area::after {
        content: ''; position: absolute; border-radius: 50%; 
        background: var(--bubble-accent); filter: blur(60px); z-index: 0;
    }
    .pos-content-area::before { width: 500px; height: 500px; top: -150px; right: -100px; }
    .pos-content-area::after { width: 350px; height: 350px; bottom: -50px; left: -80px; }

    body.mini-sidebar .pos-content-area,
    body.sidebar-icon-only .pos-content-area {
        margin-left: 0;
        width: 100%;
        max-width: 100%;
    }

    @media (max-width: 991.98px) {
        .pos-content-area { margin-left: 0 !important; width: 100% !important; max-width: 100% !important; padding: 20px; }
    }

    /* Enterprise Header Styling */
    .enterprise-header {
        position: relative; z-index: 1;
        border-left: 6px solid var(--smat-gold);
        padding-left: 20px; margin-bottom: 40px;
        display: flex; justify-content: space-between; align-items: center;
        gap: 18px;
        overflow: hidden;
    }

    .enterprise-header-title {
        flex: 0 1 310px;
        min-width: 240px;
    }

    .enterprise-header-title h3 {
        font-size: clamp(1.6rem, 2vw, 2.35rem);
        line-height: 1.08;
    }

    .enterprise-dashboard-actions {
        flex: 1 1 auto;
        min-width: 0;
        justify-content: flex-end;
        gap: 0.75rem !important;
    }

    .enterprise-dashboard-actions .branch-chip,
    .enterprise-dashboard-actions .btn {
        min-height: 54px;
        max-width: 170px;
        padding: 0.58rem 0.85rem !important;
        border-radius: 999px !important;
        font-size: 0.78rem;
        line-height: 1.18;
        white-space: normal;
        text-align: center;
        flex: 0 1 auto;
    }

    .enterprise-dashboard-actions .branch-chip {
        max-width: 190px;
        justify-content: center;
    }

    .enterprise-dashboard-actions .btn i,
    .enterprise-dashboard-actions .branch-chip i {
        margin-right: 0.35rem !important;
    }

    .enterprise-dashboard-logo {
        height: 58px;
        max-width: 120px;
        object-fit: contain;
        flex: 0 0 auto;
    }

    @media (max-width: 1500px) {
        .enterprise-header {
            padding-left: 16px;
        }

        .enterprise-dashboard-actions .branch-chip,
        .enterprise-dashboard-actions .btn {
            max-width: 148px;
            min-height: 48px;
            padding: 0.48rem 0.72rem !important;
            font-size: 0.72rem;
        }

        .enterprise-dashboard-actions .branch-chip {
            max-width: 170px;
        }

        .enterprise-dashboard-logo {
            height: 50px;
            max-width: 100px;
        }
    }

    /* Premium Card Design */
    .enterprise-card {
        border: none; border-radius: 25px;
        background: var(--glass-bg);
        backdrop-filter: blur(10px);
        box-shadow: 0 15px 35px rgba(6, 26, 68, 0.05);
        transition: transform 0.3s ease;
        z-index: 1; position: relative;
        height: 100%;
    }
    .enterprise-card:hover { transform: translateY(-5px); }

    .master-badge {
        background: linear-gradient(45deg, var(--deep-sapphire), #004a8f);
        color: white; font-size: 0.65rem;
        letter-spacing: 1px; font-weight: 800;
        padding: 6px 15px; border-radius: 50px;
        text-transform: uppercase;
        box-shadow: 0 4px 15px rgba(6, 26, 68, 0.2);
    }
    .live-chip {
        font-size: 10px;
        font-weight: 800;
        letter-spacing: .4px;
        text-transform: uppercase;
        padding: 4px 8px;
        border-radius: 999px;
        background: rgba(25, 135, 84, 0.12);
        color: #198754;
    }
    .mini-metric {
        border: 1px solid #e5edf8;
        border-radius: 12px;
        background: #fff;
        padding: 10px 12px;
        height: 100%;
    }
    .mini-metric .label { font-size: 10px; color: #64748b; text-transform: uppercase; font-weight: 700; margin-bottom: 4px; }
    .mini-metric .value { font-size: 0.88rem; font-weight: 800; color: #0f172a; line-height: 1.1; }
    .metric-glass h4 { font-size: 1.2rem; line-height: 1.1; letter-spacing: -0.02em; }
    .activity-row {
        display: flex;
        justify-content: space-between;
        gap: 12px;
        padding: 12px 0;
        border-bottom: 1px solid #eef4fb;
    }
    .activity-row:last-child { border-bottom: none; }
    .enterprise-card,
    .mini-metric {
        color: #0f172a !important;
    }

    .enterprise-card .text-white,
    .mini-metric .text-white {
        color: #0f172a !important;
    }

    .enterprise-card .text-muted,
    .mini-metric .text-muted {
        color: #64748b !important;
    }

    @media (max-width: 991.98px) {
        .enterprise-header {
            flex-direction: column;
            align-items: stretch;
            padding-left: 12px;
            margin-bottom: 24px;
            overflow: visible;
        }

        .enterprise-header-title {
            order: 2;
            min-width: 0;
        }

        .enterprise-dashboard-actions {
            order: 1;
            display: grid !important;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            width: 100%;
            gap: 8px !important;
            margin-top: 10px;
        }

        .enterprise-dashboard-actions .btn,
        .enterprise-dashboard-actions .branch-chip {
            width: 100%;
            max-width: none;
            min-height: 46px;
            margin: 0;
            padding: 0.45rem 0.6rem !important;
            justify-content: center;
            text-align: center;
            font-size: 0.7rem;
        }

        .enterprise-dashboard-logo { display: none; }
    }

    .branch-chip {
        display: inline-flex;
        align-items: center;
        gap: 0.45rem;
        padding: 0.55rem 0.95rem;
        border-radius: 999px;
        background: rgba(15, 58, 138, 0.08);
        color: #0f3a8a;
        font-size: 0.78rem;
        font-weight: 800;
        letter-spacing: 0.02em;
    }

    body.spb-dashboard .spb-dashboard-heading.enterprise-header:not(.hotel-hero):not(.farm-hero):not(.starter-hero) {
        flex-wrap: nowrap;
        align-items: center;
        gap: 12px;
        min-height: 0;
        margin-bottom: 16px !important;
        padding: 10px 16px !important;
        overflow: visible;
    }

    body.spb-dashboard .enterprise-header-title {
        flex: 0 0 390px;
        min-width: 0;
    }

    body.spb-dashboard .enterprise-header-title > .d-flex {
        flex-wrap: nowrap !important;
        align-items: center;
        gap: 8px !important;
        margin-bottom: 4px !important;
    }

    body.spb-dashboard .enterprise-header-title h3 {
        flex: 0 0 auto;
        font-size: clamp(1.35rem, 1.55vw, 1.65rem) !important;
        line-height: 1.1;
        white-space: nowrap;
    }

    body.spb-dashboard .enterprise-header-title .master-badge {
        flex: 0 0 auto;
        padding: 5px 9px;
        font-size: 0.56rem;
        letter-spacing: 0.06em;
        white-space: nowrap;
    }

    body.spb-dashboard .enterprise-header-title p {
        max-width: 42ch;
        font-size: 0.82rem;
        line-height: 1.3 !important;
    }

    body.spb-dashboard .enterprise-header .enterprise-dashboard-actions {
        flex: 1 1 0%;
        flex-wrap: nowrap !important;
        gap: 8px !important;
        min-width: 0;
        margin-top: 0;
    }

    body.spb-dashboard .enterprise-dashboard-actions .branch-chip,
    body.spb-dashboard .enterprise-dashboard-actions .btn {
        flex: 1 1 120px;
        min-width: 0;
        min-height: 40px;
        max-width: none;
        padding: 7px 10px !important;
        font-size: 0.66rem;
        line-height: 1.15;
    }

    body.spb-dashboard .enterprise-dashboard-actions .branch-chip {
        flex: 0 1 155px;
    }

    body.spb-dashboard .enterprise-dashboard-actions .enterprise-dashboard-logo {
        flex: 0 0 72px;
        width: 72px;
        height: 38px;
        max-width: 72px;
    }

    @media (max-width: 1199.98px) {
        body.spb-dashboard .spb-dashboard-heading.enterprise-header:not(.hotel-hero):not(.farm-hero):not(.starter-hero) {
            flex-direction: column;
            align-items: stretch;
            gap: 10px;
            padding: 12px 14px !important;
        }

        body.spb-dashboard .enterprise-header-title {
            order: 0;
            flex: 0 1 auto;
            min-width: 0;
        }

        body.spb-dashboard .enterprise-dashboard-actions {
            order: 1;
            display: grid !important;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            width: 100%;
            margin-top: 0;
        }

        body.spb-dashboard .enterprise-dashboard-actions .branch-chip,
        body.spb-dashboard .enterprise-dashboard-actions .btn {
            width: 100%;
            min-height: 38px;
            margin: 0;
        }

        body.spb-dashboard .enterprise-dashboard-actions .enterprise-dashboard-logo {
            display: none;
        }
    }

    @media (max-width: 575.98px) {
        body.spb-dashboard .enterprise-header-title > .d-flex {
            flex-wrap: wrap !important;
        }

        body.spb-dashboard .enterprise-header-title h3 {
            white-space: normal;
        }

        body.spb-dashboard .enterprise-dashboard-actions .branch-chip {
            grid-column: 1 / -1;
        }
    }

    /* Override btn-white hover to use theme blue instead of purple */
    .pos-content-area .btn-white {
        color: #061a44;
    }
    .pos-content-area .btn-white:hover {
        background-color: #0f3a8a !important;
        border-color: #0f3a8a !important;
        color: #fff !important;
        box-shadow: none !important;
    }
    /* Override btn-outline-primary to use theme blue */
    .pos-content-area .btn-outline-primary {
        border-color: #0f3a8a;
        color: #0f3a8a;
    }
    .pos-content-area .btn-outline-primary:hover {
        background-color: #0f3a8a !important;
        border-color: #0f3a8a !important;
        color: #fff !important;
        box-shadow: none !important;
    }

    /* Print Logic */
    @media print {
        .pos-content-area { margin-left: 0 !important; padding: 0 !important; background: white !important; }
        .sidebar, .header, .btn-print-action, .pos-content-area::before, .pos-content-area::after { display: none !important; }
        .enterprise-card { box-shadow: none !important; border: 1px solid #eee !important; }
    }
</style>

<div class="pos-content-area"> 
    @include('SuperAdmin.partials._subscription_status_banner')

    @php
        $reportingToday = \App\Support\ReportingPeriod::today();
        $salesByMonth = collect($monthlySalesData ?? [])->keyBy('month_num');
        $expensesByMonth = collect($monthlyExpenseData ?? [])->keyBy('month_num');
        $trend = collect(range(1, $reportingToday->month))->map(fn ($month) => [
            'label' => $reportingToday->startOfYear()->addMonths($month - 1)->format('M'),
            'sales' => (float) ($salesByMonth->get($month)->total_sales ?? 0),
            'expenses' => (float) ($expensesByMonth->get($month)->total_expenses ?? 0),
        ]);
        $salesPeak = $trend->sortByDesc('sales')->first();
        $bestMonthLabel = $salesPeak['sales'] > 0 ? $salesPeak['label'] : '—';
        $hasTrend = $salesByMonth->isNotEmpty() || $expensesByMonth->isNotEmpty();
        $invoiceStatuses = [
            ['label' => 'Paid', 'key' => 'paid', 'count' => (int) ($metrics['paidInvoices'] ?? 0)],
            ['label' => 'Partially paid', 'key' => 'partial', 'count' => (int) ($metrics['partialInvoices'] ?? 0)],
            ['label' => 'Unpaid', 'key' => 'unpaid', 'count' => (int) ($metrics['unpaidInvoices'] ?? 0)],
        ];
        $invoiceTotal = array_sum(array_column($invoiceStatuses, 'count'));
        $paidShare = $invoiceTotal > 0 ? round($invoiceStatuses[0]['count'] / $invoiceTotal * 100) : 0;
        $branchScope = $activeBranch['scope'] ?? 'branch';
        $branchLabel = $dashboardBranchLabel ?? ($branchScope === 'all' ? 'All Branches' : ($activeBranch['name'] ?? 'Workspace Default'));
        $dashboardBaseUrl = Route::has('workspace.business.dashboard') ? route('workspace.business.dashboard') : url()->current();
        $allBranchesUrl = $dashboardBaseUrl . '?all_branches=1&branch_scope=all';
    @endphp

    <div class="enterprise-header spb-dashboard-heading">
        <div class="enterprise-header-title"> 
            <div class="d-flex align-items-center gap-2 mb-1"> 
                <h3 class="fw-bold mb-0" style="color: var(--deep-sapphire);">Enterprise overview</h3>
                <span class="master-badge"><i class="fas fa-crown me-1 text-warning"></i> Master Access</span> 
            </div> 
            <p class="text-muted small mb-0">A clear view of sales, inventory and finance across your business.</p>
        </div> 
        <div class="d-flex align-items-center gap-3 enterprise-dashboard-actions"> 
            <span class="branch-chip">
                <i class="fas fa-code-branch"></i>
                Active Branch: {{ $branchLabel }}
            </span>
            @if($branchScope === 'all')
                <a href="{{ $dashboardBaseUrl }}" class="btn btn-white shadow-sm border-0 px-4 py-2 btn-print-action" style="border-radius: 12px; font-weight: 800; color: var(--deep-sapphire);">
                    <i class="fas fa-filter me-2 text-primary"></i> CURRENT BRANCH
                </a>
            @else
                <a href="{{ $allBranchesUrl }}" class="btn btn-white shadow-sm border-0 px-4 py-2 btn-print-action" style="border-radius: 12px; font-weight: 800; color: var(--deep-sapphire);">
                    <i class="fas fa-layer-group me-2 text-primary"></i> ALL BRANCHES
                </a>
            @endif
            <a href="{{ route('branches.index') }}" class="btn btn-white shadow-sm border-0 px-4 py-2 btn-print-action" style="border-radius: 12px; font-weight: 800; color: var(--deep-sapphire);"> 
                <i class="fas fa-code-branch me-2 text-primary"></i> MANAGE BRANCHES
            </a> 
            <button onclick="printReport()" class="btn btn-white shadow-sm border-0 px-4 py-2 btn-print-action" style="border-radius: 12px; font-weight: 800; color: var(--deep-sapphire);"> 
                <i class="fas fa-file-pdf me-2 text-danger"></i> GENERATE MASTER REPORT 
            </button> 
            <img src="{{ asset('assets/img/logos.png') }}" class="enterprise-dashboard-logo" alt="Smat Logo"> 
        </div> 
    </div>
    <details class="enterprise-period-panel" @if($reportingPeriod->key === 'custom') open @endif>
        <summary>
            <strong>Reporting period</strong>
            <span class="text-muted">{{ $reportingPeriod->label() }} · {{ $reportingPeriod->dates() }}</span>
        </summary>
        @include('SuperAdmin.partials._sales_reporting_period')
    </details>

    <div class="enterprise-overview">
        <section class="enterprise-kpis" aria-label="Financial summary">
            <article class="enterprise-revenue-card">
                <div class="enterprise-revenue-copy">
                    <h4 class="enterprise-kpi-label">Sales Revenue · {{ $reportingPeriod->label() }}</h4>
                    <p class="enterprise-kpi-value">₦{{ \App\Support\CompactNumber::format($metrics['totalSales'] ?? 0, 2) }}</p>
                    <p class="enterprise-kpi-period">{{ $branchLabel }}</p>
                </div>
                <div class="enterprise-paid-ring" style="--paid-share: {{ $paidShare }}%;">
                    <strong>{{ $invoiceTotal ? $paidShare.'%' : '—' }}</strong>
                    <small>Invoices paid</small>
                </div>
            </article>
            @foreach([
                ['label' => 'Net Profit · '.$reportingPeriod->label(), 'key' => 'netProfit', 'icon' => 'fa-chart-line', 'tone' => 'profit'],
                ['label' => 'Expenses · '.$reportingPeriod->label(), 'key' => 'totalExpenses', 'icon' => 'fa-receipt', 'tone' => 'expenses'],
                ['label' => 'Inventory Value', 'key' => 'inventoryValue', 'icon' => 'fa-warehouse', 'tone' => 'stock'],
            ] as $kpi)
                <article class="enterprise-kpi">
                    <span class="enterprise-kpi-icon is-{{ $kpi['tone'] }}" aria-hidden="true"><i class="fas {{ $kpi['icon'] }}"></i></span>
                    <h4 class="enterprise-kpi-label">{{ $kpi['label'] }}</h4>
                    <p class="enterprise-kpi-value">₦{{ \App\Support\CompactNumber::format($metrics[$kpi['key']] ?? 0, 2) }}</p>
                </article>
            @endforeach
        </section>

        <section class="enterprise-analytics" aria-label="Sales and invoice analytics">
            <article class="enterprise-analytics-panel">
                <h4>Monthly Performance Trend</h4>
                <p class="enterprise-analytics-subtitle">Sales and expenses · {{ $reportingToday->year }} year to date</p>
                @if($hasTrend)
                    <div class="enterprise-trend-chart">
                        <canvas id="enterpriseMonthlyTrend" role="img" aria-label="Monthly sales and expenses for {{ $reportingToday->year }}"></canvas>
                    </div>
                    <dl class="enterprise-trend-summary">
                        <div><dt>Best revenue month</dt><dd>{{ $bestMonthLabel }}</dd></div>
                        <div><dt>Average monthly sales</dt><dd>₦{{ \App\Support\CompactNumber::format($trend->avg('sales'), 2) }}</dd></div>
                        <div><dt>Average monthly expenses</dt><dd>₦{{ \App\Support\CompactNumber::format($trend->avg('expenses'), 2) }}</dd></div>
                    </dl>
                @else
                    <p class="enterprise-empty mt-3">No sales or expenses have been recorded this year.</p>
                @endif
            </article>

            <article class="enterprise-analytics-panel">
                <h4>Invoice Status</h4>
                <p class="enterprise-analytics-subtitle">{{ number_format($invoiceTotal) }} {{ \Illuminate\Support\Str::plural('invoice', $invoiceTotal) }} · {{ $reportingPeriod->label() }}</p>
                @if($invoiceTotal)
                    <dl class="enterprise-invoice-breakdown">
                        @foreach($invoiceStatuses as $status)
                            <div class="is-{{ $status['key'] }}">
                                <dt><span>{{ $status['label'] }}</span><span>{{ number_format($status['count']) }}</span></dt>
                                <dd aria-hidden="true"><span style="--invoice-share: {{ $status['count'] / $invoiceTotal * 100 }}%;"></span></dd>
                            </div>
                        @endforeach
                    </dl>
                @else
                    <p class="enterprise-empty mt-3">No invoices in this reporting period.</p>
                @endif
            </article>
        </section>
    </div>

    <div class="row g-4 mb-4">
        <div class="col-xl-4">
            <div class="card enterprise-card p-4">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h5 class="fw-bold mb-0" style="color: var(--deep-sapphire);">
                        <i class="fas fa-file-invoice-dollar me-2 opacity-50 text-info"></i> Latest Invoices
                    </h5>
                    <span class="text-muted small">Updated on refresh</span>
                </div>
                <div class="table-responsive">
                    @include('SuperAdmin.partials._latest_invoices')
                </div>
            </div>
        </div>
        <div class="col-xl-6">
            <div class="card enterprise-card p-4">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h5 class="fw-bold mb-0" style="color: var(--deep-sapphire);">
                        <i class="fas fa-exclamation-triangle me-2 opacity-50 text-danger"></i> Low Stock Alerts
                    </h5>
                    <button class="btn btn-sm btn-outline-danger rounded-pill px-3">Restock All</button>
                </div>
                @include('SuperAdmin.partials._low_stock')
            </div>
        </div>
    </div>

    <div class="row g-4 mb-4">
        <div class="col-xl-4">
            <div class="card enterprise-card p-4">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h5 class="fw-bold mb-0" style="color: var(--deep-sapphire);">
                        <i class="fas fa-chart-bar me-2 opacity-50 text-warning"></i> Top Product Performance
                    </h5>
                    <span class="text-muted small">{{ date('Y') }}</span>
                </div>
                <div style="height: 300px;">
                    <canvas id="enterpriseTopProductsChart"></canvas>
                </div>
            </div>
        </div>
        <div class="col-xl-4">
            <div class="card enterprise-card p-4">
                <h5 class="fw-bold mb-3" style="color: var(--deep-sapphire);">Geographic Distribution</h5>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Country</th><th class="text-end">Records</th></tr></thead>
                        <tbody>
                            @forelse($countryHeatMap as $country => $count)
                                <tr><td>{{ $country }}</td><td class="text-end">{{ number_format($count) }}</td></tr>
                            @empty
                                <tr><td colspan="2" class="text-center text-muted py-3">No countries on file.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-xl-4">
            <div class="card enterprise-card p-4">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h5 class="fw-bold mb-0" style="color: var(--deep-sapphire);">
                        <i class="fas fa-users me-2 opacity-50 text-primary"></i> Top Customers
                    </h5>
                    <span class="text-muted small">Live ranking</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Customer</th>
                                <th class="text-end">Invoices</th>
                                <th class="text-end">Spend</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse(($topCustomers ?? collect()) as $customer)
                                <tr>
                                    <td>{{ $customer->customer_name }}</td>
                                    <td class="text-end">{{ number_format($customer->invoices_count) }}</td>
                                    <td class="text-end">₦{{ \App\Support\CompactNumber::format($customer->total_spend, 2) }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="3" class="text-center text-muted py-3">No customer spend data yet</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    @php
        $enterpriseExpiredProducts = collect($expiredProducts ?? []);
        $enterpriseExpiringSoonProducts = collect($expiringSoonProducts ?? []);
    @endphp
    @if($enterpriseExpiredProducts->isNotEmpty() || $enterpriseExpiringSoonProducts->isNotEmpty())
        <div class="row g-4 mb-4">
            <div class="col-12">
                <div class="card enterprise-card p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold mb-0" style="color: var(--deep-sapphire);">
                            <i class="fas fa-calendar-times me-2 opacity-50 text-danger"></i> Expiry Watch
                        </h5>
                        <a href="{{ route('reports.expiry-report') }}" class="btn btn-sm btn-outline-danger rounded-pill px-3">View Expiry Report</a>
                    </div>

                    @if($enterpriseExpiredProducts->isNotEmpty())
                        <div class="alert alert-danger py-2 mb-3 small">
                            <strong>{{ $enterpriseExpiredProducts->count() }} product(s) have expired</strong> and should be reviewed immediately.
                        </div>
                    @endif

                    @if($enterpriseExpiringSoonProducts->isNotEmpty())
                        <div class="alert alert-warning py-2 mb-3 small">
                            <strong>{{ $enterpriseExpiringSoonProducts->count() }} product(s) will expire within 30 days</strong>.
                        </div>
                    @endif

                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th>Status</th>
                                    <th>Expiry Date</th>
                                    <th class="text-end">Stock</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($enterpriseExpiredProducts->take(5) as $product)
                                    <tr>
                                        <td>{{ $product->name }}</td>
                                        <td><span class="badge bg-danger text-white">Expired</span></td>
                                        <td>{{ optional($product->expiry_date)->format('d M Y') }}</td>
                                        <td class="text-end">{{ \App\Support\CompactNumber::format((float) ($product->stock ?? 0), 2) }}</td>
                                    </tr>
                                @endforeach
                                @foreach($enterpriseExpiringSoonProducts->take(5) as $product)
                                    <tr>
                                        <td>{{ $product->name }}</td>
                                        <td><span class="badge bg-warning text-dark">Expiring Soon</span></td>
                                        <td>{{ optional($product->expiry_date)->format('d M Y') }}</td>
                                        <td class="text-end">{{ \App\Support\CompactNumber::format((float) ($product->stock ?? 0), 2) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    @endif

    <div class="row g-4">
        <div class="col-xl-12">
            <div class="card enterprise-card p-4">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h5 class="fw-bold mb-0" style="color: var(--deep-sapphire);">
                        <i class="fas fa-stream me-2 opacity-50 text-info"></i> Operations Feed
                    </h5>
                    <span class="text-muted small">{{ count($activities ?? []) }} live events</span>
                </div>
                <div class="row g-4">
                    <div class="col-lg-5">
                        <div class="d-grid gap-3">
                            <div class="mini-metric">
                                <div class="label">Cashflow Health</div>
                                <div class="value">{{ $dashboardHealth['cashflow'] ?? 'Healthy' }}</div>
                            </div>
                            <div class="mini-metric">
                                <div class="label">Inventory Health</div>
                                <div class="value">{{ $dashboardHealth['inventory'] ?? 'Healthy' }}</div>
                            </div>
                            <div class="mini-metric">
                                <div class="label">Margin Outlook</div>
                                <div class="value">{{ $dashboardHealth['margin'] ?? 'Stable' }}</div>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-7">
                        @forelse(($activities ?? collect())->take(6) as $activity)
                            <div class="activity-row">
                                <div>
                                    <div class="fw-bold small text-dark">{{ $activity->description }}</div>
                                    <div class="text-muted small">{{ optional($activity->created_at)->diffForHumans() }}</div>
                                </div>
                                <div class="text-end">
                                    <div class="small fw-bold" style="color: var(--deep-sapphire);">₦{{ \App\Support\CompactNumber::format((float) ($activity->amount ?? 0), 2) }}</div>
                                    <div class="text-muted small text-uppercase">{{ $activity->status ?? 'paid' }}</div>
                                </div>
                            </div>
                        @empty
                            <div class="text-center text-muted py-4 small">No recent activity yet.</div>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script> 
    function printReport() { 
        window.print(); 
    } 
</script>
<script src="{{ asset('assets/plugins/chartjs/chart.min.js') }}"></script>
<script>
    (() => {
        function renderEnterpriseCharts() {
            if (!window.Chart) return;

            const trendCanvas = document.getElementById('enterpriseMonthlyTrend');
            const productsCanvas = document.getElementById('enterpriseTopProductsChart');
            const charts = [];

            if (trendCanvas && !Chart.getChart(trendCanvas)) {
                const trend = @json($trend->values());
                const currency = new Intl.NumberFormat('en-NG', { style: 'currency', currency: 'NGN' });
                const compactCurrency = new Intl.NumberFormat('en-NG', {
                    style: 'currency', currency: 'NGN', notation: 'compact', maximumFractionDigits: 1,
                });

                charts.push(new Chart(trendCanvas, {
                    type: 'line',
                    data: {
                        labels: trend.map(month => month.label),
                        datasets: [
                            {
                                label: 'Sales',
                                data: trend.map(month => month.sales),
                                borderColor: '#15488a',
                                backgroundColor: 'rgba(21, 72, 138, .08)',
                                fill: true,
                            },
                            {
                                label: 'Expenses',
                                data: trend.map(month => month.expenses),
                                borderColor: '#a87918',
                                backgroundColor: '#a87918',
                            },
                        ],
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: { mode: 'index', intersect: false },
                        elements: {
                            line: { tension: .3, borderWidth: 2.5 },
                            point: { radius: 2, hoverRadius: 5, borderWidth: 2 },
                        },
                        plugins: {
                            legend: { align: 'end', labels: { usePointStyle: true, boxWidth: 8, color: '#536782' } },
                            tooltip: {
                                callbacks: { label: item => item.dataset.label + ': ' + currency.format(item.parsed.y) },
                            },
                        },
                        scales: {
                            x: { grid: { display: false }, ticks: { color: '#536782', maxTicksLimit: 8 } },
                            y: {
                                beginAtZero: true,
                                grid: { color: '#edf1f6' },
                                ticks: { color: '#536782', maxTicksLimit: 5, callback: value => compactCurrency.format(value) },
                            },
                        },
                    },
                }));
            }

            const topProducts = @json($topProducts ?? []);
            if (productsCanvas && !Chart.getChart(productsCanvas)) {
                const enterpriseBarGradient = productsCanvas.getContext('2d').createLinearGradient(0, 0, 0, 300);
                enterpriseBarGradient.addColorStop(0, '#f8d66d');
                enterpriseBarGradient.addColorStop(0.5, '#d7a928');
                enterpriseBarGradient.addColorStop(1, '#8b5e18');

                charts.push(new Chart(productsCanvas, {
                    type: 'bar',
                    data: {
                        labels: topProducts.map(p => p.name),
                        datasets: [{
                            label: 'Qty Sold',
                            data: topProducts.map(p => Number(p.total_qty || 0)),
                            backgroundColor: enterpriseBarGradient,
                            borderRadius: 8
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: { legend: { display: false } },
                        scales: {
                            y: {
                                beginAtZero: true,
                                grid: { color: 'rgba(148, 163, 184, 0.18)' }
                            },
                            x: { grid: { display: false } }
                        }
                    }
                }));
            }

            if (charts.length) {
                document.addEventListener('livewire:navigating', () => charts.forEach(chart => chart.destroy()), { once: true });
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', renderEnterpriseCharts, { once: true });
        } else {
            renderEnterpriseCharts();
        }
        document.addEventListener('livewire:navigated', renderEnterpriseCharts, { once: true });
    })();
</script>

@endsection
