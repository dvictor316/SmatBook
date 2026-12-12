@extends('layout.mainlayout')

@section('content')
<style>
    .report-container { width: min(100%, 1320px); margin: 0 auto; }

    .report-header { 
        border-bottom: 1px solid #dbe7f5; 
        padding: 0.1rem 0 0.75rem;
        margin-bottom: 0.75rem;
    }

    /* Summary Cards */
    .summary-grid {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 0.75rem;
        margin-bottom: 1.25rem;
    }
    .summary-card {
        padding: 0.85rem 1rem;
        border-radius: 14px;
        background: #ffffff;
        border: 1px solid #dbe7f5;
        text-align: center;
        box-shadow: 0 10px 24px rgba(15, 23, 42, 0.04);
        min-width: 0;
    }
    .summary-label {
        font-size: 0.72rem;
        font-weight: 700;
        color: #64748b;
        text-transform: uppercase;
        display: block;
        margin-bottom: 4px;
        letter-spacing: 0.08em;
    }
    .summary-amount {
        font-size: clamp(0.88rem, 1.5vw, 1rem);
        font-weight: 800;
        line-height: 1.2;
        font-variant-numeric: tabular-nums;
        overflow-wrap: anywhere;
        word-break: break-word;
    }

    .section-title { 
        background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
        color: #fff; 
        padding: 0.7rem 1rem; 
        font-size: 0.78rem; 
        font-weight: 800; 
        text-transform: uppercase; 
        margin-top: 1.1rem;
        border-radius: 10px 10px 0 0;
        letter-spacing: 0.06em;
    }
    .cash-table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .cash-table { width: 100%; min-width: 640px; border-collapse: collapse; background: #fff; border: 1px solid #dbe7f5; border-top: 0; border-radius: 0 0 18px 18px; overflow: hidden; }
    .cash-table tr { border-bottom: 1px solid #f1f5f9; }
    .cash-table td { padding: 0.6rem 0.7rem; font-size: 0.9rem; }
    .amt-col { text-align: right; font-weight: 600; font-variant-numeric: tabular-nums; }

    .total-row {
        font-weight: 800;
        border-top: 1.5px solid #1e293b;
        border-bottom: 3.5px double #1e293b;
        padding: 1rem 0.25rem;
        margin-top: 1.5rem;
        font-size: 1rem;
    }

    .cash-report-company {
        font-size: 1.25rem;
        font-weight: 800;
        color: #102a5a;
        letter-spacing: -0.02em;
    }

    .cash-report-kicker {
        letter-spacing: 0.08em !important;
        font-size: 0.74rem !important;
    }

    .cash-report-toolbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 0.65rem;
        padding: 0.65rem;
        margin-bottom: 1rem;
        background: #f8fafc;
        border: 1px solid #dbe7f5;
        border-radius: 12px;
    }

    .cash-filter-form {
        display: grid;
        grid-template-columns: minmax(220px, 1.5fr) minmax(145px, 0.8fr) minmax(145px, 0.8fr) auto;
        align-items: center;
        gap: 0.5rem;
        flex: 1 1 auto;
        min-width: 0;
    }

    .cash-filter-form .form-select,
    .cash-filter-form .form-control,
    .cash-filter-form .btn,
    .cash-report-actions .btn {
        min-height: 38px;
        white-space: nowrap;
    }

    .cash-report-actions {
        display: flex;
        align-items: center;
        gap: 0.45rem;
        flex: 0 0 auto;
    }

    .cash-report-actions .btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.4rem;
        padding-inline: 0.75rem;
    }

    .cash-report-toolbar .btn { font-size: 0.82rem; }
    .cash-trend-card { margin-bottom: 1rem !important; }
    .cash-trend-card .card-body { padding: 0.85rem 1rem; }

    @media (max-width: 1199.98px) {
        .cash-report-toolbar {
            align-items: stretch;
            flex-direction: column;
        }

        .cash-filter-form {
            grid-template-columns: minmax(0, 1.5fr) minmax(130px, 0.8fr) minmax(130px, 0.8fr) auto;
        }
    }

    @media (max-width: 767.98px) {
        .summary-grid {
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 0.5rem;
        }

        .cash-report-toolbar {
            align-items: stretch;
            flex-direction: column;
        }

        .cash-filter-form {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }

        .cash-filter-form select,
        .cash-filter-form button {
            grid-column: 1 / -1;
        }

        .cash-report-actions .btn {
            flex: 1 1 auto;
        }

        .cash-report-company {
            font-size: 1.08rem;
        }

        .summary-grid {
            grid-template-columns: 1fr;
        }

        .cash-filter-form {
            grid-template-columns: 1fr;
        }

        .cash-filter-form select,
        .cash-filter-form button {
            grid-column: auto;
        }

        .cash-report-actions {
            width: 100%;
        }
    }

    @media print {
        .no-print { display: none !important; }
        .page-wrapper { padding-top: 0; }
    }
