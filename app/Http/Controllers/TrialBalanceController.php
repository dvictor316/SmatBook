<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;
use App\Models\Account;
use App\Models\Transaction;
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
        $start = isset($dates['start_date']) ? Carbon::parse($dates['start_date']) : $end->copy()->startOfMonth();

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

        $ledger = Transaction::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('transaction_date', '<', $end->copy()->addDay()->toDateString())
            ->when(($activeBranch['scope'] ?? 'branch') !== 'all', function ($query) use ($activeBranch) {
                $this->applyLegacyOpeningBalanceBranchScope($query, $activeBranch, 'transactions');
            });
        $this->applyTransactionScope($ledger, $request);

        $txnTotals = (clone $ledger)
            ->selectRaw('account_id, SUM(debit) as total_debit, SUM(credit) as total_credit')
            ->groupBy('account_id')->get()->keyBy('account_id');
        $ledgerDebits = (float) $txnTotals->sum('total_debit');
        $ledgerCredits = (float) $txnTotals->sum('total_credit');
        $ledgerDifference = round($ledgerDebits - $ledgerCredits, 2);
        $imbalancedEntries = abs($ledgerDifference) >= 0.01
            ? (clone $ledger)
                ->selectRaw('MIN(id) as transaction_id, related_type, related_id, transaction_type, reference, MIN(description) as description, SUM(debit) as total_debit, SUM(credit) as total_credit')
                ->groupBy('related_type', 'related_id', 'transaction_type', 'reference')
                ->havingRaw('ABS(SUM(debit) - SUM(credit)) >= 0.01')
                ->orderByRaw('ABS(SUM(debit) - SUM(credit)) DESC')
                ->limit(10)->get()
            : collect();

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

        $accounts = $accountsQuery->get()->map(function ($account) use ($txnTotals) {
            $totals = $txnTotals->get($account->id);
            $dr = (float) ($totals->total_debit ?? 0);
            $cr = (float) ($totals->total_credit ?? 0);
            $netDebit = round($dr - $cr, 2);
            $account->debit_balance = max(0.0, $netDebit);
            $account->credit_balance = max(0.0, -$netDebit);
            $account->has_activity = $dr != 0 || $cr != 0;
            return $account;
        })
        ->filter(fn ($account) => $account->has_activity)
        ->sortBy('code')
        ->values();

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
            'unpostedOpeningAccounts' => $unpostedOpeningAccounts,
            'activeBranch' => $activeBranch,
            'branchScope'  => $activeBranch['scope'] ?? 'branch',
        ]);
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
