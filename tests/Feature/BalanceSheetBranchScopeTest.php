<?php

namespace Tests\Feature;

use App\Http\Controllers\BalanceSheetController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TrialBalanceController;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;
use ReflectionMethod;
use Tests\TestCase;

class BalanceSheetBranchScopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->setUpSchema();
    }

    public function test_branch_scope_keeps_legacy_opening_balance_journal_balanced_without_leaking_other_unassigned_rows(): void
    {
        $user = User::query()->create([
            'name' => 'Balance User',
            'email' => 'balance@example.com',
            'password' => bcrypt('password'),
            'company_id' => 1,
        ]);

        $this->actingAs($user);
        session([
            'current_tenant_id' => 1,
            'active_branch_id' => 'branch-main',
            'active_branch_name' => 'Main Branch',
            'active_branch_scope' => 'branch',
        ]);

        DB::table('accounts')->insert([
            [
                'id' => 63,
                'name' => 'Moniepoint MFB',
                'code' => 'BANK-63',
                'type' => 'Asset',
                'sub_type' => 'Current Asset',
                'company_id' => 1,
                'branch_id' => 'branch-main',
                'branch_name' => 'Main Branch',
            ],
            [
                'id' => 99,
                'name' => 'Opening Balance Equity',
                'code' => 'OBE-001',
                'type' => 'Equity',
                'sub_type' => 'Opening Balance Equity',
                'company_id' => 1,
                'branch_id' => null,
                'branch_name' => null,
            ],
            [
                'id' => 70,
                'name' => 'Legacy Unassigned Bank',
                'code' => 'BANK-70',
                'type' => 'Asset',
                'sub_type' => 'Current Asset',
                'company_id' => 1,
                'branch_id' => null,
                'branch_name' => null,
            ],
        ]);

        DB::table('transactions')->insert([
            [
                'id' => 1,
                'account_id' => 63,
                'company_id' => 1,
                'user_id' => $user->id,
                'branch_id' => 'branch-main',
                'branch_name' => 'Main Branch',
                'transaction_date' => '2026-05-10',
                'reference' => 'OB-ACCT-63',
                'description' => 'Opening balance: Moniepoint MFB',
                'debit' => 5000000.00,
                'credit' => 0.00,
                'balance' => 0.00,
                'transaction_type' => Transaction::TYPE_OPENING_BALANCE,
                'related_id' => 63,
                'related_type' => Account::class,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'account_id' => 99,
                'company_id' => 1,
                'user_id' => $user->id,
                'branch_id' => null,
                'branch_name' => null,
                'transaction_date' => '2026-05-10',
                'reference' => 'OB-ACCT-63',
                'description' => 'Opening balance: Moniepoint MFB',
                'debit' => 0.00,
                'credit' => 5000000.00,
                'balance' => 0.00,
                'transaction_type' => Transaction::TYPE_OPENING_BALANCE,
                'related_id' => 63,
                'related_type' => Account::class,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 3,
                'account_id' => 70,
                'company_id' => 1,
                'user_id' => $user->id,
                'branch_id' => null,
                'branch_name' => null,
                'transaction_date' => '2026-05-10',
                'reference' => 'OB-ACCT-70',
                'description' => 'Opening balance: Legacy Unassigned Bank',
                'debit' => 250.00,
                'credit' => 0.00,
                'balance' => 0.00,
                'transaction_type' => Transaction::TYPE_OPENING_BALANCE,
                'related_id' => 70,
                'related_type' => Account::class,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 4,
                'account_id' => 99,
                'company_id' => 1,
                'user_id' => $user->id,
                'branch_id' => null,
                'branch_name' => null,
                'transaction_date' => '2026-05-10',
                'reference' => 'OB-ACCT-70',
                'description' => 'Opening balance: Legacy Unassigned Bank',
                'debit' => 0.00,
                'credit' => 250.00,
                'balance' => 0.00,
                'transaction_type' => Transaction::TYPE_OPENING_BALANCE,
                'related_id' => 70,
                'related_type' => Account::class,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $controller = app(BalanceSheetController::class);
        $request = Request::create('/balance-sheet', 'GET', ['date' => '2026-05-10']);
        $request->setUserResolver(fn () => $user);

        $query = Transaction::withoutGlobalScopes()
            ->select('id', 'debit', 'credit')
            ->whereNull('deleted_at')
            ->where('transaction_date', '<=', '2026-05-10');

        $this->invokePrivate($controller, 'applyTransactionScope', [$query, $request]);
        $this->invokePrivate($controller, 'applyLegacyOpeningBalanceBranchScope', [$query, [
            'id' => 'branch-main',
            'name' => 'Main Branch',
            'scope' => 'branch',
        ], 'transactions']);

        $rows = $query->orderBy('id')->get();

        $this->assertSame([1, 2], $rows->pluck('id')->all());
        $this->assertSame(5000000.0, round((float) $rows->sum('debit'), 2));
        $this->assertSame(5000000.0, round((float) $rows->sum('credit'), 2));
        $this->assertEmpty($this->invokePrivate($controller, 'imbalancedStatementEntries', [$query->reorder()->select([])]));
    }

    public function test_all_branch_scope_includes_assigned_and_legacy_unassigned_rows(): void
    {
        $user = User::query()->create([
            'name' => 'All Branch User',
            'email' => 'all-branch@example.com',
            'password' => bcrypt('password'),
            'company_id' => 1,
        ]);

        $this->actingAs($user);
        session([
            'current_tenant_id' => 1,
            'active_branch_id' => 'branch-main',
            'active_branch_name' => 'Main Branch',
            'active_branch_scope' => 'branch',
        ]);

        DB::table('accounts')->insert([
            [
                'id' => 1,
                'name' => 'Main Branch Cash',
                'code' => 'CASH-1',
                'type' => 'Asset',
                'sub_type' => 'Current Asset',
                'company_id' => 1,
                'branch_id' => 'branch-main',
                'branch_name' => 'Main Branch',
            ],
            [
                'id' => 2,
                'name' => 'Legacy Shared Cash',
                'code' => 'CASH-2',
                'type' => 'Asset',
                'sub_type' => 'Current Asset',
                'company_id' => 1,
                'branch_id' => null,
                'branch_name' => null,
            ],
        ]);

        DB::table('transactions')->insert([
            [
                'id' => 10,
                'account_id' => 1,
                'company_id' => 1,
                'user_id' => $user->id,
                'branch_id' => 'branch-main',
                'branch_name' => 'Main Branch',
                'transaction_date' => '2026-05-10',
                'reference' => 'MAIN-1',
                'description' => 'Assigned branch row',
                'debit' => 100.00,
                'credit' => 0.00,
                'balance' => 0.00,
                'transaction_type' => Transaction::TYPE_JOURNAL,
                'related_id' => 1,
                'related_type' => Account::class,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 11,
                'account_id' => 2,
                'company_id' => 1,
                'user_id' => $user->id,
                'branch_id' => null,
                'branch_name' => null,
                'transaction_date' => '2026-05-10',
                'reference' => 'LEGACY-1',
                'description' => 'Unassigned legacy row',
                'debit' => 200.00,
                'credit' => 0.00,
                'balance' => 0.00,
                'transaction_type' => Transaction::TYPE_JOURNAL,
                'related_id' => 2,
                'related_type' => Account::class,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $controller = app(BalanceSheetController::class);
        $request = Request::create('/balance-sheet', 'GET', ['branch_id' => 'all', 'date' => '2026-05-10']);
        $request->setUserResolver(fn () => $user);

        $activeBranch = $this->invokePrivate($controller, 'resolveActiveBranch', [$request]);

        $this->assertSame('all', $activeBranch['scope']);
        $this->assertNull($activeBranch['id']);
        $this->assertNull($activeBranch['name']);
        $this->assertSame('all', session('active_branch_scope'));

        $query = Transaction::withoutGlobalScopes()
            ->select('id')
            ->whereNull('deleted_at')
            ->where('transaction_date', '<=', '2026-05-10');

        $this->invokePrivate($controller, 'applyTransactionScope', [$query, $request]);

        $this->assertSame([10, 11], $query->orderBy('id')->pluck('id')->all());
    }

    public function test_balance_sheet_lists_unposted_bank_opening_separately_from_assets(): void
    {
        $user = User::query()->create([
            'name' => 'Bank Opening User',
            'email' => 'bank-opening@example.com',
            'password' => bcrypt('password'),
            'company_id' => 1,
        ]);

        $this->actingAs($user);
        session([
            'current_tenant_id' => 1,
            'active_branch_id' => 'branch-main',
            'active_branch_name' => 'Main Branch',
            'active_branch_scope' => 'branch',
        ]);

        DB::table('accounts')->insert([
            'id' => 501,
            'name' => 'Access Bank',
            'code' => 'BANK-501',
            'type' => 'Asset',
            'sub_type' => 'Current Asset',
            'company_id' => 1,
            'branch_id' => 'branch-main',
            'branch_name' => 'Main Branch',
            'opening_balance' => 125000.00,
            'current_balance' => 125000.00,
            'created_at' => '2026-05-01 00:00:00',
            'updated_at' => '2026-05-01 00:00:00',
        ]);

        $controller = app(BalanceSheetController::class);
        $request = Request::create('/balance-sheet', 'GET', ['date' => '2026-05-10']);
        $request->setUserResolver(fn () => $user);

        $view = $controller->index($request);
        $currentAssets = $view->getData()['currentAssets'];

        $bankLine = $currentAssets->firstWhere('id', 501);

        $this->assertNull($bankLine);
        $this->assertSame(0.0, $view->getData()['totalAssets']);
        $this->assertSame(125000.0, $view->getData()['unpostedOpeningAccounts']->sole()['amount']);
    }

    public function test_profit_loss_does_not_expense_inventory_before_it_is_sold(): void
    {
        $user = User::query()->create([
            'name' => 'Profit User',
            'email' => 'profit@example.com',
            'password' => bcrypt('password'),
            'company_id' => 1,
        ]);

        $this->actingAs($user);
        session([
            'current_tenant_id' => 1,
            'active_branch_scope' => 'branch',
        ]);

        DB::table('purchases')->insert([
            'id' => 801,
            'purchase_no' => 'PUR-ZERO',
            'total_amount' => 0,
            'status' => 'received',
            'company_id' => 1,
            'purchase_date' => '2026-05-10',
            'purchase_type' => 'inventory',
            'created_at' => '2026-05-10 00:00:00',
            'updated_at' => '2026-05-10 00:00:00',
        ]);

        DB::table('purchase_items')->insert([
            'purchase_id' => 801,
            'qty' => 4,
            'unit_price' => 2500,
            'line_total' => 10000,
            'created_at' => '2026-05-10 00:00:00',
            'updated_at' => '2026-05-10 00:00:00',
        ]);

        $controller = app(ReportController::class);
        $request = Request::create('/reports/profit-loss-list', 'GET', [
            'start_date' => '2026-05-01',
            'end_date' => '2026-05-31',
        ]);
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession($this->app['session.store']);
        app()->instance('request', $request);

        $view = $controller->profit_loss_list($request);
        $totals = $view->getData()['totals'];

        $this->assertSame(0.0, round((float) $totals->total_purchase_expense, 2));
    }

    public function test_new_workspace_ignores_unowned_openings_and_live_customer_debt(): void
    {
        $user = $this->statementUser();
        DB::table('accounts')->insert([
            'name' => 'Unowned cash', 'code' => 'LEGACY-CASH', 'type' => 'Asset',
            'opening_balance' => 34400, 'current_balance' => 34400,
        ]);
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->decimal('balance', 15, 2);
            $table->date('opening_balance_date')->nullable();
        });
        DB::table('customers')->insert(['company_id' => 1, 'balance' => 34400]);

        $balance = app(BalanceSheetController::class)->index($this->statementRequest($user))->getData();
        $trial = app(TrialBalanceController::class)->index($this->statementRequest($user))->getData();

        $this->assertSame(0.0, $balance['totalAssets']);
        $this->assertSame(0.0, $balance['totalEquity']);
        $this->assertSame(0.0, $balance['totalLiabilities']);
        $this->assertCount(0, $trial['accounts']);
    }

    public function test_statements_keep_real_imbalances_visible_instead_of_adding_operational_revenue(): void
    {
        $user = $this->statementUser();
        DB::table('accounts')->insert([
            'id' => 50, 'code' => 'VAT-INPUT', 'name' => 'VAT Receivable',
            'type' => 'Asset', 'company_id' => 1,
        ]);
        DB::table('transactions')->insert([
            'account_id' => 50, 'company_id' => 1, 'user_id' => $user->id,
            'transaction_date' => '2026-05-10 14:00:00', 'debit' => 34400,
            'transaction_type' => Transaction::TYPE_JOURNAL, 'reference' => 'UNBALANCED-1',
        ]);
        DB::table('sales')->insert([
            'total_amount' => 34400, 'amount_paid' => 34400, 'order_date' => '2026-05-10',
            'order_status' => 'completed', 'company_id' => 1,
        ]);

        $request = $this->statementRequest($user);
        $balance = app(BalanceSheetController::class)->index($request)->getData();
        $trial = app(TrialBalanceController::class)->index($request)->getData();

        $this->assertSame(34400.0, $balance['totalAssets']);
        $this->assertSame(0.0, $balance['totalLiabilities']);
        $this->assertSame(0.0, $balance['netIncome']);
        $this->assertSame(0.0, $balance['totalEquity']);
        $this->assertFalse($balance['isBalanced']);
        $this->assertSame(34400.0, $balance['statementDifference']);
        $this->assertSame(34400.0, $balance['reconciliationReserveDiagnostic']);
        $this->assertCount(1, $trial['accounts']);
        $this->assertSame(34400.0, $trial['totalDebits']);
        $this->assertSame(0.0, $trial['totalCredits']);
        $this->assertSame(34400.0, $trial['ledgerDifference']);

        Excel::fake();
        app(BalanceSheetController::class)->export($request);
        Excel::assertDownloaded('balance_sheet_2026-05-10.xlsx', fn ($export) => collect($export->array())
            ->contains(fn (array $row) => $row === ['Statement Difference', '', 34400.0]));
        app(TrialBalanceController::class)->export($request);
        Excel::assertDownloaded('trial_balance_2026-05-10.xlsx', fn ($export) => $export->collection()->all()
            === [['VAT-INPUT', 'VAT Receivable', 'Asset', 34400.0, 0.0], ['', 'Totals', '', 34400.0, 0.0]]);
    }

    public function test_archived_bank_clearing_account_keeps_its_posted_debit_in_both_statements(): void
    {
        $user = $this->statementUser();
        DB::table('accounts')->insert([
            ['id' => 61, 'code' => 'BANK', 'name' => 'Moniepoint Bank', 'type' => 'Asset', 'company_id' => 1, 'deleted_at' => null],
            ['id' => 62, 'code' => 'EQT-BBC', 'name' => 'Bank Balance Clearing', 'type' => 'Equity', 'company_id' => 1, 'deleted_at' => '2026-05-10'],
        ]);
        DB::table('transactions')->insert([
            ['account_id' => 61, 'company_id' => 1, 'transaction_date' => '2026-05-09', 'reference' => 'BANKZERO-61', 'debit' => 0, 'credit' => 2000000, 'transaction_type' => Transaction::TYPE_JOURNAL],
            ['account_id' => 62, 'company_id' => 1, 'transaction_date' => '2026-05-09', 'reference' => 'BANKZERO-61', 'debit' => 2000000, 'credit' => 0, 'transaction_type' => Transaction::TYPE_JOURNAL],
        ]);

        $request = $this->statementRequest($user);
        $balance = app(BalanceSheetController::class)->index($request)->getData();
        $trial = app(TrialBalanceController::class)->index($request)->getData();
        $this->assertSame(0.0, $balance['statementDifference']);
        $this->assertSame(0.0, $balance['ledgerDifference']);
        $this->assertSame(-2000000.0, $balance['totalEquity']);
        $this->assertSame(2000000.0, $trial['totalDebits']);
        $this->assertSame(2000000.0, $trial['totalCredits']);
    }

    public function test_statements_show_entered_openings_once_and_exclude_future_openings(): void
    {
        $user = $this->statementUser();
        DB::table('accounts')->insert([
            ['id' => 60, 'code' => 'CASH-A', 'name' => 'Entered cash opening', 'type' => 'Asset', 'company_id' => 1, 'opening_balance' => 50],
            ['id' => 61, 'code' => 'CASH-B', 'name' => 'Future cash opening', 'type' => 'Asset', 'company_id' => 1, 'opening_balance' => 200],
            ['id' => 62, 'code' => 'EQUITY-A', 'name' => 'Owner Capital', 'type' => 'Equity', 'company_id' => 1, 'opening_balance' => 50],
            ['id' => 63, 'code' => 'CASH-C', 'name' => 'Posted cash opening', 'type' => 'Asset', 'company_id' => 1, 'opening_balance' => 25],
        ]);
        foreach ([[61, 200, '2026-05-11'], [63, 25, '2026-05-10']] as [$account, $amount, $date]) {
            DB::table('transactions')->insert([
                ['account_id' => $account, 'company_id' => 1, 'transaction_date' => $date, 'debit' => $amount, 'credit' => 0,
                    'transaction_type' => Transaction::TYPE_OPENING_BALANCE, 'related_type' => Account::class, 'related_id' => $account],
                ['account_id' => 62, 'company_id' => 1, 'transaction_date' => $date, 'debit' => 0, 'credit' => $amount,
                    'transaction_type' => Transaction::TYPE_OPENING_BALANCE, 'related_type' => Account::class, 'related_id' => $account],
            ]);
        }

        $request = $this->statementRequest($user);
        $balance = app(BalanceSheetController::class)->index($request)->getData();
        $trial = app(TrialBalanceController::class)->index($request)->getData();

        $this->assertSame(25.0, $balance['totalAssets']);
        $this->assertSame(25.0, $balance['totalEquity']);
        $this->assertTrue($balance['isBalanced']);
        $this->assertSame(25.0, $trial['totalDebits']);
        $this->assertSame(25.0, $trial['totalCredits']);
        $this->assertSame([60, 62], $trial['unpostedOpeningAccounts']->pluck('id')->all());

        Excel::fake();
        app(BalanceSheetController::class)->export($request);
        Excel::assertDownloaded('balance_sheet_2026-05-10.xlsx', fn ($export) => collect($export->array())
            ->contains(['Total Assets', '', 25.0])
            && collect($export->array())->contains(['CASH-A · Entered cash opening (account #60)', 'Unposted opening for review', 50.0]));
        app(TrialBalanceController::class)->export($request);
        Excel::assertDownloaded('trial_balance_2026-05-10.xlsx', fn ($export) => $export->collection()
            ->contains(['', 'Totals', '', 25.0, 25.0])
            && $export->collection()->contains(['CASH-A', 'Entered cash opening (account #60) · Saved amount 50', 'Unposted opening for review', null, null]));
    }

    public function test_posted_sales_returns_remain_visible_in_both_statements(): void
    {
        $user = $this->statementUser();
        DB::table('accounts')->insert([
            ['id' => 70, 'code' => 'SALES', 'name' => 'Sales Revenue', 'type' => 'Revenue', 'company_id' => 1],
            ['id' => 71, 'code' => 'ADVANCE', 'name' => 'Customer Advances', 'type' => 'Liability', 'company_id' => 1],
        ]);
        DB::table('transactions')->insert([
            ['account_id' => 70, 'company_id' => 1, 'transaction_date' => '2026-05-10', 'debit' => 34400, 'credit' => 0,
                'transaction_type' => Transaction::TYPE_ADJUSTMENT, 'related_type' => 'credit_note', 'related_id' => 1, 'reference' => 'CN-1'],
            ['account_id' => 71, 'company_id' => 1, 'transaction_date' => '2026-05-10', 'debit' => 0, 'credit' => 34400,
                'transaction_type' => Transaction::TYPE_ADJUSTMENT, 'related_type' => 'credit_note', 'related_id' => 1, 'reference' => 'CN-1'],
        ]);

        $request = $this->statementRequest($user);
        $balance = app(BalanceSheetController::class)->index($request)->getData();
        $trial = app(TrialBalanceController::class)->index($request)->getData();

        $this->assertSame(34400.0, $balance['totalLiabilities']);
        $this->assertSame(-34400.0, $balance['netIncome']);
        $this->assertTrue($balance['isBalanced']);
        $this->assertSame(34400.0, $trial['totalDebits']);
        $this->assertSame(34400.0, $trial['totalCredits']);
    }

    public function test_inventory_ledger_audit_reports_unmatched_stock_ins_without_writing(): void
    {
        DB::table('companies')->insert(['id' => 1, 'name' => 'Bilga Global Resources']);
        DB::table('accounts')->insert([
            ['id' => 70, 'code' => 'AUTO-AST-INV-1', 'name' => 'Inventory', 'type' => 'Asset', 'company_id' => 1],
        ]);
        DB::table('purchases')->insert([
            ['id' => 11, 'company_id' => 1, 'branch_id' => 'hq', 'branch_name' => 'Headquarters', 'purchase_no' => 'AUTO-STK-11', 'total_amount' => 350, 'purchase_date' => '2026-11-20'],
            ['id' => 12, 'company_id' => 1, 'branch_id' => 'hq', 'branch_name' => 'Headquarters', 'purchase_no' => 'AUTO-STK-12', 'total_amount' => 200, 'purchase_date' => '2026-11-21'],
            ['id' => 13, 'company_id' => 1, 'branch_id' => 'hq', 'branch_name' => 'Headquarters', 'purchase_no' => 'AUTO-STK-13', 'total_amount' => 450, 'purchase_date' => '2026-11-26'],
            ['id' => 14, 'company_id' => 2, 'branch_id' => 'hq', 'branch_name' => 'Headquarters', 'purchase_no' => 'AUTO-STK-14', 'total_amount' => 999, 'purchase_date' => '2026-11-21'],
        ]);
        DB::table('purchases')->insert([
            'company_id' => 1, 'branch_id' => 'hq', 'branch_name' => 'Headquarters', 'purchase_no' => 'AUTO-STK-DELETED',
            'total_amount' => 900, 'purchase_date' => '2026-11-20', 'deleted_at' => '2026-11-22',
        ]);
        $postings = [
            ['account_id' => 70, 'company_id' => 1, 'branch_id' => 'hq', 'branch_name' => 'Headquarters', 'transaction_date' => '2026-11-21', 'reference' => 'AUTO-STK-12', 'debit' => 200, 'credit' => 0, 'transaction_type' => Transaction::TYPE_PURCHASE],
            ['account_id' => 70, 'company_id' => 1, 'branch_id' => 'hq', 'branch_name' => 'Headquarters', 'transaction_date' => '2026-11-25', 'reference' => 'SALE-1', 'debit' => 0, 'credit' => 620, 'transaction_type' => Transaction::TYPE_SALE],
        ];
        DB::table('transactions')->insert($postings);

        $this->artisan('ledger:audit-inventory', ['company' => 'BILGA GLOBAL RESOURCES', '--as-of' => '2026-11-25'])
            ->expectsOutputToContain('Bilga Global Resources (company 1) through 2026-11-25')
            ->expectsTable(['Branch ID', 'Branch', 'Type', 'Debits', 'Credits', 'Net'], [
                ['hq', 'Headquarters', Transaction::TYPE_PURCHASE, '200.00', '0.00', '200.00'],
                ['hq', 'Headquarters', Transaction::TYPE_SALE, '0.00', '620.00', '-620.00'],
            ])
            ->expectsTable(['Branch ID', 'Branch', 'Records', 'Recorded value'], [['hq', 'Headquarters', 1, '350.00']])
            ->expectsTable(['Stock-in reference', 'Branch', 'Recorded value'], [['AUTO-STK-11', 'Headquarters', '350.00']])
            ->assertSuccessful();

        $this->assertDatabaseCount('transactions', 2);
        $this->assertDatabaseCount('purchases', 5);
    }

    public function test_inventory_ledger_audit_supports_purchases_without_soft_deletes_or_purchase_dates(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->dropColumn(['deleted_at', 'purchase_date']);
        });
        DB::table('companies')->insert(['id' => 140, 'name' => 'Bilga Global Resources']);
        DB::table('purchases')->insert([
            ['company_id' => 140, 'branch_id' => 'hq', 'branch_name' => 'Headquarters', 'purchase_no' => 'AUTO-STK-20',
                'total_amount' => 350, 'created_at' => '2026-11-25 16:00:00'],
            ['company_id' => 140, 'branch_id' => 'hq', 'branch_name' => 'Headquarters', 'purchase_no' => 'AUTO-STK-21',
                'total_amount' => 450, 'created_at' => '2026-11-26 09:00:00'],
        ]);

        $this->artisan('ledger:audit-inventory', ['company' => 140, '--as-of' => '2026-11-25'])
            ->expectsTable(['Branch ID', 'Branch', 'Records', 'Recorded value'], [['hq', 'Headquarters', 1, '350.00']])
            ->expectsTable(['Stock-in reference', 'Branch', 'Recorded value'], [['AUTO-STK-20', 'Headquarters', '350.00']])
            ->assertSuccessful();
    }

    public function test_inventory_ledger_audit_traces_all_stock_ins_to_company_scoped_history(): void
    {
        Schema::create('inventory_history', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('product_id');
            $table->string('branch_id');
            $table->string('branch_name');
            $table->string('reference');
            $table->string('type');
            $table->decimal('quantity', 15, 2);
            $table->timestamps();
        });
        DB::table('companies')->insert(['id' => 140, 'name' => 'Bilga Global Resources']);
        foreach (range(101, 117) as $historyId) {
            DB::table('purchases')->insert([
                'company_id' => 140, 'purchase_no' => "AUTO-STK-{$historyId}",
                'total_amount' => 100, 'created_at' => '2026-11-24 16:00:00',
            ]);
            DB::table('inventory_history')->insert([
                'id' => $historyId, 'company_id' => $historyId === 117 ? 141 : 140, 'product_id' => 741,
                'branch_id' => 'hq', 'branch_name' => 'Headquarters', 'reference' => 'Initial Stock',
                'type' => 'in', 'quantity' => 2, 'created_at' => '2026-11-24 16:00:00',
            ]);
        }

        $this->artisan('ledger:audit-inventory', ['company' => 140, '--as-of' => '2026-11-25'])
            ->expectsTable(['History branch ID', 'History branch', 'Movement', 'Records', 'Recorded value'], [
                ['hq', 'Headquarters', 'Initial stock', 16, '1,600.00'],
                ['—', 'Unassigned', 'No matching stock-in history', 1, '100.00'],
            ])
            ->assertSuccessful();
        $this->assertDatabaseCount('inventory_history', 17);
        $this->assertDatabaseCount('transactions', 0);
    }

    private function statementUser(): User
    {
        $user = User::query()->create([
            'name' => 'Statement Owner', 'email' => 'statement@example.test',
            'password' => bcrypt('password'), 'company_id' => 1,
        ]);
        $this->actingAs($user);
        session(['current_tenant_id' => 1, 'active_branch_scope' => 'all']);

        return $user;
    }

    private function statementRequest(User $user): Request
    {
        $request = Request::create('/balance-sheet', 'GET', ['date' => '2026-05-10', 'end_date' => '2026-05-10']);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function invokePrivate(object $target, string $method, array $arguments = [])
    {
        $reflection = new ReflectionMethod($target, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($target, $arguments);
    }

    private function setUpSchema(): void
    {
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('purchase_items');
        Schema::dropIfExists('purchases');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('sales');
        Schema::dropIfExists('accounts');
        Schema::dropIfExists('companies');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->rememberToken()->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->string('type')->nullable();
            $table->string('sub_type')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('branch_id')->nullable();
            $table->string('branch_name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->decimal('current_balance', 15, 2)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('domain')->nullable();
            $table->string('plan')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('branch_id')->nullable();
            $table->string('branch_name')->nullable();
            $table->date('transaction_date');
            $table->string('reference')->nullable();
            $table->string('description')->nullable();
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
            $table->decimal('balance', 15, 2)->default(0);
            $table->string('transaction_type')->nullable();
            $table->unsignedBigInteger('related_id')->nullable();
            $table->string('related_type')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->decimal('total_amount', 15, 2)->default(0);
            $table->decimal('amount_paid', 15, 2)->default(0);
            $table->date('order_date')->nullable();
            $table->string('order_status')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('branch_id')->nullable();
            $table->string('branch_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->string('purchase_no')->nullable();
            $table->decimal('total_amount', 15, 2)->default(0);
            $table->string('status')->nullable();
            $table->date('purchase_date')->nullable();
            $table->string('purchase_type')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('branch_id')->nullable();
            $table->string('branch_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('purchase_id');
            $table->integer('qty')->default(0);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('line_total', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->decimal('amount', 15, 2)->default(0);
            $table->string('category')->nullable();
            $table->string('reference')->nullable();
            $table->text('notes')->nullable();
            $table->string('status')->nullable();
            $table->date('expense_date')->nullable();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('branch_id')->nullable();
            $table->string('branch_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
}
