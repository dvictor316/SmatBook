<?php

namespace Tests\Feature;

use App\Http\Middleware\{CheckPlanAccess, EnforceDeviceSessionLimit, ForceLogoutExpiredSession, RequireActiveBranch, SubscriptionActive, VerifyTenantSession};
use App\Models\{Account, Company, Product, Transaction, User};
use App\Support\LedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LedgerReversalTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(): User
    {
        $company = Company::create(['name' => 'Ledger workspace']);
        $admin = User::factory()->create([
            'company_id' => $company->id, 'role' => 'admin', 'password' => Hash::make('ledger-password'),
        ]);
        $this->withoutMiddleware([
            CheckPlanAccess::class, EnforceDeviceSessionLimit::class, ForceLogoutExpiredSession::class,
            RequireActiveBranch::class, SubscriptionActive::class, VerifyTenantSession::class,
        ])->actingAs($admin)->withSession([
            'current_tenant_id' => $company->id, 'active_branch_id' => 'hq', 'active_branch_name' => 'Headquarters',
        ]);

        return $admin;
    }

    public function test_account_codes_can_repeat_in_another_company_only(): void
    {
        $first = $this->workspace();
        $payload = ['code' => '001', 'name' => 'Cash', 'type' => 'Asset'];
        $this->post(route('settings.chart-of-accounts.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('settings.chart-of-accounts.store'), $payload)->assertSessionHasErrors('code');

        $second = $this->workspace();
        $this->post(route('settings.chart-of-accounts.store'), $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('accounts', ['company_id' => $first->company_id, 'code' => '001']);
        $this->assertDatabaseHas('accounts', ['company_id' => $second->company_id, 'code' => '001']);
    }

    public function test_manual_journal_reversal_keeps_other_journals_with_the_same_reference(): void
    {
        $admin = $this->workspace();
        $cash = Account::create(['company_id' => $admin->company_id, 'name' => 'Bank', 'code' => '100', 'type' => 'Asset']);
        $equity = Account::create(['company_id' => $admin->company_id, 'name' => 'Equity', 'code' => '300', 'type' => 'Equity']);
        $payload = [
            'transaction_date' => now()->toDateString(), 'reference' => 'REUSED',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 10],
                ['account_id' => $equity->id, 'credit' => 10],
            ],
        ];
        $this->post(route('settings.manual-journal.store'), $payload)->assertSessionHas('success');
        $this->post(route('settings.manual-journal.store'), $payload)->assertSessionHas('success');
        $journals = Transaction::where('reference', 'REUSED')->orderBy('id')->get()->groupBy('related_id');
        $this->assertCount(2, $journals);
        $first = $journals->first()->first();
        $this->post(route('general-ledger.reverse', $first), ['password' => 'ledger-password', 'reason' => 'Duplicate journal'])
            ->assertSessionHas('success');
        $this->assertEquals(10, Transaction::where('account_id', $cash->id)->sum('debit')
            - Transaction::where('account_id', $cash->id)->sum('credit'));
    }

    public function test_manual_journal_can_be_deleted_from_settings_with_confirmation_password_and_audit(): void
    {
        $admin = $this->workspace();
        $cash = Account::create(['company_id' => $admin->company_id, 'name' => 'Manual Delete Cash', 'code' => '101', 'type' => 'Asset']);
        $equity = Account::create(['company_id' => $admin->company_id, 'name' => 'Manual Delete Equity', 'code' => '301', 'type' => 'Equity']);

        $this->post(route('settings.manual-journal.store'), [
            'transaction_date' => now()->toDateString(),
            'reference' => 'MANUAL-DELETE-TEST',
            'description' => 'Journal created for delete flow test',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 75],
                ['account_id' => $equity->id, 'credit' => 75],
            ],
        ])->assertSessionHas('success');

        $journalLines = Transaction::where('reference', 'MANUAL-DELETE-TEST')->orderBy('id')->get();
        $this->assertCount(2, $journalLines);
        $this->assertSame(Transaction::class, $journalLines->first()->related_type);
        $this->assertSame((int) $journalLines->first()->id, (int) $journalLines->first()->related_id);
        $this->assertTrue($admin->canManageRoles());
        $journalPage = $this->get(route('manual-journal'))->assertOk();
        $listedJournalIds = $journalPage->viewData('recentJournalGroups')->flatten()->pluck('id')->all();
        $this->assertContains($journalLines->first()->id, $listedJournalIds, json_encode($listedJournalIds));
        $this->assertTrue(str_contains($journalPage->getContent(), 'Delete journal'));
        $this->assertTrue(str_contains($journalPage->getContent(), 'Continue to password'));

        $this->post(route('settings.manual-journal.delete', $journalLines->first()->id), [
            'password' => 'incorrect-password', 'reason' => 'Wrong journal entry',
        ])->assertSessionHasErrors('password');
        $this->assertSame(2, Transaction::where('reference', 'MANUAL-DELETE-TEST')->count());

        $this->post(route('settings.manual-journal.delete', $journalLines->first()->id), [
            'password' => 'ledger-password', 'reason' => 'Wrong journal entry',
        ])->assertRedirect(route('manual-journal'))->assertSessionHas('success');

        $this->assertSame(0, Transaction::where('reference', 'MANUAL-DELETE-TEST')->count());
        $this->assertSame(2, Transaction::withTrashed()->where('reference', 'MANUAL-DELETE-TEST')->count());
        $this->assertDatabaseHas('activity_logs', [
            'company_id' => $admin->company_id,
            'module' => 'General Ledger',
            'action' => 'posting_deleted',
        ]);
    }

    public function test_deleted_product_opening_requires_an_admin_password_and_reverses_the_whole_journal_once(): void
    {
        $admin = $this->workspace();
        $product = Product::create([
            'company_id' => $admin->company_id, 'user_id' => $admin->id, 'branch_id' => 'hq',
            'name' => 'Rice', 'sku' => 'REV-RICE', 'stock' => 10, 'purchase_price' => 30, 'price' => 40,
        ]);
        LedgerService::postProductOpeningStock($product, 10, 'hq', 'Headquarters');
        $original = Transaction::where('related_type', Product::class)->where('related_id', $product->id)
            ->where('transaction_type', Transaction::TYPE_OPENING_BALANCE);
        $debit = (clone $original)->where('debit', '>', 0)->sole();

        $this->delete(route('inventory.Products.destroy', $product))->assertSessionHasErrors('product_ids');
        $this->post(route('general-ledger.reverse', $debit), ['password' => 'ledger-password', 'reason' => 'Deleted stock confirmed'])
            ->assertSessionHasErrors('reason');
        DB::table('products')->where('id', $product->id)->delete();

        $cashier = User::factory()->create(['company_id' => $admin->company_id, 'role' => 'cashier']);
        $this->actingAs($cashier)->postJson(route('general-ledger.reverse', $debit), [
            'password' => 'ledger-password', 'reason' => 'Deleted stock confirmed',
        ])->assertForbidden();

        $this->actingAs($admin)->get(route('general-ledger'))->assertOk()->assertSee('Reverse posting');
        $this->post(route('general-ledger.reverse', $debit), ['password' => 'incorrect', 'reason' => 'Deleted stock confirmed'])
            ->assertSessionHasErrors('password');

        $this->post(route('general-ledger.reverse', $debit), ['password' => 'ledger-password', 'reason' => 'Deleted stock confirmed'])
            ->assertSessionHas('success');
        $this->post(route('general-ledger.reverse', $debit), ['password' => 'ledger-password', 'reason' => 'Duplicate'])
            ->assertSessionHasErrors('reason');

        $reversal = Transaction::where('reference', 'REV-GL-'.$debit->id);
        $this->assertSame(2, $original->count());
        $this->assertSame(2, $reversal->count());
        $this->assertEquals(300, (clone $reversal)->where('account_id', $debit->account_id)->sole()->credit);
        $inventory = Account::whereKey($debit->account_id)->sole();
        $this->assertEquals(0, Transaction::where('account_id', $inventory->id)->sum('debit')
            - Transaction::where('account_id', $inventory->id)->sum('credit'));
        $this->assertEquals($admin->id, (clone $reversal)->firstOrFail()->user_id);
    }

    public function test_stock_count_posting_can_be_deleted_in_stages_with_password_and_audit_trail(): void
    {
        $admin = $this->workspace();
        $product = Product::create([
            'company_id' => $admin->company_id, 'user_id' => $admin->id, 'branch_id' => 'hq',
            'name' => 'Trial stock', 'sku' => 'DELETE-TRIAL-STOCK', 'stock' => 0, 'purchase_price' => 97500, 'price' => 100000,
        ]);
        $inventory = Account::create(['company_id' => $admin->company_id, 'name' => 'Inventory', 'code' => 'INV-1', 'type' => 'Asset']);
        $adjustments = Account::create(['company_id' => $admin->company_id, 'name' => 'Inventory Adjustments', 'code' => 'EXP-1', 'type' => 'Expense']);
        $posting = collect([
            ['account_id' => $inventory->id, 'debit' => 97500, 'credit' => 0],
            ['account_id' => $adjustments->id, 'debit' => 0, 'credit' => 97500],
        ])->map(fn ($line) => Transaction::create($line + [
            'company_id' => $admin->company_id, 'branch_id' => 'hq', 'branch_name' => 'Headquarters',
            'transaction_date' => now()->toDateString(), 'reference' => 'STK-ADJ-TEST-1',
            'description' => 'Stock count adjustment: Trial stock', 'transaction_type' => Transaction::TYPE_ADJUSTMENT,
            'related_type' => Product::class, 'related_id' => $product->id, 'user_id' => $admin->id,
        ]));

        $this->get(route('general-ledger'))->assertOk()->assertSee('Delete posting')->assertSee('Continue to password');
        $this->post(route('general-ledger.delete', $posting->first()), [
            'password' => 'wrong-password', 'reason' => 'Remove trial adjustment',
        ])->assertSessionHasErrors('password');
        $this->assertSame(2, Transaction::where('reference', 'STK-ADJ-TEST-1')->count());

        $this->post(route('general-ledger.delete', $posting->first()), [
            'password' => 'ledger-password', 'reason' => 'Remove trial adjustment',
        ])->assertSessionHas('success');

        $this->assertSame(0, Transaction::where('reference', 'STK-ADJ-TEST-1')->count());
        $this->assertSame(2, Transaction::withTrashed()->where('reference', 'STK-ADJ-TEST-1')->count());
        $this->assertDatabaseHas('activity_logs', [
            'company_id' => $admin->company_id,
            'module' => 'General Ledger',
            'action' => 'posting_deleted',
        ]);
    }
}
