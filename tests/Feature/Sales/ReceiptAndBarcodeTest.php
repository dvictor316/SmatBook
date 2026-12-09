<?php

namespace Tests\Feature\Sales;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Setting;
use App\Models\User;
use App\Support\ReceiptCompanyProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReceiptAndBarcodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_receipts_never_fall_back_to_another_business_shared_address_or_footer(): void
    {
        $company = Company::create([
            'name' => 'New Demo Workspace',
            'industry' => 'retail',
            'plan' => 'Enterprise',
        ]);
        Setting::updateOrCreate(['key' => 'address_line_1'], ['value' => 'Legacy Business Address']);
        Setting::updateOrCreate(['key' => 'company_address'], ['value' => 'Legacy Business Address']);
        Setting::updateOrCreate(['key' => 'receipt_footer'], ['value' => 'Legacy Business Footer']);

        $this->assertSame('', ReceiptCompanyProfile::address($company));
        $this->assertSame('Thank you for your patronage.', ReceiptCompanyProfile::footer($company));
    }

    public function test_invoice_prints_show_previous_debt_and_combined_customer_balance(): void
    {
        $company = Company::create(['name' => 'Balance Invoice Company', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $customer = Customer::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'customer_name' => 'Balance Customer',
            'phone' => '+2348064646306',
            'balance' => 1000000,
        ]);
        $sale = Sale::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->customer_name,
            'invoice_no' => 'BALANCE-INVOICE-500K',
            'subtotal' => 500000,
            'total' => 500000,
            'paid' => 0,
            'amount_paid' => 0,
            'balance' => 500000,
            'payment_status' => 'unpaid',
        ]);
        $productId = DB::table('products')->insertGetId([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'name' => 'Balance Test Product',
            'sku' => 'BALANCE-WHATSAPP-1',
            'price' => 500000,
            'purchase_price' => 250000,
            'stock' => 1,
            'stock_quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('sale_items')->insert([
            'sale_id' => $sale->id,
            'product_id' => $productId,
            'product_name' => 'Balance Test Product',
            'qty' => 1,
            'unit_price' => 500000,
            'subtotal' => 500000,
            'total_price' => 500000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)->withoutMiddleware()
            ->get(route('sales.invoice.print', $sale->id))
            ->assertOk()
            ->assertSee('WhatsApp')
            ->assertSee(route('sales.invoice.receipt-pdf', $sale->id), false)
            ->assertDontSee('wa.me')
            ->assertSee('Previous Customer Balance')
            ->assertSee('1,000,000')
            ->assertSee('Customer Balance Due')
            ->assertSee('1,500,000');

        $this->get(route('sales.invoice.print', ['id' => $sale->id, 'format' => 'thermal', 'paper' => 80]))
            ->assertOk()
            ->assertSee('WhatsApp')
            ->assertSee(route('sales.invoice.receipt-pdf', $sale->id), false)
            ->assertDontSee('wa.me')
            ->assertSee('Previous Balance')
            ->assertSee('Current Invoice Balance')
            ->assertSee('Total Customer Balance')
            ->assertSee('1,500,000');

        $this->withViewErrors([])->get(route('sales.show', $sale->id))
            ->assertOk()
            ->assertSee('WhatsApp')
            ->assertSee(route('sales.invoice.receipt-pdf', $sale->id), false)
            ->assertDontSee('wa.me');
        $this->get(route('invoice-details', ['id' => $sale->id]))
            ->assertOk()
            ->assertSee('WhatsApp');
        $this->get(route('invoice-details-admin', ['id' => $sale->id]))
            ->assertOk()
            ->assertSee('WhatsApp');
        $this->get(route('invoice-details.print', ['id' => $sale->id]))
            ->assertOk()
            ->assertSee('WhatsApp')
            ->assertSee('Previous Customer Balance')
            ->assertSee('Customer Balance Due')
            ->assertSee('1,500,000');

        $pdfResponse = $this->get(route('sales.invoice.receipt-pdf', $sale->id));
        $pdfResponse->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition', 'attachment; filename="receipt-'.$sale->id.'.pdf"');
        $this->assertStringStartsWith('%PDF-', $pdfResponse->getContent());
    }

    public function test_editing_invoice_keeps_legacy_items_and_prints_saved_lines(): void
    {
        $company = Company::create(['name' => 'Legacy Invoice Company', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $customer = Customer::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'customer_name' => 'Legacy Invoice Customer',
        ]);
        $sale = Sale::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->customer_name,
            'invoice_no' => 'LEGACY-INVOICE-ITEMS',
            'subtotal' => 1000,
            'total' => 1000,
            'paid' => 0,
            'amount_paid' => 0,
            'balance' => 1000,
            'payment_status' => 'unpaid',
        ]);
        $productId = DB::table('products')->insertGetId([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'name' => 'Consultation Service',
            'sku' => 'LEGACY-INVOICE-ITEMS',
            'price' => 500,
            'purchase_price' => 0,
            'stock' => 10,
            'stock_quantity' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('sale_items')->insert([
            'sale_id' => $sale->id,
            'product_id' => $productId,
            'product_name' => 'Consultation Service',
            'qty' => 2,
            'unit_price' => 500,
            'subtotal' => 1000,
            'total_price' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection()->getPdo()->sqliteCreateFunction(
            'GREATEST',
            static fn (...$values) => max($values)
        );

        $this->actingAs($user)->withoutMiddleware()->withViewErrors([])
            ->withSession(['current_tenant_id' => $company->id])
            ->get(route('invoices.edit', $sale->id))
            ->assertOk()
            ->assertSee('Consultation Service')
            ->assertSee('name="items[0][qty]" class="form-control qty-input" value="2"', false);

        $updateResponse = $this->from(route('invoices.edit', $sale->id))->put(route('invoices.update', $sale->id), [
            'customer_id' => $customer->id,
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(),
            'items' => [[
                'product_id' => $productId,
                'name' => 'Consultation Service',
                'qty' => 2,
                'rate' => 500,
                'discount' => 0,
                'tax' => 0,
            ]],
            'total_amount' => 1000,
            'expenses' => 0,
        ]);
        if ($updateResponse->getSession()->has('error')) {
            $this->fail((string) $updateResponse->getSession()->get('error'));
        }
        $updateResponse->assertRedirect(route('invoices.index'));

        $this->assertDatabaseHas('activities', [
            'sale_id' => $sale->id,
            'user_id' => $user->id,
        ]);
        $this->get(route('invoice-details-admin', $sale->id))
            ->assertOk()
            ->assertSee('Invoice edited. Total: 1000.00 -> 1000.00. Previous: Consultation Service:2 x 500.00.')
            ->assertSee('id="activity-timeline"', false);
        $this->get(route('inventory.history', $productId))
            ->assertOk()
            ->assertSee(route('invoice-details-admin', $sale->id).'#activity-timeline', false)
            ->assertSee('Edited invoice');

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'product_name' => 'Consultation Service',
            'qty' => 2,
        ]);
        $this->get(route('invoice-details.print', ['id' => $sale->id]))
            ->assertOk()
            ->assertSee('Consultation Service');

        DB::table('sales')->where('id', $sale->id)->update(['deleted_at' => now()]);
        $this->get(route('invoice-details-admin', $sale->id))->assertNotFound();
        $this->get(route('inventory.history', $productId))
            ->assertOk()
            ->assertDontSee(route('invoice-details-admin', $sale->id).'#activity-timeline', false);
    }

    public function test_invoice_edit_paths_update_inventory_and_print_the_saved_receipt_lines(): void
    {
        $company = Company::create(['name' => 'Invoice Stock Edit Company', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $branch = app(\App\Support\ActiveBranchResolver::class)->resolveDefaultBranch($user);
        $customer = Customer::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'customer_name' => 'Invoice Stock Customer',
        ]);
        $sale = Sale::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->customer_name,
            'invoice_no' => 'INVOICE-STOCK-EDIT',
            'subtotal' => 4500,
            'total' => 4500,
            'paid' => 0,
            'amount_paid' => 0,
            'balance' => 4500,
            'payment_status' => 'unpaid',
        ]);
        $productId = DB::table('products')->insertGetId([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'name' => 'Invoice Stock Product',
            'sku' => 'INVOICE-STOCK-EDIT',
            'price' => 500,
            'purchase_price' => 200,
            'stock' => 40,
            'stock_quantity' => 40,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('sale_items')->insert([
            'sale_id' => $sale->id,
            'product_id' => $productId,
            'product_name' => 'Invoice Stock Product',
            'qty' => 9,
            'stock_units' => 9,
            'unit_price' => 500,
            'subtotal' => 4500,
            'total_price' => 4500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('inventory_history')->insert([
            'company_id' => $company->id,
            'product_id' => $productId,
            'user_id' => $user->id,
            'quantity' => 9,
            'type' => 'out',
            'reference' => 'Sales',
            'remarks' => json_encode(['sale_id' => $sale->id, 'invoice_no' => $sale->invoice_no]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection()->getPdo()->sqliteCreateFunction(
            'GREATEST',
            static fn (...$values) => max($values)
        );

        $this->actingAs($user)->withoutMiddleware()->withViewErrors([])
            ->withSession([
                'current_tenant_id' => $company->id,
                'active_branch_id' => $branch['id'],
                'active_branch_name' => $branch['name'],
            ])
            ->put(route('invoices.update', $sale->id), [
                'customer_id' => $customer->id,
                'invoice_date' => now()->toDateString(),
                'due_date' => now()->addDays(30)->toDateString(),
                'action' => 'send',
                'status' => 'Unpaid',
                'items' => [[
                    'product_id' => $productId,
                    'name' => 'Invoice Stock Product',
                    'qty' => 4,
                    'rate' => 500,
                    'discount' => 0,
                    'tax' => 0,
                ]],
                'total_amount' => 2000,
                'expenses' => 0,
            ])->assertRedirect(route('invoices.index'))->assertSessionHas('success');

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'product_id' => $productId,
            'product_name' => 'Invoice Stock Product',
            'qty' => 4,
        ]);
        $this->assertDatabaseHas('inventory_history', [
            'company_id' => $company->id,
            'product_id' => $productId,
            'quantity' => 5,
            'type' => 'in',
            'reference' => 'Invoice Edit',
        ]);
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 45, 'stock_quantity' => 45]);
        $this->assertDatabaseHas('product_branch_stocks', [
            'company_id' => $company->id,
            'product_id' => $productId,
            'branch_id' => $branch['id'],
            'quantity' => 45,
        ]);
        $this->assertSame(
            45.0,
            app(\App\Support\BranchInventoryService::class)->getAvailableStock(
                \App\Models\Product::findOrFail($productId),
                $branch
            )
        );
        $this->assertSame(
            4.0,
            (float) DB::table('inventory_history')
                ->where('product_id', $productId)
                ->selectRaw("SUM(CASE WHEN type = 'in' THEN quantity ELSE -quantity END) as net_movement")
                ->value('net_movement') * -1
        );
        $this->put(route('invoices.update', $sale->id), [
            'customer_id' => $customer->id,
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(),
            'action' => 'send',
            'status' => 'Unpaid',
            'items' => [[
                'product_id' => $productId,
                'name' => 'Invoice Stock Product',
                'qty' => 4,
                'rate' => 500,
                'discount' => 0,
                'tax' => 0,
            ]],
            'total_amount' => 2000,
            'expenses' => 0,
        ])->assertRedirect(route('invoices.index'))->assertSessionHas('success');
        $this->assertSame(1, DB::table('inventory_history')
            ->where('product_id', $productId)
            ->where('reference', 'Invoice Edit')
            ->count());
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 45, 'stock_quantity' => 45]);
        $this->get(route('sales.invoice.print', ['id' => $sale->id, 'format' => 'thermal', 'paper' => 80]))
            ->assertOk()
            ->assertSee('Invoice Stock Product')
            ->assertSee('4 pcs');
        $this->get(route('sales.showPos'))
            ->assertOk()
            ->assertSee('data-stock="45"', false);

        $this->put(route('sales.update', $sale->id), [
            'customer_id' => $customer->id,
            'items' => [[
                'product_id' => $productId,
                'quantity' => 3,
                'rate' => 500,
                'discount' => 0,
                'price_level' => 'retail',
                'unit_type' => 'unit',
            ]],
        ])->assertRedirect(route('sales.index'))->assertSessionHas('success');
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale->id,
            'product_id' => $productId,
            'qty' => 3,
            'stock_units' => 3,
        ]);
        $this->assertSame(2, DB::table('inventory_history')
            ->where('product_id', $productId)
            ->where('reference', 'Invoice Edit')
            ->count());
        $this->assertDatabaseHas('inventory_history', [
            'company_id' => $company->id,
            'product_id' => $productId,
            'quantity' => 1,
            'type' => 'in',
            'reference' => 'Invoice Edit',
        ]);
        $this->assertDatabaseHas('products', ['id' => $productId, 'stock' => 46, 'stock_quantity' => 46]);
        $this->assertDatabaseHas('product_branch_stocks', [
            'company_id' => $company->id,
            'product_id' => $productId,
            'branch_id' => $branch['id'],
            'quantity' => 46,
        ]);
        $this->get(route('sales.showPos'))
            ->assertOk()
            ->assertSee('data-stock="46"', false);
    }

    public function test_sale_details_preserve_trailing_zero_quantities_and_show_saved_cost_price(): void
    {
        $company = Company::create(['name' => 'Sale Details Company', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $sale = Sale::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'invoice_no' => 'DETAILS-QUANTITY-001',
            'subtotal' => 730000,
            'total' => 730000,
            'paid' => 0,
            'amount_paid' => 0,
            'balance' => 730000,
            'payment_status' => 'unpaid',
        ]);
        $productId = DB::table('products')->insertGetId([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'name' => 'Carton Quantity Product',
            'sku' => 'DETAILS-QUANTITY-001',
            'price' => 14600,
            'purchase_price' => 10000,
            'stock' => 100,
            'stock_quantity' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $productId,
            'product_name' => 'Carton Quantity Product',
            'qty' => 50,
            'unit_type' => 'carton',
            'stock_units' => 50,
            'unit_price' => 14600,
            'unit_cost' => 10000,
            'subtotal' => 730000,
            'total_price' => 730000,
        ]);

        $this->actingAs($user)->withoutMiddleware()->withViewErrors([])
            ->get(route('sales.show', $sale->id))
            ->assertOk()
            ->assertSee('Qty')
            ->assertSee('Cost Price')
            ->assertSee('50')
            ->assertSee('ctn')
            ->assertSee('₦10,000')
            ->assertSee('₦730,000');
    }

    public function test_payment_receipt_shows_customer_balance_after_payment_across_invoices(): void
    {
        $company = Company::create(['name' => 'Balance Receipt Company', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $customer = Customer::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'customer_name' => 'Receipt Balance Customer',
            'balance' => 200000,
        ]);
        $openingSale = Sale::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->customer_name,
            'invoice_no' => 'OPENING-BAL-' . $customer->id,
            'subtotal' => 1000000,
            'total' => 1000000,
            'paid' => 800000,
            'amount_paid' => 800000,
            'balance' => 200000,
            'payment_status' => 'partial',
        ]);
        Sale::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->customer_name,
            'invoice_no' => 'CURRENT-INVOICE-500K',
            'subtotal' => 500000,
            'total' => 500000,
            'paid' => 0,
            'amount_paid' => 0,
            'balance' => 500000,
            'payment_status' => 'unpaid',
        ]);
        $payment = Payment::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'created_by' => $user->id,
            'customer_id' => $customer->id,
            'sale_id' => $openingSale->id,
            'amount' => 800000,
            'method' => 'Cash',
            'status' => 'Completed',
        ]);
        $this->assertNotNull($payment->id);

        $this->actingAs($user)->withoutMiddleware()
            ->get(route('payments.receipt', $payment->id))
            ->assertOk()
            ->assertSee('Customer Balance After Payment')
            ->assertSee('700,000');
    }

    public function test_company_profile_address_is_used_for_standard_and_thermal_sales_receipts(): void
    {
        $company = Company::create([
            'name' => 'Receipt Company',
            'address' => 'Katsina Street',
            'industry' => 'retail',
            'plan' => 'Enterprise',
        ]);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        Setting::create(['key' => 'company_address', 'value' => 'Katsina Street']);
        $sale = Sale::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'invoice_no' => 'ADDRESS-TEST-1',
            'customer_name' => 'Receipt Customer',
            'subtotal' => 1000,
            'total' => 1000,
            'paid' => 1000,
            'amount_paid' => 1000,
            'balance' => 0,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);
        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'Receipt SKU Category',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $productId = DB::table('products')->insertGetId([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'name' => 'Receipt Item',
            'sku' => 'RECEIPT-SKU-001',
            'price' => 1000,
            'purchase_price' => 500,
            'stock' => 1,
            'stock_quantity' => 1,
            'category_id' => $categoryId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $productId,
            'product_name' => 'Receipt Item',
            'qty' => 1,
            'unit_price' => 1000,
            'subtotal' => 1000,
            'total_price' => 1000,
        ]);

        $this->actingAs($user)->withoutMiddleware()
            ->post(route('settings.update'), [
                'address_line_1' => '14 Market Road',
                'address_line_2' => 'Suite 3',
                'company_city' => 'Lagos',
                'company_state' => 'Lagos State',
                'company_pincode' => '100001',
                'company_country' => 'Nigeria',
                'receipt_footer' => 'Thank you from Receipt Company!',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('settings', [
            'key' => 'address_line_1_company_'.$company->id,
            'value' => '14 Market Road',
        ]);
        $this->assertDatabaseHas('settings', [
            'key' => 'receipt_footer_company_'.$company->id,
            'value' => 'Thank you from Receipt Company!',
        ]);
        $this->get(route('invoice-settings'))
            ->assertOk()
            ->assertSee('Receipt Footer Message')
            ->assertSee('Thank you from Receipt Company!');

        $this->get(route('sales.invoice.print', $sale->id))
            ->assertOk()
            ->assertSee('14 Market Road')
            ->assertSee('Lagos State')
            ->assertDontSee('Katsina Street');

        $thermalReceipt = $this->get(route('sales.invoice.print', [
            'id' => $sale->id,
            'format' => 'thermal',
            'paper' => 80,
        ]));
        $thermalReceipt->assertOk()
            ->assertSee('14 Market Road')
            ->assertSee('Thank you from Receipt Company!')
            ->assertSee('Arial, Helvetica, sans-serif')
            ->assertDontSee('Katsina Street')
            ->assertDontSee('RECEIPT-SKU-001')
            ->assertDontSee('SKU:')
            ->assertDontSee('size: 80mm auto');
    }

    public function test_pos_barcode_input_commits_the_scanned_code_on_enter(): void
    {
        $company = Company::create(['name' => 'POS Company', 'industry' => 'retail', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);

        $response = $this->actingAs($user)->withoutMiddleware()->get(route('sales.showPos'));
        $response->assertOk()
            ->assertSee('Scan barcode, then press Enter')
            ->assertSee('event.key !== \'Enter\'', false)
            ->assertSee('commitVanillaBarcodeScan(barcodeInput.value);', false);
    }
}
