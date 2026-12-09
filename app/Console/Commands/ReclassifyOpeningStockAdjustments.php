<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\Transaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReclassifyOpeningStockAdjustments extends Command
{
    protected $signature = 'ledger:reclassify-opening-stock-adjustments
        {company : Exact business name or numeric ID}
        {--product= : Limit the repair to one product ID}
        {--include-movement=* : Explicit stock movement IDs confirmed as opening stock}
        {--apply : Reclassify verified opening-stock journals. Default is read-only preview}';

    protected $description = 'Preview or reclassify first-stock adjustments that were posted as opening inventory';

    public function handle(): int
    {
        $identifier = trim((string) $this->argument('company'));
        $productId = filter_var($this->option('product'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $includeMovementIds = [];
        foreach ((array) $this->option('include-movement') as $movementId) {
            $validatedId = filter_var($movementId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($validatedId === false) {
                $this->error('Every --include-movement value must be a positive inventory history ID.');

                return self::FAILURE;
            }
            $includeMovementIds[] = $validatedId;
        }
        $includeMovementIds = array_values(array_unique($includeMovementIds));
        $companies = DB::table('companies')->whereNull('deleted_at')
            ->when(ctype_digit($identifier),
                fn ($query) => $query->where('id', $identifier),
                fn ($query) => $query->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($identifier)])
            )->limit(2)->get(['id', 'name']);

        if ($companies->count() !== 1 || ($this->option('product') !== null && !$productId)) {
            $this->error('Provide one exact business name or ID and an optional valid product ID.');

            return self::FAILURE;
        }

        if (!Schema::hasColumns('inventory_history', ['id', 'company_id', 'product_id', 'quantity', 'type', 'reference'])
            || !Schema::hasColumns('transactions', ['id', 'company_id', 'account_id', 'related_id', 'related_type', 'transaction_type', 'reference', 'debit', 'credit'])
            || !Schema::hasColumns('accounts', ['id', 'company_id', 'name', 'code', 'type', 'sub_type'])
            || !Schema::hasColumns('purchases', ['id', 'company_id', 'purchase_no', 'total_amount'])
            || !Schema::hasColumns('purchase_items', ['id', 'purchase_id', 'product_id', 'qty', 'unit_price'])) {
            $this->error('Required inventory and ledger columns are missing; no data was changed.');

            return self::FAILURE;
        }

        if ($includeMovementIds && DB::table('inventory_history')
            ->where('company_id', $companies->first()->id)
            ->whereIn('id', $includeMovementIds)
            ->where('type', 'in')
            ->where('quantity', '>', 0)
            ->when($productId, fn ($query) => $query->where('product_id', $productId))
            ->count() !== count($includeMovementIds)) {
            $this->error('Every --include-movement ID must be a positive stock-in movement belonging to this business and selected product.');

            return self::FAILURE;
        }

        $company = $companies->first();
        $apply = (bool) $this->option('apply');
        $counts = [];
        $total = 0.0;
        $this->info("{$company->name} (business {$company->id})");

        DB::table('inventory_history')
            ->where('company_id', $company->id)
            ->where('type', 'in')
            ->where('quantity', '>', 0)
            ->where(function ($query) use ($includeMovementIds) {
                $query->where(function ($source) {
                    $source->whereRaw("LOWER(TRIM(reference)) = 'product edit stock adjustment'")
                        ->orWhereRaw("LOWER(TRIM(reference)) = 'manual adjustment'")
                        ->orWhereRaw("LOWER(TRIM(reference)) LIKE 'manual adjustment - %'");
                });
                if ($includeMovementIds) {
                    $query->orWhereIn('id', $includeMovementIds);
                }
            })
            ->when($productId, fn ($query) => $query->where('product_id', $productId))
            ->orderBy('id')
            ->chunkById(100, function ($movements) use ($company, $apply, $includeMovementIds, &$counts, &$total) {
                foreach ($movements as $movement) {
                    $explicitlyIncluded = in_array((int) $movement->id, $includeMovementIds, true);
                    [$status, $amount, $reason] = DB::transaction(
                        fn () => $this->reclassify($company->id, $movement, $apply, $explicitlyIncluded)
                    );
                    $counts[$status] = ($counts[$status] ?? 0) + 1;
                    if (in_array($status, ['Would reclassify', 'Reclassified'], true)) {
                        $total += $amount;
                    }
                    $this->line(sprintf(
                        '#%d %s | %s | %s | %s',
                        $movement->product_id,
                        $movement->branch_name ?: ($movement->branch_id ?: 'Unassigned branch'),
                        $status,
                        number_format($amount, 2),
                        $reason
                    ));
                }
            });

        $this->table(['Result', 'Records'], collect($counts)->map(fn ($count, $status) => [$status, $count]));
        $this->info(number_format($total, 2).' total '.($apply ? 'reclassified.' : 'eligible for reclassification.'));
        $this->info($apply
            ? 'Reclassification completed.'
            : 'Read-only preview only. Review every candidate before rerunning with --apply.');

        return self::SUCCESS;
    }

    private function reclassify(int $companyId, object $movement, bool $apply, bool $explicitlyIncluded): array
    {
        $product = Product::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->when($apply, fn ($query) => $query->lockForUpdate())
            ->find($movement->product_id);
        if (!$product) {
            return ['Review', 0.0, 'Product ownership could not be verified.'];
        }

        if (!$this->isStockAdjustmentReference($movement->reference)) {
            return ['Review', 0.0, 'The movement reference is not a recognized manual stock-in source.'];
        }

        $reversed = DB::table('inventory_history')
            ->where('company_id', $companyId)
            ->where('product_id', $product->id)
            ->where('id', '>', $movement->id)
            ->where('type', 'out')
            ->where('quantity', $movement->quantity)
            ->where('reference', $movement->reference)
            ->exists();
        if ($reversed) {
            return ['Review', 0.0, 'A later stock-out with the same quantity and reference may reverse this receipt.'];
        }

        $alreadyOpened = DB::table('transactions')
            ->where('company_id', $companyId)
            ->where('related_type', Product::class)
            ->where('related_id', $product->id)
            ->where('transaction_type', Transaction::TYPE_OPENING_BALANCE)
            ->exists();
        if ($alreadyOpened && !$explicitlyIncluded) {
            return ['Already opening stock', 0.0, 'An opening journal already exists for this product.'];
        }

        $earlierMovement = DB::table('inventory_history')
            ->where('company_id', $companyId)
            ->where('product_id', $product->id)
            ->where('id', '<', $movement->id)
            ->where('quantity', '>', 0)
            ->exists();
        if ($earlierMovement && !$explicitlyIncluded) {
            return ['Not initial stock', 0.0, 'An earlier stock movement exists for this product.'];
        }

        if (blank($movement->branch_id) && blank($movement->branch_name)) {
            return ['Review', 0.0, 'The original branch is missing.'];
        }

        $purchaseNo = 'AUTO-STK-'.$movement->id;
        $purchases = DB::table('purchases')->where('company_id', $companyId)
            ->where('purchase_no', $purchaseNo)
            ->when(Schema::hasColumn('purchases', 'deleted_at'), fn ($query) => $query->whereNull('deleted_at'))
            ->limit(2)->get();
        if ($purchases->count() !== 1) {
            return ['Review', 0.0, 'A unique stock-cost mirror was not found.'];
        }

        $purchase = $purchases->first();
        $items = DB::table('purchase_items')->where('purchase_id', $purchase->id)->limit(2)->get();
        $item = $items->first();
        $quantity = (float) $movement->quantity;
        if ($items->count() !== 1 || (int) $item->product_id !== (int) $product->id
            || abs((float) $item->qty - $quantity) > 0.000001) {
            return ['Review', 0.0, 'The original stock quantity could not be confirmed.'];
        }

        $amount = round($quantity * (float) $item->unit_price, 2);
        if ($amount <= 0 || abs((float) $purchase->total_amount - $amount) >= 0.005) {
            return ['Review', 0.0, 'The original purchase cost could not be confirmed.'];
        }

        $adjustmentReference = 'STK-ADJ-'.$movement->id;
        $legs = DB::table('transactions')
            ->join('accounts', 'transactions.account_id', '=', 'accounts.id')
            ->where('transactions.company_id', $companyId)
            ->where('transactions.related_type', Product::class)
            ->where('transactions.related_id', $product->id)
            ->where('transactions.reference', $adjustmentReference)
            ->where('transactions.transaction_type', Transaction::TYPE_ADJUSTMENT)
            ->when($apply, fn ($query) => $query->lockForUpdate())
            ->select([
                'transactions.id',
                'transactions.account_id',
                'transactions.branch_id',
                'transactions.branch_name',
                'transactions.debit',
                'transactions.credit',
                'accounts.name as account_name',
                'accounts.code as account_code',
                'accounts.type as account_type',
                'accounts.sub_type as account_sub_type',
            ])->get();

        $debitLegs = $legs->filter(fn ($leg) => (float) $leg->debit > 0.005 && (float) $leg->credit < 0.005)->values();
        $creditLegs = $legs->filter(fn ($leg) => (float) $leg->credit > 0.005 && (float) $leg->debit < 0.005)->values();
        if ($legs->count() !== 2 || $debitLegs->count() !== 1 || $creditLegs->count() !== 1) {
            return ['Review', 0.0, 'A unique balanced adjustment journal was not found.'];
        }

        $debitLeg = $debitLegs->first();
        $creditLeg = $creditLegs->first();
        $debitAccountIsInventory = strtolower(trim((string) $debitLeg->account_type)) === 'asset'
            && (str_contains(strtolower((string) $debitLeg->account_sub_type), 'inventory')
                || str_contains(strtolower((string) $debitLeg->account_name), 'inventory')
                || str_contains(strtolower((string) $debitLeg->account_name), 'stock'));
        $creditAccountIsAdjustmentExpense = strtolower(trim((string) $creditLeg->account_type)) === 'expense'
            && str_contains(strtolower((string) $creditLeg->account_name), 'inventory adjustment');
        if (!$debitAccountIsInventory || !$creditAccountIsAdjustmentExpense
            || abs((float) $debitLeg->debit - $amount) >= 0.005
            || abs((float) $creditLeg->credit - $amount) >= 0.005) {
            return ['Review', 0.0, 'The journal accounts or value do not match an initial inventory adjustment.'];
        }

        $equityAccounts = DB::table('accounts')
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->where('type', 'Equity')
            ->where(function ($query) {
                $query->whereRaw("UPPER(code) LIKE 'SYS-OPENING-EQUITY%'")
                    ->orWhereRaw("LOWER(name) LIKE '%opening balance equity%'");
            })
            ->limit(2)->get(['id']);
        if ($equityAccounts->count() !== 1) {
            return ['Review', 0.0, 'A unique Opening Balance Equity account could not be resolved.'];
        }

        $newReference = $explicitlyIncluded || $earlierMovement
            ? 'PROD-OB-'.$product->id.'-STK-'.$movement->id
            : 'PROD-OB-'.$product->id;
        $existingReference = DB::table('transactions')
            ->where('company_id', $companyId)
            ->where('reference', $newReference)
            ->get(['transaction_type', 'related_id', 'related_type']);
        if ($existingReference->isNotEmpty()) {
            if ($existingReference->every(fn ($entry) => $entry->transaction_type === Transaction::TYPE_OPENING_BALANCE
                && $entry->related_type === Product::class
                && (int) $entry->related_id === (int) $product->id)) {
                return ['Already opening stock', 0.0, 'This stock movement has already been reclassified.'];
            }

            return ['Review', 0.0, 'The opening-stock reference already exists for another entry.'];
        }

        if (!$apply) {
            return ['Would reclassify', $amount, $adjustmentReference.' -> '.$newReference];
        }

        $description = 'Opening stock: '.$product->name.' (reclassified from '.$adjustmentReference.')';
        DB::table('transactions')->whereIn('id', $legs->pluck('id'))->update([
            'transaction_type' => Transaction::TYPE_OPENING_BALANCE,
            'reference' => $newReference,
            'description' => $description,
            'updated_at' => now(),
        ]);
        DB::table('transactions')->where('id', $creditLeg->id)->update([
            'account_id' => $equityAccounts->first()->id,
            'updated_at' => now(),
        ]);

        return ['Reclassified', $amount, $adjustmentReference.' -> '.$newReference];
    }

    private function isStockAdjustmentReference(?string $reference): bool
    {
        $reference = strtolower(trim((string) $reference));

        return $reference === 'product edit stock adjustment'
            || $reference === 'manual adjustment'
            || str_starts_with($reference, 'manual adjustment - ');
    }
}
