<?php

namespace Tests\Feature\Sales;

use App\Http\Middleware\{EnforceDeviceSessionLimit, ForceLogoutExpiredSession, RequireActiveBranch, VerifyTenantSession};
use App\Models\Company;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Illuminate\Http\Request;

class PosSalesRegisterTest extends TestCase
{
    use RefreshDatabase;

    public function test_pos_staff_can_find_and_open_an_invoice_from_the_register(): void
    {
        $company = Company::create(['name' => 'Register Workspace', 'plan' => 'Enterprise']);
        $owner = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $cashier = $this->usePosAsStaff($company);
        $sale = Sale::create([
            'company_id' => $company->id, 'user_id' => $cashier->id, 'branch_id' => 'hq',
            'invoice_no' => 'INV-FIND-301', 'receipt_no' => 'REC-FIND-301', 'terminal_id' => 'POS1',
            'total' => 100, 'amount_paid' => 100, 'payment_status' => 'paid',
        ]);
        $otherBranch = Sale::create([
            'company_id' => $company->id, 'user_id' => $owner->id, 'branch_id' => 'other-branch',
            'invoice_no' => 'INV-FIND-302', 'terminal_id' => 'POS1',
        ]);

        $this->get(route('pos.sales', ['invoice_no' => ' #inv-find-301 ']))->assertOk()
            ->assertSeeInOrder(['Date / Time', 'Invoice Info', 'INV-FIND-301'])
            ->assertSee(route('sales.invoice.show', $sale->id))
            ->assertDontSee('INV-FIND-302');
        $this->get(route('pos.sales', ['invoice_no' => 'REC-FIND-301']))->assertOk()->assertSee('INV-FIND-301');
        $this->get(route('sales.invoice.show', $sale->id))->assertOk()->assertSee('INV-FIND-301');
        $this->get(route('sales.show', $sale->id))->assertOk()->assertSee('INV-FIND-301');
        $this->getJson(route('sales.invoice.show', $otherBranch->id))->assertNotFound();
    }

    public function test_pos_staff_can_sell_to_shared_customers_and_print_the_previous_balance(): void
    {
        $company = Company::create(['name' => 'Receipt Workspace', 'plan' => 'Enterprise']);
        $otherCompany = Company::create(['name' => 'Other Receipt Workspace', 'plan' => 'Enterprise']);
        $owner = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $foreignOwner = User::factory()->create(['company_id' => $otherCompany->id]);
        $customer = Customer::create(['company_id' => $company->id, 'user_id' => $owner->id,
            'customer_name' => 'Shared Customer', 'balance' => 80]);
        Customer::create(['company_id' => $company->id, 'user_id' => $owner->id,
            'customer_name' => 'Other Branch Customer', 'branch_id' => 'other-branch']);
        Customer::create(['company_id' => $otherCompany->id, 'user_id' => $foreignOwner->id,
            'customer_name' => 'Foreign Workspace Customer']);
        $previousSale = Sale::create([
            'company_id' => $company->id, 'user_id' => $owner->id, 'customer_id' => $customer->id,
            'branch_id' => 'other-branch', 'invoice_no' => 'PREVIOUS-RECEIPT-DEBT', 'balance' => 320,
            'total' => 320, 'payment_status' => 'unpaid',
        ]);
        $product = Product::create([
            'company_id' => $company->id, 'user_id' => $owner->id, 'branch_id' => 'hq',
            'name' => 'Receipt Product', 'sku' => 'RECEIPT-PRODUCT', 'price' => 100, 'purchase_price' => 50, 'stock' => 10,
        ]);

        $this->usePosAsStaff($company);
        $this->get(route('sales.showPos'))->assertOk()->assertSee('Shared Customer')
            ->assertDontSee('Other Branch Customer')->assertDontSee('Foreign Workspace Customer')
            ->assertSee('customers: true', false);
        $response = $this->postJson(route('sales.store'), [
            'customer_id' => $customer->id, 'payment_method' => 'Credit', 'total' => 100, 'paid' => 0,
            'items' => [['id' => $product->id, 'qty' => 1, 'price' => 100, 'unitType' => 'unit']],
        ])->assertOk()->assertJsonPath('receipt_data.previous_customer_balance', 400);
        $this->assertStringContainsString('Previous Customer Balance', $response->json('receipt_html'));
        $saleId = $response->json('sale_id');
        $finalSale = Sale::findOrFail($saleId);
        $this->assertEquals(400, data_get($finalSale->payment_details, 'previous_customer_balance'));
        $this->get(route('pos.sales', ['invoice_no' => $finalSale->invoice_no]))
            ->assertOk()->assertSee(route('sales.invoice.show', $saleId));

        $previousSale->update(['balance' => 20]);
        $this->get(route('sales.invoice.print', $saleId))->assertOk()->assertViewHas('previousCustomerBalance', 400.0);
        $this->get(route('sales.invoice.print', ['id' => $saleId, 'format' => 'thermal']))
            ->assertOk()->assertSee('Previous Balance')->assertViewHas('previousCustomerBalance', 400.0);

        $company->update(['owner_id' => $owner->id]);
        $this->actingAs($owner)->get(route('invoice-details.print', $saleId))
            ->assertOk()->assertViewHas('previousCustomerBalance', 400.0);
    }

