<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Bank;
use App\Models\Expense;
use App\Models\FolioItem;
use App\Models\GuestFolio;
use App\Models\GoodsReceivedNote;
use App\Models\HotelProperty;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class LedgerService
{
    private static ?array $transactionColumns = null;
    private static ?array $accountColumns = null;

    /**
     * Company context used by resolveAccount/resolveCashAccount.
     * Set at the start of each post* method so helpers work in
     * both web (Auth user) and artisan (no session) contexts.
     */
    private static ?int $currentCompanyId = null;

    public static function postSale(Sale $sale, ?int $depositAccountId = null): void
    {
        DB::transaction(fn () => self::writeSale($sale, $depositAccountId));
    }

    private static function writeSale(Sale $sale, ?int $depositAccountId): void
    {
        if (!self::isReady()) {
            return;
        }

        $total = (float) ($sale->total ?? 0);
        $tax = max(0, (float) ($sale->tax ?? $sale->tax_amount ?? 0));
        $netSales = max(0, $total - $tax);
        if ($total <= 0) {
            return;
        }

        self::$currentCompanyId = (int) ($sale->company_id
            ?? Auth::user()?->company_id
            ?? session('current_tenant_id')
            ?? 0) ?: null;

        $reference = $sale->invoice_no ?: ('SALE-' . $sale->id);
        $date = self::resolveDate($sale->order_date ?? $sale->created_at);
        $userId = $sale->user_id ?? auth()->id();
        $branchId = $sale->branch_id ?? null;
        $branchName = $sale->branch_name ?? $sale->branch_label ?? null;

        Transaction::query()
            ->where('related_id', $sale->id)
            ->where('related_type', Sale::class)
            ->whereIn('transaction_type', [Transaction::TYPE_SALE, Transaction::TYPE_RECEIPT, Transaction::TYPE_JOURNAL])
            ->delete();

        $receivableAccount = self::resolveAccount('Accounts Receivable', 'Asset', ['receivable', 'debtor'], 'AUTO-AST-AR');
        $salesRevenueAccount = self::resolveAccount('Sales Revenue', 'Revenue', ['sales', 'income'], 'AUTO-REV-SALES');
        $taxPayableAccount = $tax > 0
            ? self::resolveAccount('Tax Payable', 'Liability', ['tax payable', 'vat payable', 'output vat', 'firs payable'], 'AUTO-LIB-TAX')
            : null;
        $cogsAccount = self::resolveAccount('Cost of Goods Sold', 'Expense', ['cost of goods sold', 'cogs', 'cost of sales'], 'AUTO-EXP-COGS');
        $inventoryAccount = self::resolveAccount('Inventory', 'Asset', ['inventory', 'stock'], 'AUTO-AST-INV');

        if ($netSales > 0) {
            self::postDoubleEntry(
                debitAccountId: $receivableAccount->id,
                creditAccountId: $salesRevenueAccount->id,
                amount: $netSales,
                date: $date,
                reference: $reference,
                description: 'Sale posted: ' . $reference,
                transactionType: Transaction::TYPE_SALE,
                relatedId: $sale->id,
                relatedType: Sale::class,
                userId: $userId,
                branchId: $branchId,
                branchName: $branchName,
                companyId: self::$currentCompanyId
            );
        }

        if ($tax > 0 && $taxPayableAccount) {
            self::postDoubleEntry(
                debitAccountId: $receivableAccount->id,
                creditAccountId: $taxPayableAccount->id,
                amount: min($tax, $total),
                date: $date,
                reference: $reference,
                description: 'Sales tax posted: ' . $reference,
                transactionType: Transaction::TYPE_SALE,
                relatedId: $sale->id,
                relatedType: Sale::class,
                userId: $userId,
                branchId: $branchId,
                branchName: $branchName,
                companyId: self::$currentCompanyId
            );
        }

        $sale->loadMissing('items.product');
        $inventoryCost = round($sale->items->sum(function ($item) {
            $quantity = max(0, (float) ($item->qty ?? 0));

            // Use the cost captured on the sale line when available. Product
            // purchase prices can change later; re-posting an older sale must
            // not rewrite its historical COGS using today's product cost.
            if ($item->unit_cost !== null && is_numeric($item->unit_cost) && (float) $item->unit_cost > 0) {
                return round(max(0, (float) $item->unit_cost) * $quantity, 2);
            }

            $product = $item->product;
            if (!$product) {
                return 0;
            }

            $stockUnits = (float) ($item->stock_units ?? 0);
            if ($stockUnits <= 0) {
                $stockUnits = InventoryQuantity::resolveSaleStockUnits(
                    $product,
                    (float) ($item->qty ?? 0),
                    $item->unit_type ?? null,
                    null
                );
            }

            $unitCost = (float) ($product->inventory_cost ?? 0);
            if ($unitCost <= 0) {
                $unitCost = (float) ($product->purchase_price ?? 0);
            }

            return $stockUnits > 0 && $unitCost > 0
                ? round($stockUnits * $unitCost, 2)
                : 0;
        }), 2);

        if ($inventoryCost > 0) {
            self::postDoubleEntry(
                debitAccountId: $cogsAccount->id,
                creditAccountId: $inventoryAccount->id,
                amount: $inventoryCost,
                date: $date,
                reference: $reference,
                description: 'Cost of goods sold posted: ' . $reference,
                transactionType: Transaction::TYPE_SALE,
                relatedId: $sale->id,
                relatedType: Sale::class,
                userId: $userId,
                branchId: $branchId,
                branchName: $branchName,
                companyId: self::$currentCompanyId
            );
        }

        $paid = min($total, (float) ($sale->paid ?? $sale->amount_paid ?? 0));
        if ($paid > 0 && Schema::hasTable('payments')) {
            $postedPayments = Transaction::withoutGlobalScope('tenant')
                ->where('related_type', Payment::class)
                ->where('transaction_type', Transaction::TYPE_RECEIPT)
                ->whereIn('related_id', Payment::withoutGlobalScopes()->where('sale_id', $sale->id)->select('id'))
                ->sum('credit');
            $paid = round($paid - (float) $postedPayments, 2);
        }
        if ($paid > 0) {
            $paymentDetails = is_array($sale->payment_details) ? $sale->payment_details : [];
            $splitDetails = is_array($paymentDetails['split'] ?? null) ? $paymentDetails['split'] : [];
            $paymentChannels = [
                'cash' => ['amount' => (float) ($splitDetails['cash'] ?? 0), 'account_id' => $paymentDetails['payment_account_id'] ?? $depositAccountId],
                'transfer' => ['amount' => (float) ($splitDetails['transfer'] ?? 0), 'account_id' => $paymentDetails['transfer_account_id'] ?? null],
                'card' => ['amount' => (float) ($splitDetails['card'] ?? 0), 'account_id' => $paymentDetails['card_account_id'] ?? null],
            ];
            $splitTotal = array_sum(array_column($paymentChannels, 'amount'));

            if ($splitTotal > 0 && (strtolower((string) $sale->payment_method) === 'split' || ($paymentDetails['source'] ?? null) === 'pos')) {
                $remainingPaid = min($paid, $total);
                foreach ($paymentChannels as $channel => $details) {
                    $channelAmount = min(max(0, $details['amount']), $remainingPaid);
                    if ($channelAmount <= 0) {
                        continue;
                    }

                    $cashAccount = !empty($details['account_id'])
                        ? (Account::withoutGlobalScopes()->find((int) $details['account_id']) ?? self::resolveCashAccount($channel, $branchId, $branchName))
                        : self::resolveCashAccount($channel, $branchId, $branchName);

                    self::postDoubleEntry(
                        debitAccountId: $cashAccount->id,
                        creditAccountId: $receivableAccount->id,
                        amount: $channelAmount,
                        date: $date,
                        reference: ($sale->receipt_no ?: $reference),
                        description: 'Sale receipt via '.ucfirst($channel).': '.$reference,
                        transactionType: Transaction::TYPE_RECEIPT,
                        relatedId: $sale->id,
                        relatedType: Sale::class,
                        userId: $userId,
                        branchId: $branchId,
                        branchName: $branchName,
                        companyId: self::$currentCompanyId
                    );

                    $remainingPaid = round($remainingPaid - $channelAmount, 2);
                }
            } else {
                $channelAccountId = match (strtolower((string) $sale->payment_method)) {
                    'transfer', 'bank transfer' => $paymentDetails['transfer_account_id'] ?? null,
                    'card', 'pos', 'pos/card' => $paymentDetails['card_account_id'] ?? null,
                    default => null,
                };
                $depositAccountId ??= (int) ($channelAccountId ?? $paymentDetails['payment_account_id'] ?? 0);
                $cashAccount = $depositAccountId
                    ? (Account::withoutGlobalScopes()->find($depositAccountId) ?? self::resolveCashAccount($sale->payment_method ?? null, $branchId, $branchName))
                    : self::resolveCashAccount($sale->payment_method ?? null, $branchId, $branchName);

                self::postDoubleEntry(
                    debitAccountId: $cashAccount->id,
                    creditAccountId: $receivableAccount->id,
                    amount: min($paid, $total),
                    date: $date,
                    reference: ($sale->receipt_no ?: $reference),
                    description: 'Sale receipt: ' . $reference,
                    transactionType: Transaction::TYPE_RECEIPT,
                    relatedId: $sale->id,
                    relatedType: Sale::class,
                    userId: $userId,
                    branchId: $branchId,
                    branchName: $branchName,
                    companyId: self::$currentCompanyId
                );
            }
        }
    }

    public static function postPurchase(Purchase $purchase): void
    {
        DB::transaction(fn () => self::writePurchase($purchase));
    }

    private static function writePurchase(Purchase $purchase): void
    {
        if (!self::isReady() || $purchase->is_purchase_order || str_starts_with((string) $purchase->purchase_no, 'AUTO-STK-')) {
            return;
        }

        if ($purchase->is_purchase_order === null && Schema::hasTable('goods_received_notes')
            && $purchase->goodsReceivedNotes()->withTrashed()->withoutGlobalScope('tenant')->where('company_id', $purchase->company_id)->exists()) {
            return;
        }

        $total = (float) ($purchase->total_amount ?? 0);
        $tax = max(0, (float) ($purchase->tax_amount ?? $purchase->tax ?? 0));
        $netInventory = max(0, $total - $tax);

        self::$currentCompanyId = (int) ($purchase->company_id
            ?? Auth::user()?->company_id
            ?? session('current_tenant_id')
            ?? 0) ?: null;

        $reference = $purchase->purchase_no ?: ($purchase->purchase_id ?? ('PUR-' . $purchase->id));
        $date = self::resolveDate($purchase->purchase_date ?? $purchase->created_at);
        $userId = auth()->id();
        $branchId = $purchase->branch_id ?? null;
        $branchName = $purchase->branch_name ?? $purchase->branch_label ?? null;

        Transaction::query()
            ->where('related_id', $purchase->id)
            ->where('related_type', Purchase::class)
            ->where('transaction_type', Transaction::TYPE_PURCHASE)
            ->delete();

        if ($total <= 0) {
            return;
        }

        $inventoryOrPurchase = self::resolveInventoryOrAssetAccount($purchase);
        $payableAccount = self::resolveAccount('Accounts Payable', 'Liability', ['payable', 'creditor'], 'AUTO-LIB-AP');
        $inputVatAccount = $tax > 0
            ? self::resolveAccount('Input VAT', 'Asset', ['input vat', 'vat receivable', 'recoverable vat', 'tax receivable'], 'AUTO-AST-TAX')
            : null;

        if ($netInventory > 0) {
            $purchaseType = strtolower(trim((string) ($purchase->purchase_type ?? 'inventory')));
            self::postDoubleEntry(
                debitAccountId: $inventoryOrPurchase->id,
                creditAccountId: $payableAccount->id,
                amount: $netInventory,
                date: $date,
                reference: $reference,
                description: ($purchaseType === 'fixed_asset' ? 'Fixed asset purchase: ' : 'Purchase posted: ') . $reference,
                transactionType: Transaction::TYPE_PURCHASE,
                relatedId: $purchase->id,
                relatedType: Purchase::class,
                userId: $userId,
                branchId: $branchId,
                branchName: $branchName
            );
        }

        if ($tax > 0 && $inputVatAccount) {
            self::postDoubleEntry(
                debitAccountId: $inputVatAccount->id,
                creditAccountId: $payableAccount->id,
                amount: min($tax, $total),
                date: $date,
                reference: $reference,
                description: 'Purchase tax posted: ' . $reference,
                transactionType: Transaction::TYPE_PURCHASE,
                relatedId: $purchase->id,
                relatedType: Purchase::class,
                userId: $userId,
                branchId: $branchId,
                branchName: $branchName
            );
        }
    }

    public static function postGoodsReceipt(GoodsReceivedNote $receipt, ?string $branchId, ?string $branchName): void
    {
        if (!self::isReady() || (int) $receipt->company_id <= 0 || ($amount = $receipt->receivedValue()) <= 0) {
            return;
        }

        $companyId = (int) $receipt->company_id;
        self::$currentCompanyId = $companyId;
        $inventory = self::resolveAccount('Inventory', 'Asset', ['inventory', 'stock'], 'AUTO-AST-INV');
        $payable = self::resolveAccount('Accounts Payable', 'Liability', ['payable', 'creditor'], 'AUTO-LIB-AP');
        self::postDoubleEntry($inventory->id, $payable->id, $amount, self::resolveDate($receipt->received_date),
            $receipt->grn_number, 'Goods received: '.$receipt->grn_number, Transaction::TYPE_PURCHASE,
            $receipt->id, GoodsReceivedNote::class, Auth::id(), $branchId, $branchName, $companyId);
    }

    public static function reverseGoodsReceipt(GoodsReceivedNote $receipt): void
    {
        if (!self::isReady()) {
            return;
        }

        $original = Transaction::withoutGlobalScopes()->whereNull('deleted_at')->where('company_id', $receipt->company_id)
            ->where('related_type', GoodsReceivedNote::class)->where('related_id', $receipt->id)
            ->where('transaction_type', Transaction::TYPE_PURCHASE)->get();
        if ($original->isEmpty()) {
            return;
        }

        $debit = $original->first(fn ($entry) => (float) $entry->debit > 0);
        $credit = $original->first(fn ($entry) => (float) $entry->credit > 0);
        if ($original->count() !== 2 || !$debit || !$credit || (float) $debit->debit !== (float) $credit->credit) {
            throw \Illuminate\Validation\ValidationException::withMessages(['grn' => 'Review the receipt postings in General Ledger before reversing this receipt.']);
        }
        self::postDoubleEntry($credit->account_id, $debit->account_id, (float) $debit->debit, max(self::resolveDate(null), self::resolveDate($debit->transaction_date)),
            'REV-'.$receipt->grn_number, 'Reversed goods receipt: '.$receipt->grn_number, Transaction::TYPE_ADJUSTMENT,
            $receipt->id, GoodsReceivedNote::class, Auth::id(), $debit->branch_id, $debit->branch_name, (int) $receipt->company_id);
    }

    public static function postPayableOpening(Model $supplier, float $amount, $date = null): void
    {
        if (!self::isReady() || $amount == 0 || !$supplier->company_id) {
            return;
        }

        $companyId = (int) $supplier->company_id;
        self::$currentCompanyId = $companyId;
        $payable = self::resolveAccount('Accounts Payable', 'Liability', ['payable', 'creditor'], 'AUTO-LIB-AP');
        $equity = self::resolveAccount('Opening Balance Equity', Account::TYPE_EQUITY, ['opening balance equity'], 'SYS-OPENING-EQUITY');
        self::postDoubleEntry($amount > 0 ? $equity->id : $payable->id, $amount > 0 ? $payable->id : $equity->id,
            abs($amount), self::resolveDate($date), 'OB-'.strtoupper(class_basename($supplier)).'-'.$supplier->id,
            'Opening payable: '.$supplier->name, Transaction::TYPE_OPENING_BALANCE, $supplier->id, $supplier::class,
            Auth::id(), $supplier->branch_id, $supplier->branch_name, $companyId);
    }

    /**
     * Post the acquisition journal for a fixed asset registered through the Fixed Assets module.
     *
     * DR Fixed Asset Account (account_id on the FixedAsset)
     * CR Accounts Payable
     *
     * Idempotent: safe to call multiple times for the same asset.
     */
    public static function postFixedAssetAcquisition(\App\Models\FixedAsset $asset): void
    {
        if (!self::isReady()) {
            return;
        }

        $cost = round((float) ($asset->cost ?? 0), 2);
        if ($cost <= 0) {
            return;
        }

        // Idempotent guard: only replace the acquisition journal, not depreciation lines.
        $reference  = 'FA-ACQ-' . $asset->id;
        Transaction::withoutGlobalScopes()
            ->where('related_id', $asset->id)
            ->where('related_type', \App\Models\FixedAsset::class)
            ->where('transaction_type', Transaction::TYPE_JOURNAL)
            ->where('reference', $reference)
            ->delete();

        self::$currentCompanyId = (int) ($asset->company_id
            ?? Auth::user()?->company_id
            ?? session('current_tenant_id')
            ?? 0) ?: null;

        // Debit a real fixed-asset ledger account. If the UI received a bank/current
        // asset account, do not reclassify that account because it would distort cash reports.
        $assetAccount = Account::withoutGlobalScopes()->find($asset->account_id)
            ?? self::resolveFixedAssetAccount('Fixed Assets', 'AUTO-AST-FA');

        $fixedSubTypes = [Account::SUBTYPE_FIXED_ASSET, 'Non-Current Asset', 'Intangible Asset'];
        if (!$assetAccount || self::accountLooksLikeCashOrBank($assetAccount)) {
            $assetAccount = self::resolveFixedAssetAccount('Fixed Assets', 'AUTO-AST-FA');
        } elseif (!in_array($assetAccount->sub_type, $fixedSubTypes, true)) {
            $assetAccount->update(['sub_type' => Account::SUBTYPE_FIXED_ASSET]);
            $assetAccount->refresh();
        }

        if ((int) ($asset->account_id ?? 0) !== (int) $assetAccount->id) {
            $asset->forceFill(['account_id' => $assetAccount->id])->saveQuietly();
        }

        $payableAccount = self::resolveAccount('Accounts Payable', 'Liability', ['payable', 'creditor'], 'AUTO-LIB-AP');

        $date       = $asset->acquired_on ?? now()->toDateString();
        $branchId   = $asset->branch_id   ?? null;
        $branchName = $asset->branch_name ?? null;

        self::postDoubleEntry(
            debitAccountId:  $assetAccount->id,
            creditAccountId: $payableAccount->id,
            amount:          $cost,
            date:            $date,
            reference:       $reference,
            description:     'Fixed asset acquired: ' . $asset->name,
            transactionType: Transaction::TYPE_JOURNAL,
            relatedId:       $asset->id,
            relatedType:     \App\Models\FixedAsset::class,
            userId:          $asset->created_by ?? auth()->id(),
            branchId:        $branchId,
            branchName:      $branchName
        );
    }

    public static function postPurchasePayment(
        Purchase $purchase,
        float $amount,
        ?string $paymentMethod = null,
        ?string $reference = null,
        ?int $paymentAccountId = null,
        ?string $paymentDate = null
    ): void {
        if (!self::isReady() || $amount <= 0) {
            return;
        }

        self::$currentCompanyId = (int) ($purchase->company_id
            ?? Auth::user()?->company_id
            ?? session('current_tenant_id')
            ?? 0) ?: null;

        $branchId = $purchase->branch_id ?? null;
        $branchName = $purchase->branch_name ?? $purchase->branch_label ?? null;

        $payableAccount = self::resolveAccount('Accounts Payable', 'Liability', ['payable', 'creditor'], 'AUTO-LIB-AP');
        $cashAccount = null;
        if ($paymentAccountId && $paymentAccountId > 0) {
            $cashAccount = Account::withoutGlobalScopes()->find($paymentAccountId);
        }
        if (!$cashAccount) {
            $cashAccount = self::resolveCashAccount($paymentMethod, $branchId, $branchName);
        }

        $ref = $reference ?: ($purchase->purchase_no ?: ('PUR-' . $purchase->id)) . '-PAY';
        $date = self::resolveDate($paymentDate ?? $purchase->paid_at ?? $purchase->updated_at ?? now());
        $userId = auth()->id();
        self::postDoubleEntry(
            debitAccountId: $payableAccount->id,
            creditAccountId: $cashAccount->id,
            amount: $amount,
            date: $date,
            reference: $ref,
            description: 'Purchase payment: ' . $ref,
            transactionType: Transaction::TYPE_PAYMENT,
            relatedId: $purchase->id,
            relatedType: Purchase::class,
            userId: $userId,
            branchId: $branchId,
            branchName: $branchName
        );
    }

    public static function postSupplierOpeningBalancePayment(
        int $supplierId,
        float $amount,
        ?string $paymentMethod = null,
        ?string $reference = null,
        ?int $paymentAccountId = null,
        ?string $paymentDate = null,
        ?int $userId = null,
        ?string $branchId = null,
        ?string $branchName = null
    ): void {
        if (!self::isReady() || $amount <= 0 || $supplierId <= 0) {
            return;
        }

        self::$currentCompanyId = (int) (
            session('current_tenant_id')
            ?? Auth::user()?->company_id
            ?? 0
        ) ?: null;

        $payableAccount = self::resolveAccount('Accounts Payable', 'Liability', ['payable', 'creditor'], 'AUTO-LIB-AP');
        $cashAccount = null;
        if ($paymentAccountId && $paymentAccountId > 0) {
            $cashAccount = Account::withoutGlobalScopes()->where('company_id', self::$currentCompanyId)->find($paymentAccountId);
        }
        if (!$cashAccount) {
            $cashAccount = self::resolveCashAccount($paymentMethod, $branchId, $branchName);
        }

        $ref = $reference ?: ('SUP-OPEN-' . $supplierId . '-PAY');

        self::postDoubleEntry(
            debitAccountId: $payableAccount->id,
            creditAccountId: $cashAccount->id,
            amount: $amount,
            date: self::resolveDate($paymentDate ?? now()),
            reference: $ref,
            description: 'Supplier opening balance payment: ' . $ref,
            transactionType: Transaction::TYPE_PAYMENT,
            relatedId: $supplierId,
            relatedType: Supplier::class,
            userId: $userId ?? auth()->id(),
            branchId: $branchId,
            branchName: $branchName
        );
    }

    /**
     * Post a double-entry opening balance journal for a newly created chart-of-accounts entry.
     * Bypasses the branch-required guard so it works for company-wide accounts.
     * Idempotent: calling it twice for the same account is safe.
     */
    public static function postAccountOpeningBalance(Account $account, ?string $date = null): void
    {
        if (!self::isReady()) {
            return;
        }

        DB::transaction(function () use ($account, $date) {
            $lockedAccount = Account::withoutGlobalScopes()->lockForUpdate()->findOrFail($account->id);
            self::writeAccountOpeningBalance($lockedAccount, $date);
        });
    }

    private static function writeAccountOpeningBalance(Account $account, ?string $date): void
    {
        $ob = (float) ($account->opening_balance ?? 0);
        if (abs($ob) < 0.005) {
            return;
        }

        // Existing journals, including partial legacy journals, must be reviewed in place.
        $alreadyPosted = Transaction::withoutGlobalScopes()
            ->where('related_id', $account->id)
            ->where('related_type', Account::class)
            ->where('transaction_type', Transaction::TYPE_OPENING_BALANCE)
            ->exists();
        if ($alreadyPosted) {
            return;
        }

        self::$currentCompanyId = (int) (
            $account->company_id
            ?? Auth::user()?->company_id
            ?? session('current_tenant_id')
            ?? 0
        ) ?: null;

        // Resolve or auto-create the system Opening Balance Equity counter-account
        $equityAccount = self::resolveAccount(
            'Opening Balance Equity',
            Account::TYPE_EQUITY,
            ['opening balance equity', 'opening balance'],
            'SYS-OPENING-EQUITY'
        );

        $reference  = 'OB-ACCT-' . $account->id;
        $date       = self::resolveDate($date);
        $userId     = (int) ($account->user_id ?? Auth::id() ?? 0) ?: null;
        $branchId   = trim((string) ($account->branch_id ?? ''));
        $branchName = trim((string) ($account->branch_name ?? ''));

        // Debit-normal accounts (Asset/Expense): DR this account, CR Opening Balance Equity
        // Credit-normal accounts (Liability/Equity/Revenue): DR Opening Balance Equity, CR this account
        $normalizedType  = strtolower(trim((string) ($account->type ?? '')));
        $isDebitNormal   = in_array($normalizedType, ['asset', 'expense'], true);
        $debitAccountId  = $isDebitNormal ? $account->id : $equityAccount->id;
        $creditAccountId = $isDebitNormal ? $equityAccount->id : $account->id;

        if ($debitAccountId === $creditAccountId) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'opening_balance' => 'Enter an opening balance on a separate account to post its Opening Balance Equity offset.',
            ]);
        }
        if ($ob < 0) {
            [$debitAccountId, $creditAccountId] = [$creditAccountId, $debitAccountId];
            $ob = abs($ob);
        }

        // Transactions inherit the posting branch when the opening account is company-wide.
        $columns = Schema::getColumnListing('transactions');
        $base = [
            'transaction_date' => $date,
            'reference'        => $reference,
            'description'      => 'Opening balance: ' . $account->name,
            'transaction_type' => Transaction::TYPE_OPENING_BALANCE,
            'related_id'       => $account->id,
            'related_type'     => Account::class,
            'user_id'          => $userId,
            'balance'          => 0,
        ];
        if (in_array('company_id', $columns, true)) {
            $base['company_id'] = $account->company_id ?? null;
        }
        if (in_array('branch_id', $columns, true) && $branchId !== '') {
            $base['branch_id'] = $branchId;
        }
        if (in_array('branch_name', $columns, true) && $branchName !== '') {
            $base['branch_name'] = $branchName;
        }

        Transaction::create(self::filterTransactionPayload(array_merge($base, [
            'account_id' => $debitAccountId,
            'debit'      => $ob,
            'credit'     => 0,
        ])));

        Transaction::create(self::filterTransactionPayload(array_merge($base, [
            'account_id' => $creditAccountId,
            'debit'      => 0,
            'credit'     => $ob,
        ])));
    }

    /**
     * Post an opening inventory journal when a new product is created with opening stock.
     *
     * DR Inventory (Asset)         = qty × purchase_price
     * CR Opening Balance Equity    = qty × purchase_price
     *
     * Idempotent: safe to call multiple times for the same product.
     */
    public static function postProductOpeningStock(
        Product $product,
        float $qty,
        ?string $branchId = null,
        ?string $branchName = null,
        ?int $companyId = null,
        ?int $userId = null,
        ?string $date = null
    ): bool {
        $companyId = (int) ($companyId ?? $product->company_id ?? session('current_tenant_id') ?? Auth::user()?->company_id);
        $unitCost = (float) ($product->inventory_cost ?? 0);
        if ($unitCost <= 0) {
            $unitCost = (float) ($product->purchase_price ?? 0);
        }
        $amount = round($qty * $unitCost, 2);
        if (!self::isReady() || $companyId <= 0 || $qty <= 0 || $amount <= 0) {
            return false;
        }
        [$branchId, $branchName] = self::withPostingBranch($branchId, $branchName, $companyId);
        if (blank($branchId) && blank($branchName)) {
            return false;
        }

        return DB::transaction(function () use ($product, $amount, $companyId, $branchId, $branchName, $userId, $date) {
            $locked = Product::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($product->id)
                ->lockForUpdate()->first(['id']);
            if (!$locked || Transaction::withoutGlobalScopes()->where('company_id', $companyId)
                ->where('related_type', Product::class)->where('related_id', $product->id)
                ->where('transaction_type', Transaction::TYPE_OPENING_BALANCE)->exists()) {
                return false;
            }

            self::$currentCompanyId = $companyId;
            $inventory = self::resolveAccount('Inventory', 'Asset', ['inventory', 'stock'], 'AUTO-AST-INV');
            $equity = self::resolveAccount('Opening Balance Equity', Account::TYPE_EQUITY, ['opening balance equity'], 'SYS-OPENING-EQUITY');
            self::postDoubleEntry(
                debitAccountId: $inventory->id,
                creditAccountId: $equity->id,
                amount: $amount,
                date: self::resolveDate($date),
                reference: 'PROD-OB-'.$product->id,
                description: 'Opening stock: '.$product->name,
                transactionType: Transaction::TYPE_OPENING_BALANCE,
                relatedId: $product->id,
                relatedType: Product::class,
                userId: $userId ?? Auth::id(),
                branchId: $branchId,
                branchName: $branchName,
                companyId: $companyId
            );

            return true;
        });
    }

    /** Keep the original opening entry and post an equal, linked reversal. */
    public static function reverseProductOpeningStock(Product $product, int $historyId, array $branch): void
    {
        $companyId = (int) ($product->company_id ?? session('current_tenant_id') ?? Auth::user()?->company_id);
        if ($companyId <= 0) {
            throw new \RuntimeException('The business could not be identified for this opening stock.');
        }

        $sourceQuery = Transaction::withoutGlobalScopes()
            ->where('related_type', Product::class)
            ->where('related_id', $product->id)
            ->where('transaction_type', Transaction::TYPE_OPENING_BALANCE)
            ->whereNull('deleted_at');
        if (Schema::hasColumn('transactions', 'company_id')) {
            $sourceQuery->where('company_id', $companyId);
        }
        $source = $sourceQuery->get();
        if ($source->isEmpty()) return;
        if (!self::isReady()) {
            throw new \RuntimeException('The opening stock has a ledger entry but the accounting ledger is unavailable for its reversal.');
        }

        $reference = 'VOID-PROD-OB-' . $historyId;
        $existingQuery = Transaction::withoutGlobalScopes()
            ->where('reference', $reference)
            ->where('related_type', Product::class)
            ->where('related_id', $product->id)
            ->where('transaction_type', Transaction::TYPE_ADJUSTMENT)
            ->whereNull('deleted_at');
        if (Schema::hasColumn('transactions', 'company_id')) {
            $existingQuery->where('company_id', $companyId);
        }
        $existing = $existingQuery->exists();
        if ($existing) return;

        $debitLine = $source->first(fn ($line) => (float) $line->debit > 0);
        $creditLine = $source->first(fn ($line) => (float) $line->credit > 0);
        if (!$debitLine || !$creditLine || round((float) $debitLine->debit, 2) !== round((float) $creditLine->credit, 2)) {
            throw new \RuntimeException('The opening stock ledger entry is incomplete or unbalanced. Review it before removing opening stock.');
        }

        self::$currentCompanyId = $companyId;
        self::postDoubleEntry(
            debitAccountId: (int) $creditLine->account_id,
            creditAccountId: (int) $debitLine->account_id,
            amount: (float) $debitLine->debit,
            date: self::resolveDate(null),
            reference: $reference,
            description: 'Reversal of unused opening stock: ' . $product->name . ' (history #' . $historyId . ')',
            transactionType: Transaction::TYPE_ADJUSTMENT,
            relatedId: $product->id,
            relatedType: Product::class,
            userId: Auth::id(),
            branchId: $branch['id'] ?? null,
            branchName: $branch['name'] ?? null,
            companyId: $companyId
        );
    }

    public static function postInventoryCountAdjustment(Product $product, float $quantityChange, int $historyId, array $branch): void
    {
        $companyId = (int) ($product->company_id ?? session('current_tenant_id') ?? Auth::user()?->company_id);
        $unitCost = (float) ($product->inventory_cost ?? 0);
        if ($unitCost <= 0) {
            $unitCost = (float) ($product->purchase_price ?? 0);
        }
        $amount = round(abs($quantityChange) * $unitCost, 2);
        if (!self::isReady()) {
            throw new \RuntimeException('Inventory adjustment was not saved because the accounting ledger is unavailable.');
        }
        if ($companyId <= 0) {
            throw new \RuntimeException('Inventory adjustment was not saved because the business could not be identified.');
        }
        if ($amount <= 0) {
            throw new \RuntimeException('Inventory adjustment was not saved because this product has no valid inventory cost. Enter its cost before adjusting stock.');
        }

        self::$currentCompanyId = $companyId;
        $inventory = self::resolveAccount('Inventory', 'Asset', ['inventory', 'stock'], 'AUTO-AST-INV');
        $adjustments = self::resolveAccount('Inventory Adjustments', 'Expense', [], 'AUTO-EXP-INV-ADJ');
        $reference = 'STK-ADJ-'.$historyId;
        $existingPostingQuery = Transaction::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('reference', $reference)
            ->where('transaction_type', Transaction::TYPE_ADJUSTMENT)
            ->where('related_type', Product::class)
            ->where('related_id', $product->id);
        if (Schema::hasColumn('transactions', 'deleted_at')) {
            $existingPostingQuery->whereNull('deleted_at');
        }
        if (Schema::hasColumn('transactions', 'branch_id')) {
            $branchId = $branch['id'] ?? null;
            $branchId === null
                ? $existingPostingQuery->whereNull('branch_id')
                : $existingPostingQuery->where('branch_id', $branchId);
        }
        $existingPosting = $existingPostingQuery->get();
        if ($existingPosting->isNotEmpty()) {
            $debitAccountId = $quantityChange > 0 ? $inventory->id : $adjustments->id;
            $creditAccountId = $quantityChange > 0 ? $adjustments->id : $inventory->id;
            $isCompleteBalancedPosting = $existingPosting->count() === 2
                && round((float) $existingPosting->sum('debit'), 2) === $amount
                && round((float) $existingPosting->sum('credit'), 2) === $amount
                && $existingPosting->contains(fn ($line) => (int) $line->account_id === (int) $debitAccountId
                    && round((float) $line->debit, 2) === $amount && (float) $line->credit === 0.0)
                && $existingPosting->contains(fn ($line) => (int) $line->account_id === (int) $creditAccountId
                    && round((float) $line->credit, 2) === $amount && (float) $line->debit === 0.0);

            if ($isCompleteBalancedPosting) {
                return;
            }

            throw new \RuntimeException('An inventory adjustment ledger posting already exists but does not match this stock movement. Review it in General Ledger before retrying.');
        }

        self::postDoubleEntry(
            debitAccountId: $quantityChange > 0 ? $inventory->id : $adjustments->id,
            creditAccountId: $quantityChange > 0 ? $adjustments->id : $inventory->id,
            amount: $amount,
            date: self::resolveDate(null),
            reference: $reference,
            description: 'Stock count adjustment: '.$product->name,
            transactionType: Transaction::TYPE_ADJUSTMENT,
            relatedId: $product->id,
            relatedType: Product::class,
            userId: Auth::id(),
            branchId: $branch['id'] ?? null,
            branchName: $branch['name'] ?? null,
            companyId: $companyId
        );
    }

    public static function backfillSupplierPaymentLedgerEntries(
        ?int $companyId = null,
        ?int $userId = null,
        ?string $branchId = null,
        ?string $branchName = null
    ): int {
        if (!self::isReady() || !Schema::hasTable('supplier_payments')) {
            return 0;
        }

        $query = SupplierPayment::withoutGlobalScopes()->orderBy('id');

        if ($companyId && Schema::hasColumn('supplier_payments', 'company_id')) {
            $query->where('company_id', $companyId);
        } elseif ($userId && Schema::hasColumn('supplier_payments', 'user_id')) {
            $query->where('user_id', $userId);
        }

        $branchId = trim((string) ($branchId ?? ''));
        $branchName = trim((string) ($branchName ?? ''));
        if ($branchId !== '' || $branchName !== '') {
            $query->where(function ($sub) use ($branchId, $branchName) {
                if ($branchId !== '' && Schema::hasColumn('supplier_payments', 'branch_id')) {
                    $sub->where('branch_id', $branchId);
                }
                if ($branchName !== '' && Schema::hasColumn('supplier_payments', 'branch_name')) {
                    $method = ($branchId !== '' && Schema::hasColumn('supplier_payments', 'branch_id')) ? 'orWhere' : 'where';
                    $sub->{$method}('branch_name', $branchName);
                }
            });
        }

        $backfilled = 0;

        foreach ($query->get() as $payment) {
            $reference = trim((string) ($payment->reference ?: $payment->payment_group ?: ''));
            $relatedId = (int) ($payment->purchase_id ?: $payment->supplier_id ?: 0);
            $relatedType = $payment->purchase_id ? Purchase::class : Supplier::class;
            $desiredSourceAccountId = self::resolveSupplierPaymentSourceAccountId($payment, $companyId, $userId, $branchId, $branchName);

            if ($relatedId <= 0) {
                continue;
            }

            self::$currentCompanyId = (int) ($payment->company_id ?? $companyId ?? session('current_tenant_id') ?? Auth::user()?->company_id ?? 0) ?: null;

            $existing = Transaction::withoutGlobalScopes()
                ->where('related_id', $relatedId)
                ->where('related_type', $relatedType)
                ->where('transaction_type', Transaction::TYPE_PAYMENT)
                ->when($reference !== '', fn ($txn) => $txn->where('reference', $reference))
                ->get();

            $isBalancedPair = $existing->count() >= 2
                && abs((float) $existing->sum('debit') - (float) $existing->sum('credit')) < 0.01;

            $existingCreditAccountId = (int) ($existing->firstWhere('credit', '>', 0)->account_id ?? 0);
            $needsSourceRepoint = $desiredSourceAccountId > 0
                && $existingCreditAccountId > 0
                && $existingCreditAccountId !== $desiredSourceAccountId;

            if ($isBalancedPair && !$needsSourceRepoint) {
                continue;
            }

            if ($existing->isNotEmpty()) {
                $existing->each->delete();
            }

            if ($payment->purchase_id) {
                $purchase = Purchase::withoutGlobalScopes()->find((int) $payment->purchase_id);
                if (!$purchase) {
                    continue;
                }

                self::postPurchasePayment(
                    $purchase,
                    (float) $payment->amount,
                    $payment->method ?: null,
                    $reference !== '' ? $reference : null,
                    $desiredSourceAccountId ?: ((int) ($payment->account_id ?? 0) ?: null),
                    optional($payment->payment_date)->toDateString() ?: optional($payment->created_at)->toDateString()
                );
                $backfilled++;
                continue;
            }

            self::postSupplierOpeningBalancePayment(
                (int) $payment->supplier_id,
                (float) $payment->amount,
                $payment->method ?: null,
                $reference !== '' ? $reference : null,
                $desiredSourceAccountId ?: ((int) ($payment->account_id ?? 0) ?: null),
                optional($payment->payment_date)->toDateString() ?: optional($payment->created_at)->toDateString(),
                (int) ($payment->created_by ?? $payment->user_id ?? auth()->id() ?? 0) ?: null,
                $payment->branch_id ? (string) $payment->branch_id : null,
                $payment->branch_name ? (string) $payment->branch_name : null
            );
            $backfilled++;
        }

        return $backfilled;
    }

    public static function backfillBankLedgerAccounts(
        ?int $companyId = null,
        ?int $userId = null,
        ?string $branchId = null,
        ?string $branchName = null
    ): int {
        if (!Schema::hasTable('banks') || !Schema::hasTable('accounts')) {
            return 0;
        }

        $query = Bank::withoutGlobalScopes()->orderBy('id');

        if ($companyId && Schema::hasColumn('banks', 'company_id')) {
            $query->where('company_id', $companyId);
        } elseif ($userId && Schema::hasColumn('banks', 'user_id')) {
            $query->where('user_id', $userId);
        }

        $branchId = trim((string) ($branchId ?? ''));
        $branchName = trim((string) ($branchName ?? ''));
        if ($branchId !== '' || $branchName !== '') {
            $query->where(function ($sub) use ($branchId, $branchName) {
                if ($branchId !== '' && Schema::hasColumn('banks', 'branch_id')) {
                    $sub->where('branch_id', $branchId);
                }
                if ($branchName !== '' && Schema::hasColumn('banks', 'branch_name')) {
                    $method = ($branchId !== '' && Schema::hasColumn('banks', 'branch_id')) ? 'orWhere' : 'where';
                    $sub->{$method}('branch_name', $branchName);
                }
            });
        }

        $created = 0;
        foreach ($query->get() as $bank) {
            $bankName = trim((string) ($bank->name ?? ''));
            if ($bankName === '') {
                continue;
            }

            $accountQuery = Account::withoutGlobalScopes()
                ->where('type', Account::TYPE_ASSET)
                ->where('name', $bankName);

            $bankCompanyId = (int) ($bank->company_id ?? $companyId ?? 0);
            $bankUserId = (int) ($bank->user_id ?? $userId ?? 0);
            $bankBranchId = trim((string) ($bank->branch_id ?? $branchId));
            $bankBranchName = trim((string) ($bank->branch_name ?? $branchName));

            if ($bankCompanyId > 0 && Schema::hasColumn('accounts', 'company_id')) {
                $accountQuery->where('company_id', $bankCompanyId);
            } elseif ($bankUserId > 0 && Schema::hasColumn('accounts', 'user_id')) {
                $accountQuery->where('user_id', $bankUserId);
            }

            $existing = $accountQuery->first();
            if ($existing) {
                continue;
            }

            // Seed from the bank master balance only. Historical supplier payments are
            // posted into the ledger separately and must not be folded into the opening
            // balance here, otherwise the asset balance gets counted twice.
            $seedBalance = (float) ($bank->balance ?? 0);

            $payload = [
                'code' => self::nextCode('AST'),
                'name' => $bankName,
                'type' => Account::TYPE_ASSET,
                'sub_type' => 'Bank',
                'opening_balance' => $seedBalance,
                'current_balance' => $seedBalance,
                'description' => 'Auto-backfilled bank ledger account.',
                'is_active' => 1,
            ];

            if ($bankCompanyId > 0 && Schema::hasColumn('accounts', 'company_id')) {
                $payload['company_id'] = $bankCompanyId;
            }
            if ($bankUserId > 0 && Schema::hasColumn('accounts', 'user_id')) {
                $payload['user_id'] = $bankUserId;
            }
            if ($bankBranchId !== '' && Schema::hasColumn('accounts', 'branch_id')) {
                $payload['branch_id'] = $bankBranchId;
            }
            if ($bankBranchName !== '' && Schema::hasColumn('accounts', 'branch_name')) {
                $payload['branch_name'] = $bankBranchName;
            }

            Account::create(self::filterAccountPayload($payload));
            $created++;
        }

        return $created;
    }

    private static function resolveSupplierPaymentSourceAccountId(
        SupplierPayment $payment,
        ?int $companyId = null,
        ?int $userId = null,
        ?string $branchId = null,
        ?string $branchName = null
    ): int {
        $accountId = (int) ($payment->account_id ?? 0);
        if ($accountId > 0) {
            return $accountId;
        }

        $bankId = (int) ($payment->bank_id ?? 0);
        if ($bankId <= 0 || !Schema::hasTable('banks')) {
            return 0;
        }

        $bank = Bank::withoutGlobalScopes()->find($bankId);
        if (!$bank) {
            return 0;
        }

        $bankName = trim((string) ($bank->name ?? ''));
        if ($bankName === '') {
            return 0;
        }

        $query = Account::withoutGlobalScopes()
            ->where('type', Account::TYPE_ASSET)
            ->whereRaw('LOWER(name) = ?', [strtolower($bankName)]);

        $scopeCompanyId = (int) ($bank->company_id ?? $companyId ?? 0);
        $scopeUserId = (int) ($bank->user_id ?? $userId ?? 0);
        $scopeBranchId = trim((string) ($bank->branch_id ?? $branchId));
        $scopeBranchName = trim((string) ($bank->branch_name ?? $branchName));

        if ($scopeCompanyId > 0 && Schema::hasColumn('accounts', 'company_id')) {
            $query->where('company_id', $scopeCompanyId);
        } elseif ($scopeUserId > 0 && Schema::hasColumn('accounts', 'user_id')) {
            $query->where('user_id', $scopeUserId);
        }

        if ($scopeBranchId !== '' || $scopeBranchName !== '') {
            $query->where(function ($sub) use ($scopeBranchId, $scopeBranchName) {
                if ($scopeBranchId !== '' && Schema::hasColumn('accounts', 'branch_id')) {
                    $sub->where('branch_id', $scopeBranchId);
                }
                if ($scopeBranchName !== '' && Schema::hasColumn('accounts', 'branch_name')) {
                    $method = ($scopeBranchId !== '' && Schema::hasColumn('accounts', 'branch_id')) ? 'orWhere' : 'where';
                    $sub->{$method}('branch_name', $scopeBranchName);
                }
            });
        }

        return (int) ($query->value('id') ?? 0);
    }

    public static function postSalePayment(Sale $sale, Payment $payment, ?string $externalReference = null): void
    {
        if (!self::isReady()) {
            return;
        }

        $amount = (float) ($payment->amount ?? 0);
        if ($amount <= 0) {
            return;
        }

        $existing = Transaction::query()
            ->where('related_id', $payment->id)
            ->where('related_type', Payment::class)
            ->where('transaction_type', Transaction::TYPE_RECEIPT)
            ->exists();

        if ($existing) {
            Transaction::query()
                ->where('related_id', $payment->id)
                ->where('related_type', Payment::class)
                ->where('transaction_type', Transaction::TYPE_RECEIPT)
                ->delete();
        }

        self::$currentCompanyId = (int) ($payment->company_id
            ?? $sale->company_id
            ?? Auth::user()?->company_id
            ?? session('current_tenant_id')
            ?? 0) ?: null;

        $receivableAccount = self::resolveAccount('Accounts Receivable', 'Asset', ['receivable', 'debtor'], 'AUTO-AST-AR');
        $cashAccount = null;
        $paymentAccountId = (int) ($payment->payment_account_id ?? $payment->account_id ?? 0);
        if ($paymentAccountId > 0) {
            $cashAccount = Account::withoutGlobalScopes()->find($paymentAccountId);
        }
        if (!$cashAccount) {
            $cashAccount = self::resolveCashAccount(
                $payment->method ?? $sale->payment_method,
                $payment->branch_id ?? $sale->branch_id,
                $payment->branch_name ?? $sale->branch_name
            );
        }
        $reference = $externalReference ?: ($payment->payment_id ?: ('PAY-' . $payment->id));
        $date = self::resolveDate($payment->created_at);
        $userId = $payment->created_by ?? $sale->user_id ?? auth()->id();
        $branchId = $payment->branch_id ?? $sale->branch_id ?? null;
        $branchName = $payment->branch_name ?? $sale->branch_name ?? $sale->branch_label ?? null;

        self::postDoubleEntry(
            debitAccountId: $cashAccount->id,
            creditAccountId: $receivableAccount->id,
            amount: $amount,
            date: $date,
            reference: $reference,
            description: 'Sale payment received: ' . ($sale->invoice_no ?: ('SALE-' . $sale->id)),
            transactionType: Transaction::TYPE_RECEIPT,
            relatedId: $payment->id,
            relatedType: Payment::class,
            userId: $userId,
            branchId: $branchId,
            branchName: $branchName,
            companyId: self::$currentCompanyId
        );
    }

    public static function postStandalonePayment(Payment $payment): void
    {
        if (!self::isReady()) {
            return;
        }

        $amount = (float) ($payment->amount ?? 0);
        if ($amount <= 0) {
            return;
        }

        self::$currentCompanyId = (int) ($payment->company_id
            ?? session('current_tenant_id')
            ?? Auth::user()?->company_id
            ?? 0) ?: null;

        $existing = Transaction::query()
            ->where('related_id', $payment->id)
            ->where('related_type', Payment::class)
            ->where('transaction_type', Transaction::TYPE_PAYMENT)
            ->exists();
        if ($existing) {
            return;
        }

        $cashAccount = null;
        $paymentAccountId = (int) ($payment->payment_account_id ?? $payment->account_id ?? 0);
        if ($paymentAccountId > 0) {
            $cashAccount = Account::withoutGlobalScopes()->find($paymentAccountId);
        }
        if (!$cashAccount) {
            $cashAccount = self::resolveCashAccount($payment->method, $payment->branch_id, $payment->branch_name);
        }
        $revenueAccount = self::resolveAccount('Other Income', 'Revenue', ['income', 'other income', 'sales'], 'AUTO-REV-OTH');
        $reference = $payment->reference ?: ($payment->payment_id ?: ('PAY-' . $payment->id));
        $branchId = $payment->branch_id ?? null;
        $branchName = $payment->branch_name ?? null;

        self::postDoubleEntry(
            debitAccountId: $cashAccount->id,
            creditAccountId: $revenueAccount->id,
            amount: $amount,
            date: self::resolveDate($payment->created_at),
            reference: $reference,
            description: 'Standalone payment posted: ' . $reference,
            transactionType: Transaction::TYPE_PAYMENT,
            relatedId: (int) $payment->id,
            relatedType: Payment::class,
            userId: $payment->created_by ?? auth()->id(),
            branchId: $branchId,
            branchName: $branchName
        );
    }

    public static function postCustomerPayment(Payment $payment): void
    {
        if (!self::isReady()) {
            return;
        }

        $amount = (float) ($payment->amount ?? 0);
        if ($amount <= 0) {
            return;
        }

        $existing = Transaction::query()
            ->where('related_id', $payment->id)
            ->where('related_type', Payment::class)
            ->where('transaction_type', Transaction::TYPE_RECEIPT)
            ->exists();
        if ($existing) {
            Transaction::query()
                ->where('related_id', $payment->id)
                ->where('related_type', Payment::class)
                ->where('transaction_type', Transaction::TYPE_RECEIPT)
                ->delete();
        }

        self::$currentCompanyId = (int) ($payment->company_id
            ?? Auth::user()?->company_id
            ?? session('current_tenant_id')
            ?? 0) ?: null;

        $cashAccount = null;
        $paymentAccountId = (int) ($payment->payment_account_id ?? $payment->account_id ?? 0);
        if ($paymentAccountId > 0) {
            $cashAccount = Account::withoutGlobalScopes()->find($paymentAccountId);
        }
        if (!$cashAccount) {
            $cashAccount = self::resolveCashAccount($payment->method, $payment->branch_id, $payment->branch_name);
        }

        $receivableAccount = self::resolveAccount('Accounts Receivable', 'Asset', ['receivable', 'debtor'], 'AUTO-AST-AR');
        $reference = $payment->reference ?: ($payment->payment_id ?: ('PAY-' . $payment->id));
        $sale = $payment->sale;
        $branchId = $payment->branch_id ?? ($sale?->branch_id ?? null);
        $branchName = $payment->branch_name ?? ($sale?->branch_name ?? $sale?->branch_label ?? null);

        self::postDoubleEntry(
            debitAccountId: $cashAccount->id,
            creditAccountId: $receivableAccount->id,
            amount: $amount,
            date: self::resolveDate($payment->created_at),
            reference: $reference,
            description: 'Customer payment received: ' . $reference,
            transactionType: Transaction::TYPE_RECEIPT,
            relatedId: (int) $payment->id,
            relatedType: Payment::class,
            userId: $payment->created_by ?? auth()->id(),
            branchId: $branchId,
            branchName: $branchName
        );
    }

    public static function postCustomerAdvanceDeposit(Payment $payment): void
    {
        if (!self::isReady()) {
            return;
        }

        $amount = (float) ($payment->wallet_amount ?? $payment->amount ?? 0);
        if ($amount <= 0) {
            return;
        }

        Transaction::query()
            ->where('related_id', $payment->id)
            ->where('related_type', Payment::class)
            ->where('transaction_type', Transaction::TYPE_RECEIPT)
            ->delete();

        self::$currentCompanyId = (int) ($payment->company_id
            ?? Auth::user()?->company_id
            ?? session('current_tenant_id')
            ?? 0) ?: null;

        $cashAccount = null;
        $paymentAccountId = (int) ($payment->payment_account_id ?? $payment->account_id ?? 0);
        if ($paymentAccountId > 0) {
            $cashAccount = Account::withoutGlobalScopes()->find($paymentAccountId);
        }
        if (!$cashAccount) {
            $cashAccount = self::resolveCashAccount($payment->method, $payment->branch_id, $payment->branch_name);
        }

        $advanceAccount = self::resolveAccount('Customer Advances', 'Liability', ['customer advance', 'customer deposit', 'unearned revenue'], 'AUTO-LIB-CADV');
        $reference = $payment->reference ?: ($payment->payment_id ?: ('PAY-' . $payment->id));

        self::postDoubleEntry(
            debitAccountId: $cashAccount->id,
            creditAccountId: $advanceAccount->id,
            amount: $amount,
            date: self::resolveDate($payment->created_at),
            reference: $reference,
            description: 'Customer advance deposit received: ' . $reference,
            transactionType: Transaction::TYPE_RECEIPT,
            relatedId: (int) $payment->id,
            relatedType: Payment::class,
            userId: $payment->created_by ?? auth()->id(),
            branchId: $payment->branch_id ?? null,
            branchName: $payment->branch_name ?? null
        );
    }

    public static function postCustomerWalletSettlement(Sale $sale, Payment $payment): void
    {
        if (!self::isReady()) {
            return;
        }

        $amount = (float) ($payment->wallet_amount ?? $payment->amount ?? 0);
        if ($amount <= 0) {
            return;
        }

        Transaction::query()
            ->where('related_id', $payment->id)
            ->where('related_type', Payment::class)
            ->where('transaction_type', Transaction::TYPE_RECEIPT)
            ->delete();

        self::$currentCompanyId = (int) ($payment->company_id
            ?? $sale->company_id
            ?? Auth::user()?->company_id
            ?? session('current_tenant_id')
            ?? 0) ?: null;

        $advanceAccount = self::resolveAccount('Customer Advances', 'Liability', ['customer advance', 'customer deposit', 'unearned revenue'], 'AUTO-LIB-CADV');
        $receivableAccount = self::resolveAccount('Accounts Receivable', 'Asset', ['receivable', 'debtor'], 'AUTO-AST-AR');
        $reference = $payment->reference ?: ($payment->payment_id ?: ('PAY-' . $payment->id));

        self::postDoubleEntry(
            debitAccountId: $advanceAccount->id,
            creditAccountId: $receivableAccount->id,
            amount: $amount,
            date: self::resolveDate($payment->created_at),
            reference: $reference,
            description: 'Customer wallet applied to sale: ' . ($sale->invoice_no ?: ('SALE-' . $sale->id)),
            transactionType: Transaction::TYPE_RECEIPT,
            relatedId: (int) $payment->id,
            relatedType: Payment::class,
            userId: $payment->created_by ?? $sale->user_id ?? auth()->id(),
            branchId: $payment->branch_id ?? $sale->branch_id ?? null,
            branchName: $payment->branch_name ?? $sale->branch_name ?? $sale->branch_label ?? null
        );
    }

    public static function postCustomerWalletRefund(
        Payment $payment,
        \App\Models\Customer $customer
    ): void {
        if (!self::isReady()) {
            return;
        }

        $amount = (float) ($payment->wallet_amount ?? $payment->amount ?? 0);
        if ($amount <= 0) {
            return;
        }

        self::$currentCompanyId = (int) ($payment->company_id
            ?? $customer->company_id
            ?? Auth::user()?->company_id
            ?? session('current_tenant_id')
            ?? 0) ?: null;

        $advanceAccount = self::resolveAccount(
            'Customer Advance Payments / Customer Deposits',
            'Liability',
            ['customer advance', 'customer deposit', 'customer advances', 'customer deposits'],
            'AUTO-LIB-CADV'
        );
        $refundAccount = null;
        $paymentAccountId = (int) ($payment->payment_account_id ?? $payment->account_id ?? 0);
        if ($paymentAccountId > 0) {
            $refundAccount = Account::withoutGlobalScopes()->find($paymentAccountId);
        }
        if (!$refundAccount) {
            $refundAccount = self::resolveCashAccount($payment->method, $payment->branch_id, $payment->branch_name);
        }

        $reference = $payment->reference ?: ($payment->payment_id ?: ('WREF-' . $payment->id));
        self::postDoubleEntry(
            debitAccountId: $advanceAccount->id,
            creditAccountId: $refundAccount->id,
            amount: $amount,
            date: self::resolveDate($payment->created_at),
            reference: $reference,
            description: 'Customer wallet refund: ' . $reference,
            transactionType: Transaction::TYPE_PAYMENT,
            relatedId: (int) $payment->id,
            relatedType: Payment::class,
            userId: $payment->created_by ?? auth()->id(),
            branchId: $payment->branch_id ?? null,
            branchName: $payment->branch_name ?? null
        );
    }

    public static function postExpense(Expense $expense): void
    {
        if (!self::isReady()) {
            return;
        }

        $amount = (float) ($expense->amount ?? 0);
        if ($amount <= 0) {
            return;
        }

        if (!in_array(strtolower((string) ($expense->status ?? '')), ['paid'], true)
            && !in_array(strtolower((string) ($expense->payment_status ?? '')), ['paid', 'completed'], true)) {
            return;
        }

        self::$currentCompanyId = (int) ($expense->company_id
            ?? Auth::user()?->company_id
            ?? session('current_tenant_id')
            ?? 0) ?: null;

        $existing = Transaction::query()
            ->where('related_id', $expense->id)
            ->where('related_type', Expense::class)
            ->where('transaction_type', 'Expense')
            ->exists();
        if ($existing) {
            return;
        }

        $expenseAccount = self::resolveAccount(
            (string) ($expense->category ?: 'General Expense'),
            'Expense',
            ['expense', 'operating', 'cost'],
            'AUTO-EXP-GEN'
        );
        $cashAccount = self::resolveCashAccount(
            $expense->payment_mode,
            $expense->branch_id,
            $expense->branch_name,
            $expense->payment_account_id
        );
        $reference = $expense->reference ?: ($expense->expense_id ?: ('EXP-' . $expense->id));
        $branchId = $expense->branch_id ?? null;
        $branchName = $expense->branch_name ?? null;

        self::postDoubleEntry(
            debitAccountId: $expenseAccount->id,
            creditAccountId: $cashAccount->id,
            amount: $amount,
            date: self::resolveDate($expense->created_at),
            reference: $reference,
            description: 'Expense posted: ' . ($expense->company_name ?: $reference),
            transactionType: 'Expense',
            relatedId: (int) $expense->id,
            relatedType: Expense::class,
            userId: $expense->created_by ?? auth()->id(),
            branchId: $branchId,
            branchName: $branchName,
            companyId: self::$currentCompanyId
        );
    }

    public static function postPurchaseReturn(
        int $relatedId,
        float $amount,
        string $reference,
        ?string $date = null,
        ?int $userId = null,
        string $relatedType = 'purchase_return'
    ): void {
        if (!self::isReady() || $amount <= 0) {
            return;
        }

        $branch = self::resolveRelatedBranchContext($relatedId, $relatedType);
        self::$currentCompanyId = (int) ($branch['company_id'] ?? session('current_tenant_id') ?? Auth::user()?->company_id ?? 0) ?: null;

        Transaction::query()
            ->where('related_id', $relatedId)
            ->where('related_type', $relatedType)
            ->where('transaction_type', Transaction::TYPE_ADJUSTMENT)
            ->delete();

        $payableAccount = self::resolveAccount('Accounts Payable', 'Liability', ['payable', 'creditor'], 'AUTO-LIB-AP');
        $inventoryAccount = self::resolveAccount('Inventory', 'Asset', ['inventory', 'stock'], 'AUTO-AST-INV');

        self::postDoubleEntry(
            debitAccountId: $payableAccount->id,
            creditAccountId: $inventoryAccount->id,
            amount: $amount,
            date: self::resolveDate($date),
            reference: $reference,
            description: 'Purchase return posted: ' . $reference,
            transactionType: Transaction::TYPE_ADJUSTMENT,
            relatedId: $relatedId,
            relatedType: $relatedType,
            userId: $userId,
            branchId: $branch['id'] ?? null,
            branchName: $branch['name'] ?? null,
            companyId: self::$currentCompanyId
        );
    }

    public static function postSalesReturn(
        int $relatedId,
        float $amount,
        string $reference,
        ?string $date = null,
        ?int $userId = null,
        string $relatedType = 'credit_note'
    ): void {
        if (!self::isReady() || $amount <= 0) {
            return;
        }

        $sale = null;
        $companyId = null;
        if ($relatedType === 'credit_note') {
            if (!Schema::hasTable('credit_notes') || !Schema::hasTable('sales')) {
                return;
            }

            $source = DB::table('credit_notes')
                ->where('id', $relatedId)
                ->when(Schema::hasColumn('credit_notes', 'deleted_at'), fn ($query) => $query->whereNull('deleted_at'))
                ->first();
            $sale = $source ? Sale::withoutGlobalScope('company_id')->find($source->sale_id) : null;
            if (!$sale) {
                return;
            }

            $noteCompanyId = (int) ($source->company_id ?? 0);
            $saleCompanyId = (int) ($sale->company_id ?? 0);
            if ($noteCompanyId > 0 && $saleCompanyId > 0 && $noteCompanyId !== $saleCompanyId) {
                return;
            }
            $companyId = $noteCompanyId ?: $saleCompanyId ?: (int) DB::table('users')
                ->where('id', $source->user_id ?? $sale->user_id)
                ->value('company_id');
            if ($companyId <= 0) {
                return;
            }
            self::$currentCompanyId = $companyId;
            $date ??= $source->credit_date ?? null;
            $userId ??= $source->user_id ?? $sale->user_id;
            $branch = !empty($source->branch_id) || !empty($source->branch_name)
                ? ['id' => $source->branch_id ?? null, 'name' => $source->branch_name ?? null]
                : ['id' => $sale->branch_id, 'name' => $sale->branch_name ?? $sale->branch_label];
        } else {
            $branch = self::resolveRelatedBranchContext($relatedId, $relatedType);
        }

        $existing = $companyId && Schema::hasColumn('transactions', 'company_id')
            ? Transaction::withoutGlobalScope('tenant')->where('company_id', $companyId)
            : Transaction::query();
        $existing
            ->where('related_id', $relatedId)
            ->where('related_type', $relatedType)
            ->where('transaction_type', Transaction::TYPE_ADJUSTMENT)
            ->delete();

        $salesRevenueAccount = self::resolveAccount('Sales Revenue', 'Revenue', ['sales', 'income'], 'AUTO-REV-SALES');
        $creditAccount = self::resolveAccount('Accounts Receivable', 'Asset', ['receivable', 'debtor'], 'AUTO-AST-AR');

        if ($sale) {
            $paidStatus = strtolower((string) ($sale->payment_status ?? ''));
            $saleBalance = round((float) ($sale->balance ?? 0), 2);
            if ($paidStatus === 'paid' || $saleBalance <= 0) {
                $creditAccount = self::resolveAccount('Customer Advances', 'Liability', ['customer advance', 'customer deposit', 'unearned revenue'], 'AUTO-LIB-CADV');
            }
        }

        self::postDoubleEntry(
            debitAccountId: $salesRevenueAccount->id,
            creditAccountId: $creditAccount->id,
            amount: $amount,
            date: self::resolveDate($date),
            reference: $reference,
            description: 'Sales return posted: ' . $reference,
            transactionType: Transaction::TYPE_ADJUSTMENT,
            relatedId: $relatedId,
            relatedType: $relatedType,
            userId: $userId,
            branchId: $branch['id'] ?? null,
            branchName: $branch['name'] ?? null,
            companyId: $companyId
        );
    }

    public static function postReturnedStockCost(int $creditNoteId, int $saleId, int $companyId, float $cost, string $date, array $branch): void
    {
        if (!self::isReady() || $companyId <= 0 || $cost <= 0) {
            return;
        }

        $ledger = Transaction::withoutGlobalScopes()->whereNull('transactions.deleted_at')
            ->where('transactions.company_id', $companyId);
        $reference = 'CN-' . $creditNoteId . '-COGS';
        if ((clone $ledger)->where('reference', $reference)->where('related_type', 'credit_note')->exists()) {
            return;
        }

        $postedCost = (clone $ledger)
            ->where('related_type', Sale::class)
            ->where('related_id', $saleId)
            ->where('transaction_type', Transaction::TYPE_SALE)
            ->where('description', 'like', 'Cost of goods sold posted:%');
        $inventoryAccount = (clone $postedCost)->where('credit', '>', 0)->value('account_id');
        $expenseAccount = (clone $postedCost)->where('debit', '>', 0)->value('account_id');
        if (!$inventoryAccount || !$expenseAccount) {
            return;
        }

        $originalCost = (float) (clone $postedCost)->where('account_id', $inventoryAccount)->sum('credit');
        $previouslyReturned = (float) (clone $ledger)->where('account_id', $inventoryAccount)
            ->where('related_type', 'credit_note')->where('reference', 'like', 'CN-%-COGS')
            ->whereIn('related_id', DB::table('credit_notes')->select('id')->where('sale_id', $saleId))
            ->sum('debit');

        self::postDoubleEntry(
            debitAccountId: (int) $inventoryAccount,
            creditAccountId: (int) $expenseAccount,
            amount: round(min($cost, max(0, $originalCost - $previouslyReturned)), 2),
            date: self::resolveDate($date),
            reference: $reference,
            description: 'Cost restored for returned stock: CN-' . $creditNoteId,
            transactionType: Transaction::TYPE_JOURNAL,
            relatedId: $creditNoteId,
            relatedType: 'credit_note',
            userId: Auth::id(),
            branchId: $branch['id'] ?? null,
            branchName: $branch['name'] ?? null,
            companyId: $companyId
        );
    }

    public static function returnedStockCost(iterable $saleLines, float $quantity): float
    {
        $cost = 0.0;
        foreach ($saleLines as $line) {
            $applied = min($quantity, (float) ($line->qty ?? $line->quantity ?? 0));
            $cost += $applied * max(0, (float) ($line->unit_cost ?? 0));
            $quantity -= $applied;
            if ($quantity <= 0) {
                break;
            }
        }

        return round($cost, 2);
    }

    public static function postHotelFolioCharge(
        FolioItem $item,
        GuestFolio $folio,
        ?string $branchId = null,
        ?string $branchName = null
    ): void {
        if (!self::isReady()) {
            return;
        }

        $amount = round((float) ($item->amount ?? 0), 2);
        if ($amount <= 0) {
            return;
        }

        self::$currentCompanyId = (int) ($folio->company_id
            ?? Auth::user()?->company_id
            ?? session('current_tenant_id')
            ?? 0) ?: null;

        Transaction::query()
            ->where('related_id', $item->id)
            ->where('related_type', FolioItem::class)
            ->where('transaction_type', Transaction::TYPE_JOURNAL)
            ->delete();

        $reference = (string) ($folio->folio_number ?: ('FOLIO-' . $folio->id));
        $description = (string) ($item->description ?: 'Hotel folio charge');
        $serviceCode = strtoupper(trim((string) ($item->service_code ?? 'OTHER_SERVICE')));
        $date = self::resolveDate($item->service_date ?? $item->created_at ?? now());
        $userId = $item->posted_by ?? auth()->id();
        [$branchId, $branchName] = self::resolveHotelFolioBranchContext($folio, $branchId, $branchName);

        $receivableAccount = self::resolveAccount('Accounts Receivable', 'Asset', ['receivable', 'debtor'], 'AUTO-AST-AR');

        $revenueAccount = match ($serviceCode) {
            'ROOM_NIGHT' => self::resolveAccount('Room Revenue', 'Revenue', ['room revenue', 'accommodation revenue', 'lodging revenue'], 'AUTO-REV-ROOM'),
            'RESTAURANT', 'ROOM_SERVICE', 'LAUNDRY', 'MINIBAR' => self::resolveAccount('Service Revenue', 'Revenue', ['service revenue', 'other income'], 'AUTO-REV-SERVICE'),
            'POS_CHARGE' => self::resolveAccount('Sales Revenue', 'Revenue', ['sales', 'income'], 'AUTO-REV-SALES'),
            default => self::resolveAccount('Service Revenue', 'Revenue', ['service revenue', 'other income'], 'AUTO-REV-SERVICE'),
        };

        self::postDoubleEntry(
            debitAccountId: $receivableAccount->id,
            creditAccountId: $revenueAccount->id,
            amount: $amount,
            date: $date,
            reference: $reference,
            description: $description,
            transactionType: Transaction::TYPE_JOURNAL,
            relatedId: $item->id,
            relatedType: FolioItem::class,
            userId: $userId,
            branchId: $branchId,
            branchName: $branchName
        );
    }

    public static function postHotelFolioPayment(
        FolioItem $item,
        GuestFolio $folio,
        ?int $depositAccountId = null,
        ?string $branchId = null,
        ?string $branchName = null
    ): void {
        if (!self::isReady()) {
            return;
        }

        $amount = round((float) ($item->amount ?? 0), 2);
        if ($amount <= 0) {
            return;
        }

        self::$currentCompanyId = (int) ($folio->company_id
            ?? Auth::user()?->company_id
            ?? session('current_tenant_id')
            ?? 0) ?: null;

        Transaction::query()
            ->where('related_id', $item->id)
            ->where('related_type', FolioItem::class)
            ->where('transaction_type', Transaction::TYPE_RECEIPT)
            ->delete();

        $reference = (string) ($folio->folio_number ?: ('FOLIO-' . $folio->id));
        $description = (string) ($item->description ?: 'Hotel folio payment');
        $date = self::resolveDate($item->service_date ?? $item->created_at ?? now());
        $userId = $item->posted_by ?? auth()->id();
        [$branchId, $branchName] = self::resolveHotelFolioBranchContext($folio, $branchId, $branchName);

        $receivableAccount = self::resolveAccount('Accounts Receivable', 'Asset', ['receivable', 'debtor'], 'AUTO-AST-AR');
        $cashAccount = $depositAccountId
            ? (Account::withoutGlobalScopes()->find($depositAccountId) ?? self::resolveCashAccount('cash', $branchId, $branchName))
            : self::resolveCashAccount('cash', $branchId, $branchName);

        self::postDoubleEntry(
            debitAccountId: $cashAccount->id,
            creditAccountId: $receivableAccount->id,
            amount: $amount,
            date: $date,
            reference: $reference,
            description: $description,
            transactionType: Transaction::TYPE_RECEIPT,
            relatedId: $item->id,
            relatedType: FolioItem::class,
            userId: $userId,
            branchId: $branchId,
            branchName: $branchName
        );
    }

    private static function isReady(): bool
    {
        return Schema::hasTable('accounts') && Schema::hasTable('transactions');
    }

    private static function resolveDate($date): string
    {
        return Carbon::parse($date ?? now())->toDateString();
    }

    private static function postDoubleEntry(
        int $debitAccountId,
        int $creditAccountId,
        float $amount,
        string $date,
        string $reference,
        string $description,
        string $transactionType,
        int $relatedId,
        string $relatedType,
        ?int $userId = null,
        ?string $branchId = null,
        ?string $branchName = null,
        ?int $companyId = null
    ): void {
        if (!is_finite($amount)) {
            throw new InvalidArgumentException('The journal amount must be finite.');
        }
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return;
        }

        if ($debitAccountId === $creditAccountId) {
            throw new InvalidArgumentException('The debit and credit accounts must be different.');
        }

        $payload = [
            'transaction_date' => $date,
            'reference' => $reference,
            'description' => $description,
            'transaction_type' => $transactionType,
            'related_id' => $relatedId,
            'related_type' => $relatedType,
            'user_id' => $userId,
            'amount' => $amount,
            'balance' => 0,
        ];
        $payload = array_merge($payload, self::resolveTenantPayload('transactions'));
        if (Schema::hasColumn('accounts', 'company_id') && Schema::hasColumn('transactions', 'company_id')) {
            $owners = Account::withoutGlobalScopes()->whereIn('id', [$debitAccountId, $creditAccountId])->pluck('company_id')
                ->filter()->map(fn ($id) => (int) $id)->unique()->values();
            if ($owners->count() > 1 || ($companyId && $owners->isNotEmpty() && $owners->first() !== $companyId)) {
                throw new InvalidArgumentException('The journal accounts must belong to the same business as the posting.');
            }
            $payload['company_id'] = $companyId ?? $owners->first() ?? ($payload['company_id'] ?? null);
            $activeCompanyId = (int) (session('current_tenant_id') ?? Auth::user()?->company_id ?? 0);
            if (Auth::check() && $activeCompanyId > 0 && (int) $payload['company_id'] !== $activeCompanyId) {
                throw new InvalidArgumentException('The journal must be posted from its own business workspace.');
            }
        }
        if ($relatedType !== \App\Models\IntercompanyTransaction::class) {
            [$branchId, $branchName] = self::withPostingBranch($branchId, $branchName, (int) ($payload['company_id'] ?? $companyId));
        }
        [$branchId, $branchName] = self::validatedBranchContext($branchId, $branchName, $transactionType, $relatedType, $reference);

        if ($branchId !== null && Schema::hasColumn('transactions', 'branch_id')) {
            $payload['branch_id'] = $branchId;
        }
        if ($branchName !== null && Schema::hasColumn('transactions', 'branch_name')) {
            $payload['branch_name'] = $branchName;
        }

        DB::transaction(function () use ($payload, $debitAccountId, $creditAccountId, $amount) {
            Transaction::create(self::filterTransactionPayload(array_merge($payload, [
                'account_id' => $debitAccountId,
                'debit' => $amount,
                'credit' => 0,
            ])));

            Transaction::create(self::filterTransactionPayload(array_merge($payload, [
                'account_id' => $creditAccountId,
                'debit' => 0,
                'credit' => $amount,
            ])));
        });
    }

    private static function withPostingBranch(?string $branchId, ?string $branchName, int $companyId): array
    {
        if (blank($branchId) && blank($branchName) && Schema::hasTable('settings')) {
            $branch = app(ActiveBranchResolver::class)->resolvePostingBranch($companyId);
            return [$branch['id'] ?? null, $branch['name'] ?? null];
        }

        return [$branchId, $branchName];
    }

    private static function validatedBranchContext(
        ?string $branchId,
        ?string $branchName,
        string $transactionType,
        string $relatedType,
        string $reference
    ): array {
        if (!Schema::hasColumn('transactions', 'branch_id')) {
            return [$branchId, $branchName];
        }

        if ($relatedType === \App\Models\IntercompanyTransaction::class) {
            return [$branchId, $branchName];
        }

        $resolvedId = trim((string) $branchId);
        $resolvedName = trim((string) $branchName);

        if ($resolvedId === '' && $resolvedName === '') {
            throw new InvalidArgumentException(
                sprintf('Branch context is required for %s posting [%s].', $transactionType, $reference)
            );
        }

        return [
            $resolvedId !== '' ? $resolvedId : null,
            $resolvedName !== '' ? $resolvedName : null,
        ];
    }

    private static function resolveHotelFolioBranchContext(
        GuestFolio $folio,
        ?string $branchId = null,
        ?string $branchName = null
    ): array {
        $resolvedId = trim((string) $branchId);
        $resolvedName = trim((string) $branchName);

        if ($resolvedId !== '' || $resolvedName !== '') {
            return [$resolvedId !== '' ? $resolvedId : null, $resolvedName !== '' ? $resolvedName : null];
        }

        $folio->loadMissing('stay');
        $stay = $folio->stay;
        $resolvedId = trim((string) ($stay?->branch_id ?? ''));
        $resolvedName = trim((string) ($stay?->branch_name ?? ''));

        if ($resolvedId === '' && (int) ($folio->property_id ?? 0) > 0 && Schema::hasTable('hotel_properties')) {
            $property = HotelProperty::withoutGlobalScopes()->find((int) $folio->property_id);
            $resolvedId = trim((string) ($property?->branch_id ?? ''));
            $resolvedName = trim((string) ($property?->name ?? ''));
        }

        if ($resolvedId === '') {
            $resolvedId = trim((string) (session('active_branch_id') ?: Auth::user()?->branch_id ?: ''));
        }

        if ($resolvedName === '') {
            $resolvedName = trim((string) (session('active_branch_name') ?: Auth::user()?->branch_name ?: ''));
        }

        if ($resolvedId === '' && (int) ($folio->company_id ?? 0) > 0) {
            $resolvedId = 'hotel-company-' . (int) $folio->company_id;
        }

        if ($resolvedName === '' && $resolvedId !== '') {
            $resolvedName = 'Hotel Branch ' . $resolvedId;
        }

        return [$resolvedId !== '' ? $resolvedId : null, $resolvedName !== '' ? $resolvedName : null];
    }

    private static function resolveRelatedBranchContext(int $relatedId, string $relatedType): array
    {
        if ($relatedId <= 0) {
            return ['id' => null, 'name' => null];
        }

        if ($relatedType === PurchaseReturn::class && class_exists(PurchaseReturn::class)) {
            $purchaseReturn = PurchaseReturn::query()->with('purchase')->find($relatedId);
            if ($purchaseReturn?->purchase) {
                return [
                    'id' => $purchaseReturn->purchase->branch_id ?? null,
                    'name' => $purchaseReturn->purchase->branch_name ?? $purchaseReturn->purchase->branch_label ?? null,
                    'company_id' => $purchaseReturn->purchase->company_id ?? null,
                ];
            }
        }

        if ($relatedType === 'credit_note' && Schema::hasTable('credit_notes')) {
            $creditNote = DB::table('credit_notes')->where('id', $relatedId)->first();
            if ($creditNote) {
                if (!empty($creditNote->branch_id) || !empty($creditNote->branch_name)) {
                    return [
                        'id' => $creditNote->branch_id ?: null,
                        'name' => $creditNote->branch_name ?: null,
                    ];
                }

                $saleId = (int) ($creditNote->sale_id ?? 0);
                if ($saleId > 0 && class_exists(Sale::class)) {
                    $sale = Sale::query()->find($saleId);
                    if ($sale) {
                        return [
                            'id' => $sale->branch_id ?? null,
                            'name' => $sale->branch_name ?? $sale->branch_label ?? null,
                        ];
                    }
                }
            }
        }

        if (class_exists($relatedType) && is_subclass_of($relatedType, Model::class)) {
            $record = $relatedType::query()->find($relatedId);
            if ($record) {
                return [
                    'id' => $record->branch_id ?? null,
                    'name' => $record->branch_name ?? $record->branch_label ?? null,
                ];
            }
        }

        return ['id' => null, 'name' => null];
    }

    private static function filterTransactionPayload(array $payload): array
    {
        if (self::$transactionColumns === null) {
            self::$transactionColumns = Schema::getColumnListing('transactions');
        }

        return array_filter(
            $payload,
            static fn ($value, $key) => in_array($key, self::$transactionColumns, true),
            ARRAY_FILTER_USE_BOTH
        );
    }

    private static function resolveCashAccount(
        ?string $paymentMethod = null,
        ?string $branchId = null,
        ?string $branchName = null,
        ?int $paymentAccountId = null
    ): Account {
        [$branchId, $branchName] = self::withPostingBranch($branchId, $branchName, (int) self::$currentCompanyId);
        $branchId = trim((string) $branchId);
        $branchName = trim((string) $branchName);
        $method = strtolower(trim((string) $paymentMethod));
        $payload = self::resolveTenantPayload('accounts');

        $accounts = Account::withoutGlobalScope('tenant')->ofType(Account::TYPE_ASSET)
            ->when(self::$currentCompanyId, function ($query, $companyId) use ($payload) {
                $userId = $payload['user_id'] ?? null;
                $query->where(function ($owner) use ($companyId, $userId) {
                    $owner->where('company_id', $companyId);
                    if ($userId) {
                        $owner->orWhere(fn ($legacy) => $legacy->whereNull('company_id')->where('user_id', $userId));
                    }
                });
            })
            ->when(!self::$currentCompanyId, fn ($query) => $query->whereNull('company_id')
                ->where('user_id', $payload['user_id'] ?? null))
            ->when($paymentAccountId, fn ($query, $id) => $query->whereKey($id), fn ($query) => $query->active())
            ->orderBy('id')
            ->get()
            ->filter(fn (Account $account) => $account->matchesAccountingBranch($branchId, $branchName))
            ->sortBy(fn (Account $account) => $account->isCompanyWide() ? 1 : 0);

        if ($paymentAccountId) {
            return $accounts->firstWhere('id', $paymentAccountId)
                ?? throw new InvalidArgumentException('The selected payment account is unavailable for this branch.');
        }

        $namedAccount = $method !== '' ? $accounts->first(
            fn (Account $account) => strtolower(trim($account->name)) === $method
        ) : null;
        if ($namedAccount) {
            return $namedAccount;
        }

        $type = str_contains($method, 'cash') ? 'Cash' : 'Bank';
        $liquid = $accounts->filter(fn (Account $account) => $account->cashOrBankType() !== null);
        $fallback = $liquid->first(fn (Account $account) => $account->cashOrBankType() === $type)
            ?? $liquid->first(fn (Account $account) => $account->cashOrBankType() === 'Cash & Bank');

        if (!$fallback && $type === 'Bank' && !preg_match('/\b(bank|transfer|card|pos|cheque|check)\b/', $method)) {
            $fallback = $liquid->first();
        }

        return $fallback ?? Account::create(self::filterAccountPayload(array_merge($payload, [
            'code' => self::nextCode($type === 'Cash' ? 'AUTO-AST-CASH' : 'AUTO-AST-BANK'),
            'name' => $type === 'Cash' ? 'Cash on Hand' : 'Main Bank Account',
            'type' => Account::TYPE_ASSET,
            'sub_type' => $type,
            'company_id' => self::$currentCompanyId,
            'branch_id' => $branchId ?: null,
            'branch_name' => $branchName ?: null,
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active' => true,
        ])));
    }

    private static function resolveAccount(string $name, string $type, array $keywords, string $autoCodePrefix): Account
    {
        $cid = self::$currentCompanyId;

        $base = Account::withoutGlobalScopes()->where('type', $type);
        if ($cid && Schema::hasColumn('accounts', 'company_id')) {
            $base->where('company_id', $cid);
        }
        if ($name === 'Inventory' && Schema::hasColumn('accounts', 'sub_type')) {
            $base->whereRaw("LOWER(TRIM(COALESCE(sub_type, ''))) NOT IN ('bank', 'bank account', 'cash', 'cash account', 'cash & bank', 'cash and bank', 'cash/bank')");
            $configured = (clone $base)->whereRaw('LOWER(TRIM(sub_type)) = ?', ['inventory'])->orderBy('id')->first();
            if ($configured) {
                return $configured;
            }
        }

        $account = (clone $base)->where('name', $name)->first();
        if ($account) {
            return $account;
        }

        $aliases = self::accountAliases($name, $keywords);
        foreach ($aliases as $alias) {
            $account = (clone $base)
                ->whereRaw('LOWER(name) = ?', [strtolower($alias)])
                ->first();
            if ($account) {
                return $account;
            }
        }

        foreach ($name === 'Inventory' ? [] : $aliases as $alias) {
            $account = (clone $base)
                ->whereRaw('LOWER(name) LIKE ?', ['%' . strtolower($alias) . '%'])
                ->orderByDesc('is_active')
                ->orderBy('id')
                ->first();
            if ($account) {
                return $account;
            }
        }

        $payload = [
            'code' => self::nextCode($autoCodePrefix),
            'name' => $name,
            'type' => $type,
            'sub_type' => self::defaultSubTypeForAccount($name, $type),
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active' => 1,
        ];
        $payload = array_merge($payload, self::resolveTenantPayload('accounts'));
        if ($cid) {
            $payload['company_id'] = $cid;
        }

        return Account::create(self::filterAccountPayload($payload));
    }

    /**
     * Resolve the debit account for a purchase based on its purchase_type.
     * – fixed_asset → use asset_account_id (or auto-create a Fixed Asset account)
     * – anything else → Inventory
     */
    private static function resolveInventoryOrAssetAccount(Purchase $purchase): Account
    {
        $purchaseType  = strtolower(trim((string) ($purchase->purchase_type ?? 'inventory')));
        $assetAcctId   = (int) ($purchase->asset_account_id ?? 0);

        if ($purchaseType === 'fixed_asset') {
            if ($assetAcctId > 0) {
                $account = Account::withoutGlobalScopes()->find($assetAcctId);
                if ($account) {
                    return $account;
                }
            }
            return self::resolveFixedAssetAccount('Fixed Assets', 'AUTO-AST-FA');
        }

        return self::resolveAccount('Inventory', 'Asset', ['inventory', 'stock'], 'AUTO-AST-INV');
    }

    /**
     * Find or auto-create a Fixed Asset (non-current asset) ledger account.
     * Uses sub_type = Account::SUBTYPE_FIXED_ASSET ('Fixed Asset') so it appears
     * in the Balance Sheet's Non-Current Assets section.
     */
    private static function resolveFixedAssetAccount(string $name, string $autoCode): Account
    {
        $cid = self::$currentCompanyId;

        $base = Account::withoutGlobalScopes()->where('type', Account::TYPE_ASSET);
        if ($cid && Schema::hasColumn('accounts', 'company_id')) {
            $base->where('company_id', $cid);
        }

        $fixedSubTypes = [Account::SUBTYPE_FIXED_ASSET, 'Non-Current Asset', 'Intangible Asset'];

        // 1. Exact name match with a fixed-asset sub_type
        $account = (clone $base)
            ->where('name', $name)
            ->whereIn('sub_type', $fixedSubTypes)
            ->first();
        if ($account) {
            return $account;
        }

        // 2. Any fixed-asset sub_type account (use the first one found)
        $account = (clone $base)
            ->whereIn('sub_type', $fixedSubTypes)
            ->whereRaw('LOWER(name) not like ?', ['%bank%'])
            ->whereRaw('LOWER(name) not like ?', ['%cash%'])
            ->whereRaw('LOWER(name) not like ?', ['%wallet%'])
            ->whereRaw('LOWER(name) not like ?', ['%petty%'])
            ->whereRaw('LOWER(name) not like ?', ['%moniepoint%'])
            ->whereRaw('LOWER(name) not like ?', ['%opay%'])
            ->whereRaw('LOWER(name) not like ?', ['%palmpay%'])
            ->whereRaw('LOWER(name) not like ?', ['%kuda%'])
            ->orderBy('id')
            ->first();
        if ($account) {
            return $account;
        }

        // 3. Auto-create with sub_type = Fixed Asset
        $payload = array_merge([
            'code'            => self::nextCode($autoCode),
            'name'            => $name,
            'type'            => Account::TYPE_ASSET,
            'sub_type'        => Account::SUBTYPE_FIXED_ASSET,
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => 1,
        ], self::resolveTenantPayload('accounts'));

        return Account::create(self::filterAccountPayload($payload));
    }

    private static function accountLooksLikeCashOrBank(Account $account): bool
    {
        $name = strtolower(trim((string) ($account->name ?? '')));
        $subType = strtolower(trim((string) ($account->sub_type ?? '')));

        return str_contains($name, 'bank')
            || str_contains($name, 'cash')
            || str_contains($name, 'wallet')
            || str_contains($name, 'petty')
            || str_contains($name, 'moniepoint')
            || str_contains($name, 'opay')
            || str_contains($name, 'palmpay')
            || str_contains($name, 'kuda')
            || str_contains($subType, 'bank')
            || str_contains($subType, 'cash')
            || str_contains($subType, 'wallet');
    }

    private static function nextCode(string $prefix): string
    {
        $id = (int) (DB::table('accounts')->max('id') ?? 0) + 1;
        return $prefix . '-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
    }

    private static function accountAliases(string $name, array $keywords): array
    {
        $normalizedName = strtolower(trim($name));

        $aliases = match ($normalizedName) {
            'accounts payable' => ['accounts payable', 'account payable', 'trade payable', 'creditor', 'creditors'],
            'accounts receivable' => ['accounts receivable', 'account receivable', 'trade receivable', 'debtor', 'debtors'],
            'sales revenue' => ['sales revenue', 'sales income', 'revenue from sales'],
            'inventory' => ['inventory', 'stock', 'stock on hand'],
            'main bank account' => ['main bank account', 'bank account', 'cash at bank'],
            'petty cash' => ['petty cash', 'cash on hand'],
            'input vat' => ['input vat', 'vat receivable', 'recoverable vat', 'tax receivable'],
            'tax payable' => ['tax payable', 'vat payable', 'vat firs', 'firs payable'],
            default => [],
        };

        return collect(array_merge([$normalizedName], $aliases, array_map(
            static fn ($keyword) => strtolower(trim((string) $keyword)),
            $keywords
        )))
            ->filter(fn ($value) => $value !== '')
            ->unique()
            ->values()
            ->all();
    }

    private static function defaultSubTypeForAccount(string $name, string $type): ?string
    {
        $normalizedName = strtolower(trim($name));
        $normalizedType = strtolower(trim($type));

        if ($normalizedType === 'asset') {
            return 'Current Asset';
        }

        if ($normalizedType === 'liability') {
            return match ($normalizedName) {
                'accounts payable' => 'Accounts Payable',
                'tax payable' => 'Tax Payable',
                default => 'Current Liability',
            };
        }

        if ($normalizedType === 'equity') {
            return 'Opening Balance Equity';
        }

        if ($normalizedType === 'revenue') {
            return 'Sales Revenue';
        }

        if ($normalizedType === 'expense') {
            return 'Operating Expense';
        }

        return null;
    }

    private static function resolveTenantPayload(string $table): array
    {
        $payload = [];
        $user = Auth::user();
        $companyId = $user?->company_id ?? session('current_tenant_id');
        $userId = $user?->id;
        $branchId = trim((string) session('active_branch_id', ''));
        $branchName = trim((string) session('active_branch_name', ''));

        if ($branchId === '' && $branchName === '' && $companyId && Schema::hasTable('settings')) {
            $branchKey = 'branches_json_company_' . $companyId;
            $rawBranches = (string) (DB::table('settings')->where('key', $branchKey)->value('value') ?? '');
            $branches = json_decode($rawBranches, true) ?: [];
            $firstBranch = collect($branches)
                ->filter(fn ($branch) => !empty($branch['id']) || !empty($branch['name']))
                ->first();
            if ($firstBranch) {
                $branchId = trim((string) ($firstBranch['id'] ?? ''));
                $branchName = trim((string) ($firstBranch['name'] ?? ''));
            }
        }

        if (Schema::hasColumn($table, 'company_id')) {
            $payload['company_id'] = $companyId ?: null;
        }
        if (Schema::hasColumn($table, 'user_id')) {
            $payload['user_id'] = $userId ?: null;
        }
        if (Schema::hasColumn($table, 'branch_id')) {
            $payload['branch_id'] = $branchId !== '' ? $branchId : null;
        }
        if (Schema::hasColumn($table, 'branch_name')) {
            $payload['branch_name'] = $branchName !== '' ? $branchName : null;
        }

        return $payload;
    }

    private static function filterAccountPayload(array $payload): array
    {
        if (self::$accountColumns === null) {
            self::$accountColumns = Schema::getColumnListing('accounts');
        }

        return array_filter(
            $payload,
            static fn ($value, $key) => in_array($key, self::$accountColumns, true),
            ARRAY_FILTER_USE_BOTH
        );
    }
}
