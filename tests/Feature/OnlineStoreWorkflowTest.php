<?php

namespace Tests\Feature;

use App\Http\Middleware\BlockExpiredDemoUser;
use App\Http\Middleware\CheckPlanAccess;
use App\Http\Middleware\EnforceDeviceSessionLimit;
use App\Http\Middleware\ForceLogoutExpiredSession;
use App\Http\Middleware\RequireActiveBranch;
use App\Http\Middleware\SubscriptionActive;
use App\Models\Company;
use App\Models\OnlineStoreOrder;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StorefrontSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\OnlineStoreOrderPlaced;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class OnlineStoreWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            SubscriptionActive::class,
            CheckPlanAccess::class,
            RequireActiveBranch::class,
            EnforceDeviceSessionLimit::class,
            ForceLogoutExpiredSession::class,
            BlockExpiredDemoUser::class,
        ]);
    }

    public function test_store_footers_keep_merchant_details_and_smartprobook_branding(): void
    {
        [, $company] = $this->workspace('Footer Market');
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'footer-market',
            'store_name' => 'Footer Market',
            'contact_phone' => '08012345678',
            'contact_email' => 'market@example.test',
            'is_enabled' => true,
        ]);

        foreach (['storefront.catalogue', 'storefront.products', 'storefront.about'] as $routeName) {
            $html = $this->get(route($routeName, 'footer-market'))
                ->assertOk()
                ->assertSee(asset('css/public-footer.css'), false)
                ->getContent();

            $this->assertSame(1, preg_match('/<footer\b[^>]*>.*?<\/footer>/s', $html, $footer));
            $this->assertStringContainsString('Footer Market', $footer[0]);
            $this->assertStringContainsString('08012345678', $footer[0]);
            $this->assertStringContainsString('market@example.test', $footer[0]);
            $this->assertStringContainsString('Powered by SmartProbook', $footer[0]);
            $this->assertStringContainsString(asset('assets/pwa/icon-192.png'), $footer[0]);
            if ($routeName === 'storefront.products') {
                $this->assertStringContainsString('href="#store-cart"', $footer[0]);
                $this->assertStringContainsString('href="#store-cart-order"', $footer[0]);
            }
        }
    }

    public function test_public_store_lists_only_its_company_products_and_reserves_stock(): void
    {
        [$user, $company] = $this->workspace('Fresh Market');
        [$foreignUser, $foreignCompany] = $this->workspace('Foreign Market');
        $categoryId = $this->category($user->id, $company->id, 'Fruit');
        $productId = $this->product($user->id, $company->id, $categoryId, 'Orange Crate', 'ORG-001', 10, 12500);
        DB::table('products')->where('id', $productId)->update([
            'description' => 'Fresh oranges packed in a sturdy crate.',
        ]);
        $outOfStockId = $this->product($user->id, $company->id, $categoryId, 'Seasonal Mangoes', 'MAN-001', 0, 5000);
        $inactiveProductId = $this->product($user->id, $company->id, $categoryId, 'Archived Pears', 'PEA-001', 5, 4000);
        DB::table('products')->where('id', $inactiveProductId)->update(['status' => 'inactive']);
        $this->product($foreignUser->id, $foreignCompany->id, $categoryId, 'Foreign Apples', 'APL-999', 8, 9000);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'fresh-market',
            'store_name' => 'Fresh Market',
            'is_enabled' => true,
        ]);

        $this->get(route('storefront.catalogue', 'fresh-market'))
            ->assertOk()
            ->assertSee('About Us')
            ->assertSee(asset('css/storefront-theme.css'), false)
            ->assertSee('Orange Crate')
            ->assertSee('Fresh oranges packed in a sturdy crate.')
            ->assertSee('Seasonal Mangoes')
            ->assertSee('0 pcs in stock')
            ->assertDontSee('Archived Pears')
            ->assertDontSee('Foreign Apples');
        $this->get(route('storefront.about', 'fresh-market'))
            ->assertOk()
            ->assertSee(asset('css/storefront-theme.css'), false);
        $this->assertDatabaseHas('products', ['id' => $outOfStockId, 'stock' => 0]);

        $this->post(route('storefront.orders.store', 'fresh-market'), [
            'order_token' => '00000000-0000-4000-8000-000000000020',
            'customer_phone' => '08000000000',
            'items' => [$outOfStockId => 1],
        ])->assertStatus(422);
        $this->assertDatabaseCount('online_store_orders', 0);

        $this->post(route('storefront.orders.store', 'fresh-market'), [
            'order_token' => '00000000-0000-4000-8000-000000000001',
            'customer_name' => 'Ada Buyer',
            'customer_phone' => '08000000000',
            'payment_method' => 'pickup',
            'items' => [$productId => 2],
        ])->assertSessionHasNoErrors()->assertSessionHas('store_order_success');

        $this->assertDatabaseHas('online_store_orders', [
            'company_id' => $company->id,
            'customer_name' => 'Ada Buyer',
            'total_amount' => 25000,
            'status' => 'pending_confirmation',
            'whatsapp_notification_status' => 'not_configured',
        ]);
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 8, 'stock_quantity' => 8]);
        $notification = $user->notifications()->firstOrFail();
        $order = OnlineStoreOrder::withoutGlobalScopes()->latest('id')->firstOrFail();
        $this->assertSame('online_store_order', $notification->data['type']);
        $this->assertSame((int) $order->id, (int) $notification->data['order_id']);
        $this->assertSame($order->order_number, $notification->data['target_item']);
        $notificationPage = $this->actingAs($user)
            ->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all'])
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('View Online Orders')
            ->assertSee(route('online-store.settings'), false);
        $notificationPage->assertSee('id="headerNotificationBadge"', false)
            ->assertSee('data-notification-id="'.$notification->id.'"', false)
            ->assertSee($notification->data['message']);
        $this->assertMatchesRegularExpression(
            '/<span[^>]*id="headerNotificationBadge"[^>]*>\s*1\s*<\/span>/',
            $notificationPage->getContent()
        );
        $this->getJson(route('notifications.summary'))
            ->assertOk()
            ->assertJsonPath('notification_count', 1);
        $this->postJson(route('notifications.mark-read', $notification->id))
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertNotNull($notification->fresh()->read_at);
        $this->getJson(route('notifications.summary'))
            ->assertOk()
            ->assertJsonPath('notification_count', 0);

        $user->notify(new OnlineStoreOrderPlaced($order, 'Fresh Market'));
        $this->postJson(route('notifications.mark-all-read'))
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->getJson(route('notifications.summary'))
            ->assertOk()
            ->assertJsonPath('notification_count', 0);
    }

    public function test_zero_stock_products_remain_in_homepage_and_gallery_catalogues(): void
    {
        [$user, $company] = $this->workspace('Availability Pagination');
        $category = $this->category($user->id, $company->id, 'Items');
        $available = $this->product($user->id, $company->id, $category, 'Available Item', 'AVAILABLE', 0, 1000);
        DB::table('products')->where('id', $available)->update([
            'stock_quantity' => 3, 'created_at' => now()->subDay(),
        ]);
        for ($i = 0; $i < 41; $i++) {
            $this->product($user->id, $company->id, $category, 'Unavailable Item ' . $i, 'EMPTY-' . $i, 0, 1000);
        }
        StorefrontSetting::create([
            'company_id' => $company->id, 'slug' => 'availability-pagination',
            'store_name' => 'Availability Pagination', 'is_enabled' => true,
        ]);

        $this->get(route('storefront.catalogue', 'availability-pagination'))
            ->assertOk()->assertSee('Available Item')->assertSee('Unavailable Item 0')
            ->assertViewHas('products', fn ($products) => $products->count() === 40);
        $this->get(route('storefront.products', 'availability-pagination'))
            ->assertOk()->assertSee('Available Item')->assertSee('in stock')
            ->assertViewHas('products', fn ($products) => $products->total() === 42 && $products->count() === 12);
    }

    public function test_store_lists_zero_stock_products_and_disables_their_purchase_controls(): void
    {
        [$user, $company] = $this->workspace('Branch Availability');
        $branch = ['id' => 'branch-a', 'name' => 'Main Branch', 'is_active' => true];
        DB::table('settings')->insert([
            'key' => 'branches_json_company_' . $company->id,
            'value' => json_encode([$branch]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $category = $this->category($user->id, $company->id, 'Footwear');
        $emptyCategory = $this->category($user->id, $company->id, 'Unavailable');
        $sharedId = $this->product($user->id, $company->id, $category, 'Shared Stock', 'SHARED-1', 4, 1000);
        $branchId = $this->product($user->id, $company->id, $category, 'Branch Stock', 'BRANCH-1', 0, 1000);
        $zeroId = $this->product($user->id, $company->id, $emptyCategory, 'Sold Out', 'ZERO-1', 9, 1000);
        $disabledId = $this->product($user->id, $company->id, $emptyCategory, 'Unavailable Branch', 'DISABLED-1', 9, 1000);
        $otherId = $this->product($user->id, $company->id, $emptyCategory, 'Other Branch Only', 'OTHER-1', 9, 1000);
        $availableVariant = $this->product($user->id, $company->id, $category, 'Running Shoe', 'SHOE-40', 3, 2000);
        $soldVariant = $this->product($user->id, $company->id, $category, 'Running Shoe', 'SHOE-41', 0, 2500);
        $group = 'c198b544-5f5c-4aeb-ae35-f323e95e40e1';
        DB::table('products')->where('id', $availableVariant)->update([
            'variant_group_id' => $group, 'fashion_size' => '40', 'created_at' => now()->subMinute(),
        ]);
        DB::table('products')->where('id', $soldVariant)->update([
            'variant_group_id' => $group, 'fashion_size' => '41', 'created_at' => now(),
        ]);
        foreach ([
            [$branchId, 'branch-a', 5, true],
            [$zeroId, 'branch-a', 0, true],
            [$disabledId, 'branch-a', 5, false],
            [$otherId, 'branch-b', 5, true],
        ] as [$productId, $branchIdValue, $quantity, $isAvailable]) {
            DB::table('product_branch_stocks')->insert([
                'product_id' => $productId, 'company_id' => $company->id,
                'branch_id' => $branchIdValue, 'branch_name' => 'Branch',
                'quantity' => $quantity, 'is_available' => $isAvailable,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        StorefrontSetting::create([
            'company_id' => $company->id, 'slug' => 'branch-availability',
            'store_name' => 'Branch Availability', 'stock_branch_id' => $branch['id'],
            'stock_branch_name' => $branch['name'], 'is_enabled' => true,
        ]);

        foreach (['storefront.catalogue', 'storefront.products'] as $route) {
            $this->get(route($route, 'branch-availability'))
                ->assertOk()->assertSee('Shared Stock')->assertSee('Branch Stock')->assertSee('Running Shoe')
                ->assertSee('Sold Out')->assertSee('Unavailable Branch')->assertSee('Other Branch Only');
        }
        $this->get(route('storefront.products', 'branch-availability'))
            ->assertOk()->assertSee('SHOE-41')->assertSee('0 pcs in stock')
            ->assertSee('data-product-max="5"', false)
            ->assertViewHas('products', fn ($products) => $products->total() === 6
                && (int) $products->getCollection()->firstWhere('name', 'Running Shoe')->id === $soldVariant)
            ->assertViewHas('categories', fn ($categories) => $categories->firstWhere('name', 'Footwear')->products_count === 3
                && $categories->firstWhere('name', 'Unavailable')->products_count === 3);
        $this->get(route('storefront.products', 'branch-availability') . '?q=SHOE-41')
            ->assertOk()->assertSee('Running Shoe')
            ->assertViewHas('products', fn ($products) => $products->total() === 1);
        $this->get(route('storefront.products', 'branch-availability') . '?per_page=2')
            ->assertOk()->assertViewHas('products', fn ($products) => $products->total() === 6 && $products->count() === 6);

        DB::table('product_branch_stocks')->where('product_id', $zeroId)->update(['quantity' => 2]);
        DB::table('products')->where('id', $soldVariant)->update(['stock' => 2, 'stock_quantity' => 2]);
        $this->get(route('storefront.products', 'branch-availability'))
            ->assertOk()->assertSee('Sold Out')->assertSee('SHOE-41')
            ->assertViewHas('products', fn ($products) => $products->getCollection()
                ->firstWhere('name', 'Running Shoe')->storefront_variants->count() === 2)
            ->assertViewHas('categories', fn ($categories) => $categories->firstWhere('name', 'Unavailable')->products_count === 3);
        $this->assertDatabaseHas('products', ['id' => $sharedId, 'stock' => 4]);
    }

    public function test_store_settings_report_catalogue_count_and_default_branch(): void
    {
        [$user, $company] = $this->workspace('Stock Diagnostics');
        $branches = [
            ['id' => 'branch-a', 'name' => 'Headquarters', 'is_active' => true],
            ['id' => 'branch-b', 'name' => 'Other Branch', 'is_active' => true],
        ];
        DB::table('settings')->insert([
            'key' => 'branches_json_company_' . $company->id,
            'value' => json_encode($branches),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $category = $this->category($user->id, $company->id, 'Items');
        $product = $this->product($user->id, $company->id, $category, 'Other Branch Item', 'OTHER', 5, 1000);
        DB::table('product_branch_stocks')->insert([
            'product_id' => $product, 'company_id' => $company->id,
            'branch_id' => 'branch-b', 'branch_name' => 'Other Branch', 'quantity' => 5,
            'is_available' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $store = StorefrontSetting::create([
            'company_id' => $company->id, 'slug' => 'stock-diagnostics',
            'store_name' => 'Stock Diagnostics', 'is_enabled' => true,
        ]);

        $this->actingAs($user)
            ->withSession(['current_tenant_id' => $company->id, 'active_branch_id' => 'branch-b', 'active_branch_name' => 'Other Branch'])
            ->get(route('online-store.settings'))
            ->assertOk()
            ->assertSee('1 active product records listed in the online store')
            ->assertSee('Stock source: Headquarters')
            ->assertSee('zero stay visible');

        $this->get(route('storefront.catalogue', $store->slug))->assertOk()->assertSee('Other Branch Item');
        $store->update(['stock_branch_id' => 'branch-b', 'stock_branch_name' => 'Other Branch']);
        $this->get(route('online-store.settings'))->assertOk()
            ->assertSee('1 active product records listed in the online store')
            ->assertSee('Stock source: Other Branch');
        $this->get(route('storefront.catalogue', $store->slug))->assertOk()->assertSee('Other Branch Item');

        $store->update(['stock_branch_id' => 'missing', 'stock_branch_name' => 'Old Branch']);
        $this->get(route('online-store.settings'))->assertOk()
            ->assertSee('The saved stock branch is no longer active.')
            ->assertDontSee('Online stock:');
    }

    public function test_store_lists_zero_stock_products_regardless_of_legacy_visibility_flag(): void
    {
        [$user, $company] = $this->workspace('Restore Catalogue');
        $category = $this->category($user->id, $company->id, 'Items');
        $empty = $this->product($user->id, $company->id, $category, 'Unavailable Item', 'EMPTY', 0, 1000);
        $availableVariant = $this->product($user->id, $company->id, $category, 'Variant Item', 'SIZE-1', 3, 1000);
        $emptyVariant = $this->product($user->id, $company->id, $category, 'Variant Item', 'SIZE-2', 0, 1000);
        $group = 'c198b544-5f5c-4aeb-ae35-f323e95e40e2';
        DB::table('products')->where('id', $availableVariant)->update([
            'variant_group_id' => $group, 'fashion_size' => '1', 'created_at' => now()->subMinute(),
        ]);
        DB::table('products')->where('id', $emptyVariant)->update([
            'variant_group_id' => $group, 'fashion_size' => '2', 'created_at' => now(),
        ]);
        $inactive = $this->product($user->id, $company->id, $category, 'Inactive Item', 'INACTIVE', 5, 1000);
        DB::table('products')->where('id', $inactive)->update(['status' => 'inactive']);
        StorefrontSetting::create([
            'company_id' => $company->id, 'slug' => 'restore-catalogue',
            'store_name' => 'Restore Catalogue', 'is_enabled' => true,
        ]);

        $this->get(route('storefront.catalogue', 'restore-catalogue'))->assertOk()->assertSee('Unavailable Item');
        $settings = [
            'slug' => 'restore-catalogue', 'store_name' => 'Restore Catalogue',
            'store_theme' => 'classic', 'is_enabled' => 1, 'show_unavailable_products' => 1,
        ];
        $this->actingAs($user)->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all'])
            ->put(route('online-store.settings.update'), $settings)->assertSessionHasNoErrors();

        $this->get(route('storefront.catalogue', 'restore-catalogue'))->assertOk()
            ->assertSee('Unavailable Item')->assertDontSee('Inactive Item')
            ->assertViewHas('categories', fn ($categories) => $categories->first()->products_count === 2);
        $gallery = $this->get(route('storefront.products', 'restore-catalogue'))->assertOk()
            ->assertSee('Unavailable Item')->assertSee('SIZE-2')->assertDontSee('Inactive Item')
            ->assertViewHas('products', fn ($products) => $products->total() === 2
                && (int) $products->getCollection()->firstWhere('name', 'Variant Item')->id === $emptyVariant);
        $this->get(route('storefront.products', 'restore-catalogue') . '?q=SIZE-2')
            ->assertOk()->assertSee('SIZE-2');
        $this->post(route('storefront.orders.store', 'restore-catalogue'), [
            'order_token' => '00000000-0000-4000-8000-000000000033',
            'customer_phone' => '08000000000',
            'items' => [$empty => 1],
        ])->assertStatus(422);
        $this->assertDatabaseCount('online_store_orders', 0);

        $settings['show_unavailable_products'] = 0;
        $this->put(route('online-store.settings.update'), $settings)->assertSessionHasNoErrors();
        $this->get(route('storefront.products', 'restore-catalogue'))->assertOk()->assertSee('Unavailable Item');
    }

    public function test_store_batches_branch_stock_queries_for_product_cards(): void
    {
        [$user, $company] = $this->workspace('Stock Batch');
        DB::table('settings')->insert([
            'key' => 'branches_json_company_' . $company->id,
            'value' => json_encode([['id' => 'branch-a', 'name' => 'Main', 'is_active' => true]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $category = $this->category($user->id, $company->id, 'Items');
        for ($i = 1; $i <= 15; $i++) {
            $id = $this->product($user->id, $company->id, $category, 'Item ' . $i, 'BATCH-' . $i, 5, 1000);
            DB::table('product_branch_stocks')->insert([
                'product_id' => $id, 'company_id' => $company->id,
                'branch_id' => 'branch-a', 'branch_name' => 'Main', 'quantity' => 5,
                'is_available' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        StorefrontSetting::create([
            'company_id' => $company->id, 'slug' => 'stock-batch', 'store_name' => 'Stock Batch',
            'stock_branch_id' => 'branch-a', 'is_enabled' => true,
        ]);

        foreach (['storefront.catalogue', 'storefront.products'] as $route) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $response = $this->get(route($route, 'stock-batch'));
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            $response->assertOk()->assertSee('Item 1')->assertSee('Item 15');
            $stockQueries = collect($queries)->filter(fn ($query) => preg_match('/^select \* from [`"]?product_branch_stocks[`"]? /i', $query['query']));
            $this->assertCount(1, $stockQueries, 'Stock cards should be loaded in one batch.');
        }
    }

    public function test_restore_blinqit_catalogue_affects_only_that_store_and_does_not_change_stock(): void
    {
        [$user, $company] = $this->workspace('Blinqit');
        [, $otherCompany] = $this->workspace('Another Store');
        $category = $this->category($user->id, $company->id, 'Essentials');
        $productId = $this->product($user->id, $company->id, $category, 'Blinqit Item', 'BLINQIT-1', 0, 1000);
        $store = StorefrontSetting::create([
            'company_id' => $company->id, 'slug' => 'blinqit-royal-success',
            'store_name' => 'Blinqit', 'is_enabled' => true,
        ]);
        $otherStore = StorefrontSetting::create([
            'company_id' => $otherCompany->id, 'slug' => 'another-store',
            'store_name' => 'Another Store', 'is_enabled' => true,
        ]);

        $this->get(route('storefront.catalogue', $store->slug))->assertOk()->assertSee('Blinqit Item');
        $migration = require database_path('migrations/2026_11_13_000002_restore_blinqit_store_catalogue.php');
        $migration->up();
        $migration->up();

        $this->assertTrue($store->fresh()->show_unavailable_products);
        $this->assertFalse($otherStore->fresh()->show_unavailable_products);
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 0, 'stock_quantity' => 0]);
        $this->get(route('storefront.catalogue', $store->slug))->assertOk()
            ->assertSee('Blinqit Item')->assertDontSee('Our collection is being prepared')
            ->assertViewHas('categories', fn ($categories) => $categories->first()->products_count === 1);
        $this->get(route('storefront.products', $store->slug))->assertOk()->assertSee('Blinqit Item')->assertSee('0 pcs in stock');
    }

    public function test_store_lists_products_and_categories_when_every_product_has_zero_stock(): void
    {
        [$user, $company] = $this->workspace('Empty Stock Catalogue');
        $category = $this->category($user->id, $company->id, 'Essentials');
        $this->product($user->id, $company->id, $category, 'Flour', 'FLOUR', 0, 1000);
        $this->product($user->id, $company->id, $category, 'Cereal', 'CEREAL', 0, 1000);
        StorefrontSetting::create([
            'company_id' => $company->id, 'slug' => 'empty-stock-catalogue',
            'store_name' => 'Empty Stock Catalogue', 'is_enabled' => true,
            'show_unavailable_products' => true,
        ]);

        $this->get(route('storefront.catalogue', 'empty-stock-catalogue'))
            ->assertOk()->assertSee('Flour')->assertSee('Cereal')->assertDontSee('Our collection is being prepared')
            ->assertViewHas('categories', fn ($categories) => $categories->first()->products_count === 2);
        $this->get(route('storefront.products', 'empty-stock-catalogue') . '?per_page=1')
            ->assertOk()->assertSee('Flour')->assertSee('Cereal')->assertSee('0 pcs in stock')
            ->assertViewHas('products', fn ($products) => $products->total() === 2 && $products->count() === 2);
    }

    public function test_storefront_categories_link_to_products_in_that_category(): void
    {
        [$user, $company] = $this->workspace('Shoe Store');
        $sneakersCategoryId = $this->category($user->id, $company->id, 'Sneakers');
        $duplicateSneakersCategoryId = $this->category($user->id, $company->id, 'sneakers');
        $sandalsCategoryId = $this->category($user->id, $company->id, 'Sandals');
        $olderSneakerId = $this->product($user->id, $company->id, $sneakersCategoryId, 'Older Sneaker', 'SHOE-001', 8, 25000);
        $newestSneakerId = $this->product($user->id, $company->id, $duplicateSneakersCategoryId, 'Newest Sneaker', 'SHOE-003', 6, 30000);
        $this->product($user->id, $company->id, $sandalsCategoryId, 'Leather Sandal', 'SHOE-002', 5, 18000);
        DB::table('products')->where('id', $olderSneakerId)->update(['created_at' => now()->subDay()]);
        DB::table('products')->where('id', $newestSneakerId)->update(['created_at' => now()]);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'shoe-store',
            'store_name' => 'Shoe Store',
            'is_enabled' => true,
        ]);

        $this->get(route('storefront.catalogue', 'shoe-store'))
            ->assertOk()
            ->assertSee('Shop by category')
            ->assertSee('Sneakers')
            ->assertSee('Sandals')
            ->assertSee('store-category-dropdown-options', false)
            ->assertSee('category_id=' . $sneakersCategoryId, false)
            ->assertViewHas('categories', fn ($categories) => $categories->count() === 2);

        $this->get(route('storefront.products', 'shoe-store') . '?category_id=' . $sneakersCategoryId)
            ->assertOk()
            ->assertSee('Newest Sneaker')
            ->assertSee('Older Sneaker')
            ->assertDontSee('Leather Sandal')
            ->assertSee('All categories')
            ->assertViewHas('products', function ($products) use ($newestSneakerId) {
                return (int) $products->first()->id === $newestSneakerId;
            });

        $this->get(route('storefront.products', 'shoe-store') . '?q=unrelated-search')
            ->assertOk()
            ->assertSee('href="' . route('storefront.products', 'shoe-store') . '?category_id=' . $sneakersCategoryId . '"', false)
            ->assertDontSee('category_id=' . $sneakersCategoryId . '&amp;q=unrelated-search', false);
    }

    public function test_storefront_shoe_group_displays_sizes_and_orders_the_selected_variant_with_phone_only(): void
    {
        [$user, $company] = $this->workspace('Shoe Sizes Store');
        $categoryId = $this->category($user->id, $company->id, 'Sneakers');
        $groupId = 'c198b544-5f5c-4aeb-ae35-f323e95e40e1';
        $sizeFortyOneId = $this->product($user->id, $company->id, $categoryId, 'Everyday Sneaker', 'SNE-041', 4, 25000);
        $sizeFortyTwoId = $this->product($user->id, $company->id, $categoryId, 'Everyday Sneaker', 'SNE-042', 7, 27000);
        DB::table('products')->where('id', $sizeFortyOneId)->update([
            'variant_group_id' => $groupId,
            'brand' => 'Stride',
            'fashion_size' => 'EU 41',
            'fashion_color' => 'White',
            'created_at' => now()->subMinute(),
        ]);
        DB::table('products')->where('id', $sizeFortyTwoId)->update([
            'variant_group_id' => $groupId,
            'brand' => 'Stride',
            'fashion_size' => 'EU 42',
            'fashion_color' => 'White',
            'created_at' => now(),
        ]);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'shoe-sizes-store',
            'store_name' => 'Shoe Sizes Store',
            'owner_whatsapp_number' => '+2348012345678',
            'is_enabled' => true,
        ]);

        $this->get(route('storefront.products', 'shoe-sizes-store') . '?category_id=' . $categoryId)
            ->assertOk()
            ->assertSee('Choose size')
            ->assertSee('Size EU 41')
            ->assertSee('Size EU 42')
            ->assertSee('data-product-price="25000"', false)
            ->assertSee('data-product-price="27000"', false)
            ->assertSee('data-variant-value="EU 41"', false)
            ->assertSee('data-variant-value="EU 42"', false)
            ->assertSee('Brand: Stride')
            ->assertDontSee('SKU:')
            ->assertSee('product-options-row', false)
            ->assertSee('data-product-meta="size"', false)
            ->assertSee('placeholder="Enter full name (optional)"', false)
            ->assertSee('Phone *')
            ->assertDontSee('name="customer_email"', false)
            ->assertDontSee('Email purchase request')
            ->assertDontSee('purchase request by SMS')
            ->assertDontSee('Full Name *')
            ->assertDontSee('Payment / Collection *')
            ->assertViewHas('products', fn ($products) => $products->total() === 1
                && $products->first()->storefront_variants->count() === 2)
            ->assertViewHas('categories', fn ($categories) => $categories->firstWhere('id', $categoryId)->products_count === 1);

        $this->post(route('storefront.orders.store', 'shoe-sizes-store'), [
            'order_token' => '00000000-0000-4000-8000-000000000010',
            'items' => [$sizeFortyTwoId => 1],
        ])->assertSessionHasErrors('customer_phone');

        $this->post(route('storefront.orders.store', 'shoe-sizes-store'), [
            'order_token' => '00000000-0000-4000-8000-000000000011',
            'customer_phone' => '+2348099999999',
            'items' => [$sizeFortyTwoId => 1],
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('store_whatsapp_link');

        $order = OnlineStoreOrder::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('+2348099999999', $order->customer_name);
        $this->assertSame('+2348099999999', $order->customer_phone);
        $this->assertSame('pay_on_delivery', $order->payment_method);
        $this->assertDatabaseHas('online_store_order_items', [
            'online_store_order_id' => $order->id,
            'product_id' => $sizeFortyTwoId,
            'sku' => 'SNE-042',
        ]);
        $this->assertDatabaseHas('products', ['id' => $sizeFortyTwoId, 'stock' => 6]);
        $this->assertDatabaseHas('products', ['id' => $sizeFortyOneId, 'stock' => 4]);
    }

    public function test_repeated_store_order_submission_creates_one_order_and_reserves_stock_once(): void
    {
        [$user, $company] = $this->workspace('Idempotent Store');
        $categoryId = $this->category($user->id, $company->id, 'Supplies');
        $productId = $this->product($user->id, $company->id, $categoryId, 'Reusable Bag', 'BAG-002', 10, 1000);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'idempotent-store',
            'store_name' => 'Idempotent Store',
            'is_enabled' => true,
        ]);
        $orderData = [
            'order_token' => '00000000-0000-4000-8000-000000000008',
            'customer_name' => 'Repeat Buyer',
            'customer_phone' => '08000000000',
            'payment_method' => 'pickup',
            'items' => [$productId => 2],
        ];

        $this->get(route('storefront.products', 'idempotent-store'))
            ->assertOk()
            ->assertSee('name="order_token"', false);

        $this->post(route('storefront.orders.store', 'idempotent-store'), $orderData)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('store_order_success');
        $this->post(route('storefront.orders.store', 'idempotent-store'), $orderData)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('store_order_success')
            ->assertSessionHas('store_order_duplicate', true);

        $this->assertDatabaseCount('online_store_orders', 1);
        $this->assertDatabaseCount('online_store_order_items', 1);
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 8, 'stock_quantity' => 8]);
    }

    public function test_custom_domain_resolves_the_enabled_store_with_zero_stock_items(): void
    {
        [$user, $company] = $this->workspace('Mapped Store');
        $category = $this->category($user->id, $company->id, 'Items');
        $this->product($user->id, $company->id, $category, 'Mapped Available', 'MAP-1', 2, 1000);
        $this->product($user->id, $company->id, $category, 'Mapped Sold Out', 'MAP-2', 0, 1000);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'mapped-store',
            'custom_domain' => 'shop.mapped-store.test',
            'store_name' => 'Mapped Store',
            'description' => 'A family business serving its customers.',
            'is_enabled' => true,
        ]);

        $this->get('http://shop.mapped-store.test/store')
            ->assertOk()
            ->assertSee('Mapped Store')
            ->assertSee('About Us')
            ->assertSee('Mapped Available')
            ->assertSee('Mapped Sold Out');
        $this->get('http://shop.mapped-store.test/store/products')
            ->assertOk()
            ->assertSee('Mapped Available')
            ->assertSee('Mapped Sold Out')->assertSee('0 pcs in stock');
        $this->get('http://shop.mapped-store.test/store/about')
            ->assertOk()
            ->assertSee('A family business serving its customers.')
            ->assertSee('Product Gallery');
    }

    public function test_storefront_shows_the_large_gallery_when_one_product_matches_even_without_stock(): void
    {
        [$owner, $company] = $this->workspace('Single Product Gallery');
        $category = $this->category($owner->id, $company->id, 'Shoes');
        $product = $this->product($owner->id, $company->id, $category, 'Sneakers', 'SNEAKERS-1', 0, 25000);
        DB::table('products')->where('id', $product)->update(['image' => 'assets/img/logos.png']);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'single-product-gallery',
            'store_name' => 'Single Product Gallery',
            'custom_domain' => 'shop.single-gallery.test',
            'is_enabled' => true,
        ]);

        $gallery = route('storefront.products', 'single-product-gallery');
        foreach ([$gallery, 'http://shop.single-gallery.test/store/products'] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('class="store-product-detail"', false)
                ->assertSee('<h1>Sneakers</h1>', false)
                ->assertSee('data-media-frame="image"', false)
                ->assertSee('0 pcs in stock')
                ->assertDontSee('Our collection');
        }

        DB::table('products')->where('id', $product)->update(['stock' => 1, 'stock_quantity' => 1]);
        $this->get($gallery)->assertOk()->assertSee('class="store-product-detail"', false)->assertSee('1 pcs in stock');

        $this->product($owner->id, $company->id, $category, 'Sandals', 'SANDALS-1', 8, 15000);
        $this->get($gallery)->assertOk()->assertSee('class="product-grid"', false)
            ->assertSee('?product='.$product, false)->assertDontSee('class="store-product-detail"', false);
        $this->get($gallery.'?q=Sneakers')->assertOk()->assertSee('class="store-product-detail"', false)
            ->assertSee('class="store-product-path-back" href="'.$gallery.'"', false)
            ->assertSee('aria-current="page">Sneakers</span>', false)->assertDontSee('Sandals');
    }

    public function test_storefront_detail_serves_only_the_selected_business_product_and_its_gallery(): void
    {
        Storage::fake('local');
        [$owner, $company] = $this->workspace('Media Shop');
        [$otherOwner, $other] = $this->workspace('Other Media Shop');
        $category = $this->category($owner->id, $company->id, 'Shoes');
        $product = $this->product($owner->id, $company->id, $category, 'Ridge Boots', 'RIDGE-9', 0, 20000);
        $variant = $this->product($owner->id, $company->id, $category, 'Ridge Boots', 'RIDGE-10', 3, 21000);
        $foreign = $this->product($otherOwner->id, $other->id, $this->category($otherOwner->id, $other->id, 'Other'), 'Foreign boots', 'OTHER-1', 1, 900);
        DB::table('products')->whereIn('id', [$product, $variant])->update(['variant_group_id' => '0756cb9b-f17a-40c4-8884-31dc226f6747']);
        DB::table('products')->where('id', $product)->update(['fashion_size' => '9', 'fashion_color' => 'Rust']);
        DB::table('products')->where('id', $variant)->update(['fashion_size' => '10', 'fashion_color' => 'Black']);
        $store = StorefrontSetting::create([
            'company_id' => $company->id, 'slug' => 'media-shop', 'store_name' => 'Media Shop',
            'custom_domain' => 'shop.media-detail.test', 'is_enabled' => true,
        ]);

        $editor = fn ($id) => route('online-store.media.update', $id);
        $this->actingAs($owner)->withSession(['current_tenant_id' => $company->id]);
        $this->get(route('online-store.settings'))->assertOk()->assertSee('Manage product photos and videos');
        $this->get(route('online-store.media', ['product' => $product]))->assertOk()->assertSee('Save gallery');
        $this->post($editor($foreign), ['_method' => 'PUT', 'photos' => [UploadedFile::fake()->image('foreign.png')]])->assertNotFound();
        $this->post($editor($product), ['_method' => 'PUT', 'photos' => [UploadedFile::fake()->image('view.png')]])
            ->assertSessionHasNoErrors()->assertRedirect(route('online-store.media', ['product' => $product]));

        $file = Product::withoutGlobalScopes()->findOrFail($product)->storefront_photos[0];
        $photo = route('storefront.media', [$store->slug, $product, $file]);
        $detail = route('storefront.products', [$store->slug, 'product' => $product, 'page' => 9]);
        $this->get($detail)->assertOk()->assertSee('store-product-detail', false)->assertSee($photo, false)
            ->assertSee('data-variant-value="Rust"', false)->assertSee('data-variant-value="10"', false)
            ->assertSee('data-product-price="21000"', false)->assertSee('0 pcs in stock')->assertDontSee('Foreign boots');
        $this->get(route('storefront.products', [$store->slug, 'product' => $foreign]))->assertNotFound();
        $this->get($photo)->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Cache-Control', 'max-age=86400, public');
        $this->get('http://shop.media-detail.test/store/products?product='.$product)
            ->assertOk()->assertSee('http://shop.media-detail.test/store/media/'.$product.'/'.$file, false);
        $this->get(route('storefront.media', [$store->slug, $foreign, $file]))->assertNotFound();

        $this->post($editor($product), ['_method' => 'PUT', 'remove_photos' => [$file]])->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing(Product::storefrontMediaPath($product, $file));
        $this->get($photo)->assertNotFound();
    }

    public function test_public_product_photos_are_cached_for_one_day(): void
    {
        Storage::fake('local');
        [$owner, $company] = $this->workspace('Cached Media Shop');
        $category = $this->category($owner->id, $company->id, 'Shoes');
        $productId = $this->product($owner->id, $company->id, $category, 'Ridge Boots', 'RIDGE-9', 5, 20000);
        $store = StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'cached-media-shop',
            'store_name' => 'Cached Media Shop',
            'is_enabled' => true,
        ]);
        $file = 'ridgeboots.png';
        Storage::disk('local')->put(Product::storefrontMediaPath($productId, $file), 'test image bytes');
        Product::withoutGlobalScopes()->findOrFail($productId)->forceFill([
            'storefront_photos' => [$file],
        ])->save();

        $this->get(route('storefront.media', [$store->slug, $productId, $file]))
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=86400, public');
    }

    public function test_storefront_accepts_a_short_video_and_rejects_a_longer_clip(): void
    {
        $finder = new ExecutableFinder;
        if (!($ffmpeg = $finder->find('ffmpeg')) || !$finder->find('ffprobe')) {
            $this->markTestSkipped('FFmpeg and ffprobe are required for real upload validation.');
        }

        Storage::fake('local');
        [$owner, $company] = $this->workspace('Video Shop');
        $product = $this->product($owner->id, $company->id, $this->category($owner->id, $company->id, 'Video'),
            'Video Product', 'VIDEO-1', 10, 20000);
        $store = StorefrontSetting::create([
            'company_id' => $company->id, 'slug' => 'video-shop', 'store_name' => 'Video Shop', 'is_enabled' => true,
        ]);
        $this->actingAs($owner)->withSession(['current_tenant_id' => $company->id]);
        $path = tempnam(sys_get_temp_dir(), 'spb-video-');
        try {
            foreach ([1, 31] as $seconds) {
                (new Process([$ffmpeg, '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', 'color=c=blue:s=32x32:r=2',
                    '-t', (string) $seconds, '-c:v', 'libx264', '-f', 'mp4', $path]))->mustRun();
                $response = $this->post(route('online-store.media.update', $product), [
                    '_method' => 'PUT', 'video' => new UploadedFile($path, 'clip.mp4', null, null, true),
                ]);
                if ($seconds === 1) {
                    $response->assertSessionHasNoErrors();
                    $file = Product::withoutGlobalScopes()->findOrFail($product)->storefront_video;
                } else {
                    $response->assertSessionHasErrors('video');
                }
            }
        } finally {
            unlink($path);
        }

        $video = route('storefront.media', [$store->slug, $product, $file]);
        $this->get(route('storefront.products', [$store->slug, 'product' => $product]))
            ->assertOk()->assertSee('<video controls playsinline preload="none"', false)->assertSee($video, false);
        $this->get($video, ['Range' => 'bytes=0-11'])->assertStatus(206)->assertHeader('Content-Type', 'video/mp4');
        $store->update(['is_enabled' => false]);
        $this->get($video)->assertNotFound();
    }

    public function test_store_homepage_has_four_product_slides_and_two_product_showcase(): void
    {
        [$user, $company] = $this->workspace('Gallery Store');
        $categoryId = $this->category($user->id, $company->id, 'Collection');
        $firstProductId = null;
        for ($number = 1; $number <= 11; $number++) {
            $productId = $this->product(
                $user->id,
                $company->id,
                $categoryId,
                sprintf('Gallery Product %02d', $number),
                sprintf('GAL-%03d', $number),
                5,
                1000 + $number
            );
            if ($number === 1) {
                $firstProductId = $productId;
            }
        }
        DB::table('products')->where('id', $firstProductId)->update([
            'brand' => 'Gallery Brand',
            'fashion_size' => 'Medium',
            'fashion_color' => 'Navy',
        ]);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'gallery-store',
            'store_name' => 'Gallery Store',
            'is_enabled' => true,
        ]);

        $homepage = $this->get(route('storefront.catalogue', 'gallery-store'))
            ->assertOk()
            ->assertSee('Product Gallery')
            ->assertSee(asset('css/storefront-theme.css'), false)
            ->assertSee('Featured in motion')
            ->assertSee('data-media-preview', false)
            ->assertSee('Product photo unavailable')
            ->assertSee('?product=', false)
            ->assertSee('Shop the collection')
            ->assertSee('data-page-count="3"', false)
            ->assertSee('data-products-per-page="4"', false)
            ->assertSee('data-carousel-next', false)
            ->assertSee('Two stand-out favourites')
            ->assertSee('animated-products-grid', false)
            ->assertSee('Gallery Product 01')
            ->assertSee('Gallery Product 10')
            ->assertSee('Gallery Product 11')
            ->assertSee(route('storefront.products', 'gallery-store'), false);
        $this->assertSame(3, substr_count($homepage->getContent(), 'data-carousel-slide role='));
        $this->assertSame(2, substr_count($homepage->getContent(), 'class="animated-product-card"'));

        $this->get(route('storefront.products', 'gallery-store'))
            ->assertOk()
            ->assertSee('Gallery Product 11')
            ->assertSee('Place Order & Reserve Stock')
            ->assertSee('Your Cart')
            ->assertSee('product-media', false)
            ->assertSee('product-meta', false)
            ->assertSee('Gallery Brand')
            ->assertSee('Size: Medium')
            ->assertSee('Colour: Navy')
            ->assertSee('product-purchase', false)
            ->assertSee('add-to-cart', false)
            ->assertSee('Add to cart')
            ->assertSee('smartprobook-cart-gallery-store');
    }

    public function test_store_navigation_and_empty_cart_are_available_on_each_public_page(): void
    {
        [, $company] = $this->workspace('Mobile Store');
        $company->update(['currency_code' => '₦']);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'mobile-store',
            'store_name' => 'Mobile Store',
            'is_enabled' => true,
        ]);

        foreach (['storefront.catalogue', 'storefront.products', 'storefront.about'] as $route) {
            $cartLink = $route === 'storefront.products'
                ? '#store-cart'
                : route('storefront.products', 'mobile-store').'#store-cart';
            $this->get(route($route, 'mobile-store'))
                ->assertOk()
                ->assertSee('class="store-cart-link" href="'.$cartLink.'"', false)
                ->assertSee('aria-controls="store-navigation"', false)
                ->assertSee('id="store-navigation"', false)
                ->assertSee('js/storefront-navigation.js')
                ->assertSeeInOrder([
                    "document.documentElement.classList.add('store-nav-enhanced')",
                    'css/storefront-theme.css',
                    'class="store-menu"',
                    'aria-controls="store-navigation"',
                    'id="store-navigation"',
                ], false)
                ->assertSee("document.documentElement.classList.remove('store-nav-enhanced')", false);
        }

        $this->get(route('storefront.products', 'mobile-store'))
            ->assertOk()
            ->assertSee('href="#store-cart"', false)
            ->assertSee('id="store-cart"', false)
            ->assertSee('const currency = "NGN";', false)
            ->assertSee('Your cart is empty.')
            ->assertSee('id="place-store-order" type="submit" disabled', false);
    }

    public function test_empty_store_hero_does_not_cover_welcome_content(): void
    {
        [$user, $company] = $this->workspace('Empty Hero Store');
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'empty-hero-store',
            'store_name' => 'Empty Hero Store',
            'is_enabled' => true,
        ]);

        $empty = $this->get(route('storefront.catalogue', 'empty-hero-store'))
            ->assertOk()
            ->assertSee('hero-inner hero-inner--empty', false)
            ->assertSee('Explore Product Gallery')
            ->assertSee('Our collection is being prepared')
            ->assertDontSee('<div class="hero-product-placeholder"', false);

        $this->assertSame(1, preg_match('/<header class="hero">.*?<\/header>/s', $empty->getContent(), $emptyHero));
        $this->assertStringNotContainsString('hero-product-placeholder', $emptyHero[0]);

        $category = $this->category($user->id, $company->id, 'Available');
        $this->product($user->id, $company->id, $category, 'Available Product', 'HERO-001', 2, 1000);
        $this->get(route('storefront.catalogue', 'empty-hero-store'))
            ->assertOk()
            ->assertDontSee('hero-inner hero-inner--empty', false)
            ->assertSee('Featured product')
            ->assertSee('<div class="hero-product-placeholder"', false)
            ->assertSee('Available Product');
    }

    public function test_business_owner_can_choose_one_of_eighteen_storefront_color_themes(): void
    {
        [$user, $company] = $this->workspace('Theme Store');
        $themes = StorefrontSetting::themes();
        $this->assertCount(18, $themes);
        $themeCss = file_get_contents(public_path('css/storefront-theme.css'));
        $this->assertIsString($themeCss);
        foreach ($themes as $key => $theme) {
            $selector = 'body[data-store-theme="'.$key.'"]';
            $this->assertSame(1, preg_match('/'.preg_quote($selector, '/').'\s*\{([^}]+)\}/', $themeCss, $palette));
            foreach (['primary', 'deep', 'accent'] as $color) {
                $this->assertStringContainsString('--theme-'.$color.': '.$theme[$color].';', $palette[1]);
            }
        }

        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'theme-store',
            'store_name' => 'Theme Store',
            'is_enabled' => true,
        ]);
        $settingsUrl = route('online-store.settings');

        $this->actingAs($user)
            ->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all']);

        $settingsPage = $this->get($settingsUrl)->assertOk()->assertSee('id="storeTheme"', false);
        foreach ($themes as $key => $theme) {
            $settingsPage->assertSee('value="'.$key.'"', false)->assertSee($theme['label']);
        }

        $this->put(route('online-store.settings.update'), [
                'slug' => 'theme-store',
                'store_name' => 'Theme Store',
                'store_theme' => 'mulberry',
                'is_enabled' => 1,
            ])
            ->assertSessionHasNoErrors();

        $successPage = $this->get($settingsUrl)
            ->assertOk()
            ->assertSee('Online store settings updated.');
        $successHtml = $successPage->getContent();
        $this->assertSame(1, preg_match_all('/<div class="alert alert-success alert-dismissible fade show"[^>]*data-flash-message/', $successHtml));
        $this->assertStringNotContainsString('spb-flash-popup-stack', $successHtml);

        $singleFlashPage = $this->withSession([
            'success' => 'Success alert marker',
            'error' => 'Error alert marker',
            'warning' => 'Warning alert marker',
            'info' => 'Info alert marker',
        ])->get($settingsUrl)
            ->assertOk()
            ->assertSee('Error alert marker');
        $singleFlashHtml = $singleFlashPage->getContent();
        $this->assertSame(1, preg_match_all('/<div class="alert alert-danger alert-dismissible fade show"[^>]*data-flash-message/', $singleFlashHtml));
        $this->assertStringNotContainsString('class="alert alert-success alert-dismissible fade show"', $singleFlashHtml);
        $this->assertStringNotContainsString('class="alert alert-warning alert-dismissible fade show"', $singleFlashHtml);
        $this->assertStringNotContainsString('class="alert alert-info alert-dismissible fade show"', $singleFlashHtml);

        $this->assertDatabaseHas('storefront_settings', [
            'company_id' => $company->id,
            'store_theme' => 'mulberry',
        ]);

        $this->get(route('storefront.catalogue', 'theme-store'))
            ->assertOk()
            ->assertSee(asset('css/storefront-theme.css'), false)
            ->assertSee('<body data-store-theme="mulberry">', false);
        $category = $this->category($user->id, $company->id, 'Theme products');
        $this->product($user->id, $company->id, $category, 'Theme Sneakers', 'THEME-1', 1, 1000);
        $this->get(route('storefront.products', 'theme-store'))
            ->assertOk()
            ->assertSee(asset('css/storefront-theme.css'), false)
            ->assertSee('<body data-store-theme="mulberry">', false)
            ->assertSee('class="store-product-path-current" aria-current="page">Theme Sneakers', false);
        $this->get(route('storefront.about', 'theme-store'))
            ->assertOk()
            ->assertSee(asset('css/storefront-theme.css'), false)
            ->assertSee('<body data-store-theme="mulberry">', false);

        $this->put(route('online-store.settings.update'), [
            'slug' => 'theme-store',
            'store_name' => 'Theme Store',
            'store_theme' => 'unsupported-theme',
            'is_enabled' => 1,
        ])->assertSessionHasErrors('store_theme');

        $this->assertDatabaseHas('storefront_settings', [
            'company_id' => $company->id,
            'store_theme' => 'mulberry',
        ]);
    }

    public function test_order_and_status_changes_send_whatsapp_cloud_template_notifications(): void
    {
        [$user, $company] = $this->workspace('WhatsApp Store');
        $categoryId = $this->category($user->id, $company->id, 'Clothing');
        $productId = $this->product($user->id, $company->id, $categoryId, 'Cotton Shirt', 'SHI-001', 8, 12000);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'whatsapp-store',
            'store_name' => 'WhatsApp Store',
            'owner_whatsapp_number' => '+2348012345678',
            'is_enabled' => true,
        ]);
        config()->set('services.whatsapp.access_token', 'test-cloud-token');
        config()->set('services.whatsapp.phone_number_id', '123456789');
        config()->set('services.whatsapp.api_version', 'v21.0');
        config()->set('services.whatsapp.order_template', 'smartprobook_order_notification');
        config()->set('services.whatsapp.template_language', 'en');
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.test']]], 200)]);

        $this->get(route('storefront.products', 'whatsapp-store'))
            ->assertOk()
            ->assertSee('Send purchase request to WhatsApp')
            ->assertSee('does not reserve stock')
            ->assertSee('wa.me/', false);

        $this->post(route('storefront.orders.store', 'whatsapp-store'), [
            'order_token' => '00000000-0000-4000-8000-000000000002',
            'customer_name' => 'Ada Buyer',
            'customer_phone' => '+2348099999999',
            'payment_method' => 'pickup',
            'items' => [$productId => 1],
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('store_order_success')
            ->assertSessionHas('store_whatsapp_link');

        $order = OnlineStoreOrder::withoutGlobalScopes()->firstOrFail();
        $this->assertDatabaseHas('online_store_orders', [
            'id' => $order->id,
            'whatsapp_notification_status' => 'sent',
        ]);
        $this->assertNotNull($order->fresh()->whatsapp_notified_at);

        $this->actingAs($user)
            ->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all'])
            ->patch(route('online-store.orders.update', $order), ['status' => 'confirmed'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('online_store_orders', [
            'id' => $order->id,
            'status' => 'confirmed',
            'whatsapp_notification_status' => 'sent',
        ]);
        Http::assertSentCount(2);
        Http::assertSent(fn (ClientRequest $request) =>
            str_contains($request->url(), '/v21.0/123456789/messages')
            && $request['template']['name'] === 'smartprobook_order_notification'
            && count($request['template']['components'][0]['parameters']) === 6
            && $request['to'] === '2348012345678'
        );
    }

    public function test_orders_use_the_business_owners_international_phone_for_whatsapp_when_no_override_is_set(): void
    {
        [$user, $company] = $this->workspace('Owner Contact Store');
        $user->forceFill(['phone' => '+2348012345678'])->save();
        $categoryId = $this->category($user->id, $company->id, 'Accessories');
        $productId = $this->product($user->id, $company->id, $categoryId, 'Travel Bag', 'BAG-001', 5, 8000);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'owner-contact-store',
            'store_name' => 'Owner Contact Store',
            'owner_whatsapp_number' => '+15551234567',
            'is_enabled' => true,
        ]);
        config()->set('services.whatsapp.access_token', 'test-cloud-token');
        config()->set('services.whatsapp.phone_number_id', '123456789');
        config()->set('services.whatsapp.api_version', 'v21.0');
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.owner']]], 200)]);

        $this->post(route('storefront.orders.store', 'owner-contact-store'), [
            'order_token' => '00000000-0000-4000-8000-000000000003',
            'customer_name' => 'Owner Fallback Buyer',
            'customer_phone' => '+2348099999999',
            'payment_method' => 'pickup',
            'items' => [$productId => 1],
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('store_whatsapp_link', fn ($link) => str_contains($link, 'wa.me/2348012345678'));

        Http::assertSent(fn (ClientRequest $request) => $request['to'] === '2348012345678');
        $this->assertDatabaseHas('online_store_orders', [
            'company_id' => $company->id,
            'whatsapp_notification_status' => 'sent',
        ]);
    }

    public function test_storefront_offers_whatsapp_only_when_owner_phone_is_local(): void
    {
        [$user, $company] = $this->workspace('Local Contact Store');
        $user->forceFill(['phone' => '08012345678'])->save();
        DB::table('companies')->where('id', $company->id)->update(['email' => 'orders@example.test']);
        $categoryId = $this->category($user->id, $company->id, 'Household');
        $productId = $this->product($user->id, $company->id, $categoryId, 'Storage Jar', 'JAR-001', 4, 3500);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'local-contact-store',
            'store_name' => 'Local Contact Store',
            'owner_whatsapp_number' => '+15551234567',
            'is_enabled' => true,
        ]);

        $this->get(route('storefront.products', 'local-contact-store'))
            ->assertOk()
            ->assertSee('Send purchase request to WhatsApp')
            ->assertDontSee('Send purchase request by SMS')
            ->assertDontSee('Email purchase request')
            ->assertDontSee('name="customer_email"', false);

        $this->post(route('storefront.orders.store', 'local-contact-store'), [
            'order_token' => '00000000-0000-4000-8000-000000000004',
            'customer_phone' => '08000000000',
            'items' => [$productId => 1],
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('store_whatsapp_link', fn ($link) => str_starts_with($link, 'https://wa.me/15551234567?text='))
            ->assertSessionMissing('store_sms_link')
            ->assertSessionMissing('store_email_link');
    }

    public function test_whatsapp_api_failure_does_not_discard_customer_order(): void
    {
        [$user, $company] = $this->workspace('WhatsApp Failure Store');
        $categoryId = $this->category($user->id, $company->id, 'Household');
        $productId = $this->product($user->id, $company->id, $categoryId, 'Storage Basket', 'BAS-001', 5, 2500);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'whatsapp-failure-store',
            'store_name' => 'WhatsApp Failure Store',
            'owner_whatsapp_number' => '+2348012345678',
            'is_enabled' => true,
        ]);
        config()->set('services.whatsapp.access_token', 'test-cloud-token');
        config()->set('services.whatsapp.phone_number_id', '123456789');
        config()->set('services.whatsapp.api_version', 'v21.0');
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Template unavailable']], 400)]);

        $this->post(route('storefront.orders.store', 'whatsapp-failure-store'), [
            'order_token' => '00000000-0000-4000-8000-000000000005',
            'customer_name' => 'Grace Customer',
            'customer_phone' => '+2348099999999',
            'payment_method' => 'pickup',
            'items' => [$productId => 1],
        ])->assertSessionHasNoErrors()->assertSessionHas('store_order_success');

        $this->assertDatabaseHas('online_store_orders', [
            'company_id' => $company->id,
            'customer_name' => 'Grace Customer',
            'status' => 'pending_confirmation',
            'whatsapp_notification_status' => 'failed',
        ]);
    }

    public function test_store_branch_stock_stays_in_sync_for_existing_and_new_orders(): void
    {
        [$user, $company] = $this->workspace('Dior Store');
        $branch = ['id' => 'branch-a', 'name' => 'Main Branch', 'is_active' => true];
        DB::table('settings')->insert([
            'key' => 'branches_json_company_' . $company->id,
            'value' => json_encode([$branch]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $categoryId = $this->category($user->id, $company->id, 'Fashion');
        $productId = $this->product($user->id, $company->id, $categoryId, 'Dior', 'DIOR-001', 27, 15000);
        DB::table('product_branch_stocks')->insert([
            'product_id' => $productId,
            'company_id' => $company->id,
            'branch_id' => $branch['id'],
            'branch_name' => $branch['name'],
            'quantity' => 30,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $store = StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'dior-online',
            'store_name' => 'Dior Store',
            'is_enabled' => true,
        ]);
        $legacyOrder = OnlineStoreOrder::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'order_number' => 'WEB-OLD-DIOR-001',
            'customer_name' => 'Previous Customer',
            'customer_phone' => '08000000000',
            'payment_method' => 'pickup',
            'status' => 'pending_confirmation',
            'subtotal' => 45000,
            'total_amount' => 45000,
        ]);
        DB::table('online_store_order_items')->insert([
            'online_store_order_id' => $legacyOrder->id,
            'product_id' => $productId,
            'product_name' => 'Dior',
            'quantity' => 3,
            'unit_price' => 15000,
            'line_total' => 45000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)
            ->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all'])
            ->get(route('online-store.settings'))
            ->assertOk()
            ->assertSee('Main Branch');

        $this->actingAs($user)
            ->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all'])
            ->put(route('online-store.settings.update'), [
                'slug' => $store->slug,
                'store_name' => $store->store_name,
                'store_theme' => 'classic',
                'stock_branch_id' => $branch['id'],
                'is_enabled' => 1,
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('storefront_settings', [
            'id' => $store->id,
            'stock_branch_id' => $branch['id'],
            'stock_branch_name' => $branch['name'],
        ]);
        $this->assertDatabaseHas('online_store_orders', [
            'id' => $legacyOrder->id,
            'branch_id' => $branch['id'],
            'branch_name' => $branch['name'],
        ]);
        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $productId,
            'branch_id' => $branch['id'],
            'quantity' => 27,
        ]);
        $this->get(route('storefront.catalogue', $store->slug))
            ->assertOk()
            ->assertSee('Dior')
            ->assertSee('27');

        $this->post(route('storefront.orders.store', $store->slug), [
            'order_token' => '00000000-0000-4000-8000-000000000006',
            'customer_name' => 'New Customer',
            'customer_phone' => '08000000001',
            'payment_method' => 'pickup',
            'items' => [$productId => 2],
        ])->assertSessionHasNoErrors();

        $newOrder = OnlineStoreOrder::withoutGlobalScopes()
            ->where('customer_name', 'New Customer')
            ->firstOrFail();
        $this->assertSame($branch['id'], $newOrder->branch_id);
        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $productId,
            'branch_id' => $branch['id'],
            'quantity' => 25,
        ]);
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 25, 'stock_quantity' => 25]);
        $this->assertDatabaseHas('inventory_history', [
            'product_id' => $productId,
            'branch_id' => $branch['id'],
            'type' => 'out',
            'quantity' => 2,
            'reference' => 'Online Store Order: ' . $newOrder->order_number,
        ]);

        $this->patch(route('online-store.orders.update', $newOrder), ['status' => 'cancelled'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('product_branch_stocks', [
            'product_id' => $productId,
            'branch_id' => $branch['id'],
            'quantity' => 27,
        ]);
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 27, 'stock_quantity' => 27]);
        $this->assertDatabaseHas('inventory_history', [
            'product_id' => $productId,
            'branch_id' => $branch['id'],
            'type' => 'in',
            'quantity' => 2,
            'reference' => 'Online Store Order Cancelled: ' . $newOrder->order_number,
        ]);
    }

    public function test_business_owner_has_a_direct_online_store_sidebar_link(): void
    {
        [$user, $company] = $this->workspace('Sidebar Store');

        $this->actingAs($user)
            ->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all'])
            ->get(route('online-store.settings'))
            ->assertOk()
            ->assertSee('href="' . route('online-store.settings') . '"', false);
    }

    public function test_company_wide_online_orders_remain_visible_when_a_branch_is_selected(): void
    {
        [$user, $company] = $this->workspace('Branch Scoped Store');
        $categoryId = $this->category($user->id, $company->id, 'Supplies');
        $productId = $this->product($user->id, $company->id, $categoryId, 'Branch Scope Item', 'BSI-001', 5, 500);
        $order = OnlineStoreOrder::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'order_number' => 'WEB-BRANCH-SCOPE-001',
            'customer_name' => 'Branch Scope Customer',
            'customer_phone' => '08000000000',
            'payment_method' => 'pickup',
            'status' => 'pending_confirmation',
            'subtotal' => 1000,
            'total_amount' => 1000,
        ]);
        $order->items()->create([
            'product_id' => $productId,
            'product_name' => 'Branch Scope Item',
            'sku' => 'BSI-001',
            'quantity' => 2,
            'unit_price' => 500,
            'line_total' => 1000,
        ]);
        config(['tenancy.enforce_scopes_in_console' => true]);

        $this->actingAs($user)
            ->withSession([
                'current_tenant_id' => $company->id,
                'active_branch_id' => 'branch-a',
                'active_branch_name' => 'Branch A',
                'active_branch_scope' => 'branch',
            ])
            ->get(route('online-store.settings'))
            ->assertOk()
            ->assertSee($order->order_number)
            ->assertSee($order->customer_name)
            ->assertSee('View ordered items')
            ->assertSee('Branch Scope Item')
            ->assertSee('Quantity: 2')
            ->assertSee('Line total');
    }

    public function test_cancelling_an_online_order_restores_reserved_stock(): void
    {
        [$user, $company] = $this->workspace('Cancellation Store');
        $categoryId = $this->category($user->id, $company->id, 'Supplies');
        $productId = $this->product($user->id, $company->id, $categoryId, 'Returnable Box', 'BOX-001', 10, 2500);
        DB::table('inventory_history')->insert([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'product_id' => $productId,
            'quantity' => 10,
            'type' => 'in',
            'reference' => 'Initial Stock',
            'created_at' => now()->subMinutes(2),
            'updated_at' => now()->subMinutes(2),
        ]);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'cancellation-store',
            'store_name' => 'Cancellation Store',
            'is_enabled' => true,
        ]);

        $this->post(route('storefront.orders.store', 'cancellation-store'), [
            'order_token' => '00000000-0000-4000-8000-000000000007',
            'customer_name' => 'Buyer One',
            'customer_phone' => '08000000000',
            'payment_method' => 'pickup',
            'items' => [$productId => 3],
        ])->assertSessionHasNoErrors();

        $order = OnlineStoreOrder::withoutGlobalScopes()->firstOrFail();
        DB::table('online_store_orders')->where('id', $order->id)->update([
            'created_at' => now()->subMinute(),
        ]);
        DB::table('products')->where('id', $productId)->update([
            'stock' => 10,
            'stock_quantity' => 7,
        ]);
        $this->actingAs($user)
            ->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all'])
            ->patch(route('online-store.orders.update', $order), ['status' => 'cancelled'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('online_store_orders', ['id' => $order->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 10, 'stock_quantity' => 10]);
        DB::table('inventory_history')
            ->where('product_id', $productId)
            ->where('reference', 'Online Store Order: ' . $order->order_number)
            ->delete();

        $this->get(route('inventory.history', $productId))
            ->assertOk()
            ->assertSee('Online Store Order: ' . $order->order_number)
            ->assertSee('Online Store Order Cancelled: ' . $order->order_number)
            ->assertViewHas('inventoryHistories', function ($histories) use ($order) {
                $movements = $histories->keyBy('reference');
                $outReference = 'Online Store Order: ' . $order->order_number;
                $inReference = 'Online Store Order Cancelled: ' . $order->order_number;

                return isset($movements[$outReference], $movements[$inReference])
                    && $movements[$outReference]->type === 'out'
                    && $movements[$inReference]->type === 'in'
                    && (float) $movements[$inReference]->running_balance === 10.0;
            });
    }

    public function test_fulfilling_an_online_order_posts_one_paid_web_sale_without_deducting_stock_again(): void
    {
        [$user, $company] = $this->workspace('Web Sales Store');
        $categoryId = $this->category($user->id, $company->id, 'Supplies');
        $productId = $this->product($user->id, $company->id, $categoryId, 'Web Order Item', 'WEB-001', 10, 2500);
        StorefrontSetting::create([
            'company_id' => $company->id,
            'slug' => 'web-sales-store',
            'store_name' => 'Web Sales Store',
            'is_enabled' => true,
        ]);

        $this->post(route('storefront.orders.store', 'web-sales-store'), [
            'order_token' => '00000000-0000-4000-8000-000000000009',
            'customer_name' => 'Web Buyer',
            'customer_phone' => '08000000000',
            'payment_method' => 'bank_transfer',
            'items' => [$productId => 3],
        ])->assertSessionHasNoErrors();

        $order = OnlineStoreOrder::withoutGlobalScopes()->firstOrFail();
        $this->actingAs($user)
            ->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all'])
            ->patch(route('online-store.orders.update', $order), ['status' => 'fulfilled'])
            ->assertRedirect()
            ->assertSessionHas('success', 'Online order status updated.')
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('online_store_orders', ['id' => $order->id, 'status' => 'fulfilled']);
        $this->patch(route('online-store.orders.update', $order), ['status' => 'fulfilled'])
            ->assertSessionHasNoErrors();

        $sale = Sale::withoutGlobalScopes()
            ->where('source_type', 'online_store_order')
            ->where('source_id', $order->id)
            ->firstOrFail();
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame('transfer', $sale->payment_method);
        $this->assertSame('web', $sale->payment_details['source']);
        $this->assertSame(7500.0, (float) $sale->total);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('payments', [
            'sale_id' => $sale->id,
            'amount' => 7500,
            'method' => 'Bank Transfer',
            'status' => 'Completed',
        ]);
        $receiptEntries = DB::table('transactions')
            ->where('related_id', $sale->id)
            ->where('related_type', Sale::class)
            ->where('transaction_type', Transaction::TYPE_RECEIPT)
            ->get();
        $this->assertCount(2, $receiptEntries);
        $this->assertSame(7500.0, (float) $receiptEntries->sum('debit'));
        $this->assertSame(7500.0, (float) $receiptEntries->sum('credit'));
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'product_id' => $productId,
            'qty' => 3,
            'stock_units' => 3,
            'total_price' => 7500,
        ]);
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 7, 'stock_quantity' => 7]);
        $this->assertDatabaseHas('inventory_history', [
            'product_id' => $productId,
            'type' => 'status',
            'quantity' => 0,
            'reference' => 'Online Store Order Fulfilled: ' . $order->order_number,
        ]);
        $this->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all'])
            ->get(route('inventory.history', $productId))
            ->assertOk()
            ->assertViewHas('inventoryHistories', function ($histories) use ($order) {
                $fulfilled = $histories->firstWhere('reference', 'Online Store Order Fulfilled: ' . $order->order_number);

                return $fulfilled
                    && $fulfilled->type === 'status'
                    && (float) $fulfilled->quantity === 0.0
                    && (float) $fulfilled->running_balance === 7.0;
            });

        $posSale = Sale::create([
            'company_id' => $company->id,
            'order_number' => 'POS-CHANNEL-TEST-001',
            'invoice_no' => 'POS-CHANNEL-TEST-001',
            'customer_name' => 'POS Buyer',
            'user_id' => $user->id,
            'terminal_id' => 'POS1',
            'subtotal' => 1000,
            'total' => 1000,
            'paid' => 1000,
            'amount_paid' => 1000,
            'balance' => 0,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'payment_details' => ['source' => 'pos'],
        ]);
        $posItem = [
            'sale_id' => $posSale->id,
            'product_id' => $productId,
            'quantity' => 1,
            'qty' => 1,
            'unit_price' => 1000,
            'subtotal' => 1000,
            'total_price' => 1000,
            'stock_units' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (Schema::hasColumn('sale_items', 'company_id')) {
            $posItem['company_id'] = $company->id;
        }
        DB::table('sale_items')->insert($posItem);

        $this->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all'])
            ->get(route('inventory.history', $productId))
            ->assertOk()
            ->assertViewHas('inventoryHistories', function ($histories) {
                $references = $histories->pluck('reference');

                return $references->contains('POS-CHANNEL-TEST-001')
                    && $references->filter(fn ($reference) => str_starts_with((string) $reference, 'Online Store Order:'))->count() === 1;
            });

        $webReport = $this->get(route('reports.sales', ['source' => 'web', 'payment_method' => 'transfer']))
            ->assertOk()
            ->assertViewHas('reportSummary', fn ($summary) => (float) $summary->quantity === 3.0 && (float) $summary->revenue === 7500.0);
        $webReport->assertSee('Channel: Online / Web');
        $this->get(route('reports.sales', ['payment_method' => 'web']))
            ->assertOk()
            ->assertViewHas('reportSummary', fn ($summary) => (float) $summary->quantity === 3.0 && (float) $summary->revenue === 7500.0);
        $this->get(route('reports.sales', ['source' => 'pos']))
            ->assertOk()
            ->assertViewHas('reportSummary', fn ($summary) => (float) $summary->quantity === 1.0 && (float) $summary->revenue === 1000.0);
        $this->get(route('reports.sales', ['source' => 'other']))
            ->assertOk()
            ->assertViewHas('reportSummary', fn ($summary) => (float) $summary->quantity === 0.0 && (float) $summary->revenue === 0.0);

        $this->get(route('user.dashboard'))
            ->assertOk()
            ->assertViewHas('periodSales', fn ($periodSales) => (float) $periodSales['today']['revenue'] === 8500.0);
        $this->get(route('online-store.settings'))
            ->assertOk()
            ->assertSee('Paid · Sale ' . $sale->invoice_no);
    }

    public function test_foreign_workspace_cannot_update_an_online_order(): void
    {
        [$owner, $ownerCompany] = $this->workspace('Order Owner');
        [$other, $otherCompany] = $this->workspace('Other Workspace');
        $order = OnlineStoreOrder::withoutGlobalScopes()->create([
            'company_id' => $ownerCompany->id,
            'order_number' => 'WEB-FOREIGN-001',
            'customer_name' => 'Customer',
            'customer_phone' => '08000000000',
            'payment_method' => 'pickup',
            'status' => 'pending_confirmation',
            'subtotal' => 1000,
            'total_amount' => 1000,
        ]);

        $this->actingAs($other)
            ->withSession(['current_tenant_id' => $otherCompany->id, 'active_branch_scope' => 'all'])
            ->patch(route('online-store.orders.update', $order), ['status' => 'fulfilled'])
            ->assertNotFound();

        $this->assertSame('pending_confirmation', $order->fresh()->status);
    }

    private function workspace(string $name): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::withoutGlobalScope('tenant')->create([
            'user_id' => $user->id,
            'owner_id' => $user->id,
            'name' => $name,
            'status' => 'active',
            'plan' => 'Enterprise Yearly',
            'currency_code' => 'NGN',
        ]);
        $user->forceFill(['company_id' => $company->id])->save();
        return [$user, $company];
    }

    private function category(int $userId, int $companyId, string $name): int
    {
        return DB::table('categories')->insertGetId([
            'company_id' => $companyId,
            'user_id' => $userId,
            'name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function product(int $userId, int $companyId, int $categoryId, string $name, string $sku, int $stock, float $price): int
    {
        return DB::table('products')->insertGetId([
            'user_id' => $userId,
            'company_id' => $companyId,
            'category_id' => $categoryId,
            'name' => $name,
            'sku' => $sku,
            'price' => $price,
            'purchase_price' => 5000,
            'stock' => $stock,
            'stock_quantity' => $stock,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