    private function usePosAsStaff(Company $company): User
    {
        $staff = User::factory()->create([
            'company_id' => $company->id, 'role' => 'cashier',
            'permissions_override' => ['sales.pos.view', 'sales.pos.create'],
        ]);
        config(['tenancy.enforce_scopes_in_console' => true]);
        $this->actingAs($staff)->withoutMiddleware([
            EnforceDeviceSessionLimit::class, ForceLogoutExpiredSession::class, RequireActiveBranch::class, VerifyTenantSession::class,
        ])->withSession([
            'current_tenant_id' => $company->id, 'active_branch_id' => 'hq', 'active_branch_name' => 'Headquarters',
        ]);

        return $staff;
    }

    public function test_cashier_can_find_and_print_an_admin_invoice_with_assigned_permissions(): void
    {
        $company = Company::create(['name' => 'Shared Invoicing Workspace', 'plan' => 'Enterprise']);
        $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $customer = Customer::create([
            'company_id' => $company->id, 'user_id' => $admin->id, 'customer_name' => 'Admin Customer',
        ]);
        $legacyCustomer = Customer::create([
            'user_id' => $admin->id, 'customer_name' => 'Legacy Admin Customer',
        ]);
        $invoice = Sale::create([
            'company_id' => $company->id, 'user_id' => $admin->id, 'customer_id' => $customer->id,
            'invoice_no' => 'INV-ADMIN-CASHIER', 'branch_id' => 'hq', 'total' => 50,
        ]);
        $product = Product::create([
            'company_id' => $company->id, 'user_id' => $admin->id, 'branch_id' => 'hq',
            'name' => 'Admin Invoice Item', 'sku' => 'ADMIN-INVOICE-ITEM', 'price' => 50, 'purchase_price' => 25,
        ]);
        $invoice->items()->create([
            'company_id' => $company->id, 'branch_id' => 'hq', 'product_id' => $product->id,
            'qty' => 1, 'unit_price' => 50, 'subtotal' => 50, 'total_price' => 50,
        ]);
        $otherCompany = Company::create(['name' => 'Separate Invoicing Workspace', 'plan' => 'Enterprise']);
        $outsider = User::factory()->create(['company_id' => $otherCompany->id, 'role' => 'admin']);
        $foreignCustomer = Customer::create(['user_id' => $outsider->id, 'customer_name' => 'Foreign Legacy Customer']);
        $foreignInvoice = Sale::create([
            'company_id' => $otherCompany->id, 'user_id' => $outsider->id, 'customer_id' => $foreignCustomer->id,
            'invoice_no' => 'INV-FOREIGN-ADMIN', 'branch_id' => 'hq', 'total' => 100,
        ]);

        $cashier = $this->usePosAsStaff($company);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Cashier Printing']);
        $role->permissions()->sync(collect([
            'sales.pos.view', 'sales.pos.create', 'customers.customers.view_all', 'sales.invoices.view_all',
        ])->map(fn ($name) => Permission::firstOrCreate(['name' => $name])->id));
        $cashier->update(['role_id' => $role->id, 'permissions_override' => null]);
        $this->actingAs($cashier->fresh());

        $this->get(route('sales.showPos'))->assertOk()->assertSee('Find Invoice')->assertSee('Legacy Admin Customer')
            ->assertDontSee('Foreign Legacy Customer');
        $this->get(route('pos.sales', ['invoice_no' => $invoice->invoice_no]))->assertOk()
            ->assertSee(route('invoices.index', ['search' => $invoice->invoice_no]));
        $this->get(route('invoices.index', ['search' => $invoice->invoice_no]))->assertOk()
            ->assertViewHas('invoices', fn ($invoices) => $invoices->pluck('id')->all() === [$invoice->id]);
        $this->get(route('customers.index'))->assertOk()->assertSee('Admin Customer')->assertSee('Legacy Admin Customer')
            ->assertDontSee('Foreign Legacy Customer');
        $this->get(route('customers.show', $customer->id))->assertOk()->assertSee($invoice->invoice_no)
            ->assertSee(route('invoice-details-admin.print', ['id' => $invoice->id, 'autoprint' => 1]));
        $this->get(route('invoice-details-admin.print', $invoice->id))->assertOk()
            ->assertSee($invoice->invoice_no)->assertSee('Admin Invoice Item');
        $this->getJson(route('customers.show', $foreignCustomer->id))->assertNotFound();
        $this->getJson(route('invoice-details-admin.print', $foreignInvoice->id))->assertNotFound();
        $this->deleteJson(route('invoices.destroy', $invoice->id))->assertForbidden();

        $cashier->update(['permissions_override' => ['sales.pos.view', 'customers.customers.view_all', 'sales.invoices.view_own']]);
        $this->actingAs($cashier->fresh());
        $this->getJson(route('customers.show', $customer->id))->assertOk()->assertDontSee($invoice->invoice_no);
        $this->getJson(route('invoice-details-admin.print', $invoice->id))->assertNotFound();
    }

