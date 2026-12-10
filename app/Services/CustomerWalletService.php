<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\CustomerWalletAllocation;
use App\Models\CustomerWalletTransaction;
use App\Models\Payment;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CustomerWalletService
{
    public function balance(Customer $customer): float
    {
        $companyId = (int) ($customer->company_id ?: 0);
        $wallet = CustomerWallet::withoutGlobalScopes()
            ->where('customer_id', $customer->id)
            ->when($companyId > 0, fn ($query) => $query->where('company_id', $companyId))
            ->first();

        if (!$wallet) {
            return 0.0;
        }

        return $wallet->balance();
    }

    public function ensureWallet(Customer $customer): CustomerWallet
    {
        $companyId = (int) ($customer->company_id ?: session('current_tenant_id') ?: auth()->user()?->company_id ?: 0) ?: null;

        return CustomerWallet::withoutGlobalScopes()->firstOrCreate([
            'company_id' => $companyId,
            'customer_id' => $customer->id,
            'currency' => $customer->currency ?: 'NGN',
        ], [
            'status' => 'active',
        ]);
    }

    public function recordDeposit(
        Customer $customer,
        float $amount,
        string $transactionReference,
        string $idempotencyKey,
        array $context = []
    ): CustomerWalletTransaction {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new RuntimeException('The wallet deposit amount must be greater than zero.');
        }

        return DB::transaction(function () use ($customer, $amount, $transactionReference, $idempotencyKey, $context) {
            $customer = Customer::withoutGlobalScopes()->lockForUpdate()->findOrFail($customer->id);
            $wallet = $this->ensureWallet($customer);
            $wallet = CustomerWallet::withoutGlobalScopes()->lockForUpdate()->findOrFail($wallet->id);

            $existing = CustomerWalletTransaction::withoutGlobalScopes()
                ->where('customer_id', $customer->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing) {
                return $existing;
            }

            $before = $wallet->balance();
            $after = round($before + $amount, 2);

            $transaction = CustomerWalletTransaction::create([
                'company_id' => $wallet->company_id,
                'customer_wallet_id' => $wallet->id,
                'customer_id' => $customer->id,
                'branch_id' => $context['branch_id'] ?? null,
                'branch_name' => $context['branch_name'] ?? null,
                'transaction_reference' => $transactionReference,
                'transaction_type' => 'Advance Deposit',
                'amount' => $amount,
                'direction' => 'credit',
                'balance_before' => $before,
                'balance_after' => $after,
                'payment_method' => $context['payment_method'] ?? null,
                'payment_account_id' => $context['payment_account_id'] ?? null,
                'source_type' => $context['source_type'] ?? (Payment::class),
                'source_id' => $context['source_id'] ?? null,
                'journal_entry_id' => $context['journal_entry_id'] ?? null,
                'idempotency_key' => $idempotencyKey,
                'description' => $context['description'] ?? 'Customer advance deposit received.',
                'transaction_date' => $context['transaction_date'] ?? now(),
                'status' => 'Posted',
                'created_by' => $context['created_by'] ?? auth()->id(),
                'approved_by' => $context['approved_by'] ?? null,
            ]);

            if (\Illuminate\Support\Facades\Schema::hasColumn('customers', 'wallet_balance')) {
                $customer->forceFill(['wallet_balance' => $after])->saveQuietly();
            }

            return $transaction;
        });
    }

    public function settleSale(
        Customer $customer,
        Sale $sale,
        float $amount,
        string $idempotencyKey,
        array $context = []
    ): CustomerWalletTransaction {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new RuntimeException('The wallet settlement amount must be greater than zero.');
        }

        return DB::transaction(function () use ($customer, $sale, $amount, $idempotencyKey, $context) {
            $customer = Customer::withoutGlobalScopes()->lockForUpdate()->findOrFail($customer->id);
            $wallet = $this->ensureWallet($customer);
            $wallet = CustomerWallet::withoutGlobalScopes()->lockForUpdate()->findOrFail($wallet->id);

            $existing = CustomerWalletTransaction::withoutGlobalScopes()
                ->where('customer_id', $customer->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing) {
                return $existing;
            }

            $before = $wallet->balance();
            if ($amount > $before + 0.005) {
                throw new RuntimeException('Insufficient customer wallet balance.');
            }

            $after = round($before - $amount, 2);
            $transaction = CustomerWalletTransaction::create([
                'company_id' => $wallet->company_id,
                'customer_wallet_id' => $wallet->id,
                'customer_id' => $customer->id,
                'branch_id' => $context['branch_id'] ?? $sale->branch_id,
                'branch_name' => $context['branch_name'] ?? $sale->branch_name,
                'transaction_reference' => $context['transaction_reference'] ?? ('WALLET-' . ($sale->receipt_no ?: $sale->id)),
                'transaction_type' => 'Sales Settlement',
                'amount' => $amount,
                'direction' => 'debit',
                'balance_before' => $before,
                'balance_after' => $after,
                'payment_method' => 'Customer Wallet',
                'payment_account_id' => null,
                'source_type' => $context['source_type'] ?? Sale::class,
                'source_id' => $sale->id,
                'journal_entry_id' => $context['journal_entry_id'] ?? null,
                'idempotency_key' => $idempotencyKey,
                'description' => $context['description'] ?? 'Customer wallet applied to sale.',
                'transaction_date' => $context['transaction_date'] ?? now(),
                'status' => 'Posted',
                'created_by' => $context['created_by'] ?? auth()->id(),
                'approved_by' => $context['approved_by'] ?? null,
            ]);

            CustomerWalletAllocation::create([
                'company_id' => $wallet->company_id,
                'wallet_transaction_id' => $transaction->id,
                'customer_id' => $customer->id,
                'sale_id' => $sale->id,
                'amount_allocated' => $amount,
                'allocation_date' => $context['transaction_date'] ?? now(),
                'status' => 'Posted',
                'created_by' => $context['created_by'] ?? auth()->id(),
            ]);

            if (\Illuminate\Support\Facades\Schema::hasColumn('customers', 'wallet_balance')) {
                $customer->forceFill(['wallet_balance' => $after])->saveQuietly();
            }

            return $transaction;
        });
    }

    public function refund(
        Customer $customer,
        float $amount,
        string $transactionReference,
        string $idempotencyKey,
        array $context = []
    ): CustomerWalletTransaction {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new RuntimeException('The wallet refund amount must be greater than zero.');
        }

        return DB::transaction(function () use ($customer, $amount, $transactionReference, $idempotencyKey, $context) {
            $customer = Customer::withoutGlobalScopes()->lockForUpdate()->findOrFail($customer->id);
            $wallet = $this->ensureWallet($customer);
            $wallet = CustomerWallet::withoutGlobalScopes()->lockForUpdate()->findOrFail($wallet->id);

            $existing = CustomerWalletTransaction::withoutGlobalScopes()
                ->where('customer_id', $customer->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing) {
                return $existing;
            }

            $before = $wallet->balance();
            if ($amount > $before + 0.005) {
                throw new RuntimeException('The refund amount cannot exceed the available wallet balance.');
            }

            $after = round($before - $amount, 2);
            $transaction = CustomerWalletTransaction::create([
                'company_id' => $wallet->company_id,
                'customer_wallet_id' => $wallet->id,
                'customer_id' => $customer->id,
                'branch_id' => $context['branch_id'] ?? null,
                'branch_name' => $context['branch_name'] ?? null,
                'transaction_reference' => $transactionReference,
                'transaction_type' => 'Customer Refund',
                'amount' => $amount,
                'direction' => 'debit',
                'balance_before' => $before,
                'balance_after' => $after,
                'payment_method' => $context['payment_method'] ?? null,
                'payment_account_id' => $context['payment_account_id'] ?? null,
                'source_type' => $context['source_type'] ?? null,
                'source_id' => $context['source_id'] ?? null,
                'journal_entry_id' => $context['journal_entry_id'] ?? null,
                'idempotency_key' => $idempotencyKey,
                'description' => $context['description'] ?? 'Customer wallet refund.',
                'transaction_date' => $context['transaction_date'] ?? now(),
                'status' => 'Posted',
                'created_by' => $context['created_by'] ?? auth()->id(),
                'approved_by' => $context['approved_by'] ?? null,
            ]);

            if (\Illuminate\Support\Facades\Schema::hasColumn('customers', 'wallet_balance')) {
                $customer->forceFill(['wallet_balance' => $after])->saveQuietly();
            }

            return $transaction;
        });
    }

    public function creditSalesReturn(Customer $customer, float $amount, string $reference, int $creditNoteId, array $context = []): CustomerWalletTransaction
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            throw new RuntimeException('The sales return wallet credit must be greater than zero.');
        }

        return DB::transaction(function () use ($customer, $amount, $reference, $creditNoteId, $context) {
            $customer = Customer::withoutGlobalScopes()->lockForUpdate()->findOrFail($customer->id);
            $wallet = $this->ensureWallet($customer);
            $wallet = CustomerWallet::withoutGlobalScopes()->lockForUpdate()->findOrFail($wallet->id);
            $key = 'return:credit-note:' . $creditNoteId;
            $existing = CustomerWalletTransaction::withoutGlobalScopes()
                ->where('company_id', $wallet->company_id)->where('idempotency_key', $key)->first();
            if ($existing) {
                return $existing;
            }

            $before = $wallet->balance();
            $after = round($before + $amount, 2);
            $transaction = CustomerWalletTransaction::create([
                'company_id' => $wallet->company_id,
                'customer_wallet_id' => $wallet->id,
                'customer_id' => $customer->id,
                'branch_id' => $context['branch_id'] ?? null,
                'branch_name' => $context['branch_name'] ?? null,
                'transaction_reference' => $reference,
                'transaction_type' => 'Sales Return Credit',
                'amount' => $amount,
                'direction' => 'credit',
                'balance_before' => $before,
                'balance_after' => $after,
                'source_type' => 'credit_note',
                'source_id' => $creditNoteId,
                'idempotency_key' => $key,
                'description' => $context['description'] ?? 'Approved sales return credited to customer wallet.',
                'transaction_date' => $context['transaction_date'] ?? now(),
                'status' => 'Posted',
                'created_by' => $context['created_by'] ?? auth()->id(),
            ]);

            if (\Illuminate\Support\Facades\Schema::hasColumn('customers', 'wallet_balance')) {
                $customer->forceFill(['wallet_balance' => $after])->saveQuietly();
            }

            return $transaction;
        });
    }

    public function reconcile(Customer $customer): array
    {
        $wallet = CustomerWallet::withoutGlobalScopes()
            ->where('customer_id', $customer->id)
            ->where('company_id', $customer->company_id)
            ->first();
        $subledger = $wallet ? $wallet->balance() : 0.0;
        $mirror = round(max(0, (float) ($customer->wallet_balance ?? 0)), 2);

        return [
            'customer_id' => $customer->id,
            'subledger_balance' => $subledger,
            'mirror_balance' => $mirror,
            'difference' => round($mirror - $subledger, 2),
        ];
    }
}
