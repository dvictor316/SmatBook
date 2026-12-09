<?php

namespace Tests\Feature\Sales;

use App\Models\Account;
use App\Models\Company;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DeletedInvoicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_model_cannot_permanently_delete_an_invoice(): void
    {
        [$company, $owner] = $this->workspace();
        $sale = Sale::create([
            'company_id' => $company->id, 'user_id' => $owner->id, 'invoice_no' => 'RETAIN-INVOICE',
        ]);

        foreach ([
            fn () => $sale->forceDeleteQuietly(),
            fn () => Sale::withoutGlobalScopes()->whereKey($sale->id)->forceDelete(),
        ] as $delete) {
            try {
                $delete();
                $this->fail('Expected permanent deletion to be blocked.');
            } catch (\LogicException $exception) {
                $this->assertSame('Invoices can only be moved to Deleted Invoices.', $exception->getMessage());
            }
        }
        $this->assertDatabaseHas('sales', ['id' => $sale->id, 'deleted_at' => null]);

        $this->assertSame(1, $sale->newModelQuery()->whereKey($sale->id)->delete());
        $this->assertSoftDeleted('sales', ['id' => $sale->id]);
        $this->assertSame(0, $sale->newModelQuery()->whereKey($sale->id)->delete());
    }

    public function test_owner_can_restore_a_deleted_pos_invoice_and_its_exact_stock_payment_and_ledger(): void
    {
        [$company, $owner] = $this->workspace();
        $account = Account::create([
            'company_id' => $company->id, 'name' => 'Cash', 'code' => 'ARCH-CASH',
            'type' => 'Asset', 'sub_type' => 'Cash', 'is_active' => true,
        ]);
        $product = Product::create([
            'company_id' => $company->id, 'user_id' => $owner->id, 'branch_id' => 'hq',
            'name' => 'Test Product', 'sku' => 'ARCH-POS', 'stock' => 10, 'stock_quantity' => 10,
            'price' => 100, 'purchase_price' => 50,
        ]);

        $saleId = $this->postJson(route('sales.store'), [
            'payment_method' => 'Cash', 'total' => 50, 'paid' => 50, 'deposit_account_id' => $account->id,
            'items' => [['id' => $product->id, 'qty' => 0.5, 'price' => 100, 'unitType' => 'unit', 'stockUnits' => 0.5]],
        ])->assertOk()->json('sale_id');
        $sale = Sale::findOrFail($saleId);
        $itemId = DB::table('sale_items')->where('sale_id', $saleId)->value('id');
        $paymentId = DB::table('payments')->where('sale_id', $saleId)->value('id');
        $this->assertNotNull($paymentId);
        $ledgerId = DB::table('transactions')->where('related_type', Sale::class)->where('related_id', $saleId)
            ->whereNull('deleted_at')->value('id');
        $this->assertNotNull($ledgerId);

        $this->delete(route('sales.destroy', $saleId))->assertRedirect(route('pos.sales'));
        $this->assertSoftDeleted('sales', ['id' => $saleId]);
        $this->assertDatabaseMissing('sale_items', ['id' => $itemId]);
        $this->assertDatabaseMissing('payments', ['id' => $paymentId]);
        $this->assertSoftDeleted('transactions', ['id' => $ledgerId]);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 10]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'branch_id' => 'hq', 'quantity' => 10]);
        $this->assertDatabaseHas('inventory_history', [
            'product_id' => $product->id, 'type' => 'in', 'quantity' => 0.5, 'remarks' => $sale->invoice_no,
        ]);
        $this->get(route('sales.deleted-invoices.index', ['invoice_no' => $sale->invoice_no]))
            ->assertOk()->assertSee($sale->invoice_no);
        $this->get(route('sales.deleted-invoices.show', $saleId))
            ->assertOk()->assertSee('Test Product')->assertSee('Restore invoice');

        DB::table('product_branch_stocks')->where('product_id', $product->id)->where('branch_id', 'hq')->update(['quantity' => 0]);
        $this->postJson(route('sales.deleted-invoices.restore', $saleId))->assertUnprocessable();
        $this->assertSoftDeleted('sales', ['id' => $saleId]);
        $this->assertDatabaseMissing('payments', ['id' => $paymentId]);
        DB::table('product_branch_stocks')->where('product_id', $product->id)->where('branch_id', 'hq')->update(['quantity' => 10]);

        $this->post(route('sales.deleted-invoices.restore', $saleId))->assertRedirect(route('sales.invoice.show', $saleId));
        $this->assertDatabaseHas('sales', ['id' => $saleId, 'deleted_at' => null]);
        $this->assertDatabaseHas('sale_items', ['id' => $itemId, 'qty' => 0.5]);
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'sale_id' => $saleId]);
        $this->assertDatabaseHas('transactions', ['id' => $ledgerId, 'deleted_at' => null]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'branch_id' => 'hq', 'quantity' => 9.5]);
        $this->post(route('sales.deleted-invoices.restore', $saleId))->assertNotFound();
    }

    public function test_owner_can_read_legacy_deletions_but_only_restore_tracked_invoices_in_their_workspace(): void
    {
        [$company, $owner] = $this->workspace();
        $other = Company::create(['name' => 'Another business']);
        $local = Sale::create(['company_id' => $company->id, 'user_id' => $owner->id, 'invoice_no' => 'LOCAL-ARCHIVE']);
        $foreign = Sale::create(['company_id' => $other->id, 'user_id' => $owner->id, 'invoice_no' => 'FOREIGN-ARCHIVE']);
        DB::table('sales')->where('id', $foreign->id)->update(['company_id' => $other->id]);
        $local->delete();
        $foreign->delete();

        $this->get(route('sales.deleted-invoices.index'))->assertOk()->assertSee('LOCAL-ARCHIVE')->assertDontSee('FOREIGN-ARCHIVE');
        $this->get(route('sales.deleted-invoices.show', $local->id))->assertOk()->assertDontSee('Restore invoice');
        $this->postJson(route('sales.deleted-invoices.restore', $local->id))->assertUnprocessable();
        $this->get(route('sales.deleted-invoices.show', $foreign->id))->assertNotFound();
        $this->postJson(route('sales.deleted-invoices.restore', $foreign->id))->assertNotFound();

        $staff = User::factory()->create([
            'company_id' => $company->id, 'role' => 'cashier', 'permissions_override' => ['sales.invoices.view', 'sales.invoices.delete'],
        ]);
        $this->actingAs($staff)->getJson(route('sales.deleted-invoices.index'))->assertForbidden();
        $this->postJson(route('sales.deleted-invoices.restore', $local->id))->assertForbidden();
    }

    public function test_regular_invoice_delete_is_reported_immediately_in_deleted_invoice_page(): void
    {
        [$company, $owner] = $this->workspace();
        $sale = Sale::create([
            'company_id' => $company->id,
            'user_id' => $owner->id,
            'invoice_no' => 'FAST-DELETED-INVOICE',
            'customer_name' => 'Fast Deleted Customer',
            'branch_id' => 'hq',
            'branch_name' => 'Headquarters',
            'total' => 12500,
            'currency' => 'NGN',
        ]);
        $product = Product::create([
            'company_id' => $company->id,
            'user_id' => $owner->id,
            'branch_id' => 'hq',
            'name' => 'Fast Deleted Product',
            'sku' => 'FAST-DELETED',
            'stock' => 5,
            'stock_quantity' => 5,
            'price' => 12500,
            'purchase_price' => 10000,
        ]);
        DB::table('sale_items')->insert([
            'company_id' => $company->id,
            'sale_id' => $sale->id,
            'branch_id' => 'hq',
            'product_id' => $product->id,
            'qty' => 1,
            'stock_units' => 0,
            'unit_price' => 12500,
            'total_price' => 12500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->delete(route('invoices.destroy', $sale->id))
            ->assertRedirect(route('invoices.index'));

        $this->assertSoftDeleted('sales', ['id' => $sale->id]);
        $this->get(route('sales.deleted-invoices.index'))
            ->assertOk()
            ->assertSee('FAST-DELETED-INVOICE')
            ->assertSee('Fast Deleted Customer');
        $this->get(route('sales.deleted-invoices.show', $sale->id))
            ->assertOk()
            ->assertSee('FAST-DELETED-INVOICE');
    }

    public function test_edited_pos_invoice_is_archived_without_returning_unverified_stock(): void
    {
        [$company, $owner] = $this->workspace();
        $product = Product::create([
            'company_id' => $company->id, 'user_id' => $owner->id, 'branch_id' => 'hq',
            'name' => 'Edited line product', 'sku' => 'EDITED-POS', 'stock' => 8,
            'price' => 10, 'purchase_price' => 5,
        ]);
        $sale = Sale::create([
            'company_id' => $company->id, 'user_id' => $owner->id, 'invoice_no' => 'EDITED-POS-ARCHIVE',
            'branch_id' => 'hq', 'payment_details' => ['source' => 'pos'],
        ]);
        $sale->items()->create([
            'company_id' => $company->id, 'branch_id' => 'hq', 'product_id' => $product->id,
            'qty' => 3, 'stock_units' => 3, 'unit_price' => 10, 'total_price' => 30,
        ]);
        DB::table('inventory_history')->insert([
            'company_id' => $company->id, 'branch_id' => 'hq', 'product_id' => $product->id, 'user_id' => $owner->id,
            'type' => 'out', 'quantity' => 2, 'reference' => 'Sales',
            'remarks' => json_encode(['sale_id' => $sale->id, 'sale_item_id' => 999, 'invoice_no' => $sale->invoice_no]),
        ]);

        $this->delete(route('invoices.destroy', $sale->id))->assertRedirect(route('invoices.index'));
        $this->assertSoftDeleted('sales', ['id' => $sale->id]);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 8]);
        $this->assertDatabaseMissing('inventory_history', ['product_id' => $product->id, 'reference' => 'Sale Deletion']);
        $this->get(route('sales.deleted-invoices.show', $sale->id))
            ->assertOk()->assertSee('Edited line product')->assertDontSee('Restore invoice');
        $this->postJson(route('sales.deleted-invoices.restore', $sale->id))->assertUnprocessable();
    }

    private function workspace(): array
    {
        $company = Company::create(['name' => 'Invoice Recovery', 'plan' => 'Enterprise']);
        $owner = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $company->update(['owner_id' => $owner->id]);
        config(['tenancy.enforce_scopes_in_console' => true]);

        $this->actingAs($owner)->withoutMiddleware([
            \App\Http\Middleware\EnforceDeviceSessionLimit::class,
            \App\Http\Middleware\ForceLogoutExpiredSession::class,
            \App\Http\Middleware\RequireActiveBranch::class,
            \App\Http\Middleware\SubscriptionActive::class,
            \App\Http\Middleware\VerifyTenantSession::class,
        ])->withSession([
            'current_tenant_id' => $company->id, 'active_branch_id' => 'hq', 'active_branch_name' => 'Headquarters',
        ]);

        return [$company, $owner];
    }
}
