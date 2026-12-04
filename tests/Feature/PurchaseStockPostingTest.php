<?php

namespace Tests\Feature;

use App\Http\Controllers\ReportController;
use App\Models\{Company, Product, ProductBranchStock, ProductUnit, Purchase, Setting, Supplier, TaxCode, Transaction, User};
use App\Support\BranchInventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PurchaseStockPostingTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(): array
    {
        $company = Company::create(['name' => 'Purchase stock checks']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $this->actingAs($user)->withoutMiddleware()->withSession([
            'current_tenant_id' => $company->id, 'active_branch_id' => 'hq', 'active_branch_name' => 'Headquarters',
        ]);
        $supplier = Supplier::create(['company_id' => $company->id, 'user_id' => $user->id, 'name' => 'Test Supplier']);
        $product = Product::create(['company_id' => $company->id, 'user_id' => $user->id, 'name' => 'Rice',
            'sku' => 'PURCHASE-STOCK', 'stock' => 5, 'price' => 150, 'purchase_price' => 100,
            'unit_type' => 'unit', 'base_unit_name' => 'pcs']);
        ProductBranchStock::create(['product_id' => $product->id, 'company_id' => $company->id,
            'branch_id' => 'hq', 'branch_name' => 'Headquarters', 'quantity' => 5]);
        return [$product, ['purchase_no' => 'PUR-STOCK-TEST', 'supplier_id' => $supplier->id,
            'products' => [['product_id' => $product->id, 'quantity' => 2, 'rate' => 100, 'unit' => 'pcs']]]];
    }

    private function assertStock(Product $product, float $global, float $branch): void
    {
        $product->refresh();
        $this->assertEquals($global, $product->stock);
        $this->assertEquals($global, $product->stock_quantity);
        $this->assertEquals($branch, app(BranchInventoryService::class)->getAvailableStock($product));
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'branch_id' => 'hq', 'quantity' => $branch]);
    }

    public function test_saved_purchases_add_up_and_edits_apply_only_the_quantity_difference(): void
    {
        [$product, $payload] = $this->workspace();
        $this->post(route('purchases.store'), $payload)->assertSessionHas('success');
        $this->assertStock($product, 7, 7);
        $purchase = Purchase::where('purchase_no', 'PUR-STOCK-TEST')->firstOrFail();
        $payload['products'][0]['quantity'] = 4;
        $this->put(route('purchases.update', $purchase), $payload)->assertSessionHas('success');
        $this->assertStock($product, 9, 9);
        $payload['purchase_no'] = 'PUR-STOCK-SECOND';
        $this->post(route('purchases.store'), $payload)->assertSessionHas('success');
        $this->assertStock($product, 13, 13);
        $this->get(route('product-list'))->assertOk()->assertViewHas('productRows',
            fn ($rows) => (float) $rows->firstWhere('id', $product->id)?->active_branch_stock === 13.0);
    }

    public function test_all_branches_shows_purchases_beyond_the_default_posting_branch(): void
    {
        [$product] = $this->workspace();
        $companyId = $product->company_id;
        $otherCompany = Company::create(['name' => 'Other Purchase Workspace']);
        Setting::updateOrCreate(['key' => "branches_json_company_{$companyId}"], ['value' => json_encode([
            ['id' => 'hq', 'name' => 'Headquarters', 'is_active' => true],
            ['id' => 'north', 'name' => 'North Branch', 'is_active' => true],
        ])]);

        foreach ([
            [$companyId, 'PUR-HQ', 'hq', 'Headquarters'],
            [$companyId, 'PUR-NORTH', 'north', 'North Branch'],
            [$otherCompany->id, 'PUR-OTHER-WORKSPACE', 'hq', 'Headquarters'],
        ] as [$ownerCompany, $number, $branchId, $branchName]) {
            Purchase::create([
                'company_id' => $ownerCompany, 'purchase_no' => $number,
                'branch_id' => $branchId, 'branch_name' => $branchName, 'total_amount' => 100,
            ]);
        }

        config(['tenancy.enforce_scopes_in_console' => true]);
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $this->withSession(['active_branch_scope' => 'all', 'active_branch_id' => null, 'active_branch_name' => null]);
        foreach (['purchases.index', 'purchase-report', 'purchase-orders'] as $name) {
            $this->get(route($name))->assertOk()->assertSee('PUR-HQ')->assertSee('PUR-NORTH')->assertDontSee('PUR-OTHER-WORKSPACE');
        }

        $this->withSession(['active_branch_scope' => 'branch', 'active_branch_id' => 'hq', 'active_branch_name' => 'Headquarters']);
        $this->get(route('purchases.index'))->assertOk()->assertSee('PUR-HQ')->assertDontSee('PUR-NORTH');
    }

    public function test_basic_purchase_menu_exposes_orders_and_goods_receipts_with_order_view_permission(): void
    {
        [$product] = $this->workspace();
        $user = User::factory()->create([
            'company_id' => $product->company_id, 'role' => 'cashier',
            'permissions_override' => ['purchase_orders.purchase_orders.view'],
        ]);
        $this->actingAs($user);
        $menu = view('layout.partials.sidebars.basic')->render();

        $this->assertStringContainsString(route('purchase-orders'), $menu);
        $this->assertStringContainsString(route('grn.index'), $menu);
        $this->assertStringNotContainsString(route('purchases.index'), $menu);
    }

    public function test_purchase_repairs_a_stale_legacy_stock_quantity_without_losing_the_addition(): void
    {
        [$product, $payload] = $this->workspace();
        DB::table('products')->where('id', $product->id)->update(['stock_quantity' => 1]);
        $this->post(route('purchases.store'), $payload)->assertSessionHas('success');
        $this->assertStock($product, 7, 7);
    }

    public function test_purchase_unit_discount_scales_with_quantity_and_survives_editing(): void
    {
        [$product, $payload] = $this->workspace();
        $jurisdictionId = DB::table('tax_jurisdictions')->insertGetId(['name' => 'Test VAT jurisdiction']);
        $tax = TaxCode::create([
            'tax_jurisdiction_id' => $jurisdictionId,
            'code' => 'PURCHASE-TEST-VAT',
            'description' => 'Test VAT',
            'rate' => 10,
        ]);
        $payload['tax_id'] = $tax->id;
        $payload['discount_type'] = 'fixed';
        $payload['discount_value'] = 50;
        $payload['products'][0] = array_replace($payload['products'][0], ['quantity' => 3, 'rate' => 500, 'discount' => 100]);

        $this->post(route('purchases.store'), $payload)->assertSessionHas('success');
        $purchase = Purchase::where('purchase_no', 'PUR-STOCK-TEST')->firstOrFail();
        $this->assertEquals(1265, $purchase->total_amount);
        $this->assertEquals(115, $purchase->tax_amount);
        $this->assertDatabaseHas('purchase_items', [
            'purchase_id' => $purchase->id, 'qty' => 3, 'unit_price' => 500, 'unit_discount' => 100, 'line_total' => 1200,
        ]);

        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $this->get(route('purchases.edit', $purchase))->assertOk()
            ->assertSee('Discount per Unit')->assertSee('"discount":100', false);

        $payload['products'][0]['quantity'] = 4;
        $this->put(route('purchases.update', $purchase), $payload)->assertSessionHas('success');
        $this->assertEquals(1705, $purchase->refresh()->total_amount);
        $this->assertEquals(155, $purchase->tax_amount);
        $this->assertEquals(1600, $purchase->items()->firstOrFail()->net_amount);
        $this->assertDatabaseHas('transactions', ['related_id' => $purchase->id, 'related_type' => Purchase::class,
            'transaction_type' => Transaction::TYPE_PURCHASE, 'deleted_at' => null]);

        $payload['products'][0]['discount'] = 600;
        $this->put(route('purchases.update', $purchase), $payload)->assertSessionHas('success');
        $this->assertEquals(0, $purchase->refresh()->total_amount);
        $this->assertEquals(0, $purchase->items()->firstOrFail()->net_amount);
        $this->assertDatabaseMissing('transactions', ['related_id' => $purchase->id, 'related_type' => Purchase::class,
            'transaction_type' => Transaction::TYPE_PURCHASE, 'deleted_at' => null]);
        $this->assertStock($product, 9, 9);

        $payload['products'][0]['discount'] = 100;
        $payload['discount_value'] = 1600;
        $this->put(route('purchases.update', $purchase), $payload)->assertSessionHas('success');
        $this->assertEquals(1600, $purchase->items()->firstOrFail()->net_amount);

        $request = Request::create(route('reports.purchase', ['search' => $purchase->purchase_no]));
        $request->setLaravelSession(app('session.store'));
        $this->app->instance('request', $request);
        $report = app(ReportController::class)->purchase_report($request)->getData();
        $this->assertEquals(0, $report['totalSum']);
        $this->assertSame(1, $report['purchases']->total());
    }

    public function test_purchase_receives_only_the_new_quantity_into_an_empty_branch(): void
    {
        [$product, $payload] = $this->workspace();
        ProductBranchStock::where('product_id', $product->id)->update(['quantity' => 0]);
        ProductBranchStock::create(['product_id' => $product->id, 'company_id' => $product->company_id,
            'branch_id' => 'other', 'branch_name' => 'Other branch', 'quantity' => 5]);
        $this->post(route('purchases.store'), $payload)->assertSessionHas('success');
        $this->assertStock($product, 7, 2);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'branch_id' => 'other', 'quantity' => 5]);
    }

    public function test_deleting_a_carton_purchase_reverses_all_units_received(): void
    {
        [$product, $payload] = $this->workspace();
        ProductUnit::create(['company_id' => $product->company_id, 'user_id' => auth()->id(), 'product_id' => $product->id,
            'unit_name' => 'Carton', 'unit_symbol' => 'ctn', 'conversion_factor' => 12, 'status' => 'active']);
        $payload['products'][0]['unit'] = 'ctn';
        $this->post(route('purchases.store'), $payload)->assertSessionHas('success');
        $this->assertStock($product, 29, 29);
        $purchase = Purchase::where('purchase_no', 'PUR-STOCK-TEST')->firstOrFail();
        $this->delete(route('purchases.destroy', $purchase))->assertSessionHas('success');
        $this->assertStock($product, 5, 5);
    }
    public function test_an_unchanged_purchase_can_be_edited_after_some_received_stock_has_been_sold(): void
    {
        [$product, $payload] = $this->workspace();
        $this->post(route('purchases.store'), $payload)->assertSessionHas('success');
        $purchase = Purchase::where('purchase_no', 'PUR-STOCK-TEST')->firstOrFail();
        DB::table('products')->where('id', $product->id)->update(['stock' => 1, 'stock_quantity' => 1]);
        ProductBranchStock::where('product_id', $product->id)->update(['quantity' => 1]);
        $this->put(route('purchases.update', $purchase), $payload)->assertSessionHas('success');
        $this->assertStock($product, 1, 1);
    }

    public function test_reversing_an_empty_branch_receipt_does_not_display_another_branchs_stock(): void
    {
        [$product, $payload] = $this->workspace();
        ProductBranchStock::where('product_id', $product->id)->update(['quantity' => 0]);
        ProductBranchStock::create(['product_id' => $product->id, 'company_id' => $product->company_id,
            'branch_id' => 'other', 'branch_name' => 'Other branch', 'quantity' => 5]);
        $this->post(route('purchases.store'), $payload)->assertSessionHas('success');
        $purchase = Purchase::where('purchase_no', 'PUR-STOCK-TEST')->firstOrFail();
        $this->delete(route('purchases.destroy', $purchase))->assertSessionHas('success');
        $this->assertStock($product, 5, 0);
    }

    public function test_a_failed_branch_update_rolls_back_the_purchase_and_product_stock(): void
    {
        [$product, $payload] = $this->workspace();
        DB::statement("CREATE TRIGGER fail_purchase_stock BEFORE UPDATE ON product_branch_stocks BEGIN SELECT RAISE(ABORT, 'forced branch stock failure'); END");
        $this->post(route('purchases.store'), $payload)->assertSessionHas('error');
        $this->assertDatabaseMissing('purchases', ['purchase_no' => 'PUR-STOCK-TEST']);
        $this->assertStock($product, 5, 5);
    }

    public function test_zero_quantity_transfer_adds_branch_catalog_visibility_without_stock_history(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);
        $historyCount = DB::table('inventory_history')->where('product_id', $product->id)->count();

        $this->post(route('inventory.transfer'), [
            'product_id' => $product->id,
            'from_branch_id' => 'hq',
            'to_branch_id' => 'branch-b',
            'quantity' => 0,
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $product->id,
            'branch_id' => 'branch-b',
            'quantity' => 0,
        ]);
        $this->assertSame($historyCount, DB::table('inventory_history')->where('product_id', $product->id)->count());
        $this->get(route('inventory.transfer-products.search', ['q' => 'Ri']))
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id);
        $this->get(route('inventory.transfer-products.search', ['q' => 'ice']))
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id);
        $this->get(route('inventory.transfer-products.search', ['q' => 'CHASE-STOCK']))
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id);

        $this->withSession(['active_branch_id' => 'branch-b', 'active_branch_name' => 'Branch B'])
            ->get(route('product-list'))
            ->assertOk()
            ->assertViewHas('productRows', fn ($rows) => $rows->contains('id', $product->id));
    }

    public function test_transfer_product_search_returns_company_products_for_the_picker(): void
    {
        [$product] = $this->workspace();
        $otherCompany = Company::create(['name' => 'Another transfer tenant']);
        Product::create([
            'company_id' => $otherCompany->id,
            'user_id' => auth()->id(),
            'name' => 'Other tenant product',
            'sku' => 'OTHER-TENANT-TRANSFER',
            'stock' => 5,
            'price' => 100,
            'purchase_price' => 50,
        ]);

        $this->getJson(route('inventory.transfer-products.search'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonMissing(['name' => 'Other tenant product']);

        $this->getJson(route('inventory.transfer-products.search', ['q' => 'PURCHASE-STOCK']))
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id);
    }

    public function test_transfer_product_picker_browses_and_paginates_all_company_products(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);
        for ($index = 1; $index <= 51; $index++) {
            Product::create([
                'company_id' => $product->company_id,
                'user_id' => auth()->id(),
                'name' => sprintf('Catalog item %02d', $index),
                'sku' => sprintf('CATALOG-%02d', $index),
                'stock' => 0,
                'price' => 100,
                'purchase_price' => 50,
            ]);
        }

        $this->get(route('inventory.transfer-products.search'))
            ->assertOk()
            ->assertJsonCount(50, 'data')
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('last_page', 2);

        $this->get(route('inventory.transfer-products.search', ['page' => 2]))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('last_page', 2);

        $response = $this->get(route('product-list'))->assertOk();
        $html = $response->getContent();
        $this->assertTrue(str_contains($html, 'Click to browse products or type a name / SKU'));
        $this->assertTrue(str_contains($html, 'Load more products'));
        $this->assertTrue(str_contains($html, 'Transfer all available stock for all company products'));
        $this->assertTrue(str_contains($html, 'position: sticky;'));
        $this->assertTrue(str_contains($html, 'right: 0;'));
    }

    public function test_positive_transfer_decreases_source_and_increases_destination_once(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);

        $this->post(route('inventory.transfer'), [
            'product_id' => $product->id,
            'from_branch_id' => 'hq',
            'to_branch_id' => 'branch-b',
            'quantity' => 2,
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $product->id,
            'branch_id' => 'hq',
            'quantity' => 3,
        ]);
        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $product->id,
            'branch_id' => 'branch-b',
            'quantity' => 2,
        ]);
        $this->assertSame(2, DB::table('inventory_history')
            ->where('product_id', $product->id)
            ->where('reference', 'like', 'Branch Transfer%')
            ->count());
    }

    public function test_selected_transfer_quantity_can_be_returned_partially_to_the_source_branch(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);

        $this->post(route('inventory.transfer'), [
            'product_id' => $product->id,
            'from_branch_id' => 'hq',
            'to_branch_id' => 'branch-b',
            'quantity' => 2,
        ])->assertSessionHas('success');
        $originalAudit = DB::table('stock_transfer_audits')
            ->where('product_id', $product->id)
            ->first();

        $this->post(route('inventory.transfer-item.return', $originalAudit->id), ['quantity' => 1])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $product->id,
            'branch_id' => 'hq',
            'quantity' => 4,
        ]);
        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $product->id,
            'branch_id' => 'branch-b',
            'quantity' => 1,
        ]);

        $this->get(route('inventory.transfer-audit'))
            ->assertOk()
            ->assertSee('Print')
            ->assertSee('Stock transfer documents');
        $this->get(route('inventory.transfer.show', $originalAudit->transfer_id))
            ->assertOk()
            ->assertSee('Return');
    }

    public function test_multi_product_transfer_posts_as_one_document_and_preserves_line_links(): void
    {
        [$firstProduct] = $this->workspace();
        $this->configureTransferBranches($firstProduct);
        $secondProduct = Product::create([
            'company_id' => $firstProduct->company_id,
            'user_id' => auth()->id(),
            'name' => 'Beans',
            'sku' => 'MULTI-TRANSFER-BEANS',
            'stock' => 4,
            'stock_quantity' => 4,
            'price' => 100,
            'purchase_price' => 50,
        ]);
        ProductBranchStock::create([
            'product_id' => $secondProduct->id,
            'company_id' => $secondProduct->company_id,
            'branch_id' => 'hq',
            'branch_name' => 'Headquarters',
            'quantity' => 4,
        ]);

        $this->post(route('inventory.transfer.store'), [
            'reference' => 'MULTI-TRANSFER-TEST',
            'transfer_date' => now()->format('Y-m-d\TH:i'),
            'from_branch_id' => 'hq',
            'to_branch_id' => 'branch-b',
            'items' => [
                ['product_id' => $firstProduct->id, 'quantity' => 2],
                ['product_id' => $secondProduct->id, 'quantity' => 3],
            ],
        ])->assertRedirect();

        $transferId = DB::table('stock_transfers')->where('reference', 'MULTI-TRANSFER-TEST')->value('id');
        $this->assertNotNull($transferId);
        $this->assertSame(2, DB::table('stock_transfer_audits')->where('transfer_id', $transferId)->count());
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $firstProduct->id, 'branch_id' => 'hq', 'quantity' => 3]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $firstProduct->id, 'branch_id' => 'branch-b', 'quantity' => 2]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $secondProduct->id, 'branch_id' => 'hq', 'quantity' => 1]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $secondProduct->id, 'branch_id' => 'branch-b', 'quantity' => 3]);
        $this->get(route('inventory.transfer.show', $transferId))
            ->assertOk()
            ->assertSee('MULTI-TRANSFER-TEST')
            ->assertSee('Rice')
            ->assertSee('Beans');
    }

    public function test_transfer_document_form_search_and_csv_export_are_available(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);

        $this->get(route('inventory.transfer.create'))
            ->assertOk()
            ->assertSee('New stock transfer')
            ->assertSee('Post transfer');
        $searchResponse = $this->getJson(route('inventory.transfer-products.search', [
            'q' => 'Rice',
            'branch_id' => 'hq',
        ]))->assertOk();
        $this->assertSame($product->id, $searchResponse->json('data.0.id'));
        $this->assertArrayHasKey('available_stock', $searchResponse->json('data.0'));

        $this->post(route('inventory.transfer.store'), [
            'transfer_date' => now()->format('Y-m-d\TH:i'),
            'from_branch_id' => 'hq',
            'to_branch_id' => 'branch-b',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertRedirect();
        $csvResponse = $this->get(route('inventory.transfer.export'));
        $csvResponse->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('TR-', $csvResponse->streamedContent());
    }

    public function test_multi_product_transfer_rolls_back_every_line_if_one_source_quantity_is_insufficient(): void
    {
        [$firstProduct] = $this->workspace();
        $this->configureTransferBranches($firstProduct);
        $secondProduct = Product::create([
            'company_id' => $firstProduct->company_id,
            'user_id' => auth()->id(),
            'name' => 'Beans',
            'sku' => 'MULTI-TRANSFER-LOW-STOCK',
            'stock' => 1,
            'stock_quantity' => 1,
            'price' => 100,
            'purchase_price' => 50,
        ]);
        ProductBranchStock::create([
            'product_id' => $secondProduct->id,
            'company_id' => $secondProduct->company_id,
            'branch_id' => 'hq',
            'branch_name' => 'Headquarters',
            'quantity' => 1,
        ]);

        $this->post(route('inventory.transfer.store'), [
            'reference' => 'MULTI-TRANSFER-ROLLBACK',
            'transfer_date' => now()->format('Y-m-d\TH:i'),
            'from_branch_id' => 'hq',
            'to_branch_id' => 'branch-b',
            'items' => [
                ['product_id' => $firstProduct->id, 'quantity' => 2],
                ['product_id' => $secondProduct->id, 'quantity' => 2],
            ],
        ])->assertSessionHas('error');

        $this->assertDatabaseMissing('stock_transfers', ['reference' => 'MULTI-TRANSFER-ROLLBACK']);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $firstProduct->id, 'branch_id' => 'hq', 'quantity' => 5]);
        $this->assertDatabaseMissing('product_branch_stocks', ['product_id' => $firstProduct->id, 'branch_id' => 'branch-b']);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $secondProduct->id, 'branch_id' => 'hq', 'quantity' => 1]);
        $this->assertDatabaseMissing('product_branch_stocks', ['product_id' => $secondProduct->id, 'branch_id' => 'branch-b']);
    }

    public function test_partial_returns_are_capped_and_document_reversal_moves_only_the_remaining_quantity(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);
        $this->post(route('inventory.transfer.store'), [
            'transfer_date' => now()->format('Y-m-d\TH:i'),
            'from_branch_id' => 'hq',
            'to_branch_id' => 'branch-b',
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertRedirect();
        $original = DB::table('stock_transfer_audits')->where('product_id', $product->id)->first();

        $this->post(route('inventory.transfer-item.return', $original->id), ['quantity' => 1])
            ->assertSessionHas('success');
        $this->post(route('inventory.transfer-item.return', $original->id), ['quantity' => 3])
            ->assertSessionHas('error', 'Only 2 units remain available to return from this transfer line.');

        $this->delete(route('inventory.transfer.destroy', $original->transfer_id))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('stock_transfer_audits', [
            'transfer_id' => $original->transfer_id,
            'product_id' => $product->id,
            'quantity' => 3,
        ]);
        $this->assertDatabaseHas('stock_transfers', ['id' => $original->transfer_id, 'status' => 'reversed']);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'branch_id' => 'hq', 'quantity' => 5]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'branch_id' => 'branch-b', 'quantity' => 0]);
    }

    public function test_deleting_a_transfer_audit_returns_stock_and_keeps_reversal_in_a_document(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);
        $this->post(route('inventory.transfer'), [
            'product_id' => $product->id,
            'from_branch_id' => 'hq',
            'to_branch_id' => 'branch-b',
            'quantity' => 2,
        ])->assertSessionHas('success');
        $transferId = (int) DB::table('stock_transfer_audits')
            ->where('product_id', $product->id)
            ->value('id');

        $this->delete(route('inventory.transfer-audit.destroy', $transferId))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $product->id,
            'branch_id' => 'hq',
            'quantity' => 5,
        ]);
        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $product->id,
            'branch_id' => 'branch-b',
            'quantity' => 0,
        ]);
        $this->assertDatabaseHas('stock_transfer_audits', ['id' => $transferId]);
        $this->assertDatabaseHas('stock_transfer_audits', [
            'reversal_of_audit_id' => $transferId,
            'product_id' => $product->id,
            'from_branch_id' => 'branch-b',
            'to_branch_id' => 'hq',
            'quantity' => 2,
        ]);
        $this->assertDatabaseHas('stock_transfers', [
            'id' => DB::table('stock_transfer_audits')->where('id', $transferId)->value('transfer_id'),
            'status' => 'completed',
        ]);
        $this->assertDatabaseHas('stock_transfers', [
            'notes' => 'Partial return from ' . DB::table('stock_transfers')
                ->where('id', DB::table('stock_transfer_audits')->where('id', $transferId)->value('transfer_id'))
                ->value('reference'),
        ]);
        $this->assertSame(4, DB::table('inventory_history')
            ->where('product_id', $product->id)
            ->where('reference', 'like', 'Branch Transfer%')
            ->count());
    }

    public function test_transfer_delete_is_rejected_if_the_destination_no_longer_has_the_transferred_quantity(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);
        $this->post(route('inventory.transfer'), [
            'product_id' => $product->id,
            'from_branch_id' => 'hq',
            'to_branch_id' => 'branch-b',
            'quantity' => 2,
        ])->assertSessionHas('success');
        $transferId = (int) DB::table('stock_transfer_audits')
            ->where('product_id', $product->id)
            ->value('id');
        ProductBranchStock::where('product_id', $product->id)
            ->where('branch_id', 'branch-b')
            ->update(['quantity' => 1]);

        $this->delete(route('inventory.transfer-audit.destroy', $transferId))
            ->assertSessionHas('error', 'The destination branch does not have enough available stock to complete this return.');

        $this->assertDatabaseHas('stock_transfer_audits', ['id' => $transferId]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'branch_id' => 'hq', 'quantity' => 3]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'branch_id' => 'branch-b', 'quantity' => 1]);
    }

    public function test_positive_transfer_seeds_a_missing_source_branch_before_debiting_it(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);
        ProductBranchStock::where('product_id', $product->id)->where('branch_id', 'hq')->delete();

        $this->post(route('inventory.transfer'), [
            'product_id' => $product->id,
            'from_branch_id' => 'hq',
            'to_branch_id' => 'branch-b',
            'quantity' => 2,
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $product->id,
            'branch_id' => 'hq',
            'quantity' => 3,
        ]);
        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $product->id,
            'branch_id' => 'branch-b',
            'quantity' => 2,
        ]);
    }

    public function test_bulk_catalog_add_is_idempotent_and_transfer_totals_cover_filtered_pages(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);
        $secondProduct = Product::create([
            'company_id' => $product->company_id,
            'user_id' => auth()->id(),
            'name' => 'Beans',
            'sku' => 'BULK-CATALOG-TEST',
            'stock' => 0,
            'price' => 100,
            'purchase_price' => 50,
        ]);

        $payload = [
            'add_all_products' => 1,
            'from_branch_id' => 'hq',
            'to_branch_id' => 'branch-b',
        ];
        $this->post(route('inventory.transfer'), $payload)->assertSessionHas('success');
        $this->post(route('inventory.transfer'), $payload)->assertSessionHas('success');
        $this->post(route('inventory.transfer'), $payload + ['transfer_all_stock' => 1])
            ->assertSessionHasErrors([
                'add_all_products' => 'Choose either zero-stock catalog add or full-stock transfer, not both.',
            ]);

        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'branch_id' => 'branch-b', 'quantity' => 0]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $secondProduct->id, 'branch_id' => 'branch-b', 'quantity' => 0]);
        $this->assertSame(2, DB::table('stock_transfer_audits')->where('to_branch_id', 'branch-b')->count());

        $this->get(route('inventory.transfer-audit', ['from_date' => now()->toDateString(), 'per_page' => 1]))
            ->assertOk()
            ->assertViewHas('transfers', fn ($transfers) => $transfers->count() === 1 && $transfers->total() === 1)
            ->assertViewHas('summary', fn ($summary) => (int) $summary->transfer_count === 1
                && (int) $summary->product_count === 2
                && (float) $summary->quantity_total === 0.0);
    }

    public function test_full_stock_transfer_moves_every_company_product_between_branches(): void
    {
        [$firstProduct] = $this->workspace();
        $this->configureTransferBranches($firstProduct);
        $secondProduct = Product::create([
            'company_id' => $firstProduct->company_id,
            'user_id' => auth()->id(),
            'name' => 'Beans',
            'sku' => 'FULL-TRANSFER-BEANS',
            'stock' => 7,
            'stock_quantity' => 7,
            'price' => 100,
            'purchase_price' => 50,
        ]);
        ProductBranchStock::create([
            'product_id' => $secondProduct->id,
            'company_id' => $secondProduct->company_id,
            'branch_id' => 'hq',
            'branch_name' => 'Headquarters',
            'quantity' => 7,
        ]);
        $zeroProduct = Product::create([
            'company_id' => $firstProduct->company_id,
            'user_id' => auth()->id(),
            'name' => 'Empty Item',
            'sku' => 'FULL-TRANSFER-EMPTY',
            'stock' => 0,
            'stock_quantity' => 0,
            'price' => 100,
            'purchase_price' => 50,
        ]);

        $this->post(route('inventory.transfer'), [
            'transfer_all_stock' => 1,
            'from_branch_id' => 'hq',
            'to_branch_id' => 'branch-b',
        ])->assertSessionHas('success', '2 product(s) transferred with 12 total stock moved. 1 product(s) had no source stock and were added with zero stock.');

        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $firstProduct->id, 'branch_id' => 'hq', 'quantity' => 0]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $firstProduct->id, 'branch_id' => 'branch-b', 'quantity' => 5]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $secondProduct->id, 'branch_id' => 'hq', 'quantity' => 0]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $secondProduct->id, 'branch_id' => 'branch-b', 'quantity' => 7]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $zeroProduct->id, 'branch_id' => 'branch-b', 'quantity' => 0]);
        $this->assertDatabaseHas('products', ['id' => $firstProduct->id, 'stock' => 5, 'stock_quantity' => 5]);
        $this->assertSame(3, DB::table('stock_transfer_audits')->where('to_branch_id', 'branch-b')->count());
        $this->assertSame(4, DB::table('inventory_history')->where('reference', 'like', 'Branch Transfer%')->count());
    }

    public function test_bulk_catalog_option_is_preserved_when_branch_validation_requires_correction(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);

        $this->from(route('product-list'))
            ->post(route('inventory.transfer'), ['add_all_products' => 1])
            ->assertRedirect(route('product-list'))
            ->assertSessionHasErrors(['from_branch_id', 'to_branch_id'])
            ->assertSessionDoesntHaveErrors('quantity')
            ->assertSessionHas('_old_input.add_all_products', 1);

        $response = $this->get(route('product-list'))->assertOk();
        $html = $response->getContent();
        $this->assertTrue(str_contains($html, 'transferAllProducts.addEventListener(\'change\', function()'));
        $this->assertTrue(str_contains($html, 'quantityInput.required = !bulkMode;'));
        $this->assertTrue(str_contains($html, 'syncTransferMode();'));
    }

    public function test_zero_stock_product_can_be_removed_from_one_branch_without_deleting_product(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);
        ProductBranchStock::create([
            'product_id' => $product->id,
            'company_id' => $product->company_id,
            'branch_id' => 'branch-b',
            'branch_name' => 'Branch B',
            'quantity' => 0,
        ]);

        $this->withSession(['active_branch_id' => 'branch-b', 'active_branch_name' => 'Branch B'])
            ->delete(route('inventory.branch-products.remove', $product->id))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $product->id,
            'branch_id' => 'branch-b',
            'quantity' => 0,
            'is_available' => 0,
        ]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'branch_id' => 'hq', 'quantity' => 5]);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'company_id' => $product->company_id]);
        $this->withSession(['active_branch_id' => 'branch-b', 'active_branch_name' => 'Branch B'])
            ->get(route('product-list'))
            ->assertOk()
            ->assertViewHas('productRows', fn ($rows) => !$rows->contains('id', $product->id));
    }

    public function test_product_with_branch_stock_cannot_be_removed_from_branch(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);
        ProductBranchStock::create([
            'product_id' => $product->id,
            'company_id' => $product->company_id,
            'branch_id' => 'branch-b',
            'branch_name' => 'Branch B',
            'quantity' => 2,
        ]);

        $this->withSession(['active_branch_id' => 'branch-b', 'active_branch_name' => 'Branch B'])
            ->from(route('product-list'))
            ->delete(route('inventory.branch-products.remove', $product->id))
            ->assertRedirect(route('product-list'))
            ->assertSessionHas('error', 'This product still has stock in Branch B. Transfer the remaining stock out before removing it from this branch.');

        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id, 'branch_id' => 'branch-b', 'quantity' => 2]);
    }

    public function test_invalid_transfer_inputs_show_actionable_errors_and_reopen_the_transfer_form(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);

        $this->from(route('product-list'))
            ->post(route('inventory.transfer'), [
                'product_id' => 'not-a-product',
                'from_branch_id' => 'hq',
                'to_branch_id' => 'branch-b',
                'quantity' => 'not-a-number',
            ])
            ->assertRedirect(route('product-list'))
            ->assertSessionHas('stock_transfer_validation_failed', true)
            ->assertSessionHasErrors([
                'product_id' => 'Please select a product from the search results.',
                'quantity' => 'Enter a valid numeric quantity (0 or more).',
            ]);

        $this->get(route('product-list'))
            ->assertOk()
            ->assertSee('Please select a product from the search results.')
            ->assertSee('Enter a valid numeric quantity (0 or more).')
            ->assertSee('bootstrap.Modal.getOrCreateInstance(transferModal).show()', false);
    }

    public function test_transfer_modal_scrolls_and_same_branch_validation_is_actionable(): void
    {
        [$product] = $this->workspace();
        $this->configureTransferBranches($product);

        $this->from(route('product-list'))
            ->post(route('inventory.transfer'), [
                'product_id' => $product->id,
                'from_branch_id' => 'hq',
                'to_branch_id' => 'hq',
                'quantity' => 1,
            ])
            ->assertRedirect(route('product-list'))
            ->assertSessionHasErrors([
                'to_branch_id' => 'Choose a destination branch different from the source branch.',
            ])
            ->assertSessionHas('_old_input.from_branch_id', 'hq')
            ->assertSessionHas('_old_input.to_branch_id', 'hq');

        $response = $this->get(route('product-list'))->assertOk();
        $html = $response->getContent();
        $this->assertTrue(str_contains($html, 'modal-dialog-centered modal-dialog-scrollable'));
        $this->assertTrue(str_contains($html, 'Choose a destination branch different from the source branch.'));
        $this->assertTrue(str_contains($html, 'min-height: 0;'));
        preg_match('/<select name="to_branch_id".*?<\\/select>/s', $html, $destinationSelect);
        $this->assertTrue(str_contains($destinationSelect[0] ?? '', 'disabled'), $destinationSelect[0] ?? 'Destination select was not rendered.');
        $this->assertTrue(str_contains($html, 'syncDestinationBranches();'));
    }

    private function configureTransferBranches(Product $product): void
    {
        Setting::create([
            'key' => 'branches_json_company_' . $product->company_id,
            'value' => json_encode([
                ['id' => 'hq', 'name' => 'Headquarters', 'is_active' => true],
                ['id' => 'branch-b', 'name' => 'Branch B', 'is_active' => true],
            ]),
        ]);
        session([
            'current_tenant_id' => $product->company_id,
            'active_branch_id' => 'hq',
            'active_branch_name' => 'Headquarters',
            'user_plan' => 'professional',
        ]);
    }

    public function test_purchase_cannot_add_stock_to_another_businesss_product(): void
    {
        [, $payload] = $this->workspace();
        config(['tenancy.enforce_scopes_in_console' => true]);
        $otherCompany = Company::create(['name' => 'Other business']);
        $otherProduct = DB::table('products')->insertGetId([
            'company_id' => $otherCompany->id, 'user_id' => auth()->id(), 'name' => 'Private product', 'sku' => 'PRIVATE-STOCK',
            'price' => 100, 'purchase_price' => 50, 'stock' => 9, 'stock_quantity' => 9, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $payload['products'][0]['product_id'] = $otherProduct;
        $this->post(route('purchases.store'), $payload)->assertSessionHas('error');
        $this->assertDatabaseHas('products', ['id' => $otherProduct, 'company_id' => $otherCompany->id, 'stock' => 9, 'stock_quantity' => 9]);
        $this->assertDatabaseMissing('purchases', ['purchase_no' => 'PUR-STOCK-TEST']);
    }

    public function test_a_legacy_purchase_product_and_branch_balance_keep_their_existing_quantity(): void
    {
        [$product, $payload] = $this->workspace();
        DB::table('products')->where('id', $product->id)->update(['company_id' => null]);
        DB::table('product_branch_stocks')->where('product_id', $product->id)->update(['company_id' => null]);
        $this->post(route('purchases.store'), $payload)->assertSessionHas('success');
        $this->assertStock($product, 7, 7);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $product->id,
            'company_id' => session('current_tenant_id'), 'branch_id' => 'hq', 'quantity' => 7]);
    }

    public function test_bill_sales_price_updates_stock_unit_price_and_preserves_separate_pack_prices(): void
    {
        [$product, $payload] = $this->workspace();
        Company::whereKey($product->company_id)->update(['owner_id' => auth()->id()]);
        ProductUnit::create(['company_id' => $product->company_id, 'user_id' => auth()->id(), 'product_id' => $product->id,
            'unit_name' => 'pcs', 'unit_symbol' => 'pcs', 'conversion_factor' => 1, 'is_base_unit' => true, 'selling_price' => 150, 'status' => 'active']);
        ProductUnit::create(['company_id' => $product->company_id, 'user_id' => auth()->id(), 'product_id' => $product->id,
            'unit_name' => 'Carton', 'unit_symbol' => 'ctn', 'conversion_factor' => 12, 'selling_price' => 1800, 'status' => 'active']);
        $payload['products'][0] += ['sales_price' => 175];
        $payload['products'][0]['unit'] = 'ctn';
        $payload['products'][0]['rate'] = 1440;
        $this->post(route('purchases.store'), $payload)->assertSessionHas('success');
        $this->assertStock($product, 29, 29);
        $this->assertEquals(175, $product->price);
        $this->assertEquals(175, $product->retail_price);
        $this->assertEquals(120, $product->purchase_price);
        $this->assertDatabaseHas('product_units', ['product_id' => $product->id, 'unit_symbol' => 'pcs', 'selling_price' => 175]);
        $this->assertDatabaseHas('product_units', ['product_id' => $product->id, 'unit_symbol' => 'pcs', 'purchase_price' => 120]);
        $this->assertDatabaseHas('product_units', ['product_id' => $product->id, 'unit_symbol' => 'ctn', 'selling_price' => 1800, 'purchase_price' => 1440]);
        $purchase = Purchase::where('purchase_no', 'PUR-STOCK-TEST')->firstOrFail();
        $this->assertEquals(2880, $purchase->total_amount);
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $this->get(route('purchases.create'))->assertOk()->assertViewHas('products', function ($products) use ($product) {
            $choices = collect($products->firstWhere('id', $product->id)->available_units)->keyBy('symbol');

            return (float) $choices['pcs']['purchase_price'] === 120.0
                && (float) $choices['ctn']['purchase_price'] === 1440.0;
        });
        $payload['products'][0]['sales_price'] = 190;
        $this->put(route('purchases.update', $purchase), $payload)->assertSessionHas('success');
        $this->assertStock($product, 29, 29);
        $this->assertEquals(190, $product->price);
        $this->assertEquals(120, $product->purchase_price);
        unset($payload['products'][0]['sales_price']);
        $payload['products'][0]['quantity'] = 3;
        $payload['products'][0]['rate'] = 1560;
        $this->put(route('purchases.update', $purchase), $payload)->assertSessionHas('success');
        $this->assertStock($product, 41, 41);
        $this->assertEquals(190, $product->price);
        $this->assertEquals(130, $product->purchase_price);

        $newBill = $payload;
        $newBill['purchase_no'] = 'PUR-STOCK-LATEST-COST';
        $newBill['products'][0]['rate'] = 1680;
        $this->post(route('purchases.store'), $newBill)->assertSessionHas('success');
        $this->put(route('purchases.update', $purchase), $payload)->assertSessionHas('success');
        $this->assertEquals(140, $product->fresh()->purchase_price);
    }

    public function test_sales_price_requires_inventory_permission_except_for_admins_and_invalid_prices_do_not_post_stock(): void
    {
        [$product, $payload] = $this->workspace();
        $payload['products'][0]['sales_price'] = -1;
        $this->post(route('purchases.store'), $payload)->assertSessionHasErrors('products.0.sales_price');
        $this->assertStock($product, 5, 5);
        auth()->user()->update(['role' => 'employee', 'permissions_override' => []]);
        $payload['products'][0]['sales_price'] = 175;
        $this->post(route('purchases.store'), $payload)->assertForbidden();
        $this->assertStock($product, 5, 5);
        $this->assertEquals(150, $product->price);
        auth()->user()->update(['role' => 'admin', 'permissions_override' => []]);
        $this->post(route('purchases.store'), $payload)->assertSessionHas('success');
        $this->assertStock($product, 7, 7);
        $this->assertEquals(175, $product->fresh()->price);
        auth()->user()->update(['role' => 'employee', 'permissions_override' => ['inventory.products.edit']]);
        $this->post(route('purchases.store'), $payload)->assertSessionHas('success');
        $this->assertStock($product, 9, 9);
        $this->assertEquals(175, $product->price);
    }

    public function test_bill_page_exposes_inline_supplier_creation_and_stock_unit_sales_prices(): void
    {
        [$product] = $this->workspace();
        Company::whereKey($product->company_id)->update(['owner_id' => auth()->id()]);
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $response = $this->get(route('purchases.create'))->assertOk()
            ->assertSee('Selling Price')->assertSee('purchaseSupplierModal')->assertSee('products[${rowIndex}][sales_price]', false);
        if ($preview = getenv('PURCHASE_PREVIEW_PATH')) {
            file_put_contents($preview, $response->getContent());
        }
        $this->postJson(route('suppliers.store'), ['name' => 'New bill supplier', 'phone' => '08012345678'])
            ->assertCreated()->assertJsonPath('supplier.name', 'New bill supplier');
        $this->assertDatabaseHas('suppliers', ['name' => 'New bill supplier', 'company_id' => $product->company_id, 'branch_id' => 'hq']);
    }

    public function test_failed_bill_edit_rolls_back_its_sales_price_change(): void
    {
        [$product, $payload] = $this->workspace();
        Company::whereKey($product->company_id)->update(['owner_id' => auth()->id()]);
        $payload['products'][0]['sales_price'] = 175;
        $this->post(route('purchases.store'), $payload)->assertSessionHas('success');
        $purchase = Purchase::where('purchase_no', 'PUR-STOCK-TEST')->firstOrFail();
        DB::table('products')->where('id', $product->id)->update(['stock' => 0, 'stock_quantity' => 0]);
        ProductBranchStock::where('product_id', $product->id)->update(['quantity' => 0]);
        $payload['products'][0]['quantity'] = 1;
        $payload['products'][0]['rate'] = 125;
        $payload['products'][0]['sales_price'] = 190;
        $this->put(route('purchases.update', $purchase), $payload)->assertSessionHas('error');
        $this->assertStock($product, 0, 0);
        $this->assertEquals(175, $product->price);
        $this->assertEquals(100, $product->purchase_price);
        $this->assertEquals(2, $purchase->items()->first()->qty);
    }

}
