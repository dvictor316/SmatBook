<?php

namespace App\Console\Commands;

use App\Models\GoodsReceivedNote;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\Transaction;
use App\Models\Vendor;
use App\Models\VendorLedgerTransaction;
use App\Support\LedgerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RepairReceivingPosting extends Command
{
    protected $signature = 'ledger:repair-receiving
        {company : ID of the business}
        {source : grn, supplier, or vendor}
        {id : ID of the receipt, supplier, or vendor}
        {--apply : Post the reviewed entry}';

    protected $description = 'Preview or post a missing receiving or supplier opening journal for one reviewed source.';

    public function handle(): int
    {
        $companyId = (int) $this->argument('company');
        $id = (int) $this->argument('id');
        $model = match ($this->argument('source')) {
            'grn' => GoodsReceivedNote::class,
            'supplier' => Supplier::class,
            'vendor' => Vendor::class,
            default => null,
        };
        if ($companyId <= 0 || $id <= 0 || !$model) {
            $this->error('Enter a valid company ID, source type, and record ID.');

            return self::FAILURE;
        }

        try {
            return DB::transaction(function () use ($model, $companyId, $id) {
                $source = $model::withoutGlobalScope('tenant')->where('company_id', $companyId)->lockForUpdate()->find($id);
                if (!$source) {
                    throw ValidationException::withMessages(['source' => 'No active record was found in that business.']);
                }

                $ledger = Transaction::withoutGlobalScopes()->where('company_id', $companyId)->whereNull('deleted_at');
                if ((clone $ledger)->where('related_type', $model)->where('related_id', $id)->exists()) {
                    throw ValidationException::withMessages(['source' => 'This record already has general ledger activity. Review its existing postings.']);
                }

                if ($source instanceof GoodsReceivedNote) {
                    if (!in_array($source->status, ['received', 'accepted', 'partially_received', 'posted', 'complete', 'completed', 'partial'], true)
                        || ($source->purchase_order_id && (clone $ledger)->where('related_type', Purchase::class)
                            ->where('related_id', $source->purchase_order_id)->exists())) {
                        throw ValidationException::withMessages(['source' => 'Review the receipt status and linked purchase postings first.']);
                    }
                    $amount = $source->receivedValue();
                    $date = $source->received_date;
                    $branchId = $source->stock_branch_id ?: $source->branch_id;
                    if (!$branchId && $source->purchase_order_id) {
                        $branchId = Purchase::withoutGlobalScopes()->where('company_id', $companyId)
                            ->whereKey($source->purchase_order_id)->value('branch_id');
                    }
                    if (!$branchId) {
                        throw ValidationException::withMessages(['source' => 'The original receiving branch is missing. Verify it in Ledger Review.']);
                    }
                } elseif ($source instanceof Supplier) {
                    if (SupplierPayment::withoutGlobalScopes()->where('company_id', $companyId)->where('supplier_id', $id)->whereNull('purchase_id')->exists()) {
                        throw ValidationException::withMessages(['source' => 'Opening-balance payments exist. Reconcile the original amount and payments together.']);
                    }
                    $amount = (float) $source->opening_balance;
                    $date = $source->opening_balance_date ?: $source->created_at;
                    $branchId = $source->branch_id;
                } else {
                    $vendorLedger = VendorLedgerTransaction::withoutGlobalScopes()->where('company_id', $companyId)->where('vendor_id', $id);
                    $opening = (clone $vendorLedger)->where('reference', 'SYS-INIT')->first();
                    if (!$opening || $vendorLedger->count() !== 1) {
                        throw ValidationException::withMessages(['source' => 'Other vendor ledger entries exist. Reconcile them with the opening first.']);
                    }
                    $amount = (float) $opening->amount;
                    $date = $opening->created_at;
                    $branchId = $source->branch_id;
                }

                if ($amount == 0 || !$date) {
                    throw ValidationException::withMessages(['source' => 'This source has no dated, nonzero amount to post.']);
                }

                $this->table(['Business', 'Source', 'ID', 'Branch', 'Posting date', 'Amount'], [
                    [$companyId, class_basename($source), $id, $branchId ?: $source->branch_name, \Carbon\Carbon::parse($date)->toDateString(), number_format($amount, 2)],
                ]);
                if (!$this->option('apply')) {
                    $this->info('Preview only. Verify the source and any separate bills, credits, or payments before applying.');

                    return self::SUCCESS;
                }

                if ($source instanceof GoodsReceivedNote) {
                    LedgerService::postGoodsReceipt($source, (string) $branchId, null);
                } else {
                    LedgerService::postPayableOpening($source, $amount, $date);
                }
                if (!(clone $ledger)->where('related_type', $model)->where('related_id', $id)->exists()) {
                    throw ValidationException::withMessages(['source' => 'The journal could not be posted. Check the accounting tables and branch setup.']);
                }
                $this->info('Missing journal posted.');

                return self::SUCCESS;
            }, 3);
        } catch (ValidationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
