<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\Transaction;
use App\Support\ScopesFinancialStatements;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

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
            'reversibleEntries' => $request->user()?->canManageRoles()
                ? $this->reversibleEntries($entries->getCollection())
                : [],
            'deletableEntries' => $request->user()?->canManageRoles()
                ? $this->deletableEntries($entries->getCollection())
                : [],
        ]);
    }

    private function isProductOpening(Transaction $entry): bool
    {
        return $entry->transaction_type === Transaction::TYPE_OPENING_BALANCE
            && $entry->related_type === Product::class
            && ($entry->reference === 'PROD-OB-'.$entry->related_id
                || str_starts_with((string) $entry->reference, 'PROD-OB-'.$entry->related_id.'-STK-'));
    }

    private function isManualJournal(Transaction $entry): bool
    {
        return $entry->transaction_type === Transaction::TYPE_JOURNAL
            && $entry->related_type === Transaction::class
            && (int) $entry->related_id === (int) $entry->id;
    }

    private function isInventoryCountAdjustment(Transaction $entry): bool
    {
        return $entry->transaction_type === Transaction::TYPE_ADJUSTMENT
            && $entry->related_type === Product::class
            && str_starts_with((string) $entry->reference, 'STK-ADJ-');
    }

    private function deletableEntries($entries): array
    {
        return $entries->filter(fn ($entry) => $this->isManualJournal($entry))
            ->pluck('id')->flip()->all();
    }

    private function reversibleEntries($entries): array
    {
        $candidates = $entries->filter(fn ($entry) => $this->isManualJournal($entry)
            || ($this->isProductOpening($entry) && (float) $entry->debit > 0));
        if ($candidates->isEmpty()) {
            return [];
        }

        $companyId = (int) (session('current_tenant_id') ?? auth()->user()?->company_id);
        $productIds = $candidates->filter(fn ($entry) => $this->isProductOpening($entry))->pluck('related_id');
        $existingProductsQuery = Product::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($productIds);
        if (Schema::hasColumn('products', 'deleted_at')) {
            $existingProductsQuery->whereNull('deleted_at');
        }
        $existingProducts = $existingProductsQuery->pluck('id')->flip();
        $reversed = Transaction::withoutGlobalScopes()->where('company_id', $companyId)
            ->where('related_type', Transaction::class)->where('transaction_type', Transaction::TYPE_ADJUSTMENT)
            ->whereIn('related_id', $candidates->modelKeys())->pluck('related_id')->flip();

        return $candidates->filter(fn ($entry) => !$reversed->has($entry->id)
            && ($this->isManualJournal($entry) || !$existingProducts->has($entry->related_id)))
            ->pluck('id')->flip()->all();
    }

    public function reverse(Request $request, int $entryId)
    {
        abort_unless($request->user()?->canManageRoles(), 403);
        $validated = $request->validate([
            'password' => ['bail', 'required', 'string', 'current_password'],
            'reason' => ['required', 'string', 'max:150'],
        ]);

        $companyId = (int) (session('current_tenant_id') ?? $request->user()->company_id);
        abort_unless($companyId > 0, 403);
        $branch = $this->resolveActiveBranch($request);

        DB::transaction(function () use ($request, $entryId, $validated, $companyId, $branch) {
            $tenantEntries = Transaction::withoutGlobalScopes()->where('company_id', $companyId);
            $entry = $this->statementLedger($request, now(), $branch)->lockForUpdate()->findOrFail($entryId);
            $original = (clone $tenantEntries)->whereNull('deleted_at')
                ->where('transaction_type', $entry->transaction_type)
                ->where('related_type', $entry->related_type)->where('related_id', $entry->related_id);
            if ($this->isProductOpening($entry) && (float) $entry->debit > 0) {
                $activeProductQuery = Product::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($entry->related_id);
                if (Schema::hasColumn('products', 'deleted_at')) {
                    $activeProductQuery->whereNull('deleted_at');
                }
                if ($activeProductQuery->exists()
                    || (clone $tenantEntries)->whereNull('deleted_at')->where('related_type', Product::class)
                        ->where('related_id', $entry->related_id)->where('transaction_type', '!=', Transaction::TYPE_OPENING_BALANCE)->exists()) {
                    throw ValidationException::withMessages(['reason' => 'Review the product and its stock movements before correcting this opening balance.']);
                }
            } elseif (!$this->isManualJournal($entry)) {
                throw ValidationException::withMessages(['reason' => 'Correct this transaction from the original document or through Ledger Review.']);
            }

            $reference = 'REV-GL-'.$entry->id;
            if ((clone $tenantEntries)->where('related_type', Transaction::class)->where('related_id', $entry->id)
                ->where('reference', $reference)->exists()) {
                throw ValidationException::withMessages(['reason' => 'This journal already has a reversal.']);
            }

            $lines = $original->orderBy('id')->lockForUpdate()->get();
            $accountIds = $lines->pluck('account_id')->unique();
            $validAccounts = Account::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $accountIds)->count();
            if ($lines->count() < 2 || ($this->isProductOpening($entry) && $lines->count() !== 2)
                || round($lines->sum('debit'), 2) <= 0 || round($lines->sum('debit') - $lines->sum('credit'), 2) !== 0.0
                || $validAccounts !== $accountIds->count()
                || $lines->contains(fn ($line) => $line->branch_id !== $entry->branch_id || $line->branch_name !== $entry->branch_name)) {
                throw ValidationException::withMessages(['reason' => 'This posting needs reconciliation in Ledger Review before it can be reversed.']);
            }

            foreach ($lines as $line) {
                Transaction::create([
                    'company_id' => $companyId,
                    'branch_id' => $line->branch_id,
                    'branch_name' => $line->branch_name,
                    'account_id' => $line->account_id,
                    'transaction_date' => now()->toDateString(),
                    'reference' => $reference,
                    'description' => 'Reversal of '.$entry->reference.' by '.$request->user()->name.' — '.$validated['reason'],
                    'debit' => $line->credit,
                    'credit' => $line->debit,
                    'balance' => 0,
                    'transaction_type' => Transaction::TYPE_ADJUSTMENT,
                    'related_type' => Transaction::class,
                    'related_id' => $entry->id,
                    'user_id' => $request->user()->id,
                ]);
            }
        }, 3);

        return redirect()->route('general-ledger', ['reference' => 'REV-GL-'.$entryId])
            ->with('success', 'Journal reversed. The original posting and reversal are retained in General Ledger.');
    }

    public function deletePosting(Request $request, int $entryId)
    {
        abort_unless($request->user()?->canManageRoles(), 403);
        $validated = $request->validate([
            'password' => ['bail', 'required', 'string', 'current_password'],
            'reason' => ['required', 'string', 'max:150'],
        ]);

        $companyId = (int) (session('current_tenant_id') ?? $request->user()->company_id);
        abort_unless($companyId > 0, 403);
        $branch = $this->resolveActiveBranch($request);

        $reference = DB::transaction(function () use ($request, $entryId, $validated, $companyId, $branch) {
            $entry = $this->statementLedger($request, now(), $branch)->lockForUpdate()->findOrFail($entryId);
            if ($this->isInventoryCountAdjustment($entry)) {
                throw ValidationException::withMessages(['reason' => 'This stock adjustment is linked to an inventory movement. It cannot be deleted from General Ledger; correct the stock through Inventory so the stock records and ledger stay synchronized.']);
            }
            if (!$this->isManualJournal($entry)) {
                throw ValidationException::withMessages(['reason' => 'Delete is available only for manual journals. Correct other postings from their source document.']);
            }

            $posting = Transaction::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereNull('deleted_at')
                ->where('transaction_type', $entry->transaction_type)
                ->where('related_type', $entry->related_type)
                ->where('related_id', $entry->related_id)
                ->where('reference', $entry->reference)
                ->where('branch_id', $entry->branch_id)
                ->where('branch_name', $entry->branch_name)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $accountIds = $posting->pluck('account_id')->unique();
            $validAccountCount = Account::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereIn('id', $accountIds)
                ->count();
            $alreadyReversed = Transaction::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereNull('deleted_at')
                ->where('transaction_type', Transaction::TYPE_ADJUSTMENT)
                ->where('related_type', Transaction::class)
                ->where('reference', 'like', 'REV-GL-%')
                ->whereIn('related_id', $posting->modelKeys())
                ->exists();

            if ($alreadyReversed) {
                throw ValidationException::withMessages(['reason' => 'This posting already has a linked reversal. The original and reversal must be reviewed together; nothing was deleted.']);
            }
            if ($posting->count() < 2) {
                throw ValidationException::withMessages(['reason' => 'Fewer than two active lines were found for this posting. It needs reconciliation; nothing was deleted.']);
            }

            $postingDebit = round((float) $posting->sum('debit'), 2);
            $postingCredit = round((float) $posting->sum('credit'), 2);
            if ($postingDebit <= 0 || abs($postingDebit - $postingCredit) >= 0.01) {
                throw ValidationException::withMessages(['reason' => 'The posting lines do not balance. Review it in Ledger Review; nothing was deleted.']);
            }
            if ($validAccountCount !== $accountIds->count() || $posting->contains(fn ($line) => $line->account_id === null)) {
                throw ValidationException::withMessages(['reason' => 'One or more posting accounts are missing or unavailable. Review it in Ledger Review; nothing was deleted.']);
            }
            if ($posting->contains(fn ($line) => $line->branch_id !== $entry->branch_id
                || $line->branch_name !== $entry->branch_name)) {
                throw ValidationException::withMessages(['reason' => 'The posting lines do not share the same branch. Review it in Ledger Review; nothing was deleted.']);
            }

            $snapshot = $posting->map(fn ($line) => [
                'id' => $line->id,
                'account_id' => $line->account_id,
                'reference' => $line->reference,
                'debit' => (float) $line->debit,
                'credit' => (float) $line->credit,
                'transaction_date' => optional($line->transaction_date)->toDateString(),
                'description' => $line->description,
            ])->values()->all();

            ActivityLog::record(
                'General Ledger',
                'posting_deleted',
                'Soft-deleted ledger posting '.$entry->reference.'; reason: '.$validated['reason'].'; lines: '.json_encode($snapshot),
                [
                    'company_id' => $companyId,
                    'branch_id' => $entry->branch_id,
                    'branch_name' => $entry->branch_name,
                    'properties' => ['transaction_ids' => $posting->modelKeys(), 'lines' => $snapshot, 'reason' => $validated['reason']],
                ]
            );

            foreach ($posting as $line) {
                $line->delete();
            }

            return (string) $entry->reference;
        }, 3);

        $redirect = $request->routeIs('settings.manual-journal.delete')
            ? redirect()->route('manual-journal')
            : redirect()->route('general-ledger', ['reference' => $reference]);

        return $redirect->with('success', 'The balanced posting was removed from active ledger reports. The deleted lines and reason were retained in the activity log.');
    }
}