    public function test_pos_sells_a_half_unit_and_records_the_fractional_stock_movement(): void
    {
        $company = Company::create(['name' => 'Measured Sales Workspace', 'plan' => 'Enterprise']);
        $owner = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $customer = Customer::create([
            'company_id' => $company->id, 'user_id' => $owner->id, 'customer_name' => 'Measured Sales Customer',
        ]);
        $product = Product::create([
            'company_id' => $company->id, 'user_id' => $owner->id, 'branch_id' => 'hq',
            'name' => 'Half Unit Product', 'sku' => 'HALF-UNIT', 'price' => 100, 'purchase_price' => 50,
            'stock' => 0.5, 'stock_quantity' => 0.5,
        ]);

        $this->usePosAsStaff($company);
        $response = $this->postJson(route('sales.store'), [
            'customer_id' => $customer->id, 'payment_method' => 'Credit', 'total' => 45, 'paid' => 0,
            'items' => [[
                'id' => $product->id, 'qty' => 0.5, 'price' => 100, 'unitType' => 'unit',
                'stockUnits' => 0.5, 'discountType' => 'fixed', 'discountValue' => 10,
            ]],
        ])->assertOk()->assertJsonPath('success', true)->assertJsonPath('receipt_data.items.0.qty', 0.5);

        $sale = Sale::findOrFail($response->json('sale_id'));
        $this->assertEquals(45, $sale->total);
        $this->assertSame(0.5, $sale->items()->sole()->qty);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 0, 'stock_quantity' => 0]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'branch_id' => 'hq', 'quantity' => 0]);
        $this->assertDatabaseHas('inventory_history', [
            'product_id' => $product->id, 'branch_id' => 'hq', 'quantity' => 0.5, 'type' => 'out',
        ]);

        $this->get(route('sales.invoice.show', $sale->id))->assertOk()->assertSee('0.5');
        $this->get(route('sales.invoice.print', ['id' => $sale->id, 'format' => 'thermal']))
            ->assertOk()->assertSee('0.5 pcs');
    }

    public function test_pos_sales_register_renders_return_links_with_one_server_paginator(): void
    {
        $company = Company::create(['name' => 'Retail Company', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);

        foreach (range(1, 16) as $number) {
            Sale::create([
                'company_id' => $company->id, 'user_id' => $user->id, 'terminal_id' => 'POS-1',
                'invoice_no' => 'POS-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT), 'customer_name' => 'Walk-in Customer',
                'subtotal' => 1000, 'total' => 1000, 'paid' => 1000, 'amount_paid' => 1000, 'balance' => 0,
                'payment_method' => 'cash', 'payment_status' => 'paid',
            ]);
        }

        $response = $this->actingAs($user)->withoutMiddleware()->get(route('pos.sales', ['per_page' => 10]));

        $response->assertOk()
            ->assertSee('Sales Register')
            ->assertSee('Process Return')
            ->assertSee('class="pos-content-area pos-sales-compact"', false)
            ->assertSee('class="payment-total-strip"', false);
        $html = $response->getContent();
        $this->assertSame(1, substr_count($html, '<nav aria-label="Results pages"'), 'Expected one Laravel paginator navigation.');
        $this->assertFalse(str_contains($html, 'table-hover datatable'), 'The server-paginated table must not initialize DataTables.');
        $this->assertFalse(str_contains($html, '$posReturnUrl'), 'The obsolete undefined POS return variable leaked into the view.');
    }

    public function test_invoice_list_uses_only_server_pagination_and_static_sales_routes_win(): void
    {
        $company = Company::create(['name' => 'Invoice Company', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        foreach (range(1, 16) as $number) {
            Sale::create([
                'company_id' => $company->id, 'user_id' => $user->id, 'invoice_no' => 'INV-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT),
                'customer_name' => 'Invoice Customer', 'subtotal' => 2500, 'total' => 2500, 'paid' => 2500, 'amount_paid' => 2500,
                'balance' => 0, 'payment_method' => 'transfer', 'payment_status' => 'paid',
            ]);
        }

        $response = $this->actingAs($user)->withoutMiddleware()->get(route('invoices'));
        $response->assertOk()->assertSee('Invoices');
        $html = $response->getContent();
        $this->assertFalse(str_contains($html, 'table-hover datatable'), 'Invoice server pagination must not also initialize DataTables.');
        $this->assertSame('sales.reports', app('router')->getRoutes()->match(Request::create('/sales/reports', 'GET'))->getName());
        $this->assertSame('sales.chart-data', app('router')->getRoutes()->match(Request::create('/sales/chart-data', 'GET'))->getName());
        $this->assertSame('sales.returnToPos', app('router')->getRoutes()->match(Request::create('/sales/return-to-pos', 'GET'))->getName());
    }

    public function test_pos_receipts_render_standard_and_both_thermal_paper_widths(): void
    {
        $company = Company::create(['name' => 'Receipt Company', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $sale = Sale::create([
            'company_id' => $company->id, 'user_id' => $user->id,
            'invoice_no' => 'POS-PRINT-1', 'customer_name' => 'Walk-in Customer',
            'subtotal' => 1000, 'total' => 1000, 'paid' => 1000,
            'amount_paid' => 1000, 'balance' => 0, 'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);

        $this->actingAs($user)->withoutMiddleware();
        $this->get(route('sales.invoice.print', $sale->id))->assertOk()->assertSee('POS-PRINT-1');
        $this->get(route('sales.invoice.print', ['id' => $sale->id, 'format' => 'thermal', 'paper' => 58]))
            ->assertOk()->assertSee('58mm')->assertSee('POS-PRINT-1');
        $this->get(route('sales.invoice.print', ['id' => $sale->id, 'format' => 'thermal', 'paper' => 80]))
            ->assertOk()->assertSee('80mm')->assertSee('POS-PRINT-1');
    }
}
