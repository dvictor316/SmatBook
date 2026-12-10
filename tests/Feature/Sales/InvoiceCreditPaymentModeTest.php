<?php

namespace Tests\Feature\Sales;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\User;
use App\Support\SalesPaymentModeFilter;
use App\Support\StockValuation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class InvoiceCreditPaymentModeTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(): array
    {
        $company = Company::create(['name' => 'Credit Invoice Business', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $customer = Customer::create(['company_id' => $company->id, 'user_id' => $user->id, 'customer_name' => 'Credit Customer', 'balance' => 0]);
        $this->actingAs($user)->withoutMiddleware()->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'branch', 'active_branch_id' => 'hq', 'active_branch_name' => 'Headquarters']);
        DB::connection()->getPdo()->sqliteCreateFunction('GREATEST', fn (...$values) => max($values));

        return [$company, $user, $customer];
    }

    private function invoicePayload(Customer $customer, int $productId): array
    {
        return ['customer_id' => $customer->id, 'invoice_date' => now()->toDateString(), 'total_amount' => 1000,
            'action' => 'send', 'status' => 'Unpaid', 'items' => [['product_id' => $productId, 'name' => 'Invoice Product', 'qty' => 1, 'rate' => 1000]]];
    }

    private function product(Company $company, User $user): int
    {
        return DB::table('products')->insertGetId(['company_id' => $company->id, 'user_id' => $user->id,
            'name' => 'Invoice Product', 'sku' => 'CREDIT-PRODUCT', 'price' => 1000, 'purchase_price' => 500,
            'stock' => 10, 'stock_quantity' => 10, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function sale(Company $company, User $user, Customer $customer, string $method, float $paid = 0): Sale
    {
        return Sale::create(['company_id' => $company->id, 'user_id' => $user->id, 'customer_id' => $customer->id,
            'invoice_no' => 'MODE-'.fake()->unique()->numerify('######'), 'customer_name' => $customer->customer_name,
            'subtotal' => 1000, 'total' => 1000, 'paid' => $paid, 'amount_paid' => $paid, 'balance' => 1000 - $paid,
            'payment_method' => $method, 'payment_status' => $paid > 0 ? 'paid' : 'unpaid']);
    }

    public function test_unpaid_invoice_is_saved_as_credit_and_prints_credit_on_standard_and_thermal_receipts(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $payload = $this->invoicePayload($customer, $this->product($company, $user));
        $response = $this->post(route('invoices.store'), $payload);
        $this->assertNull(session('error'), (string) session('error'));
        $response->assertSessionHasNoErrors()->assertSessionHas('success');
        $sale = Sale::where('company_id', $company->id)->sole();
        $this->assertSame('credit', $sale->payment_method);
        $this->assertSame(0.0, (float) $sale->amount_paid);
        $this->assertSame(1000.0, (float) $sale->balance);
        $this->assertSame(500.0, (float) $sale->items()->sole()->unit_cost);
        $this->assertSame('Credit', $sale->payment_report_label);
        $this->get(route('invoices.index'))
            ->assertOk()
            ->assertSee(route('invoice-details-admin.print', ['id' => $sale->id, 'autoprint' => 1]), false)
            ->assertDontSee('target="_blank" rel="noopener"', false);
        $this->get(route('sales.invoice.print', $sale->id))->assertOk()->assertSee('Credit');
        $this->get(route('sales.invoice.print', ['id' => $sale->id, 'format' => 'thermal']))->assertOk()->assertSee('CREDIT');
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_invoice_rejects_restricted_price_level_for_staff_without_role_permission(): void
    {
        [$company, $owner, $customer] = $this->workspace();
        $cashier = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);
        $payload = $this->invoicePayload($customer, $this->product($company, $owner));
        $payload['items'][0]['price_level'] = 'special';

        $this->actingAs($cashier)
            ->post(route('invoices.store'), $payload)
            ->assertSessionHasErrors(['items.0.price_level']);

        $this->assertDatabaseCount('sales', 0);
    }

    public function test_invoice_at_the_customer_credit_limit_is_allowed(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $customer->update(['credit_limit' => 1000]);
        $payload = $this->invoicePayload($customer, $this->product($company, $user));

        $this->post(route('invoices.store'), $payload)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success')
            ->assertSessionMissing('credit_limit_warning');

        $this->assertDatabaseCount('sales', 1);
        $this->assertSame(1000.0, (float) Sale::query()->sole()->balance);
    }

    public function test_invoice_that_would_exceed_customer_credit_limit_is_blocked(): void
    {
        [$company, $user, $customer] = $this->workspace();
        Notification::fake();
        $customer->update(['credit_limit' => 1000]);
        $this->sale($company, $user, $customer, 'credit');
        $payload = $this->invoicePayload($customer, $this->product($company, $user));
        $payload['total_amount'] = 1;
        $payload['items'][0]['rate'] = 125;

        $this->post(route('invoices.store'), $payload)
            ->assertSessionHas('credit_limit_warning', fn (array $warning) => $warning['blocked'] === true
                && (float) $warning['projected_outstanding'] === 1125.0);

        $this->assertDatabaseCount('sales', 1);
    }

    public function test_invoice_credit_limit_uses_the_balance_after_wallet_credit(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $customer->update(['credit_limit' => 500]);
        app(\App\Services\CustomerWalletService::class)->recordDeposit(
            $customer,
            600,
            'TEST-WALLET-DEPOSIT',
            'test:wallet:deposit:invoice-credit-limit'
        );
        $this->post(route('invoices.store'), $this->invoicePayload($customer, $this->product($company, $user)))
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(400.0, (float) Sale::query()->sole()->balance);
        $this->assertSame(0.0, (float) $customer->fresh()->wallet_balance);
    }

    public function test_pos_checks_other_branch_debt_and_rolls_back_a_sale_over_the_credit_limit(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $customer->forceFill(['branch_id' => 'hq', 'branch_name' => 'Headquarters', 'credit_limit' => 1500])->save();
        $existing = $this->sale($company, $user, $customer, 'credit');
        $existing->forceFill(['branch_id' => 'other', 'branch_name' => 'Other Branch'])->save();
        $product = $this->product($company, $user);
        DB::table('products')->where('id', $product)->update(['branch_id' => 'hq', 'branch_name' => 'Headquarters']);

        $payload = [
            'customer_id' => $customer->id,
            'payment_method' => 'Credit', 'total' => 1000, 'paid' => 0,
            'client_sale_id' => 'credit-approval-attempt',
            'items' => [['id' => $product, 'qty' => 1, 'price' => 1000, 'unitType' => 'unit', 'stockUnits' => 1]],
        ];
        $response = $this->postJson(route('sales.store'), $payload)
            ->assertUnprocessable()->assertJsonPath('credit_limit_warning.projected_outstanding', 2000)
            ->assertJsonPath('credit_approval_status', 'pending');
        $this->assertStringContainsString('Contact the Admin for approval.', $response->json('message'));
        $id = $response->json('credit_approval_id');
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseHas('products', ['id' => $product, 'stock' => 10]);
        $this->postJson(route('sales.store'), $payload)->assertUnprocessable()->assertJsonPath('credit_approval_id', $id);
        $this->assertDatabaseCount('pos_credit_approvals', 1);
        $review = route('pos.credit-approvals.review', $id);
        $this->post($review, ['decision' => 'approved'])->assertForbidden();

        $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $company->update(['owner_id' => $admin->id]);
        $this->actingAs($admin)->get(route('pos.credit-approvals.index'))->assertOk()
            ->assertSee('Credit Customer')->assertSee('Invoice Product');
        $this->post($review, ['decision' => 'approved'])->assertSessionHas('success');

        $this->actingAs($user);
        $changed = $payload;
        $changed['items'][0]['qty'] = 2;
        $this->postJson(route('sales.store'), $changed)->assertUnprocessable()->assertJsonPath('credit_approval_status', 'pending');
        $approved = $this->postJson(route('sales.store'), $payload)->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('pos_credit_approvals', [
            'id' => $id, 'status' => 'used', 'sale_id' => $approved->json('sale_id'), 'reviewed_by' => $admin->id,
        ]);
        $this->postJson(route('sales.store'), $payload)->assertOk()->assertJsonPath('already_synced', true);
        $this->assertDatabaseCount('sales', 2);
        $this->assertDatabaseHas('products', ['id' => $product, 'stock' => 9]);
    }

    public function test_pos_credit_sale_can_apply_wallet_credit_and_leave_only_the_remainder_as_receivable(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $product = $this->product($company, $user);
        app(\App\Services\CustomerWalletService::class)->recordDeposit(
            $customer,
            300,
            'POS-CREDIT-WALLET-DEPOSIT',
            'test:wallet:deposit:pos-credit'
        );

        $response = $this->postJson(route('sales.store'), [
            'customer_id' => $customer->id,
            'payment_method' => 'Credit',
            'total' => 1000,
            'paid' => 0,
            'wallet_amount' => 300,
            'client_sale_id' => 'wallet-credit-pos-sale',
            'items' => [[
                'id' => $product, 'qty' => 1, 'price' => 1000,
                'unitType' => 'unit', 'stockUnits' => 1,
            ]],
        ])->assertOk()->assertJsonPath('success', true);

        $sale = Sale::findOrFail($response->json('sale_id'));
        $this->assertSame(300.0, (float) $sale->amount_paid);
        $this->assertSame(700.0, (float) $sale->balance);
        $this->assertSame(0.0, app(\App\Services\CustomerWalletService::class)->balance($customer->fresh()));
        $this->assertDatabaseHas('payments', [
            'sale_id' => $sale->id,
            'source' => 'customer_wallet_application',
            'wallet_amount' => 300,
        ]);
    }

    public function test_pos_advance_payment_pays_a_sale_from_the_customer_wallet(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $product = $this->product($company, $user);
        app(\App\Services\CustomerWalletService::class)->recordDeposit(
            $customer,
            1200,
            'POS-WALLET-DEPOSIT',
            'test:wallet:deposit:pos-wallet-only'
        );

        $response = $this->postJson(route('sales.store'), [
            'customer_id' => $customer->id,
            'payment_method' => 'Wallet',
            'total' => 1000,
            'paid' => 0,
            'wallet_amount' => 1000,
            'client_sale_id' => 'wallet-only-pos-sale',
            'items' => [[
                'id' => $product, 'qty' => 1, 'price' => 1000,
                'unitType' => 'unit', 'stockUnits' => 1,
            ]],
        ])->assertOk()->assertJsonPath('success', true);

        $sale = Sale::findOrFail($response->json('sale_id'));
        $this->assertSame('paid', $sale->payment_status);
        $this->assertSame('Customer Wallet', $sale->payment_method);
        $this->assertSame(1000.0, (float) $sale->amount_paid);
        $this->assertSame(200.0, app(\App\Services\CustomerWalletService::class)->balance($customer->fresh()));
        $this->assertDatabaseHas('payments', [
            'sale_id' => $sale->id,
            'source' => 'customer_wallet_application',
            'wallet_amount' => 1000,
        ]);
    }

    public function test_pos_advance_payment_rejects_an_insufficient_wallet_without_saving_sale(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $product = $this->product($company, $user);
        app(\App\Services\CustomerWalletService::class)->recordDeposit(
            $customer,
            500,
            'POS-WALLET-INSUFFICIENT',
            'test:wallet:deposit:pos-wallet-insufficient'
        );

        $this->postJson(route('sales.store'), [
            'customer_id' => $customer->id,
            'payment_method' => 'Wallet',
            'total' => 1000,
            'paid' => 0,
            'wallet_amount' => 500,
            'items' => [[
                'id' => $product, 'qty' => 1, 'price' => 1000,
                'unitType' => 'unit', 'stockUnits' => 1,
            ]],
        ])->assertUnprocessable()->assertJsonPath('success', false);

        $this->assertDatabaseCount('sales', 0);
        $this->assertSame(500.0, app(\App\Services\CustomerWalletService::class)->balance($customer->fresh()));
        $this->assertDatabaseHas('products', ['id' => $product, 'stock' => 10]);
    }

    public function test_pos_cart_price_override_is_saved_as_the_sale_unit_price(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $customer->forceFill(['branch_id' => 'hq', 'branch_name' => 'Headquarters'])->save();
        $productId = $this->product($company, $user);
        DB::table('products')->where('id', $productId)->update(['branch_id' => 'hq', 'branch_name' => 'Headquarters']);

        $response = $this->postJson(route('sales.store'), [
            'customer_id' => $customer->id,
            'payment_method' => 'Credit',
            'total' => 875,
            'paid' => 0,
            'items' => [[
                'id' => $productId,
                'qty' => 1,
                'price' => 875,
                'unitType' => 'unit',
                'stockUnits' => 1,
            ]],
        ]);
        $this->assertSame(200, $response->status(), $response->getContent());
        $response->assertJsonPath('success', true);

        $saleId = (int) $response->json('sale_id');
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $saleId,
            'product_id' => $productId,
            'unit_price' => 875,
        ]);
        $this->assertDatabaseHas('sales', ['id' => $saleId, 'subtotal' => 875, 'total' => 875]);
    }

    public function test_pos_selected_price_level_is_saved_with_the_sale_item(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $customer->forceFill(['branch_id' => 'hq', 'branch_name' => 'Headquarters'])->save();
        $productId = $this->product($company, $user);
        DB::table('products')->where('id', $productId)->update([
            'branch_id' => 'hq',
            'branch_name' => 'Headquarters',
            'wholesale_price' => 750,
        ]);
        ProductUnit::create([
            'company_id' => $company->id, 'product_id' => $productId, 'user_id' => $user->id,
            'unit_name' => 'pcs', 'unit_symbol' => 'pcs', 'conversion_factor' => 1,
            'selling_price' => 1000, 'wholesale_price' => 0, 'status' => 'active',
        ]);
        $this->actingAs(User::factory()->create([
            'company_id' => $company->id,
            'role' => 'cashier',
            'permissions_override' => ['sales.pricing.select_wholesale'],
        ]));

        $response = $this->postJson(route('sales.store'), [
            'customer_id' => $customer->id,
            'payment_method' => 'Credit',
            'total' => 750,
            'paid' => 0,
            'items' => [[
                'id' => $productId,
                'qty' => 1,
                'price' => 1000,
                'unitType' => 'pcs',
                'stockUnits' => 1,
                'priceLevel' => 'wholesale',
                'priceLevelLabel' => 'Wholesale',
            ]],
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $response->json('sale_id'),
            'product_id' => $productId,
            'unit_price' => 750,
            'price_level' => 'wholesale',
        ]);
    }

    public function test_pos_rejects_restricted_price_level_for_staff_without_role_permission(): void
    {
        [$company, $owner, $customer] = $this->workspace();
        $customer->forceFill(['branch_id' => 'hq', 'branch_name' => 'Headquarters'])->save();
        $productId = $this->product($company, $owner);
        $cashier = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);

        $this->actingAs($cashier)->postJson(route('sales.store'), [
            'customer_id' => $customer->id,
            'payment_method' => 'Credit',
            'total' => 1000,
            'paid' => 0,
            'items' => [[
                'id' => $productId,
                'qty' => 1,
                'price' => 1000,
                'unitType' => 'unit',
                'stockUnits' => 1,
                'priceLevel' => 'special',
            ]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.priceLevel']);

        $this->assertDatabaseCount('sales', 0);
    }

    public function test_pos_checkout_uses_the_catalog_price_for_the_selected_product_and_quantity(): void
    {
        [$company, $owner, $customer] = $this->workspace();
        $company->update(['owner_id' => $owner->id]);
        $customer->forceFill(['branch_id' => 'hq', 'branch_name' => 'Headquarters'])->save();
        $productId = $this->product($company, $owner);
        $otherProduct = Product::create([
            'company_id' => $company->id, 'user_id' => $owner->id, 'name' => 'Other Product',
            'sku' => 'OTHER-LIST-PRODUCT', 'price' => 1000, 'purchase_price' => 500,
        ]);
        DB::table('products')->where('id', $productId)->update(['branch_id' => 'hq', 'branch_name' => 'Headquarters']);
        $list = PriceList::create([
            'company_id' => $company->id, 'name' => 'Volume prices', 'code' => 'POS-VOLUME',
            'type' => 'discount', 'adjustment_value' => 10, 'is_active' => true,
        ]);
        $list->items()->create(['product_id' => $productId, 'unit_price' => 0, 'min_quantity' => 1]);
        $list->items()->create(['product_id' => $productId, 'unit_price' => 750, 'min_quantity' => 2]);
        $restricted = PriceList::create([
            'company_id' => $company->id, 'name' => 'Other product only', 'code' => 'POS-OTHER',
            'type' => 'discount', 'adjustment_value' => 25, 'is_active' => true,
        ]);
        $restricted->items()->create(['product_id' => $otherProduct->id, 'unit_price' => 750, 'min_quantity' => 1]);

        foreach ([
            ['list', $list->id, 1, 900, 'list'],
            ['list', $list->id, 2, 750, 'list'],
            ['list', $restricted->id, 1, 1000, 'retail'],
            ['wholesale', null, 1, 1000, 'retail'],
            ['special', null, 1, 1000, 'retail'],
        ] as [$level, $listId, $qty, $expectedPrice, $expectedLevel]) {
            $sale = $this->postJson(route('sales.store'), [
                'customer_id' => $customer->id, 'payment_method' => 'Credit', 'total' => $expectedPrice * $qty, 'paid' => 0,
                'items' => [[
                    'id' => $productId, 'qty' => $qty, 'price' => 200, 'manualPrice' => false,
                    'unitType' => 'unit', 'priceLevel' => $level, 'priceListId' => $listId,
                ]],
            ])->assertOk()->assertJsonPath('success', true);

            $this->assertDatabaseHas('sale_items', [
                'sale_id' => $sale->json('sale_id'), 'unit_price' => $expectedPrice, 'price_level' => $expectedLevel,
                'price_list_id' => $expectedLevel === 'list' ? $listId : null,
            ]);
        }
    }

    public function test_editing_and_cloning_an_unpaid_sale_cannot_bypass_the_customer_credit_limit(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $customer->update(['credit_limit' => 1200]);
        $sale = $this->sale($company, $user, $customer, 'credit');
        $sale->forceFill(['branch_id' => 'hq', 'branch_name' => 'Headquarters'])->save();
        $product = $this->product($company, $user);

        $this->putJson(route('sales.update', $sale->id), [
            'customer_id' => $customer->id, 'final_total' => 1000,
            'items' => [['product_id' => $product, 'quantity' => 1, 'rate' => 1500]],
        ])->assertUnprocessable()->assertJsonPath('errors.customer_id.0', 'This sale would exceed the customer credit limit by 300.00.');
        $this->getJson(route('sales.clone', $sale->id))
            ->assertUnprocessable()->assertJsonValidationErrors('customer_id');
        $this->assertDatabaseCount('sales', 1);
        $this->assertSame(1000.0, (float) $sale->fresh()->balance);

        $this->put(route('sales.update', $sale->id), [
            'customer_id' => $customer->id, 'final_total' => 1000,
            'items' => [['product_id' => $product, 'quantity' => 1, 'rate' => 1100]],
        ])->assertSessionHasNoErrors()->assertRedirect(route('sales.index'));
        $this->assertSame(1100.0, (float) $sale->fresh()->balance);
    }

    public function test_invoice_can_be_saved_and_redirected_to_print_view(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $payload = $this->invoicePayload($customer, $this->product($company, $user));
        $payload['action'] = 'print';

        $response = $this->post(route('invoices.store'), $payload);
        $sale = Sale::where('company_id', $company->id)->sole();

        $response->assertSessionHasNoErrors()
            ->assertRedirect(route('sales.invoice.print', ['id' => $sale->id, 'autoprint' => 1]));
        $this->assertSame(1000.0, (float) $sale->balance);
        $this->get(route('sales.invoice.print', ['id' => $sale->id, 'autoprint' => 1]))
            ->assertOk()
            ->assertSee('const autoPrintReceipt = true;', false)
            ->assertSee('function closePrintPage()', false)
            ->assertSee('window.location.replace(printReturnUrl)', false)
            ->assertSee('Customer Balance Due');
    }

    public function test_raised_invoice_shows_and_snapshots_previous_customer_balance(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $this->sale($company, $user, $customer, 'credit');
        $response = $this->post(route('invoices.store'), $this->invoicePayload($customer, $this->product($company, $user)));
        $sale = Sale::where('company_id', $company->id)->latest('id')->firstOrFail();

        $response->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(1000.0, (float) data_get($sale->payment_details, 'previous_customer_balance'));

        $this->get(route('sales.invoice.print', $sale->id))
            ->assertOk()
            ->assertSee('Previous Customer Balance')
            ->assertSee('Current Invoice Balance')
            ->assertSee('Customer Balance Due')
            ->assertSee('2,000');
        $this->get(route('invoice-details', $sale->id))
            ->assertOk()
            ->assertSee('Previous Customer Balance')
            ->assertSee('Current Invoice Balance')
            ->assertSee('Customer Balance Due')
            ->assertSee('2,000');
        $this->get(route('invoice-details-admin', $sale->id))
            ->assertOk()
            ->assertSee('Previous Customer Balance')
            ->assertSee('Current Invoice Balance')
            ->assertSee('Customer Balance Due')
            ->assertSee('2,000');
    }

    public function test_invoice_print_posting_resolves_a_branch_when_all_branches_are_selected(): void
    {
        [$company, $user, $customer] = $this->workspace();
        session()->forget(['active_branch_id', 'active_branch_name']);
        session(['active_branch_scope' => 'all']);

        $payload = $this->invoicePayload($customer, $this->product($company, $user));
        $payload['action'] = 'print';
        $response = $this->post(route('invoices.store'), $payload);
        $this->assertNull(session('error'), (string) session('error'));
        $sale = Sale::where('company_id', $company->id)->sole();

        $response->assertSessionHasNoErrors()
            ->assertRedirect(route('sales.invoice.print', ['id' => $sale->id, 'autoprint' => 1]));
        $this->assertNotEmpty($sale->branch_id);
    }

    public function test_invoice_sells_standalone_carton_and_values_remaining_stock_at_carton_cost(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $productId = $this->product($company, $user);
        DB::table('products')->where('id', $productId)->update([
            'base_unit_name' => 'pcs',
            'unit_type' => 'carton',
            'units_per_carton' => 0,
            'stock' => 4,
            'stock_quantity' => 4,
        ]);
        DB::table('settings')->insert([
            'key' => 'branches_json_company_'.$company->id,
            'value' => json_encode([['id' => 'hq', 'name' => 'Headquarters']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_branch_stocks')->insert([
            'company_id' => $company->id,
            'product_id' => $productId,
            'branch_id' => 'hq',
            'branch_name' => 'Headquarters',
            'quantity' => 4,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('product_units')->insert([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'product_id' => $productId,
            'unit_name' => 'pcs',
            'unit_symbol' => 'pcs',
            'conversion_factor' => 1,
            'is_base_unit' => true,
            'is_purchase_unit' => true,
            'is_default_sales_unit' => true,
            'is_sales_unit' => true,
            'purchase_price' => 500,
            'selling_price' => 1000,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $product = Product::findOrFail($productId);
        $this->assertSame('carton', $product->salesUnitConfiguration()['options'][0]['name']);
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 4]);
        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $productId, 'branch_id' => 'hq', 'quantity' => 4]);
        $invoicePage = $this->withViewErrors([])->get(route('sales.create'))->assertOk();
        $this->assertStringContainsString(
            '"name":"carton"',
            html_entity_decode($invoicePage->getContent(), ENT_QUOTES | ENT_HTML5)
        );

        $payload = $this->invoicePayload($customer, $productId);
        $payload['items'][0]['unit_type'] = 'carton';
        $response = $this->post(route('invoices.store'), $payload);
        $this->assertNull(session('error'), (string) session('error'));
        $response->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertDatabaseHas('product_branch_stocks', ['product_id' => $productId, 'branch_id' => 'hq', 'quantity' => 3]);
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 3, 'stock_quantity' => 3]);
        $valuation = app(StockValuation::class)->summary(
            app(StockValuation::class)->rowsQuery($company->id, $user->id, [
                'scope' => 'branch',
                'id' => 'hq',
                'name' => 'Headquarters',
            ])
        );
        $this->assertSame(1500.0, $valuation['value']);
    }

    public function test_existing_unpaid_manual_send_and_cash_rows_display_as_credit_without_rewriting_financial_data(): void
    {
        [$company, $user, $customer] = $this->workspace();
        foreach (['manual', 'send', 'cash', 'credit'] as $method) {
            $sale = $this->sale($company, $user, $customer, $method);
            $this->assertSame('Credit', $sale->payment_mode_label);
            $this->assertSame('Credit', $sale->payment_report_label);
            $this->assertSame($method, $sale->fresh()->payment_method);
        }
        $paidCash = $this->sale($company, $user, $customer, 'cash', 1000);
        $this->assertSame('Cash', $paidCash->payment_mode_label);
        $unknownPaid = $this->sale($company, $user, $customer, 'manual', 1000);
        $this->assertSame('Payment not specified', $unknownPaid->payment_mode_label);
    }

    public function test_cash_filters_exclude_unpaid_legacy_cash_invoices_and_credit_filter_finds_them(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $credit = $this->sale($company, $user, $customer, 'cash');
        $cash = $this->sale($company, $user, $customer, 'cash', 1000);
        $cashQuery = Sale::query();
        SalesPaymentModeFilter::apply($cashQuery, 'cash');
        $this->assertSame([$cash->id], $cashQuery->pluck('id')->all());
        $creditQuery = Sale::query();
        SalesPaymentModeFilter::apply($creditQuery, 'credit');
        $this->assertSame([$credit->id], $creditQuery->pluck('id')->all());
    }

    public function test_editing_an_invoice_preserves_actual_receipts_and_payment_account_details(): void
    {
        [$company, $user, $customer] = $this->workspace();
        $productId = $this->product($company, $user);
        $payload = $this->invoicePayload($customer, $productId);
        $this->post(route('invoices.store'), $payload)->assertSessionHas('success');
        $sale = Sale::where('company_id', $company->id)->sole();
        $sale->update(['payment_method' => 'transfer', 'amount_paid' => 300, 'paid' => 300, 'balance' => 700,
            'payment_details' => ['transfer_account_id' => 123, 'transfer_account_name' => 'UBA Bank']]);
        Payment::create(['company_id' => $company->id, 'user_id' => $user->id, 'created_by' => $user->id,
            'sale_id' => $sale->id, 'customer_id' => $customer->id, 'amount' => 300, 'method' => 'Bank Transfer', 'status' => 'Completed']);
        $payload['status'] = 'Partially paid';
        $this->put(route('invoices.update', $sale->id), $payload)->assertSessionHasNoErrors()->assertSessionHas('success');
        $sale->refresh();
        $this->assertSame('transfer', $sale->payment_method);
        $this->assertSame(300.0, (float) $sale->amount_paid);
        $this->assertSame(700.0, (float) $sale->balance);
        $this->assertSame('UBA Bank', $sale->payment_details['transfer_account_name']);
        $this->assertSame('Bank Transfer', $sale->load('payments')->payment_mode_label);
    }
}
