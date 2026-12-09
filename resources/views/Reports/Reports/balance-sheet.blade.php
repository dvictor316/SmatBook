<?php $page = 'balance-sheet'; ?>
@extends('layout.mainlayout')

@section('content')
@php
use Carbon\Carbon;

/* ─────────────────────────────────────────────────────────────────
 *  CURRENCY HELPERS
 * ──────────────────────────────────────────────────────────────── */
$currencyCode   = $geoCurrency       ?? \App\Support\GeoCurrency::currentCurrency();
$currencyLocale = $geoCurrencyLocale ?? \App\Support\GeoCurrency::currentLocale();
$fmt = fn (float|int $v) => \App\Support\GeoCurrency::format((float) $v, 'NGN', $currencyCode, $currencyLocale);

/* ─────────────────────────────────────────────────────────────────
 *  REPORT META
 * ──────────────────────────────────────────────────────────────── */
$reportCompany   = optional(auth()->user())->company;
$companyName     = optional($reportCompany)->company_name
                ?? optional($reportCompany)->name
                ?? 'SmartProbook';
$activeBranchName = trim((string) ($activeBranch['name'] ?? ''));
$asOfDate        = Carbon::parse($reportDate ?? now());
$asOfStr         = $asOfDate->toDateString();
$ledgerContext = [
    'branch_id' => $activeBranch['id'] ?? null,
    'branch_scope' => $activeBranch['scope'] ?? 'branch',
    'end_date' => $asOfStr,
    'from_inception' => 1,
];
$activeCompareTo  = $compareTo ?? 'none';

/* ─────────────────────────────────────────────────────────────────
 *  DATE FILTER PRESETS
 * ──────────────────────────────────────────────────────────────── */
