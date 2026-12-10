<?php

namespace Tests\Feature\Sales;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Account;
use App\Models\FinanceApproval;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CustomerWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use App\Http\Controllers\FinanceApprovalController;
use Tests\TestCase;

class CustomerWalletServiceTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): array
    {
        $company = Company::create(['name' => 'Wallet Service Test', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $customer = Customer::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'customer_name' => 'Wallet Test Customer',
            'currency' => 'NGN',
            'wallet_balance' => 0,
            'balance' => 0,
        ]);
        $this->actingAs($user)->withSession(['current_tenant_id' => $company->id]);

        return [$company, $user, $customer, app(CustomerWalletService::class)];
    }

    public function test_posted_deposit_settlement_refund_and_return_credit_keep_audited_balance(): void
    {
        [$company, $user, $customer, $wallets] = $this->customer();
        $wallets->recordDeposit($customer, 500, 'DEP-1', 'test:dep:1');

        $sale = Sale::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'customer_id' => $customer->id,
            'invoice_no' => 'WALLET-INV-1',
            'subtotal' => 200,
            'total' => 200,
            'paid' => 0,
            'amount_paid' => 0,
            'balance' => 200,
            'payment_status' => 'unpaid',
        ]);

        $wallets->settleSale($customer, $sale, 200, 'test:settle:1');
        $wallets->refund($customer, 100, 'REF-1', 'test:refund:1');
        $wallets->creditSalesReturn($customer, 50, 'CN-1', 1);

        $this->assertSame(250.0, $wallets->balance($customer->fresh()));
        $this->assertDatabaseCount('customer_wallet_allocations', 1);
        $this->assertDatabaseCount('customer_wallet_transactions', 4);
        $this->assertSame(250.0, (float) $customer->fresh()->wallet_balance);
    }

    public function test_wallet_cannot_be_refunded_below_zero_and_return_credit_is_idempotent(): void
    {
        [, , $customer, $wallets] = $this->customer();
        $wallets->recordDeposit($customer, 100, 'DEP-2', 'test:dep:2');
        $wallets->creditSalesReturn($customer, 25, 'CN-2', 2);
        $wallets->creditSalesReturn($customer, 25, 'CN-2', 2);

        try {
            $wallets->refund($customer, 126, 'REF-2', 'test:refund:2');
            $this->fail('An over-refund should be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('cannot exceed', $exception->getMessage());
        }

        $this->assertSame(125.0, $wallets->balance($customer->fresh()));
        $this->assertDatabaseCount('customer_wallet_transactions', 2);
    }

    public function test_wallet_refund_requires_a_different_approver_and_posts_only_after_approval(): void
    {
        [$company, $requester, $customer, $wallets] = $this->customer();
        $wallets->recordDeposit($customer, 400, 'DEP-APPROVAL', 'test:dep:approval');
        $cash = Account::create([
            'company_id' => $company->id, 'user_id' => $requester->id,
            'name' => 'Wallet Refund Cash', 'code' => 'WRCASH', 'type' => Account::TYPE_ASSET,
            'sub_type' => 'Cash', 'is_active' => true,
        ]);
        $sale = Sale::create([
            'company_id' => $company->id, 'user_id' => $requester->id,
            'customer_id' => $customer->id, 'invoice_no' => 'REFUND-TEST-SALE',
            'subtotal' => 400, 'total' => 400, 'paid' => 400, 'amount_paid' => 400,
            'balance' => 0, 'payment_status' => 'paid',
        ]);
        $paymentPayload = [
            'company_id' => $company->id,
            'sale_id' => $sale->id,
            'customer_id' => $customer->id,
            'created_by' => $requester->id,
            'reference' => 'WREF-APPROVAL',
            'amount' => 125,
            'wallet_amount' => 125,
            'method' => 'Cash',
            'source' => 'customer_wallet_refund',
            'status' => 'Pending Approval',
            'note' => 'Approved refund test',
        ];
        if (Schema::hasColumn('payments', 'payment_account_id')) {
            $paymentPayload['payment_account_id'] = $cash->id;
        } elseif (Schema::hasColumn('payments', 'account_id')) {
            $paymentPayload['account_id'] = $cash->id;
        }
        $payment = Payment::create($paymentPayload);
        $approval = FinanceApproval::create([
            'company_id' => $company->id,
            'requested_by' => $requester->id,
            'approval_type' => 'payment',
            'approvable_type' => Payment::class,
            'approvable_id' => $payment->id,
            'reference_no' => 'WREF-APPROVAL',
            'title' => 'Wallet refund approval test',
            'amount' => 125,
            'status' => 'pending',
            'submitted_at' => now(),
            'snapshot' => ['defer_posting' => true, 'wallet_refund' => true],
        ]);

        $this->actingAs($requester)->withSession(['current_tenant_id' => $company->id]);
        try {
            app(FinanceApprovalController::class)->approve(Request::create('/', 'POST'), $approval);
            $this->fail('A requester must not approve their own wallet refund.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approval', $exception->errors());
        }
        $this->assertSame(400.0, $wallets->balance($customer->fresh()));

        $approver = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $this->actingAs($approver)->withSession(['current_tenant_id' => $company->id]);
        app(FinanceApprovalController::class)->approve(Request::create('/', 'POST'), $approval);

        $this->assertSame(275.0, $wallets->balance($customer->fresh()));
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'Completed']);
        $this->assertDatabaseHas('finance_approvals', ['id' => $approval->id, 'status' => 'approved', 'approved_by' => $approver->id]);
        $this->assertDatabaseHas('customer_wallet_transactions', [
            'customer_id' => $customer->id, 'transaction_type' => 'Customer Refund', 'amount' => 125,
        ]);
    }

    public function test_company_reconciliation_compares_wallet_subledger_with_the_liability_control(): void
    {
        [$company, $user, $customer, $wallets] = $this->customer();
        $wallets->recordDeposit($customer, 250, 'DEP-RECON', 'test:dep:recon');
        $liability = Account::create([
            'company_id' => $company->id, 'user_id' => $user->id,
            'name' => 'Customer Advances', 'code' => 'CADV',
            'type' => Account::TYPE_LIABILITY, 'sub_type' => 'Current Liability', 'is_active' => true,
        ]);
        Transaction::create([
            'company_id' => $company->id, 'branch_id' => 'hq', 'branch_name' => 'Headquarters',
            'account_id' => $liability->id, 'transaction_date' => now()->toDateString(),
            'reference' => 'DEP-RECON', 'description' => 'Customer advance deposit',
            'debit' => 0, 'credit' => 250, 'balance' => 250,
            'transaction_type' => Transaction::TYPE_RECEIPT, 'related_type' => Payment::class,
            'related_id' => 999, 'user_id' => $user->id,
        ]);

        $this->get(route('customers.wallet.reconciliation'))
            ->assertOk()
            ->assertSee('The wallet subledger and customer advance liability control account agree.');
    }
}
