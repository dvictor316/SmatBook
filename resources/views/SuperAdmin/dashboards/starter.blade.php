@extends('layout.mainlayout')

@section('dashboard_variant', 'starter')

@section('content')

<link rel="stylesheet" href="{{ asset('assets/css/plan-dashboards.css') }}?v={{ filemtime(public_path('assets/css/plan-dashboards.css')) }}">
<script src="{{ asset('assets/plugins/chartjs/chart.min.js') }}"></script>
@php
    $recentSales = collect($latestInvoices ?? collect())->take(6);
    $topSelling = collect($topProducts ?? [])->take(6);
    $lowStockItems = collect($lowStockProducts ?? collect())->take(6);
    $monthlySalesRows = collect($monthlySalesData ?? [])->take(-6)->values();
    $salesChartLabels = $monthlySalesRows->map(fn ($row) => $row->month ?? 'Month')->all();
    $salesChartTotals = $monthlySalesRows->map(fn ($row) => (float) ($row->total_sales ?? 0))->all();
    $topProductLabels = $topSelling->map(fn ($product) => data_get($product, 'name', 'Product'))->all();
    $topProductTotals = $topSelling->map(fn ($product) => (float) data_get($product, 'total_qty', 0))->all();
    $hasSalesChartData = count(array_filter($salesChartTotals, fn ($value) => (float) $value > 0)) > 0;
    $hasProductChartData = count(array_filter($topProductTotals, fn ($value) => (float) $value > 0)) > 0;
@endphp

