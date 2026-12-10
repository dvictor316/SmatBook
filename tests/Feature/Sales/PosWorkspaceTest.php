<?php

namespace Tests\Feature\Sales;

use App\Models\Account;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_pos_schema_introspection_is_bounded_per_request(): void
    {
        $company = Company::create(['name' => 'POS Schema Cache', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $this->actingAs($user)->withoutMiddleware()->withSession([
            'current_tenant_id' => $company->id,
            'active_branch_id' => 'hq',
            'active_branch_name' => 'Headquarters',
        ]);

        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $this->get(route('sales.showPos'))->assertOk();
            $schemaQueries = collect(DB::getQueryLog())
                ->filter(fn (array $query) => preg_match('/information_schema|sqlite_master|pragma_(table_info|table_xinfo)/i', $query['query']))
                ->count();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertGreaterThan(0, $schemaQueries, 'The POS request should record schema metadata queries.');
        $this->assertLessThanOrEqual(60, $schemaQueries, "POS schema metadata queries were not effectively cached ({$schemaQueries}).");
    }

    public function test_sell_and_checkout_screens_share_the_existing_payment_controls(): void
    {
        $company = Company::create(['name' => 'Workspace Retail', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $this->actingAs($user)->withoutMiddleware()->withSession([
            'current_tenant_id' => $company->id,
            'active_branch_id' => 'hq',
            'active_branch_name' => 'Headquarters',
        ]);
        $walletCustomer = new Customer();
        $walletCustomer->forceFill([
            'company_id' => $company->id, 'user_id' => $user->id,
            'branch_id' => 'hq', 'branch_name' => 'Headquarters',
            'customer_name' => 'Wallet Customer', 'phone' => '08055550123',
            'wallet_balance' => 750, 'balance' => 0,
        ])->save();
        app(\App\Services\CustomerWalletService::class)->recordDeposit(
            $walletCustomer,
            750,
            'POS-WALLET-SEED',
            'test:wallet:deposit:pos-workspace'
        );
        Account::create([
            'company_id' => $company->id, 'name' => 'Cash Drawer', 'code' => 'CASH',
            'type' => Account::TYPE_ASSET, 'sub_type' => 'Cash', 'is_active' => true,
        ]);
        foreach (['Peak Milk 400g', 'Groundnut Oil 1.5L', 'Chocolate Cookies', 'Breakfast Cereal', 'Orange Juice', 'Premium Rice'] as $index => $name) {
            Product::create([
                'company_id' => $company->id, 'user_id' => $user->id,
                'branch_id' => 'hq', 'branch_name' => 'Headquarters',
                'name' => $name, 'sku' => 'ITEM-'.$index, 'barcode' => '00012345678'.$index,
                'stock' => 50, 'price' => 2000 + $index * 500,
                'retail_price' => 2000 + $index * 500, 'purchase_price' => 1000,
            ]);
        }
        $response = $this->get(route('sales.showPos'))->assertOk();
        $html = $response->getContent();
        $dom = new \DOMDocument();
        @$dom->loadHTML($html);
        $xpath = new \DOMXPath($dom);
        foreach (['amount-paid', 'process-btn', 'customer-select', 'customer-search-input', 'product-select', 'quick-search', 'grand-total', 'pos-search-guide'] as $id) {
            $this->assertSame(1, $xpath->query('//*[@id="'.$id.'"]')->length, $id.' must remain unique');
        }
        $this->assertSame('pos-product-search-suggestions', $xpath->query('//*[@id="quick-search"]')->item(0)->getAttribute('aria-controls'));
        $this->assertSame('pos-customer-search-suggestions', $xpath->query('//*[@id="customer-search-input"]')->item(0)->getAttribute('aria-controls'));
        $this->assertSame(1, $xpath->query('//*[@id="customer-select"]/option[@data-phone="08055550123"]')->length);
        $this->assertStringContainsString('pos-live-search.js', $html);
        $this->assertSame(1, $xpath->query('//*[@id="pos-checkout-screen"]//*[@id="process-btn"]')->length);
        $this->assertSame(0, $xpath->query('//*[@id="pos-sell-screen"]//*[@id="amount-paid"]')->length);
        $this->assertSame(6, $xpath->query('//*[@id="product-grid"]/*[@role="button"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="pos-add-customer"]')->length);
        $this->assertStringContainsString('class="cart-price-toggle"', $html);
        $this->assertStringContainsString('class="cart-price-editor" hidden', $html);
        $this->assertStringContainsString('cart-price-level-select', $html);
        $this->assertStringContainsString('Special Discount', $html);
        $this->assertSame(1, $xpath->query('//*[@id="pos-offline-lock-email" and not(@readonly)]')->length);
        $this->assertStringContainsString('(not configured)', $html);
        if ($preview = getenv('POS_PREVIEW_PATH')) {
            file_put_contents($preview, $html);
        }
    }

    public function test_cashier_can_select_only_price_levels_granted_by_the_role(): void
    {
        $company = Company::create(['name' => 'Price Group Access', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $cashier = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);
        $this->actingAs($cashier)->withoutMiddleware()->withSession([
            'current_tenant_id' => $company->id,
            'active_branch_id' => 'hq',
            'active_branch_name' => 'Headquarters',
        ]);

        $readPriceLevels = static function (string $html): array {
            $dom = new \DOMDocument();
            @$dom->loadHTML($html);
            $xpath = new \DOMXPath($dom);

            $levels = [];
            foreach ($xpath->query('//*[@id="price-tier"]/option') as $option) {
                $levels[$option->getAttribute('value')] = $option->hasAttribute('disabled');
            }

            return $levels;
        };

        $deniedLevels = $readPriceLevels($this->get(route('sales.showPos'))->assertOk()->getContent());
        $this->assertTrue($deniedLevels['wholesale']);
        $this->assertTrue($deniedLevels['special']);

        $cashier->update([
            'permissions_override' => [
                'sales.pricing.select_wholesale',
                'sales.pricing.select_special',
            ],
        ]);
        $grantedLevels = $readPriceLevels($this->get(route('sales.showPos'))->assertOk()->getContent());
        $this->assertFalse($grantedLevels['wholesale']);
        $this->assertFalse($grantedLevels['special']);
    }

    public function test_staff_cart_price_editor_uses_the_company_price_edit_setting(): void
    {
        $company = Company::create(['name' => 'Staff POS Pricing', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);
        $this->actingAs($user)->withoutMiddleware()->withSession([
            'current_tenant_id' => $company->id,
            'active_branch_id' => 'hq',
            'active_branch_name' => 'Headquarters',
        ]);

        $this->get(route('sales.showPos'))->assertOk()
            ->assertDontSee('class="cart-price-toggle"', false);

        Setting::create([
            'key' => 'pos_allow_staff_price_edit_company_'.$company->id,
            'value' => '1',
        ]);

        $this->get(route('sales.showPos'))->assertOk()
            ->assertSee('class="cart-price-toggle"', false)
            ->assertSee('editPrice: true', false);
    }

    public function test_cashier_can_add_a_customer_and_is_directed_to_admin_for_missing_cash_account(): void
    {
        $company = Company::create(['name' => 'Cashier Customer Retail', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier',
            'permissions_override' => ['sales.sales.create', 'customers.customers.view']]);
        $this->actingAs($user)->withoutMiddleware()->withSession([
            'current_tenant_id' => $company->id, 'active_branch_id' => 'hq', 'active_branch_name' => 'Headquarters',
        ]);
        $response = $this->get(route('sales.showPos'))->assertOk()
            ->assertSee('Contact your administrator to create a cash account for this branch.')
            ->assertSee('id="pos-add-customer"', false)
            ->assertSee('showDenyButton: true', false);
        $dom = new \DOMDocument();
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(0, $xpath->query('//*[@id="pos-cash-account-wrap"]//a')->length);
        if ($preview = getenv('POS_NO_CASH_PREVIEW_PATH')) file_put_contents($preview, $response->getContent());
        $result = $this->postJson(route('customers.store'), ['customer_name' => 'Counter Customer', 'phone' => '08012345678'])
            ->assertCreated()->assertJsonPath('customer.name', 'Counter Customer');
        $this->assertDatabaseHas('customers', ['id' => $result->json('customer.id'), 'company_id' => $company->id, 'branch_id' => 'hq']);
        $this->assertDatabaseCount('sales', 0);
        $user->update(['permissions_override' => ['customers.customers.view']]);
        $this->get(route('sales.showPos'))->assertOk()->assertDontSee('id="pos-add-customer"', false)
            ->assertSee('showDenyButton: false', false);
    }

}
