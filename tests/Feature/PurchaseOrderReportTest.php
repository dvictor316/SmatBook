<?php

namespace Tests\Feature;

use App\Http\Middleware\{CheckPlanAccess, EnforceDeviceSessionLimit, ForceLogoutExpiredSession, RequireActiveBranch, SubscriptionActive, VerifyTenantSession};
use App\Models\{Company, Customer, GoodsReceivedNote, Product, ProductUnit, Purchase, Supplier, Transaction, Unit, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $company = Company::create(['name' => 'Purchase Report Workspace', 'plan' => 'Enterprise']);
        $this->user = User::factory()->create([
            'company_id' => $company->id,
            'role' => 'cashier',
            'permissions_override' => [
                'purchase_orders.purchase_orders.view',
                'purchase_orders.purchase_orders.create',
                'purchase_orders.purchase_orders.delete',
                'reports.reports.view',
            ],
        ]);
        $this->withoutMiddleware([
            CheckPlanAccess::class, EnforceDeviceSessionLimit::class, ForceLogoutExpiredSession::class,
            RequireActiveBranch::class, SubscriptionActive::class, VerifyTenantSession::class,
        ])->actingAs($this->user)->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all']);
    }

    public function test_order_moves_from_outstanding_to_received_as_deliveries_are_recorded(): void
    {
        config(['tenancy.enforce_scopes_in_console' => true]);
        $this->withSession(['active_branch_scope' => 'branch', 'active_branch_id' => '1']);
        $supplier = Supplier::create(['name' => 'Sunrise Foods', 'company_id' => $this->user->company_id, 'branch_id' => '1']);
        $product = Product::create([
            'name' => 'Rice', 'sku' => 'REPORT-RICE', 'price' => 150, 'purchase_price' => 100,
            'company_id' => $this->user->company_id, 'user_id' => $this->user->id, 'branch_id' => '1',
        ]);
        $this->post(route('purchase-orders.store'), [
            'purchase_id' => 'SUNRISE-ORDER-001',
            'supplier_id' => $supplier->id,
            'purchase_date' => '2026-11-01',
            'items' => [['product_id' => $product->id, 'quantity' => 5, 'rate' => 100]],
        ])->assertSessionHasNoErrors()->assertRedirect(route('purchase-orders'));
        $order = Purchase::where('purchase_no', 'SUNRISE-ORDER-001')->firstOrFail();
        $this->assertTrue((bool) $order->is_purchase_order);
        $outstanding = route('reports.outstanding-purchase-orders');
        $received = route('reports.received-purchase-orders-by-vendor');

        $this->get($outstanding)->assertOk()->assertSee('SUNRISE-ORDER-001')
            ->assertSee('Rice')->assertSee('Outstanding: 5');
        $this->get($received)->assertOk()->assertDontSee('SUNRISE-ORDER-001');

        $receipt = [
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $order->id,
            'received_date' => '2026-11-05',
            'items' => [['product_id' => $product->id, 'product_name' => $product->name, 'received_quantity' => 2]],
        ];
        $this->assertSame(0.0, $order->payableAmount());
        $this->post(route('grn.store'), $receipt)->assertSessionHasNoErrors()->assertRedirect(route('grn.index'));
        $firstReceipt = GoodsReceivedNote::where('purchase_order_id', $order->id)->sole();
        $postings = Transaction::with('account')->where('related_type', GoodsReceivedNote::class)->where('related_id', $firstReceipt->id)->get();
        $this->assertCount(2, $postings);
        $this->assertEquals(200, $postings->firstWhere('account.name', 'Inventory')->debit);
        $this->assertEquals(200, $postings->firstWhere('account.name', 'Accounts Payable')->credit);
        $this->assertSame(200.0, $order->payableAmount());
        $this->get(route('balance-sheet', ['date' => '2026-11-05']))
            ->assertOk()->assertViewHas('totalAssets', 200.0)->assertViewHas('totalLiabilities', 200.0);
        $this->delete(route('purchase-orders.destroy', $order))->assertSessionHas('error', fn ($message) => str_contains($message, 'linked Goods Received Note'));
        $this->assertDatabaseHas('purchases', ['id' => $order->id]);
        $order->update(['status' => 'paid']);
        $this->get($outstanding)->assertOk()->assertSee('SUNRISE-ORDER-001')
            ->assertSee('Rice')->assertSee('Outstanding: 3');
        $this->get($received)->assertOk()->assertSee('SUNRISE-ORDER-001')
            ->assertSee('Sunrise Foods')->assertSee('Partially received')->assertSee('05 Nov 2026');

        $receipt['items'][0]['received_quantity'] = 3;
        $receipt['received_date'] = '2026-11-06';
        $this->post(route('grn.store'), $receipt)->assertRedirect(route('grn.index'));
        $this->get($outstanding)->assertOk()->assertDontSee('SUNRISE-ORDER-001');
        $this->get($received)->assertOk()->assertSee('SUNRISE-ORDER-001')
            ->assertSee('Fully received')->assertSee('06 Nov 2026');

        $unit = Unit::create(['name' => 'Carton', 'symbol' => 'ctn', 'company_id' => $this->user->company_id]);
        $product->update(['purchase_unit_id' => $unit->id, 'conversion_rate' => 12]);
        $latestReceipt = GoodsReceivedNote::where('purchase_order_id', $order->id)->latest('received_date')->firstOrFail();
        $this->delete(route('grn.destroy', $latestReceipt))->assertRedirect(route('grn.index'));
        $this->assertEquals(2, $product->fresh()->stock);
        $this->get($outstanding)->assertOk()->assertSee('SUNRISE-ORDER-001')->assertSee('Outstanding: 3');
        $this->get($received)->assertOk()->assertSee('Partially received')->assertSee('05 Nov 2026')->assertDontSee('06 Nov 2026');
        $this->assertDatabaseHas('transactions', ['related_type' => GoodsReceivedNote::class, 'related_id' => $latestReceipt->id,
            'reference' => 'REV-'.$latestReceipt->grn_number, 'debit' => 300]);
        $this->assertSame(200.0, $order->payableAmount());

        // Reproduce an old receipt whose order was removed before the deletion guard existed.
        $order->delete();
        $this->delete(route('grn.destroy', $firstReceipt))->assertSessionHasNoErrors()->assertRedirect(route('grn.index'));
        $this->assertEquals(0, $product->fresh()->stock);
    }

    public function test_receiving_updates_only_an_explicit_and_authorized_stock_unit_selling_price(): void
    {
        $this->withSession(['active_branch_scope' => 'branch', 'active_branch_id' => '1']);
        $supplier = Supplier::create(['name' => 'Unit Supplier', 'company_id' => $this->user->company_id, 'branch_id' => '1']);
        $product = Product::create([
            'name' => 'Rice', 'sku' => 'RECEIVING-PRICE', 'price' => 150, 'retail_price' => 150, 'purchase_price' => 100,
            'company_id' => $this->user->company_id, 'user_id' => $this->user->id, 'branch_id' => '1', 'base_unit_name' => 'pcs',
        ]);
        $units = ['company_id' => $product->company_id, 'user_id' => $this->user->id, 'product_id' => $product->id, 'status' => 'active'];
        $base = ProductUnit::create($units + ['unit_name' => 'Piece', 'unit_symbol' => 'pcs', 'conversion_factor' => 1, 'selling_price' => 140, 'is_base_unit' => true]);
        $carton = ProductUnit::create($units + ['unit_name' => 'Carton', 'unit_symbol' => 'ctn', 'conversion_factor' => 12, 'selling_price' => 1800]);

        $this->post(route('purchase-orders.store'), [
            'purchase_id' => 'RECEIVING-PRICE-PO', 'supplier_id' => $supplier->id, 'purchase_date' => '2026-11-01',
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'rate' => 100]],
        ])->assertSessionHasNoErrors()->assertRedirect(route('purchase-orders'));
        $order = Purchase::where('purchase_no', 'RECEIVING-PRICE-PO')->firstOrFail();
        $receipt = [
            'supplier_id' => $supplier->id, 'purchase_order_id' => $order->id, 'received_date' => '2026-11-05',
            'items' => [['product_id' => $product->id, 'product_name' => $product->name, 'received_quantity' => 1, 'unit_cost' => 112.25, 'sales_price' => 175.5]],
        ];

        $this->get(route('grn.create', ['purchase_order_id' => $order->id]))->assertOk()->assertDontSee('Selling Price');
        $this->postJson(route('grn.store'), $receipt)->assertForbidden();
        $this->assertEquals(0, $product->fresh()->stock);
        $this->user->update(['permissions_override' => [...$this->user->permissions_override, 'inventory.products.edit', 'sales.pos.view', 'sales.pos.create']]);

        $this->get(route('grn.create', ['purchase_order_id' => $order->id]))->assertOk()
            ->assertSee('Selling Price')->assertSee('data-stock-unit="pcs"', false);
        $this->post(route('grn.store'), $receipt)->assertSessionHasNoErrors()->assertRedirect(route('grn.index'));
        $this->assertEquals(175.5, $product->fresh()->price);
        $this->assertEquals(175.5, $product->fresh()->retail_price);
        $this->assertEquals(175.5, $base->fresh()->selling_price);
        $this->assertEquals(1800, $carton->fresh()->selling_price);
        $this->assertEquals(112.25, $product->fresh()->purchase_price);
        $this->assertEquals(112.25, $base->fresh()->purchase_price);
        $this->assertEquals(100, $order->items()->sole()->unit_price);

        $receipt['items'][0]['sales_price'] = '';
        $this->post(route('grn.store'), $receipt)->assertSessionHasNoErrors()->assertRedirect(route('grn.index'));
        $this->assertEquals(175.5, $product->fresh()->price);
        $this->assertEquals(2, $product->fresh()->stock);
        $this->assertSame('received', $order->fresh()->status);

        $customer = Customer::create([
            'company_id' => $product->company_id, 'user_id' => $this->user->id, 'customer_name' => 'Receiving Price Customer',
        ]);
        $sale = $this->postJson(route('sales.store'), [
            'customer_id' => $customer->id, 'payment_method' => 'Credit', 'total' => 175.5, 'paid' => 0,
            'items' => [['id' => $product->id, 'qty' => 1, 'price' => 150, 'manualPrice' => false, 'unitType' => 'pcs']],
        ])->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('sale_items', ['sale_id' => $sale->json('sale_id'), 'product_id' => $product->id, 'unit_price' => 175.5]);

        unset($receipt['purchase_order_id']);
        $receipt['items'][0]['sales_price'] = 0;
        $this->post(route('grn.store'), $receipt)->assertSessionHasNoErrors()->assertRedirect(route('grn.index'));
        $this->assertEquals(0, $product->fresh()->price);
        $this->assertEquals(0, $base->fresh()->selling_price);
    }

    public function test_reports_filter_legacy_orders_and_scope_results_to_the_active_workspace_and_branch(): void
    {
        $this->withSession(['active_branch_scope' => 'branch', 'active_branch_id' => '1']);
        $otherCompany = Company::create(['name' => 'Other Workspace']);
        $alpha = Supplier::create(['name' => 'Alpha Supply', 'company_id' => $this->user->company_id, 'branch_id' => '1']);
        $zenith = Supplier::create(['name' => 'Zenith Supply', 'company_id' => $this->user->company_id, 'branch_id' => '1']);

        $defaults = ['status' => 'received', 'company_id' => $this->user->company_id, 'branch_id' => '1'];
        foreach ([
            ['purchase_no' => 'PO-ZENITH', 'supplier_id' => $zenith->id],
            ['purchase_no' => 'PO-ALPHA', 'supplier_id' => $alpha->id],
            ['purchase_no' => 'PO-DIRECT', 'is_purchase_order' => false],
            ['purchase_no' => 'PO-OTHER-BRANCH', 'branch_id' => '2'],
            ['purchase_no' => 'PO-OTHER-WORKSPACE', 'company_id' => $otherCompany->id],
            ['purchase_no' => 'LEGACY-CUSTOM-OPEN', 'status' => 'pending'],
            ['purchase_no' => 'PO-CANCELLED', 'status' => 'cancelled'],
        ] as $attributes) {
            $purchase = new Purchase($attributes + $defaults);
            $purchase->created_at = '2026-11-10 17:10:00';
            $purchase->save();
        }

        config(['tenancy.enforce_scopes_in_console' => true]);
        $this->get(route('reports.received-purchase-orders-by-vendor'))
            ->assertOk()->assertSeeInOrder(['PO-ALPHA', 'PO-ZENITH'])
            ->assertDontSee('PO-DIRECT')->assertDontSee('PO-OTHER-BRANCH')->assertDontSee('PO-OTHER-WORKSPACE');
        $this->get(route('reports.received-purchase-orders-by-vendor', ['vendor' => 'zenith', 'to_date' => '2026-11-10']))
            ->assertOk()->assertSee('PO-ZENITH')->assertDontSee('PO-ALPHA');
        $this->get(route('reports.received-purchase-orders-by-vendor', ['from_date' => '2026-11-11']))
            ->assertOk()->assertDontSee('PO-ZENITH');
        $this->get(route('reports.outstanding-purchase-orders'))
            ->assertOk()->assertSee('LEGACY-CUSTOM-OPEN')->assertDontSee('PO-CANCELLED');
    }

    public function test_report_links_and_routes_require_purchase_order_view_permission(): void
    {
        $this->get(route('reports.hub'))->assertOk()->assertSee('Outstanding Purchase Orders')
            ->assertSee('Received Purchase Orders by Vendor');

        $this->user->update(['permissions_override' => ['reports.reports.view']]);
        $this->get(route('reports.hub'))->assertOk()->assertDontSee('Outstanding Purchase Orders')
            ->assertDontSee('Received Purchase Orders by Vendor');
        $this->getJson(route('reports.outstanding-purchase-orders'))->assertForbidden();
        $this->getJson(route('reports.received-purchase-orders-by-vendor'))->assertForbidden();
    }
}