<div class="starter-dashboard plan-dashboard">
    <div class="starter-shell">
        @include('SuperAdmin.partials._subscription_status_banner')

        <section class="starter-hero spb-dashboard-heading plan-dashboard-header">
            <div class="plan-dashboard-title">
                <span class="plan-dashboard-tier">Starter</span>
                @include('SuperAdmin.partials.dashboard-business-identity', ['dashboardViewLabel' => 'Sales & inventory'])
            </div>
            <div class="starter-actions plan-dashboard-actions">
                <a href="{{ route('sales.showPos') }}" class="starter-action"><i class="fas fa-plus-circle"></i> New Sale</a>
                <a href="{{ route('product-list') }}" class="starter-action"><i class="fas fa-box"></i> Products</a>
                <a href="{{ route('inventory.Products') }}" class="starter-action"><i class="fas fa-warehouse"></i> Inventory</a>
                <a href="{{ route('reports.hub') }}" class="starter-action"><i class="fas fa-chart-line"></i> Reports</a>
            </div>
        </section>

        <section class="starter-grid plan-dashboard-kpis" aria-label="Sales and inventory summary">
            <article class="starter-card starter-kpi plan-dashboard-kpi">
                <div class="starter-label">Today's Sales</div>
                <div class="starter-value">₦{{ number_format((float) ($metrics['todayRevenue'] ?? 0), 0) }}</div>
            </article>
            <article class="starter-card starter-kpi plan-dashboard-kpi">
                <div class="starter-label">Today's Transactions</div>
                <div class="starter-value">{{ number_format((int) ($metrics['totalOrders'] ?? 0)) }}</div>
            </article>
            <article class="starter-card starter-kpi plan-dashboard-kpi kpi-alert">
                <div class="starter-label">Low Stock Products</div>
                <div class="starter-value">{{ number_format((int) ($metrics['lowStockCount'] ?? 0)) }}</div>
            </article>
            <article class="starter-card starter-kpi plan-dashboard-kpi">
                <div class="starter-label">Units on Hand</div>
                <div class="starter-value">{{ number_format((float) ($metrics['activeStock'] ?? 0), 0) }}</div>
            </article>
            <article class="starter-card starter-kpi plan-dashboard-kpi kpi-gold">
                <div class="starter-label">Stock Value</div>
                <div class="starter-value">₦{{ number_format((float) ($metrics['inventoryValue'] ?? 0), 0) }}</div>
            </article>
            <article class="starter-card starter-kpi plan-dashboard-kpi">
                <div class="starter-label">Items Sold Today</div>
                <div class="starter-value">{{ number_format((int) ($metrics['itemsSoldToday'] ?? 0)) }}</div>
            </article>
        </section>

        @include('SuperAdmin.partials._sales_reporting_period')

        <section class="starter-chart-grid">
            <article class="starter-chart-card">
                <h2 class="starter-chart-head">Monthly Sales Trend</h2>
                <div class="starter-chart-wrap">
                    @if($hasSalesChartData)
                        <canvas id="starterSalesBarChart"></canvas>
                    @else
                        <div class="plan-dashboard-chart-empty">
                            <i class="fas fa-chart-column" aria-hidden="true"></i>
                            <p>No sales to chart yet.</p>
                        </div>
                    @endif
                </div>
            </article>

            <article class="starter-chart-card">
                <h2 class="starter-chart-head">Top Product Mix</h2>
                <div class="starter-chart-wrap is-doughnut">
                    @if($hasProductChartData)
                        <canvas id="starterProductDoughnutChart"></canvas>
                    @else
                        <div class="plan-dashboard-chart-empty">
                            <i class="fas fa-chart-pie" aria-hidden="true"></i>
                            <p>No product sales to chart yet.</p>
                        </div>
                    @endif
                </div>
            </article>

            <article class="starter-chart-card">
                <h2 class="plan-dashboard-chart-title">Monthly Transactions</h2>
                @include('SuperAdmin.partials._dashboard_chart', [
                    'heading' => 'Monthly Transactions',
                    'type' => 'line',
                    'labels' => collect($salesCountByMonth ?? [])->pluck('month'),
                    'values' => collect($salesCountByMonth ?? [])->pluck('total_orders'),
                    'emptyMessage' => 'No transactions to chart yet.',
                ])
            </article>
            <article class="starter-chart-card">
                <h2 class="plan-dashboard-chart-title">Sales Payment Status</h2>
                @include('SuperAdmin.partials._dashboard_chart', [
                    'heading' => 'Sales Payment Status',
                    'type' => 'pie',
                    'labels' => ['Paid', 'Partially paid', 'Unpaid'],
                    'values' => [$metrics['paidInvoices'] ?? 0, $metrics['partialInvoices'] ?? 0, $metrics['unpaidInvoices'] ?? 0],
                    'emptyMessage' => 'No sales payments in this period.',
                ])
            </article>
        </section>

        <section class="starter-split">
            <article class="starter-card">
                <div class="starter-label">Recent Sales</div>
                <div class="starter-list">
                    @forelse($recentSales as $sale)
                        <div class="starter-row">
                            <div>
                                <div class="starter-row-title">{{ $sale->invoice_no ?? $sale->order_no ?? ('Sale #' . $sale->id) }}</div>
                                <div class="starter-row-sub">{{ $sale->customer->customer_name ?? $sale->customer->name ?? 'Walk-in Customer' }}</div>
                            </div>
                            <span class="starter-pill">₦{{ number_format((float) ($sale->total ?? 0), 0) }}</span>
                        </div>
                    @empty
                        <div class="starter-empty">No recent sales yet.</div>
                    @endforelse
                </div>
            </article>

            <article class="starter-card">
                <div class="starter-label">Top Selling Products</div>
                <div class="starter-list">
                    @forelse($topSelling as $product)
                        <div class="starter-row">
                            <div>
                                <div class="starter-row-title">{{ data_get($product, 'name', 'Product') }}</div>
                                </div>
                            <span class="starter-pill">{{ number_format((float) data_get($product, 'total_qty', 0), 0) }} sold</span>
                        </div>
                    @empty
                        <div class="starter-empty">No product sales data yet.</div>
                    @endforelse
                </div>
            </article>
        </section>

        <section class="starter-split">
            <article class="starter-card">
                <div class="starter-label">Low Stock Products</div>
                <div class="starter-list">
                    @forelse($lowStockItems as $product)
                        <div class="starter-row">
                            <div>
                                <div class="starter-row-title">{{ $product->name ?? 'Product' }}</div>
                                <div class="starter-row-sub">{{ $product->category->name ?? 'Uncategorized' }}</div>
                            </div>
                            <span class="starter-pill">{{ number_format((float) ($product->available_stock ?? $product->stock ?? 0), 0) }} left</span>
                        </div>
                    @empty
                        <div class="starter-empty">Inventory levels look healthy right now.</div>
                    @endforelse
                </div>
            </article>

            <article class="starter-card">
                <div class="starter-label">Inventory At A Glance</div>
                <div class="starter-list">
                    <div class="starter-row">
                        <div>
                            <div class="starter-row-title">Products ranked by sales</div>
                        </div>
                        <span class="starter-pill">{{ number_format(collect($topProducts ?? [])->count()) }}</span>
                    </div>
                    <div class="starter-row">
                        <div>
                            <div class="starter-row-title">Customers</div>
                        </div>
                        <span class="starter-pill">{{ number_format((int) ($metrics['activeCustomers'] ?? 0)) }}</span>
                    </div>
                    <div class="starter-row">
                        <div>
                            <div class="starter-row-title">Current plan</div>
                            <div class="starter-row-sub">{{ $currentSubscription?->planLabel() ?? 'STARTER' }} · {{ ucfirst(strtolower((string) ($currentSubscription?->billing_cycle ?? 'yearly'))) }}</div>
                        </div>
                        <a href="{{ route('membership-plans') }}" class="starter-pill text-decoration-none">Manage Billing</a>
                    </div>
                </div>
            </article>
        </section>
    </div>
