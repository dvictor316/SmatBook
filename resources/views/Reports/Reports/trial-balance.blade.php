<?php $page = 'trial-balance'; ?>
@extends('layout.mainlayout')

@section('content')
@php
    $currencyCode = $geoCurrency ?? \App\Support\GeoCurrency::currentCurrency();
    $currencyLocale = $geoCurrencyLocale ?? \App\Support\GeoCurrency::currentLocale();
    $currencySymbol = $geoCurrencySymbol ?? \App\Support\GeoCurrency::currentSymbol();
@endphp
<style>
    :root {
        --text-dark: #1e293b;
        --text-light: #94a3b8;
        --brand-blue: #2563eb;
        --bg-alice: #f8fafc;
        --border-faint: #f1f5f9;
        --border-blue: #e0f2fe;
    }

    .report-container {
        max-width: 1280px;
        margin: 0 auto 24px auto;
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 22px;
        box-shadow: 0 16px 34px rgba(15, 23, 42, 0.06);
        padding: 1.25rem;
    }

    .report-header {
        border-bottom: 1px solid #dbe7f5;
        padding-bottom: 1rem;
        margin-bottom: 1.5rem;
    }

    .company-name {
        font-size: 1.2rem;
        font-weight: 800;
        text-transform: none;
        letter-spacing: -0.02em;
        margin: 0;
        color: #102a5a;
    }

    .report-title {
        font-size: 0.7rem;
        font-weight: 800;
        color: var(--brand-blue);
        text-transform: uppercase;
        letter-spacing: 0.12em;
    }

    .filter-card {
        background: #f8fbff;
        border: 1px solid #dbe7f5;
        border-radius: 16px;
        padding: 0.95rem;
        margin-bottom: 1.5rem;
    }

    .summary-grid {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 0.85rem;
        margin-bottom: 1.5rem;
    }

    .summary-card {
        padding: 0.9rem 1rem;
        border-radius: 16px;
        background: #ffffff;
        border: 1px solid #dbe7f5;
        box-shadow: 0 10px 24px rgba(15, 23, 42, 0.04);
        min-width: 0;
    }

    .summary-label {
        font-size: 0.66rem;
        font-weight: 700;
        color: var(--text-light);
        text-transform: uppercase;
        margin-bottom: 2px;
        display: block;
        letter-spacing: 0.08em;
    }

    .summary-amount {
        font-size: clamp(0.84rem, 1.35vw, 0.98rem);
        font-weight: 800;
        line-height: 1.2;
        font-variant-numeric: tabular-nums;
        overflow-wrap: anywhere;
        word-break: break-word;
    }

    .table-card {
        border-top: 1px solid #dbe7f5;
        border-radius: 18px;
        overflow: hidden;
        border: 1px solid #dbe7f5;
        background: #fff;
    }

    .table-scroll {
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }

    .table {
        margin-bottom: 0;
        min-width: 680px;
    }

    .table thead th {
        background: #f5f9ff;
        color: #102a5a;
        text-transform: uppercase;
        font-size: 0.68rem;
        font-weight: 800;
        letter-spacing: 0.08em;
        border-bottom: 1px solid #dbe7f5 !important;
        padding: 0.75rem 0.65rem;
    }

    .table tbody td {
        font-size: 0.82rem;
        padding: 0.75rem 0.65rem;
        border-bottom: 1px solid var(--border-faint);
        vertical-align: middle;
    }

    .account-code {
        font-weight: 700;
        color: var(--brand-blue);
        background: #eff6ff;
        padding: 0.25rem 0.5rem;
        border-radius: 999px;
        font-size: 0.66rem;
    }

    .total-row {
        background: transparent !important;
        border-top: 1.5px solid var(--text-dark);
    }

    .total-row td {
        font-weight: 800 !important;
        font-size: 0.86rem !important;
        border-bottom: 3.5px double var(--text-dark) !important; /* Accounting double line */
        padding: 0.85rem 0.65rem !important;
    }

    .btn-export {
        font-size: 0.7rem;
        padding: 0.55rem 0.85rem;
        font-weight: 700;
        text-transform: uppercase;
        border-radius: 999px;
        border: 1px solid #dbe7f5;
        background: white;
        transition: 0.2s;
    }

    .btn-export:hover { background: var(--bg-alice); }

    .status-strip {
        margin-top: 1rem;
        padding: 0.65rem 0.8rem;
        font-size: 0.62rem;
        font-weight: 800;
        text-align: center;
        border-radius: 12px;
        letter-spacing: 0.05em;
        text-transform: uppercase;
    }

    .balanced { background: #f0fdf4; color: #166534; border: 1px solid #dcfce7; }
    .unbalanced { background: #fef2f2; color: #991b1b; border: 1px solid #fee2e2; }

    .dt-buttons { display: none !important; }
    @media (max-width: 991.98px) {
        .report-container {
            padding: 1rem;
            border-radius: 18px;
        }
        .summary-grid {
            grid-template-columns: 1fr;
        }
    }
    @media (max-width: 767.98px) {
        .company-name {
            font-size: 1.05rem;
        }
        .table thead th,
        .table tbody td {
            font-size: 0.78rem !important;
        }
        .summary-amount {
            font-size: 0.82rem;
        }
        .export-actions {
            flex-wrap: wrap;
            justify-content: flex-start;
        }
        .table {
            min-width: 620px;
        }
    }
    @media print { .no-print { display: none !important; } .page-wrapper { padding-top: 0; } }
</style>

<div class="page-wrapper">
    <div class="content container-fluid">
        @php
            $reportCompany = optional(auth()->user())->company;
            $reportCompanyName = optional($reportCompany)->company_name
                ?? optional($reportCompany)->name
                ?? 'SmartProbook';
        @endphp
        <div class="page-header">
            <div class="content-page-header">
                <h5>Trial Balance</h5>
            </div>
        </div>
        @include('Reports.partials.context-strip', [
            'reportLabel' => 'Trial Balance Report',
            'periodLabel' => 'As of ' . $endDate,
        ])
        <div class="report-container">

        <div class="report-header d-flex justify-content-between align-items-end no-print">
            <div>
                <div class="report-title">Financial Audit Report</div>
                <h1 class="company-name">{{ $reportCompanyName }}</h1>
                <div class="text-muted small mt-1" style="font-size: 0.82rem;">
                    As of {{ $endDate }}
                    @if(!empty($activeBranch['name'] ?? null))
                        <span class="ms-2">· Branch: {{ $activeBranch['name'] }}</span>
                    @endif
                </div>
            </div>
            <div class="export-actions d-flex gap-1">
                <button onclick="triggerAction('.buttons-print')" class="btn-export"><i class="feather-printer me-1"></i> Print</button>
                <button onclick="triggerAction('.buttons-pdf')" class="btn-export text-danger"><i class="feather-file-text me-1"></i> PDF</button>
                <a href="{{ route('trial-balance.export', ['end_date' => $endDate, 'branch_scope' => $activeBranch['scope'] ?? 'branch', 'branch_id' => $activeBranch['id'] ?? null]) }}" class="btn-export text-success"><i class="feather-download me-1"></i> Excel</a>
            </div>
        </div>

        <div class="filter-card no-print">
            <form action="" method="GET" class="row g-2 align-items-end">
                <div class="col-md-5">
                    <label class="form-label small fw-bold text-muted">As of Date</label>
                    <input type="date" name="end_date" class="form-control form-control-sm" value="{{ $endDate }}">
                    <input type="hidden" name="start_date" value="{{ $startDate }}">
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-dark btn-sm w-100 fw-bold">Refresh</button>
                </div>
                <div class="col-12">
                    <p class="mb-0 text-muted" style="font-size:0.72rem;">
                        <i class="feather-info me-1"></i>
                        A Trial Balance is cumulative — it shows all account balances from inception up to the selected date.
                    </p>
                </div>
            </form>
        </div>

        <div class="summary-grid">
            <div class="summary-card">
                <span class="summary-label">Total Debits</span>
                <div class="summary-amount text-success">{{ \App\Support\GeoCurrency::format($totalDebits, 'NGN', $currencyCode, $currencyLocale) }}</div>
            </div>
            <div class="summary-card">
                <span class="summary-label">Total Credits</span>
                <div class="summary-amount text-danger">{{ \App\Support\GeoCurrency::format($totalCredits, 'NGN', $currencyCode, $currencyLocale) }}</div>
            </div>
            <div class="summary-card">
                <span class="summary-label">Balance Difference</span>
                <div class="summary-amount {{ abs($totalDebits - $totalCredits) < 0.01 ? 'text-muted' : 'text-danger' }}">
                    {{ \App\Support\GeoCurrency::format(abs($totalDebits - $totalCredits), 'NGN', $currencyCode, $currencyLocale) }}
                </div>
            </div>
        </div>

        @if (abs(($ledgerDifference ?? 0)) >= 0.01)
            <div class="alert alert-danger mb-3">
                <div class="fw-semibold mb-1">Ledger imbalance detected</div>
                <div>Debits: {{ \App\Support\GeoCurrency::format($ledgerDebits ?? 0, 'NGN', $currencyCode, $currencyLocale) }} · Credits: {{ \App\Support\GeoCurrency::format($ledgerCredits ?? 0, 'NGN', $currencyCode, $currencyLocale) }} · Difference: {{ \App\Support\GeoCurrency::format(abs($ledgerDifference ?? 0), 'NGN', $currencyCode, $currencyLocale) }}</div>
                @if (!empty($imbalancedEntries) && $imbalancedEntries->isNotEmpty())
                    <div class="mt-2 small">Top unbalanced entries:</div>
                    <ul class="mb-0 ps-3 small">
                        @foreach ($imbalancedEntries as $entry)
                            <li>
                                Txn #{{ $entry->transaction_id ?? 'N/A' }}
                                ·
                                {{ $entry->transaction_type ?? 'Entry' }}
                                · Ref:
                                @if(!empty($entry->reference))
                                    <a href="{{ route('general-ledger', ['reference' => $entry->reference]) }}">{{ $entry->reference }}</a>
                                @else
                                    N/A
                                @endif
                                · Related: {{ $entry->related_type ?: 'N/A' }} #{{ $entry->related_id ?: 'N/A' }}
                                · {{ $entry->description ?: 'No description' }}
                                · Δ {{ \App\Support\GeoCurrency::format(abs(((float) $entry->total_debit) - ((float) $entry->total_credit)), 'NGN', $currencyCode, $currencyLocale) }}
                            </li>
                        @endforeach
                    </ul>
                @endif
                <details class="mt-3 small">
                    <summary class="fw-semibold">Step-by-step: resolve this imbalance</summary>
                    <ol class="mt-2 mb-2 ps-3">
                        <li>Open a listed reference in General Ledger and review all debit and credit postings.</li>
                        <li>Compare the posting with its original sale, purchase, payment, or opening document, including date and branch.</li>
                        <li>Correct the source transaction in its original screen where possible. If a journal correction is necessary, use only a verified amount and the correct accounts.</li>
                        <li>Refresh both reports and confirm the debit/credit difference is zero.</li>
                    </ol>
                    <p class="mb-2">Do not add a balancing amount without supporting records; this report never creates adjustment entries.</p>
                    <a href="{{ route('general-ledger') }}">Open General Ledger</a>
                    <span aria-hidden="true"> · </span>
                    <a href="{{ route('manual-journal') }}">Open Manual Journal</a>
                </details>
            </div>
        @endif

        @if (abs($statementDifference ?? 0) >= 0.01 && abs($ledgerDifference ?? 0) < 0.01)
            <div class="alert alert-warning mb-3">The displayed account balances differ by {{ \App\Support\GeoCurrency::format(abs($statementDifference), 'NGN', $currencyCode, $currencyLocale) }}. Review opening balances and account assignments.</div>
        @endif

        @php $reportBalancesVerified = abs($totalDebits - $totalCredits) < 0.01 && abs($ledgerDifference ?? 0) < 0.01; @endphp
        @include('Reports.Reports.unposted-openings', [
            'openings' => $unpostedOpeningAccounts ?? collect(),
            'formatOpening' => fn ($amount) => \App\Support\GeoCurrency::format($amount, 'NGN', $currencyCode, $currencyLocale),
            'reportBalancesVerified' => $reportBalancesVerified,
        ])
        <div class="table-card">
            <div class="table-scroll">
            <table class="table align-middle" id="trialBalanceTable">
                <thead>
                    <tr>
                        <th class="ps-1">Code</th>
                        <th>Account Description</th>
                        <th>Type</th>
                        <th class="text-end">Debit ({{ $currencySymbol }})</th>
                        <th class="text-end pe-1">Credit ({{ $currencySymbol }})</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($accounts as $account)
                    <tr>
                        <td class="ps-1"><span class="account-code">{{ $account->code }}</span></td>
                        <td class="fw-bold" style="color: var(--text-dark)">
                            {{ $account->name }}
                            <a class="ms-1 small no-print" href="{{ route('general-ledger', ['account_id' => $account->id, 'end_date' => $endDate, 'branch_id' => $activeBranch['id'] ?? null, 'branch_scope' => $activeBranch['scope'] ?? 'branch', 'from_inception' => 1]) }}">Ledger</a>
                        </td>
                        <td class="text-muted" style="font-size: 0.65rem;">{{ $account->type }}</td>
                        <td class="text-end fw-bold">{{ $account->debit_balance > 0 ? \App\Support\CompactNumber::format($account->debit_balance, 2) : '0.00' }}</td>
                        <td class="text-end fw-bold pe-1">{{ $account->credit_balance > 0 ? \App\Support\CompactNumber::format($account->credit_balance, 2) : '0.00' }}</td>
                    </tr>
                    @empty
                    <tr><td colspan="5" class="text-center py-4">No ledger records found.</td></tr>
                    @endforelse
                </tbody>
                <tfoot>
                    <tr class="total-row">
                        <td colspan="3" class="ps-1">TOTALS</td>
                        <td class="text-end">{{ \App\Support\GeoCurrency::format($totalDebits, 'NGN', $currencyCode, $currencyLocale) }}</td>
                        <td class="text-end pe-1">{{ \App\Support\GeoCurrency::format($totalCredits, 'NGN', $currencyCode, $currencyLocale) }}</td>
                    </tr>
                </tfoot>
            </table>
            </div>
        </div>

        @php $isBalanced = $reportBalancesVerified; @endphp
        <div class="status-strip {{ $isBalanced ? 'balanced' : 'unbalanced' }}">
            {{ $isBalanced ? '✓ Posted Trial Balance is Balanced' : '⚠ Discrepancy Detected in Trial Balance' }}
        </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.0.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/vfs_fonts.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js"></script>

<script>
$(document).ready(function() {
    window.tbTable = $('#trialBalanceTable').DataTable({
        "pageLength": 500,
        "dom": 'Bfrtip',
        "ordering": false,
        "buttons": [
            { 
                extend: 'pdfHtml5', 
                className: 'buttons-pdf', 
                title: 'Trial Balance', 
                footer: true,
                customize: function (doc) {
                    doc.styles.tableHeader.fillColor = '#2563eb';
                    doc.styles.tableFooter.fillColor = '#f8fafc';
                }
            },
            { extend: 'print', className: 'buttons-print', title: 'Trial Balance', footer: true }
        ]
    });
});

function triggerAction(buttonClass) {
    if (!window.tbTable) return;
    window.tbTable.button(buttonClass).trigger();
}
</script>
@endsection
