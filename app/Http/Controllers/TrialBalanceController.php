<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;
use App\Models\Account;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\TrialBalanceExport;
use App\Support\ScopesFinancialStatements;

class TrialBalanceController extends Controller
{
    use ScopesFinancialStatements;

    public function index(Request $request)
    {
        $activeBranch = $this->resolveActiveBranch($request);
        $dates = $request->validate([
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $end = isset($dates['end_date']) ? Carbon::parse($dates['end_date'])->endOfDay() : now()->endOfDay();
        $start = $end->copy()->startOfYear();

        if (!Schema::hasTable('accounts') || !Schema::hasTable('transactions')) {
            return view('Reports.Reports.trial-balance', [
                'message' => 'Accounting tables are missing.',
                'startDate' => $start->toDateString(),
                'endDate' => $end->toDateString(),
                'accounts' => collect(),
                'totalDebits' => 0,
                'totalCredits' => 0,
                'activeBranch' => $activeBranch,
            ]);
        }

        $ledger = $this->statementLedger($request, $end, $activeBranch);
        $txnTotals = (clone $ledger)
            ->selectRaw('account_id, SUM(debit) as total_debit, SUM(credit) as total_credit')
            ->selectRaw('SUM(CASE WHEN transaction_date < ? THEN COALESCE(credit, 0) - COALESCE(debit, 0) ELSE 0 END) as prior_earnings', [$start->toDateString()])
            ->groupBy('account_id')->get()->keyBy('account_id');
        $ledgerDebits = (float) $txnTotals->sum('total_debit');
        $ledgerCredits = (float) $txnTotals->sum('total_credit');
        $ledgerDifference = round($ledgerDebits - $ledgerCredits, 2);
        $imbalancedEntries = $this->imbalancedStatementEntries($ledger);
        $correctionData = $request->routeIs('trial-balance')
            ? app(\App\Services\LedgerCorrectionProposalService::class)->forReport(
                $imbalancedEntries,
                (int) (session('current_tenant_id') ?? $request->user()?->company_id ?? 0),
                $request->user(),
                $activeBranch
            )
            : [
                'canManageLedgerCorrections' => false,
                'journalCorrectionProposals' => collect(),
                'recentLedgerCorrections' => collect(),
            ];

        $unpostedOpeningAccounts = $this->unpostedAccountOpenings($request, $end, $activeBranch);
        $accountIds = $txnTotals->keys()->all();
        // Use withoutGlobalScopes() to bypass TenantScoped's strict branch filter.
        // System-created accounts (AR, Revenue, Petty Cash) may have branch_id = ''
        // and would otherwise be excluded. We include them as global accounts.
        $accountsQuery = Account::withoutGlobalScopes()
            ->where(function ($query) use ($accountIds) {
                if (!empty($accountIds)) {
                    $query->whereIn('id', $accountIds);
                } else {
                    $query->whereRaw('1 = 0');
                }
            });
        $this->applyAccountScope($accountsQuery, $request);

        $accounts = $accountsQuery->get();
        $unmappedPostings = $this->unmappedStatementPostings($txnTotals, $accounts);
        $priorEarnings = 0.0;
        $accounts = $accounts->toBase()->map(function ($account) use ($txnTotals, &$priorEarnings) {
            $totals = $txnTotals->get($account->id);
            $netDebit = (float) ($totals->total_debit ?? 0) - (float) ($totals->total_credit ?? 0);
            $account->is_income_statement_account = in_array($this->normalizeAccountType($account->type), ['revenue', 'expense'], true);
            if ($account->is_income_statement_account) {
                $priorEarnings += (float) ($totals->prior_earnings ?? 0);
                $netDebit += (float) ($totals->prior_earnings ?? 0);
            }

            $account->debit_balance = max(0.0, round($netDebit, 2));
            $account->credit_balance = max(0.0, round(-$netDebit, 2));

            return $account;
        })->filter(fn ($account) => $account->debit_balance > 0 || $account->credit_balance > 0)
            ->sortBy('code')->values();

        if (abs(round($priorEarnings, 2)) >= 0.01) {
            $accounts->push((object) [
                'id' => null,
                'code' => '',
                'name' => 'Retained Earnings (Prior Years)',
                'type' => 'Equity',
                'debit_balance' => max(0.0, round(-$priorEarnings, 2)),
                'credit_balance' => max(0.0, round($priorEarnings, 2)),
            ]);
        }

        $totalDebits = $accounts->sum('debit_balance');
        $totalCredits = $accounts->sum('credit_balance');
        return view('Reports.Reports.trial-balance', [
            'startDate'    => $start->toDateString(),
            'endDate'      => $end->toDateString(),
            'reportDate'   => $end, // Added fallback for header logic
            'accounts'     => $accounts,
            'totalDebits'  => $totalDebits,
            'totalCredits' => $totalCredits,
            'ledgerDebits' => $ledgerDebits,
            'ledgerCredits' => $ledgerCredits,
            'ledgerDifference' => $ledgerDifference,
            'statementDifference' => round($totalDebits - $totalCredits, 2),
            'imbalancedEntries' => $imbalancedEntries,
            'unmappedPostings' => $unmappedPostings,
            'unpostedOpeningAccounts' => $unpostedOpeningAccounts,
            'activeBranch' => $activeBranch,
            'branchScope'  => $activeBranch['scope'] ?? 'branch',
        ] + $correctionData);
    }

    public function export(Request $request)
    {
        $report = $this->index($request)->getData();

        return Excel::download(
            new TrialBalanceExport(
                $report['accounts'],
                $report['totalDebits'],
                $report['totalCredits'],
                $report['unpostedOpeningAccounts'] ?? collect(),
            ),
            'trial_balance_' . ($report['endDate'] ?? now()->toDateString()) . '.xlsx'
        );
    }
}
