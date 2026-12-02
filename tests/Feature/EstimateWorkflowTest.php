<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class EstimateWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(): array
    {
        $company = Company::create(['name' => 'Estimate Business', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $this->actingAs($user)->withoutMiddleware()->withSession([
            'current_tenant_id' => $company->id,
            'active_branch_id' => 'hq',
            'active_branch_name' => 'Headquarters',
        ]);
        view()->share('errors', new ViewErrorBag());

        return [$company, $user];
    }

    public function test_estimate_form_has_searchable_customer_and_product_selectors(): void
    {
        $this->workspace();

        $this->get(route('estimates.create'))
            ->assertOk()
            ->assertSee('select2.min.css')
            ->assertSee('select2.min.js')
            ->assertSee('id="estimate-customer" class="form-select estimate-searchable-select"', false)
            ->assertSee('data-placeholder="Search customers"', false)
            ->assertSee('class="form-select estimate-product estimate-searchable-select"', false)
            ->assertSee('data-placeholder="Search products"', false)
            ->assertSee('class="form-control estimate-qty"', false)
            ->assertSee('.estimate-items-table td:nth-child(3) { min-width: 92px; width: 92px; }', false)
            ->assertSee('.estimate-items-table td:nth-child(4) { min-width: 180px; width: 180px; }', false)
            ->assertSee('.estimate-items-table .estimate-rate { min-width: 180px; width: 100%; }', false)
            ->assertSee('class="estimate-totals mt-4"', false)
            ->assertDontSee('<aside class="estimate-panel">', false);
    }

    public function test_accepted_estimate_preserves_whole_and_fractional_rates_until_invoice_is_saved(): void
    {
        [$company, $user] = $this->workspace();
        $customer = Customer::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'customer_name' => 'Estimate Credit Customer',
        ]);

        $this->post(route('estimates.store'), [
            'estimate_number' => 'EST-PRICING-001',
            'customer_id' => $customer->id,
            'issue_date' => '2026-12-02',
            'expiry_date' => '2026-12-16',
            'status' => 'Accepted',
            'items' => [
                ['name' => 'Fractional priced item', 'quantity' => 1, 'rate' => '199999.96', 'discount' => 0, 'tax' => 0],
                ['name' => 'Whole priced item', 'quantity' => 1, 'rate' => '200000', 'discount' => 0, 'tax' => 0],
            ],
        ])->assertRedirect(route('estimates.index'));

        $estimate = Estimate::where('estimate_number', 'EST-PRICING-001')->firstOrFail();
        $this->assertEquals(199999.96, $estimate->items[0]['rate']);
        $this->assertEquals(200000, $estimate->items[1]['rate']);
        $this->assertDatabaseCount('sales', 0);

        $this->get(route('estimates.convert-invoice', $estimate->id))
            ->assertRedirect(route('add-invoice'))
            ->assertSessionHas('quotation_prefill.items.0.rate', '199999.96')
            ->assertSessionHas('quotation_prefill.items.1.rate', '200000.00');
        $this->assertDatabaseCount('sales', 0);
    }
}
