<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\Transaction;
use App\Support\SchemaColumnCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeletedInvoiceService
{
    public function delete(Sale $sale, bool $pos): Sale
    {
        $companyId = (int) (session('current_tenant_id') ?: auth()->user()?->company_id);
        abort_unless($companyId > 0 && (int) $sale->company_id === $companyId, 404);

        return DB::transaction(function () use ($sale, $pos) {
            $sale = Sale::withoutGlobalScopes()->where('company_id', $sale->company_id)
                ->whereNull('deleted_at')->lockForUpdate()->findOrFail($sale->id);
            $pos = $pos || data_get($sale->payment_details, 'source') === 'pos';
            $walletPaymentQuery = DB::table('payments')->where('sale_id', $sale->id);
            $walletPaymentQuery->where(function ($query) {
                if (app(SchemaColumnCache::class)->hasColumn('payments', 'source')) {
                    $query->whereIn('source', ['customer_wallet_application', 'customer_wallet_refund', 'customer_wallet_deposit']);
                }
                if (app(SchemaColumnCache::class)->hasColumn('payments', 'method')) {
                    $methodQuery = app(SchemaColumnCache::class)->hasColumn('payments', 'source') ? 'orWhereRaw' : 'whereRaw';
                    $query->{$methodQuery}("LOWER(COALESCE(method, '')) = 'customer wallet'");
                }
            });
            if ($walletPaymentQuery->exists()) {
                throw ValidationException::withMessages([
                    'invoice' => 'This invoice has posted customer wallet activity. Reverse it through an authorised wallet workflow before deleting the invoice.',
                ]);
            }
            $items = DB::table('sale_items')->where('sale_id', $sale->id)->orderBy('id')->lockForUpdate()->get();
            $payments = $pos
                ? DB::table('payments')->where('sale_id', $sale->id)->lockForUpdate()->get()
                : collect();
            $ledger = DB::table('transactions')
                ->whereNull('deleted_at')
                ->where(fn ($query) => $query->where('company_id', $sale->company_id)->orWhereNull('company_id'))
                ->where(function ($query) use ($sale, $pos, $payments) {
                    $query->where(function ($saleEntries) use ($sale, $pos) {
                        $saleEntries->where('related_type', Sale::class)->where('related_id', $sale->id);
                        if (!$pos) {
                            $saleEntries->whereIn('transaction_type', [
                                Transaction::TYPE_JOURNAL, Transaction::TYPE_SALE, Transaction::TYPE_RECEIPT,
                            ]);
                        }
                    });
                    if ($pos && $payments->isNotEmpty()) {
                        $query->orWhere(fn ($paymentEntries) => $paymentEntries->where('related_type', Payment::class)
                            ->whereIn('related_id', $payments->pluck('id')));
                    }
                })->lockForUpdate()->get(['id', 'account_id']);

            $stock = $pos ? $this->verifiedStock($sale, $items) : [];
            if ($pos && $stock === null) {
                throw ValidationException::withMessages([
                    'invoice' => 'This invoice has missing or ambiguous stock-out records. Review its stock and accounting before deleting it.',
                ]);
            }
            if ($stock !== null) {
                $this->moveStock($sale, $stock, true);
            }

            $names = DB::table('products')->where('company_id', $sale->company_id)
                ->whereIn('id', $items->pluck('product_id')->filter())->pluck('name', 'id');
            $sale->forceFill(['deletion_snapshot' => [
                'pos' => $pos,
                'deleted_by' => auth()->id(),
                'items' => $items->toArray(),
                'product_names' => $names->all(),
                'payments' => $payments->toArray(),
                'ledger_ids' => $ledger->pluck('id')->all(),
                'stock' => $stock,
            ]])->save();
            if ($pos) {
                DB::table('payments')->whereIn('id', $payments->pluck('id'))->delete();
                DB::table('sale_items')->where('sale_id', $sale->id)->delete();
            }
            DB::table('transactions')->whereIn('id', $ledger->pluck('id'))->update(['deleted_at' => now()]);
            $sale->delete();
            $this->updateAccounts($ledger->pluck('account_id'));

            return $sale;
        }, 3);
    }

    public function restore(Sale $sale): void
    {
        DB::transaction(function () use ($sale) {
            $sale = Sale::withoutGlobalScopes()->where('company_id', $sale->company_id)
                ->whereNotNull('deleted_at')->lockForUpdate()->findOrFail($sale->id);
            $snapshot = $sale->deletion_snapshot;
            if (!$snapshot || $snapshot['stock'] === null) {
                throw ValidationException::withMessages(['invoice' => 'This invoice requires a stock and accounting review before restoration.']);
            }

            $ledger = DB::table('transactions')->whereIn('id', $snapshot['ledger_ids'])
                ->whereNotNull('deleted_at')->lockForUpdate()->get(['id', 'account_id']);
            if ($ledger->count() !== count($snapshot['ledger_ids'])) {
                throw ValidationException::withMessages(['invoice' => 'A linked accounting entry has changed. Review the invoice before restoring it.']);
            }

            $this->moveStock($sale, $snapshot['stock'], false);
            if ($snapshot['pos']) {
                if ($snapshot['items']) {
                    DB::table('sale_items')->insert($snapshot['items']);
                }
                if ($snapshot['payments']) {
                    DB::table('payments')->insert($snapshot['payments']);
                }
            }
            DB::table('transactions')->whereIn('id', $snapshot['ledger_ids'])->update(['deleted_at' => null]);
            $sale->restore();
            $this->updateAccounts($ledger->pluck('account_id'));
        }, 3);
    }

    private function verifiedStock(Sale $sale, Collection $items): ?array
    {
        if ($items->isEmpty()) {
            return null;
        }

        $movements = DB::table('inventory_history')->whereIn('product_id', $items->pluck('product_id')->filter())
            ->where('reference', 'Sales')->where('type', 'out')
            ->where('company_id', $sale->company_id)
            ->where('remarks', 'like', '%'.$sale->invoice_no.'%')
            ->get()->filter(function ($movement) use ($sale) {
                $details = json_decode($movement->remarks, true);

                return (string) ($details['sale_id'] ?? '') === (string) $sale->id
                    && (string) $movement->branch_id === (string) $sale->branch_id;
            })->groupBy(fn ($movement) => (int) (json_decode($movement->remarks, true)['sale_item_id'] ?? 0));

        if ($movements->count() !== $items->count()) {
            return null;
        }

        $stock = [];
        foreach ($items as $item) {
            $matching = $movements->get($item->id, collect());
            $movement = $matching->first();
            if ($matching->count() !== 1 || (int) $movement->product_id !== (int) $item->product_id
                || (float) $movement->quantity <= 0
                || abs((float) $movement->quantity - (float) $item->stock_units) > 0.000001) {
                return null;
            }
            $stock[$item->product_id] = ($stock[$item->product_id] ?? 0) + (float) $movement->quantity;
        }

        return $stock;
    }

    private function moveStock(Sale $sale, array $stock, bool $returnStock): void
    {
        ksort($stock);
        foreach ($stock as $productId => $quantity) {
            $products = DB::table('products')->where('company_id', $sale->company_id)->where('id', $productId);
            $product = $products->lockForUpdate()->first(['stock', 'name']);
            $branch = null;
            $branchStocks = DB::table('product_branch_stocks')->where('company_id', $sale->company_id)
                ->where('product_id', $productId)->where('branch_id', $sale->branch_id);
            if ($sale->branch_id) {
                $branch = $branchStocks->lockForUpdate()->first(['quantity']);
            }
            if (!$product || ($sale->branch_id && !$branch) ||
                (!$returnStock && ((float) $product->stock < $quantity || ($branch && (float) $branch->quantity < $quantity)))) {
                throw ValidationException::withMessages(['invoice' => 'Stock for '.$sale->invoice_no.' could not be adjusted. Check the original branch balance.']);
            }

            $delta = $returnStock ? $quantity : -$quantity;
            $changes = ['stock' => $delta];
            if (app(SchemaColumnCache::class)->hasColumn('products', 'stock_quantity')) {
                $changes['stock_quantity'] = $delta;
            }
            $products->incrementEach($changes, ['updated_at' => now()]);
            if ($branch) {
                $branchStocks->increment('quantity', $delta, ['updated_at' => now()]);
            }

            DB::table('inventory_history')->insert([
                'product_id' => $productId, 'company_id' => $sale->company_id, 'user_id' => auth()->id(),
                'branch_id' => $sale->branch_id, 'branch_name' => $sale->branch_name,
                'type' => $returnStock ? 'in' : 'out', 'quantity' => $quantity,
                'reference' => $returnStock ? 'Sale Deletion' : 'Sale Restoration',
                'remarks' => $sale->invoice_no,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function updateAccounts(Collection $accountIds): void
    {
        $accounts = Account::withoutGlobalScope('tenant')->withTrashed()->whereIn('id', $accountIds->filter()->unique())
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($accounts as $account) {
            $account->forceFill(['current_balance' => $account->calculateBalance(allBranches: true)])->save();
        }
    }
}