</div>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        if (typeof Chart === 'undefined') {
            return;
        }

        const salesLabels = @json($salesChartLabels);
        const salesTotals = @json($salesChartTotals);
        const productLabels = @json($topProductLabels);
        const productTotals = @json($topProductTotals);

        const salesCanvas = document.getElementById('starterSalesBarChart');
        if (salesCanvas && salesLabels.length) {
            new Chart(salesCanvas.getContext('2d'), {
                type: 'bar',
                data: {
                    labels: salesLabels,
                    datasets: [{
                        label: 'Sales',
                        data: salesTotals,
                        backgroundColor: [
                            '#0f3a8a',
                            '#1d4ed8',
                            '#2563eb',
                            '#3b82f6',
                            '#60a5fa',
                            '#93c5fd'
                        ],
                        borderRadius: 10,
                        borderSkipped: false,
                        maxBarThickness: 42
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            backgroundColor: 'rgba(6, 26, 68, 0.94)',
                            callbacks: {
                                label: (context) => 'Sales: ₦' + Number(context.parsed.y || 0).toLocaleString()
                            }
                        }
                    },
                    scales: {
                        x: {
                            grid: { display: false },
                            ticks: { color: '#64748b' }
                        },
                        y: {
                            beginAtZero: true,
                            grid: { color: 'rgba(148, 163, 184, 0.16)' },
                            ticks: {
                                color: '#64748b',
                                callback: (value) => '₦' + Number(value).toLocaleString()
                            }
                        }
                    }
                }
            });
        }

        const doughnutCanvas = document.getElementById('starterProductDoughnutChart');
        if (doughnutCanvas && productLabels.length) {
            new Chart(doughnutCanvas.getContext('2d'), {
                type: 'doughnut',
                data: {
                    labels: productLabels,
                    datasets: [{
                        data: productTotals,
                        backgroundColor: ['#19558d', '#c78e26', '#c44653', '#5487bc', '#886a35', '#86475a'],
                        borderColor: '#ffffff',
                        borderWidth: 3,
                        hoverOffset: 8
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '64%',
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: {
                                boxWidth: 12,
                                color: '#475569',
                                padding: 14
                            }
                        },
                        tooltip: {
                            backgroundColor: 'rgba(6, 26, 68, 0.94)',
                            callbacks: {
                                label: (context) => `${context.label}: ${Number(context.parsed || 0).toLocaleString()} sold`
                            }
                        }
                    }
                }
            });
        }
    });
</script>
@endsection
