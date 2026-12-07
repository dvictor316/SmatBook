<?php

namespace App\Console\Commands;

use App\Http\Controllers\BalanceSheetController;
use App\Http\Controllers\TrialBalanceController;
use App\Models\Account;
use App\Models\Transaction;
use App\Support\ActiveBranchResolver;
use App\Support\ScopesFinancialStatements;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class AuditFinancialReports extends Command
{
    use ScopesFinancialStatements;

    protected $signature = 'ledger:audit-reports
        {--all-companies : Check all businesses}
        {--company= : Check one business ID and include journal references}
        {--as-of= : Statement cutoff in YYYY-MM-DD format}
        {--statements : Show the actual Balance Sheet and Trial Balance totals for one business}
        {--branch= : Branch ID for the statement totals, defaulting to all branches}';

    protected $description = 'Check posted balances and their source journals without changing financial records';

    public function handle(): int
    {
        $companyId = $this->option('company');
        $all = $this->option('all-companies');
        $date = $this->option('as-of') ?? now()->toDateString();
        $statements = $this->option('statements');
        $branchId = trim((string) $this->option('branch'));
        if (($all ? $companyId !== null : !ctype_digit((string) $companyId) || !(int) $companyId)
            || Validator::make(['date' => $date], ['date' => 'required|date_format:Y-m-d'])->fails()) {
            $this->error('Supply --all-companies or --company=ID and an optional --as-of=YYYY-MM-DD.');

            return self::FAILURE;
        }
        if (($statements && $all) || ($branchId !== '' && !$statements)) {
            $this->error('Use --statements with one --company. Use --branch to limit the statement totals.');

            return self::FAILURE;
        }

        $companies = DB::table('companies')->whereNull('deleted_at')
            ->when($companyId, fn ($query) => $query->where('id', $companyId))
            ->orderBy('id')->get(['id', 'name']);
        if ($companies->isEmpty()) {
            $this->error('No businesses matched.');

            return self::FAILURE;
        }

        $summary = [];
        foreach ($companies as $company) {
            $postings = DB::table('transactions')->where('transactions.company_id', $company->id)
                ->whereNull('transactions.deleted_at')->whereDate('transactions.transaction_date', '<=', $date);
            $ledger = (clone $postings)
                ->selectRaw('COALESCE(SUM(COALESCE(debit, 0) - COALESCE(credit, 0)), 0) AS difference')->first();
            $journalGaps = (clone $postings)->whereNotNull('reference')->where('reference', '<>', '')
                ->select('reference', 'transaction_type', 'related_type', 'related_id', 'transaction_date')
                ->selectRaw('SUM(COALESCE(debit, 0) - COALESCE(credit, 0)) AS difference')
                ->groupBy('reference', 'transaction_type', 'related_type', 'related_id', 'transaction_date')
                ->havingRaw('ABS(SUM(COALESCE(debit, 0) - COALESCE(credit, 0))) >= 0.01');
            $invalidAccounts = (clone $postings)->leftJoin('accounts', function ($join) {
                $join->on('accounts.id', '=', 'transactions.account_id')
                    ->on('accounts.company_id', '=', 'transactions.company_id');
            })->whereNull('accounts.id');
            $openings = $this->unpostedOpenings((int) $company->id, $date);
            $negativeAssets = $this->negativeAssetBalances($postings);
            $missingBranch = (clone $postings)
                ->whereRaw("TRIM(COALESCE(branch_id, '')) = '' AND TRIM(COALESCE(branch_name, '')) = ''")
                ->where(fn ($entry) => $entry->whereNull('related_type')
                    ->orWhere('related_type', '<>', \App\Models\IntercompanyTransaction::class));
            $row = [
                $company->id, $company->name, number_format((float) $ledger->difference, 2),
                DB::query()->fromSub($journalGaps, 'journal_gaps')->count(),
                $invalidAccounts->count(), $openings->count(), $negativeAssets->count(), $missingBranch->count(),
            ];
            if ($companyId || abs((float) $ledger->difference) >= 0.01 || array_sum(array_slice($row, 3)) > 0) {
                $summary[] = $row;
            }

            if ($companyId) {
                $this->info("{$company->name} through {$date}");
                $this->table(['Journal reference', 'Date', 'Type', 'Debit less credit'], $journalGaps->orderByDesc('transaction_date')->orderBy('reference')->limit(30)->get()->map(fn ($entry) => [
                    $entry->reference, $entry->transaction_date, $entry->transaction_type, number_format((float) $entry->difference, 2),
                ]));
                $this->table(['Unassigned account ID', 'Journal reference'], $invalidAccounts->limit(30)
                    ->get(['transactions.account_id', 'transactions.reference'])->map(fn ($entry) => [$entry->account_id, $entry->reference]));
                $this->table(['Unposted opening account', 'Name', 'Saved amount'], $openings->get(['id', 'code', 'name', 'opening_balance'])
                    ->map(fn ($entry) => [$entry->code, $entry->name, number_format((float) $entry->opening_balance, 2)]));
                $this->table(['Journal reference with missing branch', 'Date', 'Type'], $missingBranch
                    ->orderByDesc('transaction_date')->orderBy('id')->limit(30)
                    ->get(['reference', 'transaction_date', 'transaction_type'])
                    ->map(fn ($entry) => [$entry->reference, $entry->transaction_date, $entry->transaction_type]));
                $this->table(['Negative asset account', 'Branch', 'Category', 'Posted balance'], $negativeAssets->map(fn ($entry) => [
                    $entry['code'], $entry['branch'], $entry['category'], number_format($entry['balance'], 2),
                ]));
            }
        }

        $this->info("Checked {$companies->count()} business(es) through {$date}. Negative balances may reflect real overdrafts or inventory movements.");
        $this->table(['Company ID', 'Business', 'Ledger difference', 'Journal gaps', 'Account scope issues', 'Unposted openings', 'Negative asset balances', 'Missing branch'], $summary);
        if ($all) {
            $unassigned = DB::table('transactions')->whereNull('deleted_at')->whereDate('transaction_date', '<=', $date)
                ->where(fn ($query) => $query->whereNull('company_id')
                    ->orWhereNotIn('company_id', DB::table('companies')->select('id')))
                ->count();
            if ($unassigned > 0) {
                $this->warn("{$unassigned} posted row(s) have no matching business ID and are outside the business totals above.");
            }
        }

        if ($statements) {
            return $this->showStatements((int) $companyId, $date, $branchId);
        }

        return self::SUCCESS;
    }

    private function showStatements(int $companyId, string $date, string $branchId): int
    {
        $branch = $branchId !== ''
            ? app(ActiveBranchResolver::class)->resolveCompanyBranch($companyId, $branchId)
            : null;
        if ($branchId !== '' && (!$branch || (string) $branch['id'] !== $branchId)) {
            $this->error('That branch ID was not found for this business.');

            return self::FAILURE;
        }

        $session = session();
        $previousSession = $session->all();
        try {
            $session->put([
                'current_tenant_id' => $companyId,
                'active_branch_scope' => $branch ? 'branch' : 'all',
                'active_branch_id' => $branch['id'] ?? null,
                'active_branch_name' => $branch['name'] ?? null,
            ]);
            // Calling the controllers without a report route skips creation of review proposals.
            $balanceSheet = app(BalanceSheetController::class)->index(Request::create('/balance-sheet', 'GET', ['date' => $date]))->getData();
            $trialBalance = app(TrialBalanceController::class)->index(Request::create('/trial-balance', 'GET', ['end_date' => $date]))->getData();
        } finally {
            $session->flush();
            $session->replace($previousSession);
        }

        $this->info('Statement totals for '.($branch['name'] ?? 'all branches'));
        $amount = fn ($value) => number_format((float) $value, 2);
        $inventoryValue = $balanceSheet['inventoryStockValue'];
        $this->table(['Report', 'Measure', 'Amount'], [
            ['Balance Sheet', 'Assets', $amount($balanceSheet['totalAssets'])],
            ['Balance Sheet', 'Liabilities', $amount($balanceSheet['totalLiabilities'])],
            ['Balance Sheet', 'Equity', $amount($balanceSheet['totalEquity'])],
            ['Balance Sheet', 'Assets less liabilities and equity', $amount($balanceSheet['statementDifference'])],
            ['Trial Balance', 'Debits', $amount($trialBalance['totalDebits'])],
            ['Trial Balance', 'Credits', $amount($trialBalance['totalCredits'])],
            ['Trial Balance', 'Debits less credits', $amount($trialBalance['statementDifference'])],
            ['Inventory', 'Posted inventory', $amount($balanceSheet['inventoryLedgerBalance'])],
            ['Inventory', 'Current stock at recorded cost', $inventoryValue === null ? 'Unavailable for this date' : $amount($inventoryValue)],
            ['Inventory', 'Posted inventory less current stock value', $inventoryValue === null ? 'Unavailable for this date' : $amount($balanceSheet['inventoryLedgerBalance'] - $inventoryValue)],
        ]);

        return self::SUCCESS;
    }

    private function unpostedOpenings(int $companyId, string $date): Builder
    {
        return DB::table('accounts')->where('company_id', $companyId)->whereNull('deleted_at')
            ->whereRaw('ABS(COALESCE(opening_balance, 0)) >= 0.005')
            ->where(fn ($account) => $account->whereNull('created_at')->orWhereDate('created_at', '<=', $date))
            ->whereNotExists(fn ($journal) => $journal->selectRaw('1')->from('transactions')
                ->whereColumn('transactions.account_id', 'accounts.id')->whereColumn('transactions.company_id', 'accounts.company_id')
                ->whereColumn('transactions.related_id', 'accounts.id')->whereNull('transactions.deleted_at')
                ->where('transactions.related_type', Account::class)
                ->where('transactions.transaction_type', Transaction::TYPE_OPENING_BALANCE));
    }

    private function negativeAssetBalances(Builder $postings): Collection
    {
        return (clone $postings)->join('accounts', function ($join) {
            $join->on('accounts.id', '=', 'transactions.account_id')->on('accounts.company_id', '=', 'transactions.company_id');
        })->select('accounts.code', 'accounts.name', 'accounts.type', 'accounts.sub_type', 'accounts.description', 'transactions.branch_id')
            ->selectRaw('MAX(transactions.branch_name) AS branch_name, SUM(COALESCE(transactions.debit, 0) - COALESCE(transactions.credit, 0)) AS balance')
            ->groupBy('transactions.account_id', 'accounts.code', 'accounts.name', 'accounts.type', 'accounts.sub_type', 'accounts.description', 'transactions.branch_id')
            ->havingRaw('SUM(COALESCE(transactions.debit, 0) - COALESCE(transactions.credit, 0)) <= -0.01')
            ->get()->filter(fn ($row) => $this->normalizeAccountType($row->type) === 'asset')
            ->map(function ($row) {
                $account = new Account(['type' => Account::TYPE_ASSET] + (array) $row);
                $category = $account->cashOrBankType();
                if (!$category && (str_starts_with($row->code, 'AUTO-AST-INV')
                    || strtolower((string) $row->sub_type) === 'inventory'
                    || in_array(strtolower($row->name), ['inventory', 'stock', 'stock on hand'], true))) {
                    $category = 'Inventory';
                }

                return [
                    'code' => $row->code,
                    'branch' => $row->branch_name ?: ($row->branch_id ?: 'Unassigned'),
                    'category' => $category,
                    'balance' => (float) $row->balance,
                ];
            })->filter(fn ($row) => $row['category'] !== null);
    }
}
