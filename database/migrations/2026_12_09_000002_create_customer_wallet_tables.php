<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('customer_wallets')) {
            Schema::create('customer_wallets', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->unsignedBigInteger('customer_id');
                $table->string('currency', 10)->default('NGN');
                $table->string('status', 30)->default('active');
                $table->timestamps();

                $table->unique(['company_id', 'customer_id', 'currency'], 'customer_wallet_unique');
                $table->index(['company_id', 'status']);
                $table->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
            });
        }

        if (!Schema::hasTable('customer_wallet_transactions')) {
            Schema::create('customer_wallet_transactions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->unsignedBigInteger('customer_wallet_id');
                $table->unsignedBigInteger('customer_id');
                // SmartProBook branch identifiers are string slugs (for example "hq").
                $table->string('branch_id', 64)->nullable();
                $table->string('branch_name', 191)->nullable();
                $table->string('transaction_reference', 191);
                $table->string('transaction_type', 50);
                $table->decimal('amount', 15, 2);
                $table->enum('direction', ['credit', 'debit']);
                $table->decimal('balance_before', 15, 2)->default(0);
                $table->decimal('balance_after', 15, 2)->default(0);
                $table->string('payment_method', 100)->nullable();
                $table->unsignedBigInteger('payment_account_id')->nullable();
                $table->string('source_type', 191)->nullable();
                $table->unsignedBigInteger('source_id')->nullable();
                $table->unsignedBigInteger('journal_entry_id')->nullable();
                $table->unsignedBigInteger('reversal_of_id')->nullable();
                $table->string('idempotency_key', 191)->nullable();
                $table->text('description')->nullable();
                $table->dateTime('transaction_date');
                $table->string('status', 30)->default('Posted');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'idempotency_key'], 'customer_wallet_idempotency_unique');
                $table->index(['company_id', 'customer_id', 'status', 'transaction_date'], 'customer_wallet_history_index');
                $table->index(['source_type', 'source_id']);
                $table->foreign('customer_wallet_id')->references('id')->on('customer_wallets')->restrictOnDelete();
                $table->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
                $table->foreign('reversal_of_id')->references('id')->on('customer_wallet_transactions')->nullOnDelete();
            });
        }

        if (!Schema::hasTable('customer_wallet_allocations')) {
            Schema::create('customer_wallet_allocations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->unsignedBigInteger('wallet_transaction_id');
                $table->unsignedBigInteger('customer_id');
                $table->unsignedBigInteger('sale_id')->nullable();
                $table->decimal('amount_allocated', 15, 2);
                $table->dateTime('allocation_date');
                $table->string('status', 30)->default('Posted');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'customer_id', 'sale_id'], 'customer_wallet_allocation_index');
                $table->index(['wallet_transaction_id', 'sale_id']);
                $table->foreign('wallet_transaction_id')->references('id')->on('customer_wallet_transactions')->restrictOnDelete();
                $table->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
                $table->foreign('sale_id')->references('id')->on('sales')->nullOnDelete();
            });
        }

        $this->backfillExistingWallets();
    }

    private function backfillExistingWallets(): void
    {
        if (!Schema::hasTable('customers') || !Schema::hasTable('customer_wallets')
            || !Schema::hasTable('customer_wallet_transactions')) {
            return;
        }

        if (!Schema::hasColumn('customers', 'wallet_balance')) {
            return;
        }

        $customerQuery = DB::table('customers')->select([
            'id',
            'company_id',
            'currency',
            'wallet_balance',
        ]);
        foreach ($customerQuery->get() as $customer) {
            $companyId = (int) ($customer->company_id ?: 0) ?: null;
            $currency = trim((string) ($customer->currency ?: 'NGN')) ?: 'NGN';
            $walletId = DB::table('customer_wallets')->where('customer_id', $customer->id)
                ->where('company_id', $companyId)
                ->where('currency', $currency)
                ->value('id');
            if (!$walletId) {
                $walletId = DB::table('customer_wallets')->insertGetId([
                    'company_id' => $companyId,
                    'customer_id' => $customer->id,
                    'currency' => $currency,
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $walletBalance = 0.0;
            $postedPayments = collect();
            if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'source')
                && Schema::hasColumn('payments', 'wallet_amount')) {
                $paymentColumns = [
                    'id', 'source', 'reference', 'amount', 'wallet_amount', 'sale_id', 'method',
                    'branch_id', 'branch_name', 'created_by', 'created_at',
                ];
                if (Schema::hasColumn('payments', 'payment_account_id')) {
                    $paymentColumns[] = 'payment_account_id';
                } elseif (Schema::hasColumn('payments', 'account_id')) {
                    $paymentColumns[] = 'account_id';
                }
                $postedPayments = DB::table('payments')
                    ->where('customer_id', $customer->id)
                    ->where(function ($query) {
                        $query->where(function ($deposit) {
                            $deposit->where('source', 'customer_wallet_deposit')
                                ->whereRaw("LOWER(COALESCE(status, '')) IN ('completed', 'paid', 'posted', 'approved')");
                        })->orWhere(function ($application) {
                            $application->where('source', 'customer_wallet_application')
                                ->whereRaw("LOWER(COALESCE(status, '')) NOT IN ('failed', 'error', 'cancelled', 'canceled', 'rejected', 'refunded', 'void', 'pending approval')");
                        });
                    })
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->get($paymentColumns);
            }

            foreach ($postedPayments as $payment) {
                $amount = round((float) ($payment->wallet_amount ?? $payment->amount ?? 0), 2);
                if ($amount <= 0) {
                    continue;
                }

                $direction = $payment->source === 'customer_wallet_deposit' ? 'credit' : 'debit';
                if ($direction === 'debit' && $amount > $walletBalance + 0.005) {
                    // Preserve the no-negative-balance invariant. Any orphaned legacy debit
                    // remains visible in the source payment data for manual reconciliation.
                    continue;
                }
                $idempotencyKey = 'legacy:' . $payment->source . ':' . $payment->id;
                if (DB::table('customer_wallet_transactions')
                    ->where('customer_id', $customer->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->exists()) {
                    continue;
                }

                $before = $walletBalance;
                $walletBalance = round(
                    $direction === 'credit' ? $before + $amount : $before - $amount,
                    2
                );
                DB::table('customer_wallet_transactions')->insert([
                    'company_id' => $companyId,
                    'customer_wallet_id' => $walletId,
                    'customer_id' => $customer->id,
                    'branch_id' => $payment->branch_id ?? null,
                    'branch_name' => $payment->branch_name ?? null,
                    'transaction_reference' => $payment->reference ?: ('LEGACY-WALLET-' . $payment->id),
                    'transaction_type' => $direction === 'credit' ? 'Advance Deposit' : 'Sales Settlement',
                    'amount' => $amount,
                    'direction' => $direction,
                    'balance_before' => $before,
                    'balance_after' => $walletBalance,
                    'payment_method' => $payment->method ?: 'Customer Wallet',
                    'payment_account_id' => $payment->payment_account_id ?? $payment->account_id ?? null,
                    'source_type' => 'App\\Models\\Payment',
                    'source_id' => $payment->id,
                    'idempotency_key' => $idempotencyKey,
                    'description' => 'Legacy customer wallet payment imported during wallet ledger migration.',
                    'transaction_date' => $payment->created_at ?: now(),
                    'status' => 'Posted',
                    'created_by' => $payment->created_by ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($direction === 'debit' && Schema::hasTable('customer_wallet_allocations')
                    && isset($payment->sale_id)) {
                    DB::table('customer_wallet_allocations')->insert([
                        'company_id' => $companyId,
                        'wallet_transaction_id' => DB::table('customer_wallet_transactions')
                            ->where('idempotency_key', $idempotencyKey)
                            ->value('id'),
                        'customer_id' => $customer->id,
                        'sale_id' => $payment->sale_id,
                        'amount_allocated' => $amount,
                        'allocation_date' => $payment->created_at ?: now(),
                        'status' => 'Posted',
                        'created_by' => $payment->created_by ?? null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            // Do not infer opening balances from the editable legacy mirror.
            // Only explicitly tagged payment records above are imported.
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_wallet_allocations');
        Schema::dropIfExists('customer_wallet_transactions');
        Schema::dropIfExists('customer_wallets');
    }
};