$presets = [
    'today'        => ['label' => 'Today',             'date' => now()->toDateString()],
    'this_month'   => ['label' => 'This Month',        'date' => now()->endOfMonth()->toDateString()],
    'this_quarter' => ['label' => 'This Quarter',      'date' => now()->endOfQuarter()->toDateString()],
    'this_year'    => ['label' => 'This Year to Date', 'date' => now()->toDateString()],
    'last_month'   => ['label' => 'Last Month',        'date' => now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
    'last_quarter' => ['label' => 'Last Quarter',      'date' => now()->subQuarter()->endOfQuarter()->toDateString()],
    'last_year'    => ['label' => 'Last Year',         'date' => now()->subYear()->endOfYear()->toDateString()],
    'custom'       => ['label' => 'Custom',            'date' => $asOfStr],
];
$activePreset = 'custom';
foreach ($presets as $key => $p) {
    if ($key !== 'custom' && $p['date'] === $asOfStr) { $activePreset = $key; break; }
}

// Consolidation state (passed from controller when all-branches mode)
$consolidate   = (bool) ($consolidate   ?? false);
$accountLedgerUrl = fn ($account) => !empty($account->id) && !$consolidate
    ? route('general-ledger', $ledgerContext + ['account_id' => $account->id])
    : null;
$isAllBranches = (bool) ($isAllBranches ?? (($activeBranch['scope'] ?? '') === 'all'));
$showZeroAccounts = request()->boolean('show_zero_accounts');

/* ─────────────────────────────────────────────────────────────────
 *  DISPLAY COLLECTIONS
 * ──────────────────────────────────────────────────────────────── */
$visibleOnly = fn ($items) => $showZeroAccounts
    ? collect($items ?? [])->values()
    : collect($items ?? [])->reject(fn ($a) => abs((float)($a->balance ?? 0)) < 0.005)->values();
$processedCurrentAssets = $visibleOnly($currentAssets ?? []);
$processedFixedAssets = $visibleOnly($fixedAssets ?? []);
$currentLiabilityLines  = $visibleOnly($currentLiabilities ?? []);
$overdraftAdminLines = $currentLiabilityLines->filter(fn ($account) => !empty($account->_overdraft))->values();
$longTermLiabilityLines = $visibleOnly($longTermLiabilities ?? []);
$equityCapitalLines     = $visibleOnly($equityCapital ?? []);
$equityRetainedLines    = $visibleOnly($equityRetained ?? []);
$isOpeningBalanceEquityLine = fn ($account) =>
    strtolower(trim((string) ($account->_bs_group ?? ''))) === 'opening balance equity'
    || strtolower(trim((string) ($account->name ?? ''))) === 'opening balance equity'
    || str_starts_with(strtoupper(trim((string) ($account->code ?? ''))), 'SYS-OPENING-EQUITY');
$equityPresentationLines = collect($equityReserves ?? []);
$equityOpeningBalanceLines = $visibleOnly($equityPresentationLines->filter($isOpeningBalanceEquityLine));
$equityReserveLines = $visibleOnly($equityPresentationLines->reject($isOpeningBalanceEquityLine));
$retainedEarningsLines  = $visibleOnly($retainedEarningsLines ?? []);

/* ─────────────────────────────────────────────────────────────────
 *  DISPLAY TOTALS  (after reclassifications and system-account removal)
 * ──────────────────────────────────────────────────────────────── */
$visTotalCurrentAssets  = $totalCurrentAssets ?? 0;
$visTotalFixedAssets    = $totalFixedAssets ?? 0;
$visTotalAssets         = $totalAssets ?? 0;

$visTotalCurrentLiab    = $totalCurrentLiabilities ?? 0;
$visTotalLongTermLiab   = $totalLongTermLiabilities ?? 0;
$visTotalLiabilities    = $totalLiabilities ?? 0;

$visTotalEquityCapital  = $equityCapitalLines->sum(fn ($a) => (float) ($a->balance ?? 0));
$visTotalEquityRetained = $equityRetainedLines->sum(fn ($a) => (float) ($a->balance ?? 0));
$visTotalOpeningBalanceEquity = $equityOpeningBalanceLines->sum(fn ($a) => (float) ($a->balance ?? 0));
$visTotalEquityReserves = $equityReserveLines->sum(fn ($a) => (float) ($a->balance ?? 0));
$visTotalCurrentEarnings = $retainedEarningsLines->sum(fn ($a) => (float) ($a->balance ?? 0));
$visTotalEquity         = $totalEquity ?? 0;

$visTotalLiabEquity     = $visTotalLiabilities + $visTotalEquity;
$equationDiff           = $statementDifference ?? 0;
$isBalanced             = ($isBalanced ?? true) && abs($ledgerDifference ?? 0) < 0.01;

/* ─────────────────────────────────────────────────────────────────
 *  COMPARISON PERIOD DATA
 * ──────────────────────────────────────────────────────────────── */
$hasCmp  = !empty($compareData);
$colCount = $hasCmp ? 4 : 2;

$cmpTotalCurrentAssets = 0.0;
$cmpTotalFixedAssets   = 0.0;
$cmpTotalAssets        = 0.0;
$cmpTotalCurrentLiab   = 0.0;
$cmpTotalLongTermLiab  = 0.0;
$cmpTotalLiabilities   = 0.0;
$cmpTotalEquity        = 0.0;
$cmpTotalLiabEquity    = 0.0;
$cmpLookup             = collect();

if ($hasCmp) {
    $cmpCurrentAssetsVis = collect($compareData['currentAssets'] ?? [])->values();
    $cmpFixedAssetsVis = collect($compareData['fixedAssets'] ?? [])->values();
    $cmpCurrentLiabVis = collect($compareData['currentLiabilities'] ?? [])->values();
    $cmpLongTermLiabVis = collect($compareData['longTermLiabilities'] ?? [])->values();
    $cmpEquityCapitalVis = collect($compareData['equityCapital'] ?? [])->values();
    $cmpEquityRetainedVis = collect($compareData['equityRetained'] ?? [])->values();
    $cmpEquityOpeningBalanceVis = collect($compareData['equityReserves'] ?? [])
        ->filter($isOpeningBalanceEquityLine)->values();
    $cmpEquityReserveVis = collect($compareData['equityReserves'] ?? [])
        ->reject($isOpeningBalanceEquityLine)->values();
    $cmpRetainedEarningsVis = collect($compareData['retainedEarningsLines'] ?? [])->values();

    $cmpTotalCurrentAssets = $cmpCurrentAssetsVis->sum(fn ($a) => (float) ($a->balance ?? 0));
    $cmpTotalFixedAssets   = $cmpFixedAssetsVis->sum(fn ($a) => (float) ($a->balance ?? 0));
    $cmpTotalAssets        = $cmpTotalCurrentAssets + $cmpTotalFixedAssets;
    $cmpTotalCurrentLiab   = $cmpCurrentLiabVis->sum(fn ($a) => (float) ($a->balance ?? 0));
    $cmpTotalLongTermLiab  = $cmpLongTermLiabVis->sum(fn ($a) => (float) ($a->balance ?? 0));
    $cmpTotalLiabilities   = $cmpTotalCurrentLiab + $cmpTotalLongTermLiab;
    $cmpTotalEquity        = $cmpEquityCapitalVis->sum(fn ($a) => (float) ($a->balance ?? 0))
                            + $cmpEquityRetainedVis->sum(fn ($a) => (float) ($a->balance ?? 0))
                            + $cmpEquityOpeningBalanceVis->sum(fn ($a) => (float) ($a->balance ?? 0))
                            + $cmpEquityReserveVis->sum(fn ($a) => (float) ($a->balance ?? 0))
                            + $cmpRetainedEarningsVis->sum(fn ($a) => (float) ($a->balance ?? 0));
    $cmpTotalLiabEquity    = $cmpTotalLiabilities + $cmpTotalEquity;

    // Name-keyed lookup for per-account comparison amounts
    $cmpLookup = collect()
        ->concat($compareData['currentAssets'] ?? [])
        ->concat($compareData['fixedAssets']   ?? [])
        ->concat($compareData['currentLiabilities'] ?? [])
        ->concat($compareData['longTermLiabilities'] ?? [])
        ->concat($compareData['equityCapital'] ?? [])
        ->concat($compareData['equityRetained'] ?? [])
        ->concat($compareData['equityReserves'] ?? [])
        ->concat($compareData['retainedEarningsLines'] ?? [])
        ->keyBy(fn ($a) => strtolower(trim((string) ($a->name ?? ''))));
}

/* ─────────────────────────────────────────────────────────────────
 *  GROUPING HELPER
 * ──────────────────────────────────────────────────────────────── */
$groupAccounts = function ($items, string $fallback) {
    return collect($items)
        ->groupBy(function ($item) use ($fallback) {
            $forced = trim((string) ($item->_bs_group ?? ''));
            if ($forced !== '') {
                return $forced;
            }
            $sub = trim((string) ($item->sub_type ?? ''));
            return $sub !== '' ? $sub : $fallback;
        })
        ->map(fn ($group, $label) => [
            'label' => (string) $label,
            'items' => collect($group)->values(),
            'total' => collect($group)->sum(fn ($a) => (float) ($a->balance ?? 0)),
        ])
        ->values();
};

// Helper: comparison amount for a single account by name
$cmpAmt = fn ($account) => isset($cmpLookup[strtolower(trim((string) ($account->name ?? '')))])
    ? (float) ($cmpLookup[strtolower(trim((string) ($account->name ?? '')))]->balance ?? 0)
    : null;

// Helper: render change column — $ change and optional % for comparison
$changeCell = function (float $current, ?float $compare) use ($hasCmp): string {
    if (!$hasCmp || $compare === null) return '';
    $delta = $current - $compare;
    $cls   = $delta < 0 ? 'bs-amt-neg' : ($delta > 0 ? 'bs-amt-pos' : '');
    $prefix = $delta > 0 ? '+' : '';
    $pct   = '';
    if (abs($compare) >= 0.01) {
        $pctVal = round(($delta / abs($compare)) * 100, 1);
        $pct = ' <span class="bs-change-pct">(' . ($pctVal > 0 ? '+' : '') . $pctVal . '%)</span>';
    }
    return '<td class="bs-chg-amt ' . $cls . '">' . $prefix . \App\Support\CompactNumber::format($delta, 2) . $pct . '</td>';
};
@endphp

{{-- ══════════════════════════════════════════════════════════════
     STYLES
══════════════════════════════════════════════════════════════════ --}}
<style>
/* ── Filter bar ──────────────────────────────────────────── */
.bs-filter-bar {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 16px 22px;
    margin-bottom: 20px;
    display: flex;
    flex-wrap: wrap;
    gap: 16px;
    align-items: flex-end;
    box-shadow: 0 1px 4px rgba(15,23,42,.05);
}
.bs-filter-group { display: flex; flex-direction: column; gap: 5px; }
.bs-filter-label {
    font-size: 0.70rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: #64748b;
}
.bs-filter-bar select,
.bs-filter-bar input[type=date] {
    border: 1px solid #cbd5e1;
    border-radius: 7px;
    padding: 8px 11px;
    font-size: 0.855rem;
    color: #1e293b;
    background: #f8fafc;
    min-width: 150px;
    outline: none;
    transition: border-color .15s;
}
.bs-filter-bar select:focus,
.bs-filter-bar input[type=date]:focus {
    border-color: #6366f1;
    background: #fff;
    box-shadow: 0 0 0 3px rgba(99,102,241,.12);
}
.bs-method-toggle {
    display: flex;
    border: 1px solid #cbd5e1;
    border-radius: 7px;
    overflow: hidden;
}
.bs-method-toggle a {
    padding: 8px 18px;
    font-size: 0.825rem;
    font-weight: 600;
    color: #475569;
    text-decoration: none;
    background: #f8fafc;
    user-select: none;
}
.bs-method-toggle a.active { background: #6366f1; color: #fff; }
.bs-filter-actions { align-self: flex-end; }
.bs-btn-run {
    background: linear-gradient(135deg, var(--spb-theme-blue, #1e40af) 0%, var(--spb-theme-blue-bright, #3b82f6) 100%);
    color: #fff;
    border: 1px solid var(--spb-theme-gold, #d7a928);
    border-radius: 7px;
    padding: 9px 24px;
    font-size: 0.845rem;
    font-weight: 700;
    cursor: pointer;
    letter-spacing: 0.02em;
    box-shadow: 0 10px 20px rgba(6, 26, 68, 0.12);
}
.bs-btn-run:hover {
    background: linear-gradient(135deg, var(--report-accent-deep, #0f2d5c) 0%, var(--spb-theme-blue, #1e40af) 100%);
}

/* ── Toolbar ─────────────────────────────────────────────── */
.bs-toolbar { display: flex; justify-content: flex-end; gap: 8px; margin-bottom: 14px; }
.bs-action-btn {
    border: 1px solid var(--spb-theme-gold, #d7a928);
    background: linear-gradient(135deg, var(--spb-theme-blue, #1e40af) 0%, var(--spb-theme-blue-bright, #3b82f6) 100%);
    color: #fff;
    border-radius: 7px;
    padding: 7px 16px;
    font-size: 0.78rem;
    font-weight: 600;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 5px;
    box-shadow: 0 10px 18px rgba(6, 26, 68, 0.10);
}
.bs-action-btn:hover {
    border-color: var(--spb-theme-gold, #d7a928);
    background: linear-gradient(135deg, var(--report-accent-deep, #0f2d5c) 0%, var(--spb-theme-blue, #1e40af) 100%);
}
.bs-action-btn svg { width: 14px; height: 14px; }

/* ── Report wrapper ──────────────────────────────────────── */
.bs-page  { max-width: 960px; margin: 0 auto 30px; }
.bs-sheet {
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 36px 44px 32px;
    box-shadow: 0 4px 24px rgba(15,23,42,.07);
}
.bs-balance-status {
    margin-top: 16px;
    padding: 10px 12px;
    border: 1px solid;
    border-radius: 8px;
    text-align: center;
    font-size: 0.8rem;
    font-weight: 700;
}
.bs-balance-status.is-balanced { color: #166534; background: #f0fdf4; border-color: #dcfce7; }
.bs-balance-status.is-unbalanced { color: #991b1b; background: #fef2f2; border-color: #fee2e2; }

/* ── Report header ───────────────────────────────────────── */
.bs-header {
    text-align: center;
    padding-bottom: 22px;
    border-bottom: 2px solid #1e293b;
    margin-bottom: 8px;
}
.bs-company-name {
    font-size: 1.05rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: #111827;
    margin: 0 0 2px;
}
.bs-report-title {
    font-size: 1.55rem;
    font-weight: 700;
    color: #0f172a;
    margin: 0 0 6px;
}
.bs-report-date   { font-size: 0.92rem; color: #475569; margin: 0; }
.bs-report-branch { font-size: 0.84rem; color: #64748b; margin-top: 3px; }
.bs-cash-badge {
    display: inline-block;
    background: #fef9c3;
    color: #854d0e;
    border: 1px solid #fde68a;
    border-radius: 4px;
    font-size: 0.72rem;
    font-weight: 700;
    padding: 2px 7px;
    margin-top: 5px;
    letter-spacing: 0.04em;
    text-transform: uppercase;
}

/* ── Main table ──────────────────────────────────────────── */
.bs-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 0.905rem;
    color: #1e293b;
    margin-top: 4px;
}
.bs-table col.col-label  { width: 60%; }
.bs-table col.col-amount { width: 20%; }
.bs-table td { padding: 0; vertical-align: middle; }

/* Column header */
.bs-col-head td {
    padding: 8px 0;
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.07em;
    color: #64748b;
    border-bottom: 1.5px solid #cbd5e1;
}
.bs-col-head td:not(:first-child) { text-align: right; padding-right: 2px; }
.bs-col-head td.col-cmp { color: #94a3b8; }

/* ASSETS / LIABILITIES / EQUITY label */
.bs-section-head td {
    padding: 20px 0 5px;
    font-size: 0.80rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.10em;
    color: #0f172a;
}

/* Sub-section (e.g. "Current Assets") */
.bs-sub-head td {
    padding: 8px 0 4px 12px;
    font-size: 0.88rem;
    font-weight: 700;
    color: #1e293b;
}

/* Sub-group header */
.bs-group-head td:first-child {
    padding: 5px 0 3px 24px;
    font-size: 0.875rem;
    font-weight: 600;
    color: #334155;
}

/* Individual account line */
.bs-line td:first-child          { padding: 4px 0 4px 24px; font-size: 0.89rem; color: #374151; }
.bs-line-indented td:first-child { padding-left: 40px; }

/* Amount column */
.bs-amt {
    text-align: right;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
    padding-right: 2px;
    color: #1e293b;
}
.bs-amt-neg  { color: #dc2626; }
.bs-amt-dash { color: #94a3b8; text-align: right; padding-right: 2px; font-size: 0.85rem; }

/* Comparison column */
.bs-cmp-amt {
    text-align: right;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
    padding-right: 2px;
    color: #64748b;
    font-size: 0.875rem;
}
.bs-cmp-amt-neg { color: #f87171; }

/* Change / variance column */
.bs-chg-amt {
    text-align: right;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
    padding-right: 2px;
    font-size: 0.82rem;
    color: #475569;
    font-weight: 600;
}
.bs-chg-amt.bs-amt-pos { color: #16a34a; }
.bs-chg-amt.bs-amt-neg { color: #dc2626; }
.bs-change-pct {
    font-size: 0.73rem;
    font-weight: 500;
    opacity: 0.80;
}

/* Sub-total */
.bs-sub-total td {
    padding: 6px 0 6px 24px;
    font-weight: 700;
    font-size: 0.895rem;
    color: #1e293b;
    border-top: 1px solid #e2e8f0;
    background: #f8fafc;
}
.bs-sub-total td:not(:first-child) { padding-right: 2px; }

/* Section total */
.bs-section-total td {
    padding: 8px 0;
    font-size: 0.94rem;
    font-weight: 800;
    color: #0f172a;
    border-top: 2px solid #334155;
    border-bottom: 1px solid #334155;
}
.bs-section-total td:not(:first-child) { padding-right: 2px; }

/* Grand total */
.bs-grand-total td {
    padding: 10px 0;
    font-size: 0.97rem;
    font-weight: 800;
    color: #111827;
    border-top: 3px double #111827;
    border-bottom: 2px solid #111827;
}
.bs-grand-total td:not(:first-child) { padding-right: 2px; }

.bs-spacer td { padding: 5px 0; }

/* Deficit / accumulated loss badge */
.bs-deficit-tag {
    display: inline-block;
    background: #fef2f2;
    color: #b91c1c;
    border: 1px solid #fecaca;
    border-radius: 4px;
    font-size: 0.66rem;
    font-weight: 700;
    padding: 1px 5px;
    vertical-align: middle;
    margin-left: 5px;
    text-transform: uppercase;
    letter-spacing: 0.04em;
}

/* Overdraft badge */
.bs-overdraft-tag {
    display: inline-block;
    background: #fff7ed;
    color: #c2410c;
    border: 1px solid #fed7aa;
    border-radius: 4px;
    font-size: 0.66rem;
    font-weight: 700;
    padding: 1px 5px;
    vertical-align: middle;
    margin-left: 5px;
    text-transform: uppercase;
    letter-spacing: 0.04em;
}
/* Vendor credit badge (AP with debit balance reclassified to current assets) */
.bs-vendor-credit-tag {
    display: inline-block;
    background: #f0f9ff;
    color: #0369a1;
    border: 1px solid #bae6fd;
    border-radius: 4px;
    font-size: 0.66rem;
    font-weight: 700;
    padding: 1px 5px;
    vertical-align: middle;
    margin-left: 5px;
    text-transform: uppercase;
    letter-spacing: 0.04em;
}
/* Hidden-equity debug panel (?debug=1) */
.bs-hidden-debug {
    margin-top: 12px;
    padding: 12px 16px;
    background: #fefce8;
    border: 1px solid #fde68a;
    border-radius: 8px;
    font-size: 0.79rem;
    color: #713f12;
}
.bs-hidden-debug summary {
    cursor: pointer;
    font-weight: 700;
    color: #92400e;
}
.bs-hidden-debug table { width: 100%; margin-top: 8px; border-collapse: collapse; }
.bs-hidden-debug td { padding: 3px 6px; border-bottom: 1px solid #fde68a; }
.bs-hidden-debug td:last-child { text-align: right; font-variant-numeric: tabular-nums; }

/* Responsive */
@media (max-width: 767.98px) {
    .bs-sheet { padding: 20px 14px; }
    .bs-filter-bar { flex-direction: column; }
    .bs-page { margin: 0 0 20px; }
}

/* Print */
@media print {
    .no-print { display: none !important; }
    .bs-page  { max-width: none; margin: 0; }
    .bs-sheet { box-shadow: none; border: none; border-radius: 0; padding: 8px 0; }
    .bs-header { border-bottom-color: #000; }
    .bs-section-total td { border-top-color: #000; border-bottom-color: #000; }
    .bs-grand-total td   { border-top-color: #000; border-bottom-color: #000; }
    .bs-col-head td { border-bottom-color: #000; }
}

.report-workspace .balance-sheet-report-page > .page-header {
    margin-bottom: 8px !important;
}
.report-workspace .balance-sheet-report-page > .page-header > .content-page-header {
    padding: 8px 14px !important;
    border-radius: 14px;
}
.report-workspace .balance-sheet-report-page .content-page-header h5 {
    font-size: 1.1rem !important;
    line-height: 1.2;
}
.report-workspace .balance-sheet-report-page .report-context-strip {
    min-height: 0;
    padding: 8px 12px !important;
    margin-bottom: 8px !important;
    gap: 8px;
}
.report-workspace .balance-sheet-report-page .report-context-kicker {
    margin-bottom: 1px;
    font-size: 0.62rem;
}
.report-workspace .balance-sheet-report-page .report-context-company {
    font-size: 0.9rem;
    line-height: 1.2;
}
.report-workspace .balance-sheet-report-page .report-context-meta {
    gap: 6px;
}
.report-workspace .balance-sheet-report-page .report-context-pill {
    padding: 5px 9px;
    font-size: 0.68rem;
}
.report-workspace .balance-sheet-report-page .bs-filter-bar {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(135px, 1fr));
    gap: 7px 9px;
    padding: 8px 12px;
    margin-bottom: 8px;
}
.report-workspace .balance-sheet-report-page .bs-filter-group { gap: 3px; min-width: 0; }
.report-workspace .balance-sheet-report-page .bs-filter-label { font-size: 0.62rem; }
.report-workspace .balance-sheet-report-page .bs-filter-bar select,
.report-workspace .balance-sheet-report-page .bs-filter-bar input[type=date] {
    width: 100%;
    min-width: 0;
    padding: 5px 8px;
    font-size: 0.78rem;
}
.report-workspace .balance-sheet-report-page .bs-method-toggle a {
    padding: 5px 8px;
    font-size: 0.74rem;
}
.report-workspace .balance-sheet-report-page .bs-btn-run {
    width: 100%;
    padding: 6px 12px;
    font-size: 0.78rem;
}
.report-workspace .balance-sheet-report-page [data-testid="financial-review-panel"] {
    padding: 8px 12px !important;
    margin-bottom: 8px !important;
    font-size: 0.78rem;
    line-height: 1.25;
}
.report-workspace .balance-sheet-report-page [data-testid="financial-review-panel"] .fw-semibold {
    font-size: 0.88rem;
}
.report-workspace .balance-sheet-report-page [data-testid="financial-review-panel"] .small {
    font-size: 0.72rem;
}

@media (max-width: 767.98px) {
    .report-workspace .balance-sheet-report-page .bs-filter-bar {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
@media (max-width: 420px) {
    .report-workspace .balance-sheet-report-page .bs-filter-bar {
        grid-template-columns: 1fr;
    }
}
</style>

<div class="page-wrapper">
<div class="content container-fluid balance-sheet-report-page">

    <div class="page-header no-print">
        <div class="content-page-header"><h5>Balance Sheet</h5></div>
    </div>

    @include('Reports.partials.context-strip', [
        'reportLabel' => 'Balance Sheet',
        'periodLabel' => 'As at ' . $asOfDate->format('d M Y'),
    ])

    {{-- ─── Filter Bar ──────────────────────────────────────────── --}}
    <form method="GET" action="{{ route('balance-sheet') }}" class="bs-filter-bar no-print" id="bsFilterForm">
        <div class="bs-filter-group">
            <span class="bs-filter-label">Report Period</span>
            <select id="bsPreset" onchange="bsApplyPreset(this.value)">
                @foreach($presets as $key => $p)
                    <option value="{{ $key }}" data-date="{{ $p['date'] }}"
                        {{ $activePreset === $key ? 'selected' : '' }}>
                        {{ $p['label'] }}
                    </option>
                @endforeach
            </select>
        </div>
        <div class="bs-filter-group">
            <span class="bs-filter-label">As of Date</span>
            <input type="date" name="date" id="bsDate" value="{{ $asOfStr }}"
                   onchange="document.getElementById('bsPreset').value='custom'">
        </div>
        <div class="bs-filter-group">
            <span class="bs-filter-label">Compare to</span>
            <select name="compare_to">
                <option value="none"            {{ $activeCompareTo === 'none'            ? 'selected' : '' }}>None</option>
                <option value="previous_period" {{ $activeCompareTo === 'previous_period' ? 'selected' : '' }}>Previous Period</option>
                <option value="previous_year"   {{ $activeCompareTo === 'previous_year'   ? 'selected' : '' }}>Previous Year</option>
            </select>
        </div>
        @if(isset($allBranches) && $allBranches->count() > 1)
        <div class="bs-filter-group">
            <span class="bs-filter-label">Branch</span>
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
        @if($isAllBranches)
        <div class="bs-filter-group">
            <span class="bs-filter-label">Account View</span>
            <input type="hidden" name="consolidate" id="bsConsolidate" value="{{ $consolidate ? '1' : '0' }}">
            <div class="bs-method-toggle">
                <a href="#" data-val="0" onclick="bsSetConsolidate(0); return false;"
                   class="{{ !$consolidate ? 'active' : '' }}">By Branch</a>
                <a href="#" data-val="1" onclick="bsSetConsolidate(1); return false;"
                   class="{{ $consolidate ? 'active' : '' }}">Consolidated</a>
            </div>
        </div>
        @endif
        <div class="bs-filter-group">
            <span class="bs-filter-label">Display</span>
            <label style="display:flex;align-items:center;gap:8px;font-size:.85rem;color:#334155;">
                <input type="checkbox" name="show_zero_accounts" value="1" {{ $showZeroAccounts ? 'checked' : '' }}>
                Show zero-balance accounts
            </label>
        </div>
        <div class="bs-filter-actions">
            <button type="submit" class="bs-btn-run">Run Report</button>
        </div>
    </form>

    {{-- ─── Report Page ─────────────────────────────────────────── --}}
    <div class="bs-page">

        @if($cashBasisRequested ?? false)
            <div class="alert alert-info">This report uses the posted accrual ledger. Open the <a href="{{ route('reports.cash-flow') }}">Cash Flow report</a> to review cash movements.</div>
        @endif
        @include('Reports.Reports.ledger-review', [
            'formatAmount' => $fmt,
            'reportTitle' => 'Balance Sheet',
            'isBalanced' => $isBalanced,
            'inventoryLedgerBalance' => $inventoryLedgerBalance,
            'inventoryStockValue' => $inventoryStockValue,
            'negativeInventoryAccounts' => $negativeInventoryAccounts,
            'unplacedAccounts' => $unplacedAccounts,
            'unpostedOpeningAccounts' => $unpostedOpeningAccounts ?? collect(),
            'consolidate' => $consolidate,
        ])

        @if($compareData['needsReview'] ?? false)
            <div class="alert alert-warning no-print">
                The comparison date {{ $comparePeriodLabel }} needs review.
                <a href="{{ route('balance-sheet', ['date' => $compareDate->toDateString(), 'branch_id' => $ledgerContext['branch_id'], 'branch_scope' => $ledgerContext['branch_scope']]) }}">Open the report for that date and follow the admin steps</a>.
            </div>
        @endif

        <div class="bs-toolbar no-print">
            <button type="button" class="bs-action-btn" onclick="window.print()">
                <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path d="M6 9V2h12v7M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2m-8 0v4h8v-4H8z"/>
                </svg>
                Print / PDF
            </button>
            <button type="button" class="bs-action-btn" onclick="bsExportExcel()">
                <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <rect x="3" y="3" width="18" height="18" rx="2"/>
                    <path d="M8 12h8M12 8v8"/>
                </svg>
                Export Excel
            </button>
        </div>

        <div class="bs-sheet">

            <div class="bs-header">
                <p class="bs-company-name">{{ $companyName }}</p>
                <h1 class="bs-report-title">Balance Sheet</h1>
                <p class="bs-report-date">As of {{ $asOfDate->format('F j, Y') }}</p>
                <span class="bs-cash-badge">Accrual Basis</span>
                @php
                    $headerBranchLabel = '';
                    if ($isAllBranches) {
                        $headerBranchLabel = $consolidate
                            ? 'Consolidated — All Branches'
                            : 'All Branches — Branch Detail View';
                    } elseif ($activeBranchName !== '') {
                        $headerBranchLabel = 'Branch: ' . $activeBranchName;
                    }
                @endphp
                @if($headerBranchLabel !== '')
                    <p class="bs-report-branch">{{ $headerBranchLabel }}</p>
                @endif
            </div>

            <table class="bs-table">
                <colgroup>
                    <col class="col-label">
                    <col class="col-amount">
                    @if($hasCmp)<col class="col-amount"><col style="width:18%">@endif
                </colgroup>
                <tbody>

                    <tr class="bs-col-head">
                        <td></td>
                        <td>{{ $asOfDate->format('M j, Y') }}</td>
                        @if($hasCmp)
                            <td class="col-cmp">{{ $comparePeriodLabel }}</td>
                            <td class="col-cmp" style="text-align:right;padding-right:2px;">Change ($)</td>
                        @endif
                    </tr>

                    {{-- ════════════════════════════════════════
                         ASSETS
                    ════════════════════════════════════════════ --}}
                    <tr class="bs-section-head"><td colspan="{{ $colCount }}">Assets</td></tr>

                    {{-- Current Assets --}}
                    @if($processedCurrentAssets->isNotEmpty())
                        <tr class="bs-sub-head"><td colspan="{{ $colCount }}">Current Assets</td></tr>
                        @php $caGroups = $groupAccounts($processedCurrentAssets, 'Other Current Assets'); @endphp
                        @foreach($caGroups as $group)
                            @php
                            $trivialCaLabels = ['current assets', 'current asset', 'other current assets', 'current', 'assets', 'asset'];
                            $showCaGroupHead = $group['items']->count() > 1 && !in_array(strtolower(trim($group['label'])), $trivialCaLabels, true);
                            @endphp
                            @if($showCaGroupHead)
                                <tr class="bs-group-head">
                                    <td>{{ $group['label'] }}</td>
                                    <td></td>
                                    @if($hasCmp)<td></td><td></td>@endif
                                </tr>
                            @endif
                            @foreach($group['items'] as $account)
                                @php $cv = $cmpAmt($account); $bal = (float)($account->balance ?? 0); @endphp
                                <tr class="{{ $showCaGroupHead ? 'bs-line bs-line-indented' : 'bs-line' }}">
                                    <td>
                                        {{ !empty($account->_vendor_credit) ? ($account->_display_name ?? 'Supplier Advance') : $account->name }}
                                        @if(!empty($account->_vendor_credit))<span class="bs-vendor-credit-tag">Prepaid</span>@endif
                                        @if($url = $accountLedgerUrl($account))
                                            <a href="{{ $url }}" class="ms-1 small no-print">Ledger</a>
                                        @endif
                                    </td>
                                    <td class="bs-amt {{ $bal < 0 ? 'bs-amt-neg' : '' }}">
                                        {{ $fmt($bal) }}
                                    </td>
                                    @if($hasCmp)
                                        @if($cv !== null)
                                            <td class="bs-cmp-amt {{ $cv < 0 ? 'bs-cmp-amt-neg' : '' }}">{{ $fmt($cv) }}</td>
                                        @else
                                            <td class="bs-amt-dash">—</td>
                                        @endif
                                        {!! $changeCell($bal, $cv) !!}
                                    @endif
                                </tr>
                            @endforeach
                            @if($showCaGroupHead)
                                <tr class="bs-sub-total">
                                    <td>Total {{ $group['label'] }}</td>
                                    <td class="bs-amt">{{ $fmt($group['total']) }}</td>
                                    @if($hasCmp)<td></td><td></td>@endif
                                </tr>
                            @endif
                        @endforeach
                        <tr class="bs-sub-total">
                            <td>Total Current Assets</td>
                            <td class="bs-amt">{{ $fmt($visTotalCurrentAssets) }}</td>
                            @if($hasCmp)
                                <td class="bs-cmp-amt">{{ $fmt($cmpTotalCurrentAssets) }}</td>
                                {!! $changeCell($visTotalCurrentAssets, $cmpTotalCurrentAssets) !!}
                            @endif
                        </tr>
                    @endif

                    {{-- Fixed / Non-Current Assets --}}
                    @if($processedFixedAssets->isNotEmpty())
                        <tr class="bs-spacer"><td colspan="{{ $colCount }}"></td></tr>
                        <tr class="bs-sub-head"><td colspan="{{ $colCount }}">Fixed Assets</td></tr>
                        @php $faGroups = $groupAccounts($processedFixedAssets, 'Fixed Assets'); @endphp
                        @foreach($faGroups as $group)
                            @php
                            $trivialFaLabels = ['fixed assets', 'fixed asset', 'non-current assets', 'non-current asset', 'property plant and equipment', 'ppe'];
                            $showFaGroupHead = $group['items']->count() > 1 && !in_array(strtolower(trim($group['label'])), $trivialFaLabels, true);
                            @endphp
                            @if($showFaGroupHead)
                                <tr class="bs-group-head">
                                    <td>{{ $group['label'] }}</td>
                                    <td></td>
                                    @if($hasCmp)<td></td><td></td>@endif
                                </tr>
                            @endif
                            @foreach($group['items'] as $account)
                                @php $cv = $cmpAmt($account); $bal = (float)($account->balance ?? 0); @endphp
                                <tr class="{{ $showFaGroupHead ? 'bs-line bs-line-indented' : 'bs-line' }}">
                                    <td>
                                        {{ $account->name }}
                                        @if($url = $accountLedgerUrl($account))
                                            <a href="{{ $url }}" class="ms-1 small no-print">Ledger</a>
                                        @endif
                                    </td>
                                    <td class="bs-amt {{ $bal < 0 ? 'bs-amt-neg' : '' }}">
                                        {{ $fmt($bal) }}
                                    </td>
                                    @if($hasCmp)
                                        @if($cv !== null)
                                            <td class="bs-cmp-amt {{ $cv < 0 ? 'bs-cmp-amt-neg' : '' }}">{{ $fmt($cv) }}</td>
                                        @else
                                            <td class="bs-amt-dash">—</td>
                                        @endif
                                        {!! $changeCell($bal, $cv) !!}
                                    @endif
                                </tr>
                            @endforeach
                            @if($showFaGroupHead)
                                <tr class="bs-sub-total">
                                    <td>Total {{ $group['label'] }}</td>
                                    <td class="bs-amt">{{ $fmt($group['total']) }}</td>
                                    @if($hasCmp)<td></td><td></td>@endif
                                </tr>
                            @endif
                        @endforeach
                        <tr class="bs-sub-total">
                            <td>Total Fixed Assets</td>
                            <td class="bs-amt">{{ $fmt($visTotalFixedAssets) }}</td>
                            @if($hasCmp)
                                <td class="bs-cmp-amt">{{ $fmt($cmpTotalFixedAssets) }}</td>
                                {!! $changeCell($visTotalFixedAssets, $cmpTotalFixedAssets) !!}
                            @endif
                        </tr>
                    @endif

                    {{-- Total Assets --}}
                    <tr class="bs-spacer"><td colspan="{{ $colCount }}"></td></tr>
                    <tr class="bs-section-total">
                        <td>Total Assets</td>
                        <td class="bs-amt">{{ $fmt($visTotalAssets) }}</td>
                        @if($hasCmp)
                            <td class="bs-cmp-amt">{{ $fmt($cmpTotalAssets) }}</td>
                            {!! $changeCell($visTotalAssets, $cmpTotalAssets) !!}
                        @endif
                    </tr>

                    <tr class="bs-spacer"><td colspan="{{ $colCount }}"></td></tr>
                    <tr class="bs-spacer"><td colspan="{{ $colCount }}"></td></tr>

                    {{-- ════════════════════════════════════════
                         LIABILITIES
                    ════════════════════════════════════════════ --}}
                    <tr class="bs-section-head"><td colspan="{{ $colCount }}">Liabilities</td></tr>

                    {{-- Current Liabilities --}}
                    @if($currentLiabilityLines->isNotEmpty())
                        <tr class="bs-sub-head"><td colspan="{{ $colCount }}">Current Liabilities</td></tr>
                        @foreach($currentLiabilityLines as $account)
                            @php $cv = $cmpAmt($account); $bal = (float)($account->balance ?? 0); @endphp
                            <tr class="bs-line">
                                <td>
                                    {{ $account->name }}
                                    @if(!empty($account->_overdraft))
                                        <span class="bs-overdraft-tag">Overdraft</span>
                                    @endif
                                    @if($url = $accountLedgerUrl($account))
                                        <a href="{{ $url }}" class="ms-1 small no-print">Ledger</a>
                                    @endif
                                </td>
                                <td class="bs-amt">{{ $fmt($bal) }}</td>
                                @if($hasCmp)
                                    @if($cv !== null)
                                        <td class="bs-cmp-amt {{ $cv < 0 ? 'bs-cmp-amt-neg' : '' }}">{{ $fmt($cv) }}</td>
                                    @else
                                        <td class="bs-amt-dash">—</td>
                                    @endif
                                    {!! $changeCell($bal, $cv) !!}
                                @endif
                            </tr>
                        @endforeach
                        <tr class="bs-sub-total">
                            <td>Total Current Liabilities</td>
                            <td class="bs-amt">{{ $fmt($visTotalCurrentLiab) }}</td>
                            @if($hasCmp)
                                <td class="bs-cmp-amt">{{ $fmt($cmpTotalCurrentLiab) }}</td>
                                {!! $changeCell($visTotalCurrentLiab, $cmpTotalCurrentLiab) !!}
                            @endif
                        </tr>
                    @endif

                    {{-- Long-Term Liabilities --}}
                    @if($longTermLiabilityLines->isNotEmpty())
                        <tr class="bs-spacer"><td colspan="{{ $colCount }}"></td></tr>
                        <tr class="bs-sub-head"><td colspan="{{ $colCount }}">Long-Term Liabilities</td></tr>
                        @foreach($longTermLiabilityLines as $account)
                            @php $cv = $cmpAmt($account); $bal = (float)($account->balance ?? 0); @endphp
                            <tr class="bs-line">
                                <td>
                                    {{ $account->name }}
                                    @if($url = $accountLedgerUrl($account))
                                        <a href="{{ $url }}" class="ms-1 small no-print">Ledger</a>
                                    @endif
                                </td>
                                <td class="bs-amt">{{ $fmt($bal) }}</td>
                                @if($hasCmp)
                                    @if($cv !== null)
                                        <td class="bs-cmp-amt {{ $cv < 0 ? 'bs-cmp-amt-neg' : '' }}">{{ $fmt($cv) }}</td>
                                    @else
                                        <td class="bs-amt-dash">—</td>
                                    @endif
                                    {!! $changeCell($bal, $cv) !!}
                                @endif
                            </tr>
                        @endforeach
                        <tr class="bs-sub-total">
                            <td>Total Long-Term Liabilities</td>
                            <td class="bs-amt">{{ $fmt($visTotalLongTermLiab) }}</td>
                            @if($hasCmp)
                                <td class="bs-cmp-amt">{{ $fmt($cmpTotalLongTermLiab) }}</td>
                                {!! $changeCell($visTotalLongTermLiab, $cmpTotalLongTermLiab) !!}
                            @endif
                        </tr>
                    @endif

                    {{-- Total Liabilities --}}
                    <tr class="bs-spacer"><td colspan="{{ $colCount }}"></td></tr>
                    <tr class="bs-section-total">
                        <td>Total Liabilities</td>
                        <td class="bs-amt">{{ $fmt($visTotalLiabilities) }}</td>
                        @if($hasCmp)
                            <td class="bs-cmp-amt">{{ $fmt($cmpTotalLiabilities) }}</td>
                            {!! $changeCell($visTotalLiabilities, $cmpTotalLiabilities) !!}
                        @endif
                    </tr>

                    <tr class="bs-spacer"><td colspan="{{ $colCount }}"></td></tr>
                    <tr class="bs-spacer"><td colspan="{{ $colCount }}"></td></tr>

                    {{-- ════════════════════════════════════════
                         EQUITY
                    ════════════════════════════════════════════ --}}
                    <tr class="bs-section-head"><td colspan="{{ $colCount }}">Equity</td></tr>

                    @if($equityCapitalLines->isNotEmpty())
                        <tr class="bs-sub-head"><td colspan="{{ $colCount }}">Capital</td></tr>
                        @foreach($equityCapitalLines as $account)
                            @php $cv = $cmpAmt($account); $bal = (float)($account->balance ?? 0); @endphp
                            <tr class="bs-line">
                                <td>
                                    {{ $account->name }}
                                    @if($url = $accountLedgerUrl($account))
                                        <a href="{{ $url }}" class="ms-1 small no-print">Ledger</a>
                                    @endif
                                </td>
                                <td class="bs-amt {{ $bal < 0 ? 'bs-amt-neg' : '' }}">{{ $fmt($bal) }}</td>
                                @if($hasCmp)
                                    @if($cv !== null)
                                        <td class="bs-cmp-amt {{ $cv < 0 ? 'bs-cmp-amt-neg' : '' }}">{{ $fmt($cv) }}</td>
                                    @else
                                        <td class="bs-amt-dash">&mdash;</td>
                                    @endif
                                    {!! $changeCell($bal, $cv) !!}
                                @endif
                            </tr>
                        @endforeach
                        <tr class="bs-sub-total">
                            <td>Total Capital</td>
                            <td class="bs-amt {{ $visTotalEquityCapital < 0 ? 'bs-amt-neg' : '' }}">{{ $fmt($visTotalEquityCapital) }}</td>
                            @if($hasCmp)
                                @php $cmpCapTotal = $cmpEquityCapitalVis->sum(fn ($a) => (float)($a->balance ?? 0)); @endphp
                                <td class="bs-cmp-amt {{ $cmpCapTotal < 0 ? 'bs-cmp-amt-neg' : '' }}">{{ $fmt($cmpCapTotal) }}</td>
                                {!! $changeCell($visTotalEquityCapital, $cmpCapTotal) !!}
                            @endif
                        </tr>
                    @endif

                    @if($equityOpeningBalanceLines->isNotEmpty())
                        <tr class="bs-spacer"><td colspan="{{ $colCount }}"></td></tr>
                        <tr class="bs-sub-head"><td colspan="{{ $colCount }}">Opening Balance Equity</td></tr>
                        @foreach($equityOpeningBalanceLines as $account)
                            @php $cv = $cmpAmt($account); $bal = (float)($account->balance ?? 0); @endphp
                            <tr class="bs-line">
                                <td>
                                    {{ $account->_display_name ?? $account->name }}
                                    @if($url = $accountLedgerUrl($account))
                                        <a href="{{ $url }}" class="ms-1 small no-print">Ledger</a>
                                    @endif
                                </td>
                                <td class="bs-amt {{ $bal < 0 ? 'bs-amt-neg' : '' }}">{{ $fmt($bal) }}</td>
                                @if($hasCmp)
                                    @if($cv !== null)
                                        <td class="bs-cmp-amt {{ $cv < 0 ? 'bs-cmp-amt-neg' : '' }}">{{ $fmt($cv) }}</td>
                                    @else
                                        <td class="bs-amt-dash">&mdash;</td>
                                    @endif
                                    {!! $changeCell($bal, $cv) !!}
                                @endif
                            </tr>
                        @endforeach
                        <tr class="bs-sub-total">
                            <td>Total Opening Balance Equity</td>
                            <td class="bs-amt {{ $visTotalOpeningBalanceEquity < 0 ? 'bs-amt-neg' : '' }}">{{ $fmt($visTotalOpeningBalanceEquity) }}</td>
                            @if($hasCmp)
                                @php $cmpOpeningTotal = $cmpEquityOpeningBalanceVis->sum(fn ($a) => (float)($a->balance ?? 0)); @endphp
                                <td class="bs-cmp-amt {{ $cmpOpeningTotal < 0 ? 'bs-cmp-amt-neg' : '' }}">{{ $fmt($cmpOpeningTotal) }}</td>
                                {!! $changeCell($visTotalOpeningBalanceEquity, $cmpOpeningTotal) !!}
                            @endif
                        </tr>
                    @endif

                    @if($equityRetainedLines->isNotEmpty() || $retainedEarningsLines->isNotEmpty())
                        <tr class="bs-spacer"><td colspan="{{ $colCount }}"></td></tr>
                        <tr class="bs-sub-head"><td colspan="{{ $colCount }}">Retained Earnings</td></tr>
                        @foreach($equityRetainedLines as $account)
                            @php $cv = $cmpAmt($account); $bal = (float)($account->balance ?? 0); @endphp
                            <tr class="bs-line">
                                <td>
                                    {{ $account->name }}
                                    @if($url = $accountLedgerUrl($account))
                                        <a href="{{ $url }}" class="ms-1 small no-print">Ledger</a>
                                    @endif
                                </td>
                                <td class="bs-amt {{ $bal < 0 ? 'bs-amt-neg' : '' }}">{{ $fmt($bal) }}</td>
                                @if($hasCmp)
                                    @if($cv !== null)
                                        <td class="bs-cmp-amt {{ $cv < 0 ? 'bs-cmp-amt-neg' : '' }}">{{ $fmt($cv) }}</td>
                                    @else
                                        <td class="bs-amt-dash">&mdash;</td>
                                    @endif
                                    {!! $changeCell($bal, $cv) !!}
                                @endif
                            </tr>
                        @endforeach
                        @foreach($retainedEarningsLines as $account)
                            @php $cv = $cmpAmt($account); $bal = (float)($account->balance ?? 0); @endphp
                            <tr class="bs-line">
                                <td>
                                    {{ $account->name }}
                                    @if(!empty($account->_deficit))<span class="bs-deficit-tag">Deficit</span>@endif
                                </td>
                                <td class="bs-amt {{ $bal < 0 ? 'bs-amt-neg' : '' }}">{{ $fmt($bal) }}</td>
                                @if($hasCmp)
                                    @if($cv !== null)
                                        <td class="bs-cmp-amt {{ $cv < 0 ? 'bs-cmp-amt-neg' : '' }}">{{ $fmt($cv) }}</td>
                                    @else
                                        <td class="bs-amt-dash">&mdash;</td>
                                    @endif
                                    {!! $changeCell($bal, $cv) !!}
                                @endif
                            </tr>
                        @endforeach
                        @php $visTotalRE = $visTotalEquityRetained + $visTotalCurrentEarnings; @endphp
                        <tr class="bs-sub-total">
                            <td>Total Retained Earnings</td>
                            <td class="bs-amt {{ $visTotalRE < 0 ? 'bs-amt-neg' : '' }}">{{ $fmt($visTotalRE) }}</td>
                            @if($hasCmp)
                                @php $cmpRETotal = $cmpEquityRetainedVis->sum(fn ($a) => (float)($a->balance ?? 0))
                                                + $cmpRetainedEarningsVis->sum(fn ($a) => (float)($a->balance ?? 0)); @endphp
                                <td class="bs-cmp-amt {{ $cmpRETotal < 0 ? 'bs-cmp-amt-neg' : '' }}">{{ $fmt($cmpRETotal) }}</td>
                                {!! $changeCell($visTotalRE, $cmpRETotal) !!}
                            @endif
                        </tr>
                    @endif

                    @if($equityReserveLines->isNotEmpty())
                        <tr class="bs-spacer"><td colspan="{{ $colCount }}"></td></tr>
                        <tr class="bs-sub-head"><td colspan="{{ $colCount }}">Reserves</td></tr>
                        @foreach($equityReserveLines as $account)
                            @php $cv = $cmpAmt($account); $bal = (float)($account->balance ?? 0); @endphp
                            <tr class="bs-line">
                                <td>
                                    {{ $account->name }}
                                    @if($url = $accountLedgerUrl($account))
                                        <a href="{{ $url }}" class="ms-1 small no-print">Ledger</a>
                                    @endif
                                </td>
                                <td class="bs-amt {{ $bal < 0 ? 'bs-amt-neg' : '' }}">{{ $fmt($bal) }}</td>
                                @if($hasCmp)
                                    @if($cv !== null)
                                        <td class="bs-cmp-amt {{ $cv < 0 ? 'bs-cmp-amt-neg' : '' }}">{{ $fmt($cv) }}</td>
                                    @else
                                        <td class="bs-amt-dash">&mdash;</td>
                                    @endif
                                    {!! $changeCell($bal, $cv) !!}
                                @endif
                            </tr>
                        @endforeach
                        <tr class="bs-sub-total">
                            <td>Total Reserves</td>
                            <td class="bs-amt {{ $visTotalEquityReserves < 0 ? 'bs-amt-neg' : '' }}">{{ $fmt($visTotalEquityReserves) }}</td>
                            @if($hasCmp)
                                @php $cmpResTotal = $cmpEquityReserveVis->sum(fn ($a) => (float)($a->balance ?? 0)); @endphp
                                <td class="bs-cmp-amt {{ $cmpResTotal < 0 ? 'bs-cmp-amt-neg' : '' }}">{{ $fmt($cmpResTotal) }}</td>
                                {!! $changeCell($visTotalEquityReserves, $cmpResTotal) !!}
                            @endif
                        </tr>
                    @endif

                    <tr class="bs-spacer"><td colspan="{{ $colCount }}"></td></tr>
                    <tr class="bs-section-total">
                        <td>Total Equity</td>
                        <td class="bs-amt {{ $visTotalEquity < 0 ? 'bs-amt-neg' : '' }}">
                            {{ $fmt($visTotalEquity) }}
                        </td>
                        @if($hasCmp)
                            <td class="bs-cmp-amt {{ $cmpTotalEquity < 0 ? 'bs-cmp-amt-neg' : '' }}">
                                {{ $fmt($cmpTotalEquity) }}
                            </td>
                            {!! $changeCell($visTotalEquity, $cmpTotalEquity) !!}
                        @endif
                    </tr>

                    <tr class="bs-spacer"><td colspan="{{ $colCount }}"></td></tr>

                    {{-- ════════════════════════════════════════
                         GRAND TOTAL
                    ════════════════════════════════════════════ --}}
                    <tr class="bs-grand-total">
                        <td>Total Liabilities &amp; Equity</td>
                        <td class="bs-amt">{{ $fmt($visTotalLiabEquity) }}</td>
                        @if($hasCmp)
                            <td class="bs-cmp-amt">{{ $fmt($cmpTotalLiabEquity) }}</td>
                            {!! $changeCell($visTotalLiabEquity, $cmpTotalLiabEquity) !!}
                        @endif
                    </tr>

                </tbody>
            </table>

            @php
                $reportIsInBalance = abs((float) $equationDiff) < 0.01
                    && abs((float) ($ledgerDifference ?? 0)) < 0.01;
            @endphp
            <div class="bs-balance-status {{ $reportIsInBalance ? 'is-balanced' : 'is-unbalanced' }}"
                role="status" data-testid="balance-sheet-balance-status">
                {{ $reportIsInBalance ? '✓ Report is in Balance' : '⚠ Report is not in Balance' }}
            </div>

        </div>{{-- /.bs-sheet --}}
    </div>{{-- /.bs-page --}}

</div>{{-- /.content --}}
</div>{{-- /.page-wrapper --}}

<script>
function bsApplyPreset(key) {
    const opts = document.querySelectorAll('#bsPreset option');
    opts.forEach(opt => {
        if (opt.value === key) {
            document.getElementById('bsDate').value = opt.dataset.date;
        }
    });
}

function bsSetConsolidate(val) {
    var el = document.getElementById('bsConsolidate');
    if (el) el.value = val;
    document.querySelectorAll('[data-val="0"],[data-val="1"]').forEach(function(a) {
        if (a.closest('.bs-method-toggle')) {
            a.classList.toggle('active', parseInt(a.dataset.val) === val);
        }
    });
}

function bsExportExcel() {
    const form = document.getElementById('bsFilterForm');
    const filters = new URLSearchParams(new FormData(form));
    window.location.href = @json(route('balance-sheet.export')) + '?' + filters.toString();
}
</script>
@endsection
