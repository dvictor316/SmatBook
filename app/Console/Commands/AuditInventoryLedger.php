<?php

namespace App\Console\Commands;

use App\Models\Purchase;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\GoodsReceivedNote;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class AuditInventoryLedger extends Command
{
    protected $signature = 'ledger:audit-inventory
        {company : Exact company name or numeric ID}
        {--as-of= : Report cutoff in YYYY-MM-DD format}
        {--details : List individual inventory ledger postings for source tracing}
        {--trace-limit=15 : Number of unmatched stock-in source rows to print (max 500)}';

    protected $description = 'Inspect inventory postings and unmatched stock-in records for one business without making changes';

    public function handle(): int
    {
        $cutoff = $this->option('as-of') ?? now()->toDateString();
        if (Validator::make(['date' => $cutoff], ['date' => 'required|date_format:Y-m-d'])->fails()) {
            $this->error('Enter a valid as-of date in YYYY-MM-DD format.');

            return self::FAILURE;
        }

        $identifier = trim((string) $this->argument('company'));
        $companies = DB::table('companies')->whereNull('deleted_at')
            ->when(ctype_digit($identifier),
                fn ($query) => $query->where('id', $identifier),
                fn ($query) => $query->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($identifier)])
            )->limit(2)->get(['id', 'name']);
        if ($companies->count() !== 1) {
            $this->error('Enter one active company ID or a unique exact name.');

            return self::FAILURE;
        }

        $company = $companies->first();
        $traceLimit = max(1, min(500, (int) $this->option('trace-limit')));
        $inventoryAccounts = DB::table('accounts')->select('id')
            ->where('company_id', $company->id)->whereNull('deleted_at')
            ->whereRaw("LOWER(type) IN ('asset', 'assets', 'inventory', 'stock')")
            ->where(function ($query) {
                $query->where('code', 'like', 'AUTO-AST-INV%')
                    ->orWhereRaw('LOWER(name) LIKE ?', ['%inventory%'])
                    ->orWhereRaw('LOWER(name) LIKE ?', ['%stock%']);
            });
        $postings = DB::table('transactions')
            ->where('transactions.company_id', $company->id)->whereNull('transactions.deleted_at')
            ->whereDate('transactions.transaction_date', '<=', $cutoff)
            ->whereIn('transactions.account_id', $inventoryAccounts);

        $this->info("{$company->name} (company {$company->id}) through {$cutoff}");
        $this->info('Posted inventory by branch and transaction type');
        $totals = (clone $postings)->select('branch_id', 'branch_name', 'transaction_type')
            ->selectRaw('SUM(debit) AS debits, SUM(credit) AS credits')
            ->groupBy('branch_id', 'branch_name', 'transaction_type')
            ->orderBy('branch_name')->orderBy('branch_id')->orderBy('transaction_type')->get();
        $this->table(['Branch ID', 'Branch', 'Type', 'Debits', 'Credits', 'Net'], $totals->map(fn ($row) => [
            $row->branch_id ?: '—',
            $row->branch_name ?: 'Unassigned',
            $row->transaction_type ?: 'Unspecified',
            $this->money($row->debits),
            $this->money($row->credits),
            $this->money($row->debits - $row->credits),
        ]));

        if ($this->option('details')) {
            $entries = (clone $postings)->join('accounts', 'accounts.id', '=', 'transactions.account_id')
                ->orderBy('transactions.transaction_date')->orderBy('transactions.id')
                ->limit(1000)
                ->get([
                    'transactions.id', 'transactions.transaction_date', 'transactions.reference',
                    'transactions.transaction_type', 'transactions.related_type', 'transactions.related_id',
                    'transactions.branch_name', 'accounts.name as account_name',
                    'transactions.debit', 'transactions.credit',
                ]);
            $this->info('Individual inventory postings (first 1,000; use company/date to narrow the audit)');
            $this->table(['ID', 'Date', 'Reference', 'Type', 'Related source', 'Related ID', 'Branch', 'Account', 'Debit', 'Credit'],
                $entries->map(fn ($row) => [
                    $row->id,
                    substr((string) $row->transaction_date, 0, 10),
                    $row->reference ?: '—',
                    $row->transaction_type ?: '—',
                    $row->related_type ? class_basename($row->related_type) : '—',
                    $row->related_id ?: '—',
                    $row->branch_name ?: 'Unassigned',
                    $row->account_name,
                    $this->money($row->debit),
                    $this->money($row->credit),
                ]));
        }

        $purchaseDate = Schema::hasColumn('purchases', 'purchase_date')
            ? DB::raw('COALESCE(purchases.purchase_date, purchases.created_at)')
            : 'purchases.created_at';
        $unmatched = DB::table('purchases')
            ->where('company_id', $company->id)
            ->when(Schema::hasColumn('purchases', 'deleted_at'), fn ($query) => $query->whereNull('purchases.deleted_at'))
            ->where('purchase_no', 'like', 'AUTO-STK-%')->where('total_amount', '>', 0)
            ->whereDate($purchaseDate, '<=', $cutoff)
            ->whereNotExists((clone $postings)->selectRaw('1')->where('debit', '>', 0)
                ->where(function ($source) {
                    $source->where(function ($purchase) {
                        $purchase->where('related_type', Purchase::class)
                            ->whereColumn('related_id', 'purchases.id');
                    })->orWhereColumn('reference', 'purchases.purchase_no');
                }));
        if (Schema::hasColumns('inventory_history', ['company_id', 'product_id', 'reference'])) {
            $unmatched->whereNotExists((clone $postings)->selectRaw('1')->where('debit', '>', 0)
                ->where('related_type', Product::class)->where('transaction_type', Transaction::TYPE_OPENING_BALANCE)
                ->whereExists(fn ($history) => $history->selectRaw('1')->from('inventory_history')
                    ->whereColumn('inventory_history.company_id', 'transactions.company_id')
                    ->whereColumn('inventory_history.product_id', 'transactions.related_id')
                    ->whereRaw("LOWER(TRIM(inventory_history.reference)) = 'initial stock'")
                    ->whereRaw('CAST(inventory_history.id AS CHAR) = SUBSTR(purchases.purchase_no, 10)')));

            // Product edits and manual stock-ins are represented by STK-ADJ history postings,
            // not by the synthetic AUTO-STK purchase row. Count those inventory debits as matched.
            $unmatched->whereNotExists(function ($historyMatch) use ($company, $cutoff, $inventoryAccounts) {
                $historyMatch->selectRaw('1')->from('inventory_history as h')
                    ->where('h.company_id', $company->id)
                    ->whereDate('h.created_at', '<=', $cutoff)
                    ->whereRaw("LOWER(TRIM(h.type)) = 'in'")
                    ->where('h.quantity', '>', 0)
                    ->whereRaw('CAST(h.id AS CHAR) = SUBSTR(purchases.purchase_no, 10)')
                    ->whereExists(function ($posting) use ($inventoryAccounts, $cutoff) {
                        $posting->selectRaw('1')->from('transactions as stock_adjustment')
                            ->whereColumn('stock_adjustment.company_id', 'h.company_id')
                            ->whereIn('stock_adjustment.account_id', clone $inventoryAccounts)
                            ->whereColumn('stock_adjustment.related_id', 'h.product_id')
                            ->whereRaw("stock_adjustment.reference = CONCAT('STK-ADJ-', h.id)")
                            ->where('stock_adjustment.transaction_type', Transaction::TYPE_ADJUSTMENT)
                            ->where('stock_adjustment.related_type', Product::class)
                            ->where('stock_adjustment.debit', '>', 0)
                            ->whereDate('stock_adjustment.transaction_date', '<=', $cutoff)
                            ->whereNull('stock_adjustment.deleted_at');
                        if (Schema::hasColumn('transactions', 'branch_id') && Schema::hasColumn('inventory_history', 'branch_id')) {
                            $posting->whereColumn('stock_adjustment.branch_id', 'h.branch_id');
                        }
                    });
            });

            // Product stock changes made while recording a normal purchase also create
            // an AUTO-STK mirror. Match that history movement to its real bill line and
            // Inventory debit so a correctly posted bill is not reported as missing.
            $purchaseUnits = Schema::hasColumn('purchase_items', 'stock_units')
                ? 'COALESCE(NULLIF(i.stock_units, 0), '
                    .(Schema::hasColumn('purchase_items', 'conversion_factor')
                        ? 'i.qty * COALESCE(NULLIF(i.conversion_factor, 0), 1)'
                        : 'i.qty').')'
                : (Schema::hasColumn('purchase_items', 'conversion_factor')
                    ? 'i.qty * COALESCE(NULLIF(i.conversion_factor, 0), 1)'
                    : 'i.qty');
            if (Schema::hasColumns('purchase_items', ['purchase_id', 'product_id', 'qty', 'created_at'])
                && Schema::hasColumns('purchases', ['company_id', 'purchase_no', 'created_at'])) {
                $unmatched->whereNotExists(function ($historyMatch) use ($company, $cutoff, $inventoryAccounts, $purchaseUnits) {
                    $historyMatch->selectRaw('1')->from('inventory_history as h')
                        ->where('h.company_id', $company->id)
                        ->whereDate('h.created_at', '<=', $cutoff)
                        ->whereRaw("LOWER(TRIM(h.type)) = 'in'")
                        ->where('h.quantity', '>', 0)
                        ->whereRaw('CAST(h.id AS CHAR) = SUBSTR(purchases.purchase_no, 10)')
                        ->whereExists(function ($source) use ($company, $cutoff, $inventoryAccounts, $purchaseUnits) {
                            $source->selectRaw('1')->from('purchase_items as i')
                                ->join('purchases as p', 'p.id', '=', 'i.purchase_id')
                                ->whereColumn('i.product_id', 'h.product_id')
                                ->where('p.company_id', $company->id)
                                ->where('p.purchase_no', 'not like', 'AUTO-STK-%')
                                ->whereRaw('ABS(TIMESTAMPDIFF(SECOND, h.created_at, i.created_at)) <= 2')
                                ->whereRaw("ABS(h.quantity - {$purchaseUnits}) < 0.00001")
                                ->whereExists(function ($posting) use ($inventoryAccounts, $cutoff) {
                                    $posting->selectRaw('1')->from('transactions as purchase_posting')
                                        ->whereColumn('purchase_posting.company_id', 'p.company_id')
                                        ->whereIn('purchase_posting.account_id', clone $inventoryAccounts)
                                        ->where('purchase_posting.debit', '>', 0)
                                        ->where('purchase_posting.transaction_type', Transaction::TYPE_PURCHASE)
                                        ->whereNull('purchase_posting.deleted_at')
                                        ->whereDate('purchase_posting.transaction_date', '<=', $cutoff)
                                        ->where(function ($reference) {
                                            $reference->where(function ($related) {
                                                $related->where('purchase_posting.related_type', Purchase::class)
                                                    ->whereColumn('purchase_posting.related_id', 'p.id');
                                            })->orWhereColumn('purchase_posting.reference', 'p.purchase_no');
                                        });
                                    if (Schema::hasColumn('transactions', 'branch_id')
                                        && Schema::hasColumn('inventory_history', 'branch_id')) {
                                        $posting->whereColumn('purchase_posting.branch_id', 'h.branch_id');
                                    }
                                });
                        });
                });
            }

            // Goods Received Notes post against the GRN itself, rather than the AUTO-STK mirror.
            if (Schema::hasTable('goods_received_notes')
                && Schema::hasColumns('goods_received_notes', ['company_id', 'grn_number'])) {
                $unmatched->whereNotExists(function ($historyMatch) use ($company, $cutoff, $inventoryAccounts) {
                    $historyMatch->selectRaw('1')->from('inventory_history as h')
                        ->where('h.company_id', $company->id)
                        ->whereDate('h.created_at', '<=', $cutoff)
                        ->whereRaw("LOWER(TRIM(h.type)) = 'in'")
                        ->where('h.quantity', '>', 0)
                        ->whereRaw('CAST(h.id AS CHAR) = SUBSTR(purchases.purchase_no, 10)')
                        ->whereExists(function ($receipt) use ($inventoryAccounts, $cutoff) {
                            $receipt->selectRaw('1')->from('goods_received_notes as grn')
                                ->whereColumn('grn.company_id', 'h.company_id')
                                ->where(function ($source) use ($cutoff) {
                                    // Some legacy stock-in history rows say only "Stock In".
                                    // When their units, cost, product, and date exactly match a
                                    // GRN item, use that source link instead of requiring the
                                    // GRN number to have been copied into the history text.
                                    $source->whereRaw("LOWER(h.reference) LIKE CONCAT('%', LOWER(grn.grn_number), '%')")
                                        ->orWhereExists(function ($itemMatch) use ($cutoff) {
                                            $historyUnits = Schema::hasColumn('grn_items', 'stock_units')
                                                ? 'COALESCE(NULLIF(gi.stock_units, 0), gi.received_quantity)'
                                                : 'gi.received_quantity';
                                            $itemMatch->selectRaw('1')->from('grn_items as gi')
                                                ->join('purchase_items as auto_item', function ($join) {
                                                    $join->on('auto_item.purchase_id', '=', 'purchases.id')
                                                        ->on('auto_item.product_id', '=', 'h.product_id');
                                                })
                                                ->whereColumn('gi.grn_id', 'grn.id')
                                                ->whereColumn('gi.product_id', 'h.product_id')
                                                ->whereRaw("ABS(h.quantity - {$historyUnits}) < 0.00001")
                                                ->whereRaw('ABS(auto_item.unit_price - COALESCE(gi.unit_cost, 0)) < 0.01')
                                                ->whereRaw('DATE(h.created_at) = grn.received_date');
                                            if (Schema::hasColumn('goods_received_notes', 'branch_id')
                                                && Schema::hasColumn('inventory_history', 'branch_id')) {
                                                $itemMatch->whereColumn('grn.branch_id', 'h.branch_id');
                                            }
                                        });
                                })
                                ->whereNull('grn.deleted_at')
                                ->whereExists(function ($posting) use ($inventoryAccounts, $cutoff) {
                                    $posting->selectRaw('1')->from('transactions as grn_posting')
                                        ->whereColumn('grn_posting.company_id', 'grn.company_id')
                                        ->whereIn('grn_posting.account_id', clone $inventoryAccounts)
                                        ->whereColumn('grn_posting.related_id', 'grn.id')
                                        ->where('grn_posting.related_type', GoodsReceivedNote::class)
                                        ->where('grn_posting.transaction_type', Transaction::TYPE_PURCHASE)
                                        ->where('grn_posting.debit', '>', 0)
                                        ->whereDate('grn_posting.transaction_date', '<=', $cutoff)
                                        ->whereColumn('grn_posting.reference', 'grn.grn_number')
                                        ->whereNull('grn_posting.deleted_at');
                                    if (Schema::hasColumn('transactions', 'branch_id') && Schema::hasColumn('inventory_history', 'branch_id')) {
                                        $posting->whereColumn('grn_posting.branch_id', 'h.branch_id');
                                    }
                                });
                        });
                });
            }

            // A deleted GRN that has a matching reversal stock-out is not an
            // outstanding receipt. Its original stock-in history remains in the
            // audit trail, but must not be posted again as opening inventory.
            if (Schema::hasTable('goods_received_notes') && Schema::hasTable('grn_items')) {
                $unmatched->whereNotExists(function ($reversedReceipt) use ($company, $cutoff) {
                    $historyUnits = Schema::hasColumn('grn_items', 'stock_units')
                        ? 'COALESCE(NULLIF(gi.stock_units, 0), gi.received_quantity)'
                        : 'gi.received_quantity';
                    $reversedReceipt->selectRaw('1')->from('inventory_history as h')
                        ->join('grn_items as gi', 'gi.product_id', '=', 'h.product_id')
                        ->join('purchases as auto_purchase', function ($join) {
                            $join->on('auto_purchase.company_id', '=', 'h.company_id')
                                ->whereRaw('auto_purchase.purchase_no = CONCAT(CHAR(65,85,84,79,45,83,84,75,45), h.id)');
                        })
                        ->join('purchase_items as auto_item', function ($join) {
                            $join->on('auto_item.purchase_id', '=', 'auto_purchase.id')
                                ->on('auto_item.product_id', '=', 'h.product_id');
                        })
                        ->join('goods_received_notes as grn', function ($join) {
                            $join->on('grn.id', '=', 'gi.grn_id')->on('grn.company_id', '=', 'h.company_id');
                        })
                        ->where('h.company_id', $company->id)
                        ->whereDate('h.created_at', '<=', $cutoff)
                        ->whereRaw("LOWER(TRIM(h.type)) = 'in'")
                        ->where('h.quantity', '>', 0)
                        ->whereRaw('CAST(h.id AS CHAR) = SUBSTR(purchases.purchase_no, 10)')
                        ->whereNotNull('grn.deleted_at')
                        ->whereRaw("ABS(h.quantity - {$historyUnits}) < 0.00001")
                        ->whereRaw('ABS(COALESCE(gi.unit_cost, 0) - auto_item.unit_price) < 0.01')
                        ->whereRaw('DATE(h.created_at) = grn.received_date')
                        ->whereExists(function ($reversal) use ($company, $cutoff) {
                            $reversal->selectRaw('1')->from('inventory_history as reversed')
                                ->where('reversed.company_id', $company->id)
                                ->whereColumn('reversed.product_id', 'h.product_id')
                                ->whereColumn('reversed.branch_id', 'h.branch_id')
                                ->where('reversed.type', 'out')
                                ->whereRaw("reversed.reference = CONCAT('Reversed goods receipt ', grn.grn_number)")
                                ->whereRaw('ABS(reversed.quantity - h.quantity) < 0.00001')
                                ->whereDate('reversed.created_at', '<=', $cutoff);
                        });
                    if (Schema::hasColumn('goods_received_notes', 'branch_id')
                        && Schema::hasColumn('inventory_history', 'branch_id')) {
                        $reversedReceipt->whereColumn('grn.branch_id', 'h.branch_id');
                    }
                });
            }

            // Deleting a POS invoice restores its stock and soft-deletes the
            // original sale journals. That stock-in must not be treated as a
            // new receipt requiring another Inventory debit.
            if (Schema::hasColumns('inventory_history', ['company_id', 'reference'])) {
                $unmatched->whereNotExists(function ($historyMatch) use ($company, $cutoff) {
                    $historyMatch->selectRaw('1')->from('inventory_history as h')
                        ->where('h.company_id', $company->id)
                        ->whereDate('h.created_at', '<=', $cutoff)
                        ->whereRaw("LOWER(TRIM(h.type)) = 'in'")
                        ->whereRaw("LOWER(TRIM(h.reference)) = 'sale deletion'")
                        ->where('h.quantity', '>', 0)
                        ->whereRaw('CAST(h.id AS CHAR) = SUBSTR(purchases.purchase_no, 10)');
                        // Legacy deletion rows predate invoice references and snapshots.
                        // The system-generated movement reference is the available source marker.
                });
            }
        }
        $this->info('Stock-in records without a matching Inventory debit by bill, stock-adjustment, or GRN posting');
        $candidates = (clone $unmatched)->select('branch_id', 'branch_name')
            ->selectRaw('COUNT(*) AS records, SUM(total_amount) AS recorded_value')
            ->groupBy('branch_id', 'branch_name')->orderBy('branch_name')->orderBy('branch_id')->get();
        $this->table(['Branch ID', 'Branch', 'Records', 'Recorded value'], $candidates->map(fn ($row) => [
            $row->branch_id ?: '—',
            $row->branch_name ?: 'Unassigned',
            $row->records,
            $this->money($row->recorded_value),
        ]));
        $examples = (clone $unmatched)->orderByDesc('total_amount')->orderBy('id')->limit($traceLimit)
            ->get(['purchase_no', 'branch_name', 'total_amount']);
        if ($examples->isNotEmpty()) {
            $this->table(['Stock-in reference', 'Branch', 'Recorded value'], $examples->map(fn ($row) => [
                $row->purchase_no,
                $row->branch_name ?: 'Unassigned',
                $this->money($row->total_amount),
            ]));
        }

        $this->traceStockHistory($unmatched, (int) $company->id, $cutoff, $traceLimit);
        $this->line('Match these records to source documents before posting corrections. Separate journals may already cover some receipts.');

        return self::SUCCESS;
    }

    private function traceStockHistory(Builder $unmatched, int $companyId, string $cutoff, int $traceLimit): void
    {
        if (!Schema::hasColumns('inventory_history', ['company_id', 'branch_id', 'branch_name', 'reference'])) {
            return;
        }

        $groups = [];
        $examples = collect();
            $unmatched->reorder()->select(['id', 'purchase_no', 'total_amount'])
            ->chunkById(300, function ($purchases) use ($companyId, $cutoff, &$groups, &$examples, $traceLimit) {
                $historyId = static function (string $reference): ?int {
                    return preg_match('/^AUTO-STK-([1-9][0-9]*)$/', $reference, $matches) ? (int) $matches[1] : null;
                };
                $history = DB::table('inventory_history')
                    ->where('company_id', $companyId)
                    ->whereDate('created_at', '<=', $cutoff)
                    ->whereRaw("LOWER(type) = 'in'")->where('quantity', '>', 0)
                    ->whereIn('id', $purchases->pluck('purchase_no')->map($historyId)->filter()->all())
                    ->get(['id', 'product_id', 'branch_id', 'branch_name', 'reference', 'created_at', 'quantity'])
                    ->keyBy('id');

                foreach ($purchases as $purchase) {
                    $movement = $history->get($historyId($purchase->purchase_no));
                    $branchId = trim((string) ($movement->branch_id ?? ''));
                    $branchName = trim((string) ($movement->branch_name ?? ''));
                    $branch = $branchName ?: ($branchId ? 'Unnamed' : 'Unassigned');
                    $reference = strtolower(trim((string) ($movement->reference ?? '')));
                    $source = match (true) {
                        !$movement => 'No matching stock-in history',
                        $reference === 'initial stock' => 'Initial stock',
                        str_starts_with($reference, 'manual adjustment') => 'Manual adjustment',
                        $reference === 'stock in' => 'Stock in',
                        default => 'Other stock-in reference',
                    };

                    $key = json_encode([$branchId, $branch, $source]);
                    $groups[$key] ??= ['branch_id' => $branchId ?: '—', 'branch' => $branch, 'source' => $source, 'count' => 0, 'amount' => 0.0];
                    $groups[$key]['count']++;
                    $groups[$key]['amount'] += (float) $purchase->total_amount;

                    $examples->push([
                        'reference' => $purchase->purchase_no,
                        'branch' => $branch,
                        'product' => $movement->product_id ?? '—',
                        'date' => $movement ? substr((string) $movement->created_at, 0, 10) : '—',
                        'description' => $movement->reference ?? $source,
                        'quantity' => $movement->quantity ?? '—',
                        'amount' => (float) $purchase->total_amount,
                    ]);
                }
                $examples = $examples->sortByDesc('amount')->take($traceLimit)->values();
            });

        if ($groups === []) {
            return;
        }

        $this->info('Unmatched stock-ins traced to original inventory history');
        $this->table(['History branch ID', 'History branch', 'Movement', 'Records', 'Recorded value'], collect($groups)
            ->sortBy(['branch', 'source'])->map(fn ($row) => [
                $row['branch_id'], $row['branch'], $row['source'], $row['count'], $this->money($row['amount']),
            ])->values());
        $this->table(['Stock-in reference', 'History branch', 'Product ID', 'Movement date', 'Movement reference', 'Quantity', 'Recorded value'],
            $examples->map(fn ($row) => [
                $row['reference'], $row['branch'], $row['product'], $row['date'],
                $row['description'], $row['quantity'], $this->money($row['amount']),
            ]));
    }

    private function money(float|string $value): string
    {
        return number_format((float) $value, 2);
    }
}
