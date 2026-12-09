<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckPlanAccess;
use App\Http\Middleware\EnforceDeviceSessionLimit;
use App\Http\Middleware\ForceLogoutExpiredSession;
use App\Http\Middleware\RequireActiveBranch;
use App\Http\Middleware\SubscriptionActive;
use App\Http\Middleware\VerifyTenantSession;
use App\Models\Company;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_stock_entered_after_creating_a_zero_stock_product_is_opening_stock(): void
    {
        $company = Company::create(['name' => 'Opening Stock Edit Business']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'super_admin']);
        $productId = DB::table('products')->insertGetId([
            'company_id' => $company->id, 'user_id' => $user->id, 'name' => 'First Stock Product',
            'sku' => 'FIRST-STOCK-EDIT', 'price' => 200, 'purchase_price' => 100,
            'stock' => 0, 'stock_quantity' => 0, 'unit_type' => 'unit', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_branch_stocks')->insert([
            'company_id' => $company->id, 'product_id' => $productId, 'branch_id' => 'hq',
            'branch_name' => 'Headquarters', 'quantity' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($user)->withoutMiddleware([
            SubscriptionActive::class, RequireActiveBranch::class, CheckPlanAccess::class,
            ForceLogoutExpiredSession::class, EnforceDeviceSessionLimit::class, VerifyTenantSession::class,
        ])->withSession([
            'current_tenant_id' => $company->id,
            'active_branch_id' => 'hq',
            'active_branch_name' => 'Headquarters',
        ]);

        $this->put(route('inventory.Products.update', $productId), [
            'name' => 'First Stock Product', 'sku' => 'FIRST-STOCK-EDIT',
            'price' => 200, 'purchase_price' => 100,
            'stock' => 10, 'unit_type' => 'unit', 'status' => 'active',
        ])->assertRedirect(route('product-list'))->assertSessionHas('success');

        $movement = DB::table('inventory_history')->where('product_id', $productId)
            ->where('reference', 'Initial Stock')->where('quantity', 10)->sole();
        $journal = DB::table('transactions')->where('reference', 'PROD-OB-'.$productId)->get();
        $this->assertCount(2, $journal);
        $this->assertTrue($journal->every(fn ($row) => $row->transaction_type === Transaction::TYPE_OPENING_BALANCE
            && (int) $row->company_id === $company->id && $row->branch_id === 'hq'));
        $this->assertSame(1000.0, round((float) $journal->sum('debit'), 2));
        $this->assertSame(1000.0, round((float) $journal->sum('credit'), 2));
        $this->assertDatabaseMissing('transactions', ['reference' => 'STK-ADJ-'.$movement->id]);

        $this->put(route('inventory.Products.update', $productId), [
            'name' => 'First Stock Product', 'sku' => 'FIRST-STOCK-EDIT',
            'price' => 200, 'purchase_price' => 100,
            'stock' => 12, 'unit_type' => 'unit', 'status' => 'active',
        ])->assertRedirect(route('product-list'))->assertSessionHas('success');

        $adjustmentMovement = DB::table('inventory_history')
            ->where('product_id', $productId)
            ->where('reference', 'Product Edit Stock Adjustment')->sole();
        $this->assertDatabaseHas('transactions', [
            'reference' => 'STK-ADJ-'.$adjustmentMovement->id,
            'transaction_type' => Transaction::TYPE_ADJUSTMENT,
        ]);
    }

    public function test_editing_branch_stock_posts_one_balanced_inventory_adjustment(): void
    {
        $company = Company::create(['name' => 'Stock Posting Business']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'super_admin']);
        $productId = DB::table('products')->insertGetId([
            'company_id' => $company->id, 'user_id' => $user->id, 'name' => 'Stock Posting Product',
            'sku' => 'STOCK-POST-EDIT', 'price' => 200, 'purchase_price' => 100,
            'stock' => 5, 'stock_quantity' => 5, 'unit_type' => 'unit', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_branch_stocks')->insert([
            'company_id' => $company->id, 'product_id' => $productId, 'branch_id' => 'hq',
            'branch_name' => 'Headquarters', 'quantity' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('inventory_history')->insert([
            'company_id' => $company->id, 'user_id' => $user->id, 'product_id' => $productId,
            'branch_id' => 'hq', 'branch_name' => 'Headquarters', 'type' => 'in', 'quantity' => 5,
            'reference' => 'Opening Stock', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($user)->withoutMiddleware([SubscriptionActive::class, RequireActiveBranch::class,
            CheckPlanAccess::class, ForceLogoutExpiredSession::class, EnforceDeviceSessionLimit::class,
            VerifyTenantSession::class])->withSession(['current_tenant_id' => $company->id,
                'active_branch_id' => 'hq', 'active_branch_name' => 'Headquarters']);
        $this->put(route('inventory.Products.update', $productId), [
            'name' => 'Stock Posting Product', 'sku' => 'STOCK-POST-EDIT', 'price' => 200,
            'purchase_price' => 100, 'stock' => 3.125, 'unit_type' => 'unit', 'status' => 'active',
        ])->assertRedirect(route('product-list'))->assertSessionHas('success');
        $movement = DB::table('inventory_history')->where('product_id', $productId)
            ->where('reference', 'Product Edit Stock Adjustment')->sole();
        $this->assertEquals(1.875, $movement->quantity);
        $journal = DB::table('transactions')->where('reference', 'STK-ADJ-'.$movement->id)->get();
        $this->assertCount(2, $journal);
        $this->assertEquals(187.50, $journal->sum('debit'));
        $this->assertEquals(187.50, $journal->sum('credit'));
        $this->assertTrue($journal->every(fn ($row) => $row->company_id == $company->id && $row->branch_id === 'hq'));
        $this->assertDatabaseHas('inventory_history', [
            'product_id' => $productId, 'reference' => 'Opening Stock', 'type' => 'in', 'quantity' => 5,
        ]);
    }

    public function test_existing_product_stock_edit_saves_without_legacy_unit_fields(): void
    {
        $company = Company::create(['name' => 'Stock Edit Business']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $productId = DB::table('products')->insertGetId([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'name' => 'Existing Stock',
            'sku' => 'EDIT-STOCK-1',
            'price' => 200,
            'purchase_price' => 100,
            'stock' => 5,
            'stock_quantity' => 5,
            'unit_type' => 'unit',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_branch_stocks')->insert([
            'company_id' => $company->id, 'product_id' => $productId,
            'branch_id' => 'hq', 'branch_name' => 'Headquarters',
            'quantity' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_branch_stocks')->insert([
            'company_id' => $company->id, 'product_id' => $productId,
            'branch_id' => 'other', 'branch_name' => 'Other Branch',
            'quantity' => 4, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($user)->withoutMiddleware([
            SubscriptionActive::class,
            RequireActiveBranch::class,
            CheckPlanAccess::class,
            ForceLogoutExpiredSession::class,
            EnforceDeviceSessionLimit::class,
            VerifyTenantSession::class,
        ])->withSession([
            'current_tenant_id' => $company->id,
            'active_branch_id' => 'hq',
            'active_branch_name' => 'Headquarters',
        ]);

        $this->put(route('inventory.Products.update', $productId), [
            'name' => 'Existing Stock', 'sku' => 'EDIT-STOCK-1',
            'price' => 200, 'purchase_price' => 100,
            'stock' => 3.125, 'unit_type' => 'unit', 'status' => 'active',
        ])->assertRedirect(route('product-list'))->assertSessionHas('success');

        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 3.125, 'stock_quantity' => 3.125, 'base_unit_name' => 'pcs']);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $productId, 'branch_id' => 'hq', 'quantity' => 3.125]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $productId, 'branch_id' => 'other', 'quantity' => 4]);

        $editUrl = route('inventory.Products.edit', $productId);
        $this->from($editUrl)->put(route('inventory.Products.update', $productId), [
            'name' => 'Existing Stock', 'price' => '', 'purchase_price' => 100,
            'stock' => 3.125, 'unit_type' => 'unit', 'status' => 'active',
        ])->assertRedirect($editUrl)->assertSessionHasErrors('price');
        $validationPage = $this->get($editUrl);
        $validationPage->assertOk()->assertSee('Please fix the following and try again.');
        $this->assertSame(1, substr_count($validationPage->getContent(), 'The price field is required.'));
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 3.125]);

        DB::statement("CREATE TRIGGER fail_branch_stock_update BEFORE UPDATE ON product_branch_stocks BEGIN SELECT RAISE(ABORT, 'forced save failure'); END");
        $this->from($editUrl)->put(route('inventory.Products.update', $productId), [
            'name' => 'Existing Stock', 'price' => 200, 'purchase_price' => 100,
            'stock' => 2, 'unit_type' => 'unit', 'status' => 'active',
        ])->assertRedirect($editUrl)->assertSessionHasErrors('save');
        $this->get($editUrl)->assertOk()->assertSee('Stock details could not be saved.');
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 3.125]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $productId, 'quantity' => 3.125]);
    }

    public function test_edit_form_updates_price_list_price_and_selected_branch_stock(): void
    {
        $company = Company::create(['name' => 'Price List Edit Business']);
        $user = User::factory()->create([
            'company_id' => $company->id,
            'role' => 'super_admin',
        ]);
        $productId = DB::table('products')->insertGetId([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'name' => 'Editable Price List Product',
            'sku' => 'EDIT-PRICE-LIST-1',
            'price' => 200,
            'purchase_price' => 100,
            'stock' => 5,
            'stock_quantity' => 5,
            'unit_type' => 'unit',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('companies')->where('id', $company->id)->update(['fashion_catalog_enabled' => true]);
        $variantGroupId = 'edit-variant-family';
        DB::table('products')->where('id', $productId)->update([
            'brand' => 'Edit Test Brand',
            'fashion_size' => 'M',
            'fashion_color' => 'Black',
            'variant_group_id' => $variantGroupId,
        ]);
        $siblingVariantId = DB::table('products')->insertGetId([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'name' => 'Editable Price List Product',
            'sku' => 'EDIT-PRICE-LIST-2',
            'price' => 200,
            'purchase_price' => 100,
            'stock' => 3,
            'stock_quantity' => 3,
            'brand' => 'Edit Test Brand',
            'fashion_size' => 'L',
            'fashion_color' => 'Black',
            'variant_group_id' => $variantGroupId,
            'unit_type' => 'unit',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_branch_stocks')->insert([
            ['company_id' => $company->id, 'product_id' => $productId, 'branch_id' => 'hq', 'branch_name' => 'Headquarters', 'quantity' => 5, 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $company->id, 'product_id' => $productId, 'branch_id' => 'other', 'branch_name' => 'Other Branch', 'quantity' => 4, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $priceListId = DB::table('price_lists')->insertGetId([
            'company_id' => $company->id,
            'name' => 'Wholesale',
            'type' => 'fixed',
            'adjustment_value' => 0,
            'currency' => 'NGN',
            'is_active' => true,
            'created_by' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('price_list_items')->insert([
            'price_list_id' => $priceListId,
            'product_id' => $productId,
            'unit_price' => 75,
            'min_quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('settings')->insert([
            'key' => 'branches_json_company_'.$company->id,
            'value' => json_encode([
                ['id' => 'hq', 'name' => 'Headquarters'],
                ['id' => 'other', 'name' => 'Other Branch'],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)->withoutMiddleware()->withViewErrors([])->withSession([
            'current_tenant_id' => $company->id,
            'active_branch_id' => 'hq',
            'active_branch_name' => 'Headquarters',
            'active_branch_scope' => 'branch',
        ]);

        $this->get(route('inventory.Products.edit', $productId))->assertOk()
            ->assertSee('Price List Prices')
            ->assertSee('price_list_prices['.$priceListId.']', false)
            ->assertSee('name="branch_id"', false)
            ->assertSee('Product Variants')
            ->assertSee('Selling price')
            ->assertSee('EDIT-PRICE-LIST-2')
            ->assertSee(route('inventory.Products.edit', $siblingVariantId), false);

        $payload = [
            'name' => 'Editable Price List Product',
            'sku' => 'EDIT-PRICE-LIST-1',
            'price' => 200,
            'purchase_price' => 100,
            'stock' => 2,
            'unit_type' => 'unit',
            'status' => 'active',
            'branch_id' => 'other',
            'price_list_prices' => [$priceListId => 90],
        ];
        $this->put(route('inventory.Products.update', $productId), $payload)
            ->assertRedirect(route('product-list'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('price_list_items', [
            'price_list_id' => $priceListId,
            'product_id' => $productId,
            'unit_price' => 90,
        ]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $productId, 'branch_id' => 'other', 'quantity' => 2]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $productId, 'branch_id' => 'hq', 'quantity' => 5]);

        $payload['price_list_prices'][$priceListId] = '';
        $this->put(route('inventory.Products.update', $productId), $payload)
            ->assertRedirect(route('product-list'))
            ->assertSessionHas('success');
        $this->assertDatabaseHas('price_list_items', [
            'price_list_id' => $priceListId,
            'product_id' => $productId,
        ]);
        $this->assertNotNull(DB::table('price_list_items')
            ->where('price_list_id', $priceListId)
            ->where('product_id', $productId)
            ->value('deleted_at'));
    }

    public function test_legacy_kg_product_can_edit_stock_without_setting_up_cartons(): void
    {
        $company = Company::create(['name' => 'Measured Stock Business']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $productId = DB::table('products')->insertGetId([
            'company_id' => $company->id, 'user_id' => $user->id,
            'name' => 'Loose Kg Product', 'sku' => 'KG-EDIT-1',
            'price' => 250, 'purchase_price' => 150,
            'stock' => 10, 'stock_quantity' => 10,
            'base_unit_name' => 'kg', 'unit_type' => 'carton', 'units_per_carton' => 0,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_branch_stocks')->insert([
            'company_id' => $company->id, 'product_id' => $productId,
            'branch_id' => 'hq', 'branch_name' => 'Headquarters',
            'quantity' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($user)->withoutMiddleware([
            SubscriptionActive::class, RequireActiveBranch::class, CheckPlanAccess::class,
            ForceLogoutExpiredSession::class, EnforceDeviceSessionLimit::class, VerifyTenantSession::class,
        ])->withSession([
            'current_tenant_id' => $company->id,
            'active_branch_id' => 'hq', 'active_branch_name' => 'Headquarters',
        ]);

        $editUrl = route('inventory.Products.edit', $productId);
        $page = $this->get($editUrl);
        $page->assertOk()->assertSee('Edit product')->assertSee('Packaging and units')
            ->assertDontSee('Update product details without losing the stock');
        $this->assertStringContainsString('name="measurement_mode" id="edit_measurement_mode_input" value="custom"', $page->getContent());

        $this->from($editUrl)->put(route('inventory.Products.update', $productId), [
            'name' => 'Loose Kg Product', 'sku' => 'KG-EDIT-1',
            'price' => 250, 'purchase_price' => 150, 'stock' => 7.5,
            'measurement_mode' => 'custom', 'kg_per_carton' => 0, 'base_unit_name' => 'kg',
            'unit_type' => 'carton', 'units_per_carton' => 0, 'status' => 'active',
        ])->assertRedirect(route('product-list'))->assertSessionHas('success');

        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 7.5]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $productId, 'branch_id' => 'hq', 'quantity' => 7.5]);

        $this->from($editUrl)->put(route('inventory.Products.update', $productId), [
            'name' => 'Loose Kg Product', 'price' => 250, 'purchase_price' => 150,
            'stock' => 7, 'measurement_mode' => 'kg_carton', 'kg_per_carton' => 0,
            'unit_type' => 'carton', 'status' => 'active',
        ])->assertRedirect($editUrl)->assertSessionHasErrors('kg_per_carton');
        $errorPage = $this->get($editUrl);
        $errorPage->assertOk()->assertSee('The kg per carton field must be greater than 0.');
        $this->assertSame(1, substr_count($errorPage->getContent(), 'The kg per carton field must be greater than 0.'));
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 7.5]);
    }

    public function test_product_edit_can_set_stock_by_cartons_rolls_and_loose_pieces(): void
    {
        $company = Company::create(['name' => 'Packaging Stock Business']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $productId = DB::table('products')->insertGetId([
            'company_id' => $company->id, 'user_id' => $user->id,
            'name' => 'Packaged Stock', 'sku' => 'PACKAGED-STOCK-1',
            'price' => 20, 'purchase_price' => 10,
            'stock' => 5, 'stock_quantity' => 5,
            'base_unit_name' => 'pcs', 'unit_type' => 'carton',
            'units_per_carton' => 12, 'units_per_roll' => 5,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('product_branch_stocks')->insert([
            'company_id' => $company->id, 'product_id' => $productId,
            'branch_id' => 'hq', 'branch_name' => 'Headquarters',
            'quantity' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($user)->withoutMiddleware([
            SubscriptionActive::class, RequireActiveBranch::class, CheckPlanAccess::class,
            ForceLogoutExpiredSession::class, EnforceDeviceSessionLimit::class, VerifyTenantSession::class,
        ])->withSession([
            'current_tenant_id' => $company->id,
            'active_branch_id' => 'hq', 'active_branch_name' => 'Headquarters',
        ]);

        $page = $this->get(route('inventory.Products.edit', $productId));
        $page->assertOk()->assertSee('Enter stock as cartons, rolls, and loose pieces');

        $this->put(route('inventory.Products.update', $productId), [
            'name' => 'Packaged Stock', 'sku' => 'PACKAGED-STOCK-1',
            'price' => 20, 'purchase_price' => 10,
            'stock_entry_mode' => 'packaging', 'stock' => 999,
            'stock_cartons' => 2, 'stock_rolls' => 3, 'stock_units' => 4,
            'base_unit_name' => 'pcs', 'unit_type' => 'carton',
            'units_per_carton' => 12, 'units_per_roll' => 5, 'status' => 'active',
        ])->assertRedirect(route('product-list'))->assertSessionHas('success');

        $this->assertDatabaseHas('products', [
            'id' => $productId, 'stock' => 43, 'stock_quantity' => 43,
            'units_per_carton' => 12, 'units_per_roll' => 5,
        ]);
        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $productId, 'branch_id' => 'hq', 'quantity' => 43,
        ]);
    }
}
