<?php

namespace Tests\Feature;

use App\Http\Middleware\{CheckPlanAccess, EnforceDeviceSessionLimit, ForceLogoutExpiredSession, RequireActiveBranch, SubscriptionActive, VerifyTenantSession};
use App\Models\{Company, GoodsReceivedNote, Product, Purchase, Supplier, Unit, User};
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
        $this->post(route('grn.store'), $receipt)->assertRedirect(route('grn.index'));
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