</style>

<div class="page-wrapper">
    <div class="report-container">
        @php
            $cashFlowCompany = \App\Models\Company::find(session('current_tenant_id')) ?? auth()->user()?->company;
            $cashFlowCompanyName = optional($cashFlowCompany)->company_name
                ?? optional($cashFlowCompany)->name
                ?? (\App\Models\Setting::businessProfile()['company_name'] ?? null)
                ?? 'SmartProbook';
        @endphp
        @include('Reports.partials.context-strip', [
            'reportLabel' => 'Cash Flow Statement',
            'periodLabel' => 'Period: ' . $start->format('d M Y') . ' to ' . $end->format('d M Y'),
        ])

        <div class="report-header">
            <div>
                <div class="text-primary fw-bold small text-uppercase cash-report-kicker">Statement of Cash Flows</div>
                <h1 class="cash-report-company m-0">{{ $cashFlowCompanyName }}</h1>
                <div class="text-muted small">{{ $accountLabel }} <span class="mx-1">·</span> {{ $start->format('d M Y') }} – {{ $end->format('d M Y') }}</div>
            </div>
        </div>

        <div class="cash-report-toolbar no-print">
                <form action="{{ route('reports.cash-flow') }}" method="GET" class="cash-filter-form">
                    <select name="account" class="form-select form-select-sm w-auto" aria-label="Cash or bank account">
                        <option value="">All Cash &amp; Bank Accounts</option>
                        <option value="cash" @selected($accountFilter === 'cash')>Cash Accounts</option>
                        <option value="bank" @selected($accountFilter === 'bank')>Bank &amp; Clearing Accounts</option>
                        @foreach($accounts as $account)
                            <option value="{{ $account->id }}" @selected($accountFilter === (string) $account->id)>{{ $account->name }} ({{ $account->code }})</option>
                        @endforeach
                    </select>
                    <input type="date" name="start_date" aria-label="Start date" value="{{ $start->toDateString() }}" class="form-control form-control-sm">
                    <input type="date" name="end_date" aria-label="End date" value="{{ $end->toDateString() }}" class="form-control form-control-sm">
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-filter" aria-hidden="true"></i> Filter</button>
                </form>
                <div class="cash-report-actions">
                    <a href="{{ route('reports.cash-flow.export', ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'account' => $accountFilter]) }}" class="btn btn-outline-success btn-sm fw-bold">
                        <i class="fas fa-file-csv" aria-hidden="true"></i> Export CSV
                    </a>
                    <button type="button" onclick="window.print()" class="btn btn-outline-dark btn-sm fw-bold"><i class="fas fa-print" aria-hidden="true"></i> Print</button>
                </div>
        </div>

        <div class="card border-0 bg-light mb-4 no-print cash-trend-card">
            <div class="card-body">
                <h6 class="small fw-bold text-muted text-uppercase mb-3">Cash Trend (Last 6 Months)</h6>
                <canvas id="cashFlowChart" style="max-height: 180px;"></canvas>
            </div>
        </div>

        @if(!$ledger)
            <div class="alert alert-info">Estimated cash movements from payments and paid expenses. Set up cash or bank ledger accounts to report posted balances.</div>
        @endif
        @include('Reports.Reports.unposted-openings', [
            'openings' => $unpostedOpeningAccounts,
            'formatOpening' => fn ($amount) => \App\Support\GeoCurrency::format($amount),
        ])

        <div class="summary-grid">
            <div class="summary-card">
                <span class="summary-label">Opening Balance</span>
                <span class="summary-amount">₦{{ \App\Support\CompactNumber::format($openingBalance, 2) }}</span>
            </div>
            <div class="summary-card">
                <span class="summary-label">Net Movement</span>
                <span class="summary-amount {{ $netCashFlow >= 0 ? 'text-success' : 'text-danger' }}">
                    {{ $netCashFlow >= 0 ? '+' : '' }}₦{{ \App\Support\CompactNumber::format($netCashFlow, 2) }}
                </span>
            </div>
            <div class="summary-card" style="border-left: 4px solid #2563eb;">
                <span class="summary-label text-primary">Closing Balance</span>
                <span class="summary-amount">₦{{ \App\Support\CompactNumber::format($closingBalance, 2) }}</span>
            </div>
        </div>

        <div class="section-title">01. Cash Inflows (Receipts)</div>
        <div class="cash-table-wrap">
        <table class="cash-table">
            @forelse($inflows as $inflow)
            <tr>
                <td>{{ \Carbon\Carbon::parse($inflow->transaction_date)->format('d M Y') }}</td>
                <td>{{ $inflow->description ?? '' }}
                    @if($inflow->account ?? null)
                        <div class="small text-muted">{{ $inflow->account->name }}</div>
                    @endif</td>
                <td class="amt-col text-success">+{{ \App\Support\CompactNumber::format($inflow->flow_amount ?? $inflow->debit, 2) }}</td>
            </tr>
            @empty
            <tr><td colspan="3" class="text-center text-muted py-3">No inflows recorded for this period.</td></tr>
            @endforelse
            <tr style="background: #f8fafc; font-weight: 700;">
                <td colspan="2">Total Period Receipts</td>
                <td class="amt-col text-success">₦{{ \App\Support\CompactNumber::format($totalInflow, 2) }}</td>
            </tr>
        </table>
        </div>
        <div class="d-flex justify-content-end mt-3">
            {{ $inflows->links() }}
        </div>

        <div class="section-title" style="background: linear-gradient(135deg, #64748b 0%, #475569 100%);">02. Cash Outflows (Payments)</div>
        <div class="cash-table-wrap">
        <table class="cash-table">
            @forelse($outflows as $outflow)
            <tr>
                <td>{{ \Carbon\Carbon::parse($outflow->transaction_date)->format('d M Y') }}</td>
                <td>{{ $outflow->description ?? '' }}
                    @if($outflow->account ?? null)
                        <div class="small text-muted">{{ $outflow->account->name }}</div>
                    @endif</td>
                <td class="amt-col text-danger">-{{ \App\Support\CompactNumber::format($outflow->flow_amount ?? $outflow->credit, 2) }}</td>
            </tr>
            @empty
            <tr><td colspan="3" class="text-center text-muted py-3">No outflows recorded for this period.</td></tr>
            @endforelse
            <tr style="background: #f8fafc; font-weight: 700;">
                <td colspan="2">Total Period Payments</td>
                <td class="amt-col text-danger">(₦{{ \App\Support\CompactNumber::format($totalOutflow, 2) }})</td>
            </tr>
        </table>
        </div>
        <div class="d-flex justify-content-end mt-3">
            {{ $outflows->links() }}
        </div>

        <div class="total-row d-flex justify-content-between">
            <span class="text-uppercase">Net Cash Position at Period End</span>
            <span>₦{{ \App\Support\CompactNumber::format($closingBalance, 2) }}</span>
        </div>

    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
    document.addEventListener('DOMContentLoaded', function() {
        const ctx = document.getElementById('cashFlowChart').getContext('2d');
        new Chart(ctx, {
            type: 'bar',
            data: {
                labels: {!! json_encode($chartData['labels']) !!},
                datasets: [
                    { label: 'Inflows', data: {!! json_encode($chartData['inflows']) !!}, backgroundColor: '#22c55e' },
                    { label: 'Outflows', data: {!! json_encode($chartData['outflows']) !!}, backgroundColor: '#ef4444' }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: { y: { beginAtZero: true } }
            }
        });
    });
</script>
@endsection
