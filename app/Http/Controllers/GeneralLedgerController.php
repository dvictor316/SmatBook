<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Transaction;
use App\Support\ScopesFinancialStatements;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class GeneralLedgerController extends Controller
{
    use ScopesFinancialStatements;

    public function index(Request $request)
    {
        $activeBranch = $this->resolveActiveBranch($request);
        $filters = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'account_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:200'],
            'from_inception' => ['nullable', 'boolean'],
            'source_id' => ['nullable', 'integer', 'min:1', 'required_with:source_type'],
            'source_type' => ['nullable', 'string', 'max:191', 'required_with:source_id'],
            'reference' => ['nullable', 'string', 'max:191'],
            'transaction_type' => ['nullable', 'string', 'max:191'],
            'posting_branch_id' => ['nullable', 'string', 'max:64'],
            'entry_id' => ['nullable', 'integer', 'min:1'],
            'account_issue' => ['nullable', 'in:unmapped'],
        ]);
        $endDate = Carbon::parse($filters['end_date'] ?? now())->endOfDay();
        $startDate = Carbon::parse($filters['start_date'] ?? $endDate->copy()->startOfMonth())->startOfDay();
        if ($endDate->lt($startDate)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['end_date' => 'The end date must be on or after the start date.']);
        }

        if (! Schema::hasTable('accounts') || ! Schema::hasTable('transactions')) {
            return view('Reports.Reports.general-ledger', [
                'message' => 'Accounting tables are missing. Run migrations to enable General Ledger.',
                'entries' => collect(),
                'accounts' => collect(),
                'startDate' => $startDate->toDateString(),
                'endDate' => $endDate->toDateString(),
                'totals' => ['debit' => 0, 'credit' => 0],
                'selectedAccountId' => null,
                'search' => '',
            ]);
        }

        $query = $this->statementLedger($request, $endDate, $activeBranch);
        $selectedAccountId = $filters['account_id'] ?? null;
        $source = array_intersect_key($filters, array_flip(['source_id', 'source_type', 'reference', 'entry_id', 'transaction_type', 'posting_branch_id']));
        $unmappedOnly = ($filters['account_issue'] ?? null) === 'unmapped';
        if (isset($source['entry_id'])) {
            $query->whereKey($source['entry_id']);
        }
        if (isset($source['source_id'], $source['source_type'])) {
            $query->where('related_id', $source['source_id'])->where('related_type', $source['source_type']);
        }
        if (isset($source['reference'])) {
            $query->where('reference', $source['reference']);
        }
        if (isset($source['transaction_type'])) {
            $query->where('transaction_type', $source['transaction_type']);
        }
        if (isset($source['posting_branch_id'])) {
            $query->where('transactions.branch_id', $source['posting_branch_id']);
        }
        $accountsQuery = Account::withoutGlobalScopes()->select('accounts.id', 'accounts.code', 'accounts.name');
        $this->applyAccountScope($accountsQuery, $request);
        if ($unmappedOnly) {
            $eligibleIds = (clone $accountsQuery)->select('accounts.id');
            $query->where(fn ($rows) => $rows->whereNull('account_id')->orWhereNotIn('account_id', $eligibleIds));
        }
        if (empty($filters['start_date']) && $request->boolean('from_inception')) {
            $earliest = (clone $query)->when($selectedAccountId, fn ($ledger) => $ledger->where('account_id', $selectedAccountId))
                ->min('transaction_date');
            if ($earliest) {
                $startDate = Carbon::parse($earliest)->startOfDay();
            }
        }
        $query->where('transaction_date', '>=', $startDate->toDateString());

        $this->applyReportAccountVisibility($accountsQuery, $query, $activeBranch);
        $accounts = $accountsQuery->orderBy('code')->orderBy('name')->get();

        if (!$unmappedOnly && $source === []) {
            $query->whereIn('account_id', $accounts->modelKeys());
        }
        $query->with(['account' => fn ($account) => $account->withoutGlobalScopes()->whereIn('accounts.id', $accounts->modelKeys())]);
        if ($selectedAccountId) {
            $query->where('account_id', $selectedAccountId);
        }

        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $searchTerm = mb_strtolower($search);
            $matchingAccounts = $accounts->filter(fn ($account) => str_contains(mb_strtolower((string) $account->name), $searchTerm)
                || str_contains(mb_strtolower((string) $account->code), $searchTerm));
            $query->where(function ($q) use ($search, $matchingAccounts) {
                $q->where('reference', 'like', '%'.$search.'%')
                    ->orWhere('description', 'like', '%'.$search.'%')
                    ->orWhereIn('account_id', $matchingAccounts->modelKeys());
            });
        }

        $totals = [
            'debit' => (float) (clone $query)->sum('debit'),
            'credit' => (float) (clone $query)->sum('credit'),
        ];

        $entries = $query->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc')
            ->paginate(\App\Support\PageSize::resolve())->withQueryString();

        return view('Reports.Reports.general-ledger', [
            'entries' => $entries,
            'accounts' => $accounts,
            'startDate' => $startDate->toDateString(),
            'endDate' => $endDate->toDateString(),
            'totals' => $totals,
            'selectedAccountId' => $selectedAccountId,
            'search' => $search,
            'activeBranch' => $activeBranch,
            'source' => $source,
            'unmappedOnly' => $unmappedOnly,
        ]);
    }
}
