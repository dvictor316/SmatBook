<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckPlanAccess;
use App\Http\Middleware\EnforceDeviceSessionLimit;
use App\Http\Middleware\EnsureHotelTenant;
use App\Http\Middleware\ForceLogoutExpiredSession;
use App\Http\Middleware\RequireActiveBranch;
use App\Http\Middleware\SubscriptionActive;
use App\Http\Middleware\VerifyTenantSession;
use App\Models\Account;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Purchase;
use App\Models\Quotation;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Vendor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class PermissionsAndOpeningBalanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            CheckPlanAccess::class, EnforceDeviceSessionLimit::class, ForceLogoutExpiredSession::class,
            RequireActiveBranch::class, SubscriptionActive::class, VerifyTenantSession::class, EnsureHotelTenant::class,
        ]);
    }

    private function workspace(string $role = 'cashier', ?array $permissions = []): array
    {
        $company = Company::create(['name' => 'Permission Test', 'plan' => 'Enterprise']);
        $user = User::factory()->create(['company_id' => $company->id, 'role' => $role, 'permissions_override' => $permissions]);
        $this->actingAs($user)->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all']);

        return [$user, $company];
    }

    public function test_dashboard_and_stock_routes_enforce_revoked_permissions_for_staff(): void
    {
        $this->workspace('cashier');
        $this->getJson(route('user.dashboard'))->assertForbidden();
        $this->getJson(route('workspace.business.dashboard'))->assertForbidden();
        $this->postJson(route('inventory.adjust'), ['type' => 'in', 'quantity' => 10])->assertForbidden();
        $this->postJson(route('inventory.Products.store'), ['stock' => 10])->assertForbidden();
        $this->postJson(route('inventory.Products.import'))->assertForbidden();
    }

    public function test_product_creation_does_not_grant_opening_stock_access(): void
    {
        $this->workspace('cashier', ['inventory.products.create']);
        $this->postJson(route('inventory.Products.store'), ['stock_cartons' => 2])->assertForbidden();
        $this->postJson(route('inventory.Products.import'))->assertForbidden();
    }

    public function test_individual_report_permission_does_not_grant_access_to_other_reports(): void
    {
        $this->workspace('cashier', ['reports.sales_report.view']);

        $this->get(route('reports.hub'))->assertOk();
        $this->getJson(route('reports.purchase'))->assertForbidden();
    }

    public function test_revoked_purchase_permissions_block_module_pages_and_actions(): void
    {
        $this->workspace('cashier', []);

        foreach ([
            ['getJson', route('purchases.index')],
            ['getJson', route('purchases.create')],
            ['getJson', route('purchase-details', 999)],
            ['getJson', route('purchases.pdf', 999)],
            ['getJson', route('purchase-orders')],
            ['getJson', route('add-purchases-order')],
            ['getJson', route('purchase-requisitions.index')],
            ['getJson', route('rfq.index')],
            ['getJson', route('grn.index')],
            ['getJson', route('landed-costs.index')],
            ['getJson', route('suppliers.index')],
            ['postJson', route('purchases.store')],
            ['postJson', route('purchase-orders.store')],
            ['deleteJson', route('purchase-orders.destroy', 999)],
            ['postJson', route('purchases.record-payment', 999)],
            ['getJson', route('purchase-report')],
        ] as [$method, $url]) {
            $this->{$method}($url)->assertForbidden();
        }
    }

    public function test_invoice_list_aliases_enforce_view_permissions_without_blocking_administrators(): void
    {
        $this->workspace('cashier', []);

        foreach ([
            'invoices.index',
            'invoices-paid',
            'invoices-unpaid',
            'invoices-cancelled',
            'invoices-draft',
            'invoices-overdue',
            'invoices-refunded',
        ] as $routeName) {
            $this->getJson(route($routeName))->assertForbidden();
        }

        $this->workspace('cashier', ['sales.invoices.view_own']);
        $this->get(route('invoices.index'))->assertOk();

        [$admin, $company] = $this->workspace('admin', null);
        $company->update(['user_id' => $admin->id, 'owner_id' => $admin->id]);
        $this->get(route('invoices.index'))->assertOk();
    }

    public function test_purchase_permissions_are_action_specific(): void
    {
        $this->workspace('cashier', ['purchases.purchases.view_all']);
        $this->getJson(route('purchases.index'))->assertOk();
        $this->getJson(route('purchases.create'))->assertForbidden();
        $this->getJson(route('purchase-orders'))->assertForbidden();

        $this->workspace('cashier', ['purchase_orders.purchase_orders.view']);
        $this->getJson(route('purchase-orders'))->assertOk();
        $this->getJson(route('add-purchases-order'))->assertForbidden();
        $this->getJson(route('purchases.index'))->assertForbidden();

        $this->workspace('cashier', ['purchases.purchases.create']);
        $this->get(route('add-purchase-return'))->assertOk();

        [$admin, $company] = $this->workspace('admin', null);
        $company->update(['user_id' => $admin->id, 'owner_id' => $admin->id]);
        $this->getJson(route('purchases.index'))->assertOk();
    }

    public function test_administrator_can_view_workspace_modules_and_reports_without_assigned_permissions(): void
    {
        [$owner, $company] = $this->workspace('admin', null);
        $company->update(['user_id' => $owner->id, 'owner_id' => $owner->id]);
        $this->getJson(route('customers.index'))->assertOk();
        $this->get(route('reports.hub'))->assertOk();
        $this->get(route('reports.purchase'))->assertOk();
        $this->get(route('reports.outstanding-purchase-orders'))->assertOk();

        $administratorRole = Role::firstOrCreate(['name' => 'Administrator']);
        $owner->update(['role_id' => $administratorRole->id, 'permissions_override' => []]);
        $this->get(route('reports.hub'))->assertOk();
        $this->getJson(route('purchases.create'))->assertOk();
        $this->getJson(route('purchase-orders'))->assertOk();
        $this->getJson(route('purchase-requisitions.index'))->assertOk();
        $this->getJson(route('rfq.index'))->assertOk();
        $this->getJson(route('grn.index'))->assertOk();
        $this->getJson(route('landed-costs.index'))->assertOk();
        $this->getJson(route('suppliers.index'))->assertOk();
        $sidebar = view('layout.partials.sidebars.basic')->render();
        $this->assertStringContainsString('Purchases</span>', $sidebar);
        $this->assertStringContainsString('Purchase Orders</a>', $sidebar);
        $this->assertTrue($owner->hasPermissionTo('purchases.purchases.delete'));
        $this->assertTrue($owner->hasPermissionTo('purchase_orders.purchase_orders.delete'));
        $this->assertTrue($owner->hasPermissionTo('vendors.vendors.delete'));
        $this->assertTrue($owner->hasPermissionTo('inventory.products.view_purchase_price'));
        $this->assertTrue($owner->canManageRoles());
        $this->assertTrue($owner->hasPermissionTo('finance.payments.delete'));
        $this->assertTrue($owner->hasPermissionTo('user_management.users.delete'));
        $this->get(route('roles.index'))->assertOk();
        $emailReportResponse = $this->postJson(route('reports.email-report'));
        $this->assertNotSame(403, $emailReportResponse->getStatusCode(), $emailReportResponse->getContent());

        [$administrator] = $this->workspace('admin', []);
        $this->assertTrue($administrator->canManageRoles());
        $this->getJson(route('reports.hub'))->assertOk();
        $this->get(route('users.index'))->assertOk();
        $this->get(route('roles.index'))->assertOk();
        $this->getJson(route('purchases.create'))->assertOk();
    }

    public function test_workspace_owner_can_restore_admin_role_after_changing_to_store_manager(): void
    {
        [$owner, $company] = $this->workspace('admin', []);
        $company->update(['user_id' => $owner->id, 'owner_id' => $owner->id]);
        $storeManager = Role::create([
            'company_id' => $company->id,
            'name' => 'Store Manager',
            'is_system_role' => false,
        ]);
        $owner->update([
            'role' => 'store_manager',
            'role_id' => $storeManager->id,
            'permissions_override' => [],
        ]);
        $owner = $owner->fresh();
        $this->actingAs($owner)->withSession(['current_tenant_id' => $company->id, 'active_branch_scope' => 'all']);

        $this->assertFalse($owner->hasRole('administrator'));
        $this->assertTrue($owner->canManageRoles());
        $this->assertTrue($owner->hasPermissionTo('user_management.users.view'));
        $this->get(route('users.index'))->assertOk();
        $this->get(route('users.edit', $owner->id))->assertOk()->assertSee('Administrator');
        $this->get(route('roles.index'))->assertOk();

        Role::firstOrCreate(['name' => 'Administrator']);
        $this->put(route('users.update', $owner->id), [
            'name' => $owner->name,
            'email' => $owner->email,
            'role' => 'Administrator',
            'permission_mode' => 'role',
        ])->assertRedirect();

        $restoredOwner = $owner->fresh();
        $this->assertTrue($restoredOwner->hasRole('administrator'));
        $this->assertTrue($restoredOwner->hasPermissionTo('user_management.users.view'));
    }

    public function test_pos_credit_approvals_appears_in_sales_for_workspace_owners(): void
    {
        [$owner, $company] = $this->workspace('admin', []);
        $company->update(['owner_id' => $owner->id]);
        $url = route('pos.credit-approvals.index');

        foreach (['basic', 'pro', 'enterprise', 'starter'] as $sidebar) {
            $this->assertStringContainsString($url, view("layout.partials.sidebars.{$sidebar}")->render());
        }

        $this->get($url)->assertOk()
            ->assertSeeInOrder(['POS Sales', $url, 'POS Credit Approvals'], false)
            ->assertSee('class="active" aria-current="page"', false);

        $this->workspace('cashier', ['approval_queue.approval_queue.view']);
        foreach (['basic', 'pro', 'enterprise', 'starter'] as $sidebar) {
            $this->assertStringNotContainsString($url, view("layout.partials.sidebars.{$sidebar}")->render());
        }
        $this->getJson($url)->assertForbidden();
    }

    public function test_staff_need_their_assigned_route_permissions(): void
    {
        $this->workspace('cashier', []);
        $this->getJson(route('reports.hub'))->assertForbidden();
        $this->getJson(route('customers.create'))->assertForbidden();
        $this->workspace('cashier', ['customers.customers.create']);
        $this->getJson(route('customers.create'))->assertOk();
    }

    public function test_unannotated_expense_routes_use_the_assigned_action_permission(): void
    {
        $this->workspace('cashier', []);
        $this->postJson(route('expenses.store'), [])->assertForbidden();

        $this->workspace('cashier', ['finance.expenses.create']);
        $this->postJson(route('expenses.store'), [])->assertRedirect();
    }

    public function test_hotel_and_deployment_manager_routes_enforce_catalog_permissions(): void
    {
        $this->workspace('cashier', []);
        $this->getJson(route('hotel.dashboard'))->assertForbidden();
        $this->getJson(route('deployment.crm.agents'))->assertForbidden();

        $this->workspace('cashier', ['hotel.frontdesk.manage']);
        $this->getJson(route('hotel.dashboard'))->assertOk();
    }

    public function test_super_admin_remains_the_emergency_access_exception(): void
    {
        [$superAdmin, $company] = $this->workspace('super_admin', []);
        $this->assertTrue($superAdmin->isSuperAdmin());
        $this->assertTrue($superAdmin->canManageRoles());
        $this->assertTrue($superAdmin->hasPermissionTo('user_management.users.delete'));
        $this->assertTrue($superAdmin->hasPermissionTo('finance.payments.delete'));
        $this->getJson(route('purchases.index'))->assertOk();
        $this->get(route('users.index'))->assertOk();
        $this->get(route('roles.index'))->assertOk();

        $superAdminRole = Role::firstOrCreate(['name' => 'Super Admin']);
        $superAdmin->update([
            'role' => 'super_admin',
            'role_id' => $superAdminRole->id,
            'permissions_override' => [],
        ]);
        $superAdmin = $superAdmin->fresh();
        $this->actingAs($superAdmin)->withSession([
            'current_tenant_id' => $company->id,
            'active_branch_scope' => 'all',
        ]);

        $this->assertTrue($superAdmin->isSuperAdmin());
        $this->assertTrue($superAdmin->hasPermissionTo('roles.roles.delete'));
        $this->get(route('super_admin.users.index'))->assertOk();
    }

    public function test_administrator_view_permissions_apply_to_named_gates(): void
    {
        [$owner, $company] = $this->workspace('admin', null);
        $company->update(['user_id' => $owner->id, 'owner_id' => $owner->id]);
        $this->assertTrue(Gate::forUser($owner)->allows('manage_products'));
        $this->assertTrue($owner->hasPermissionTo('inventory.products.view_purchase_price'));

        [$staff] = $this->workspace('cashier', []);
        $this->assertFalse(Gate::forUser($staff)->allows('manage_products'));
        $staff->update(['permissions_override' => ['inventory.products.view']]);
        $this->assertTrue(Gate::forUser($staff->fresh())->allows('manage_products'));
    }

    public function test_purchase_view_own_permission_limits_results_to_the_current_user(): void
    {
        [$user, $company] = $this->workspace('cashier', ['purchases.purchases.view_own']);
        $otherUser = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);

        foreach ([
            [$user->id, 'OWN-PURCHASE-ACCESS'],
            [$otherUser->id, 'OTHER-PURCHASE-ACCESS'],
        ] as [$userId, $purchaseNo]) {
            Purchase::create([
                'company_id' => $company->id,
                'user_id' => $userId,
                'branch_id' => 'hq',
                'branch_name' => 'Headquarters',
                'purchase_no' => $purchaseNo,
                'total_amount' => 100,
                'status' => 'received',
            ]);
        }

        $response = $this->get(route('purchases.index'))->assertOk();
        $purchases = $response->viewData('purchases');
        $this->assertSame(1, $purchases->total());
        $this->assertSame('OWN-PURCHASE-ACCESS', $purchases->first()->purchase_no);
    }

    public function test_view_own_permissions_limit_customers_sales_and_vendors(): void
    {
        [$user, $company] = $this->workspace('cashier', [
            'customers.customers.view_own',
            'sales.invoices.view_own',
            'sales.quotations.view_own',
            'vendors.vendors.view_own',
        ]);
        $otherUser = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);

        $ownCustomer = Customer::create([
            'company_id' => $company->id, 'user_id' => $user->id, 'customer_name' => 'Own Customer',
        ]);
        Customer::create([
            'company_id' => $company->id, 'user_id' => $otherUser->id, 'customer_name' => 'Other Customer',
        ]);
        $sales = [];
        foreach ([
            [$user->id, 'OWN-SALE', $ownCustomer->id],
            [$otherUser->id, 'OTHER-SALE', $ownCustomer->id],
        ] as [$userId, $invoiceNo, $customerId]) {
            $sales[] = Sale::create([
                'company_id' => $company->id, 'user_id' => $userId, 'customer_id' => $customerId,
                'invoice_no' => $invoiceNo, 'subtotal' => 100, 'total' => 100, 'balance' => 100,
            ]);
        }
        Quotation::create([
            'company_id' => $company->id, 'user_id' => $user->id, 'quotation_id' => 'OWN-QUOTE',
        ]);
        Quotation::create([
            'company_id' => $company->id, 'user_id' => $otherUser->id, 'quotation_id' => 'OTHER-QUOTE',
        ]);
        Vendor::create([
            'company_id' => $company->id, 'user_id' => $user->id,
            'name' => 'Own Vendor', 'email' => 'own.vendor@example.test',
        ]);
        Vendor::create([
            'company_id' => $company->id, 'user_id' => $otherUser->id,
            'name' => 'Other Vendor', 'email' => 'other.vendor@example.test',
        ]);

        $this->get(route('customers.index'))->assertOk()
            ->assertViewHas('customers', fn ($customers) => $customers->getCollection()->pluck('customer_name')->all() === ['Own Customer']);
        $this->get(route('sales.index'))->assertOk()
            ->assertViewHas('sales', fn ($sales) => $sales->getCollection()->pluck('invoice_no')->all() === ['OWN-SALE']);
        $this->get(route('sales.invoice.show', $sales[0]->id))->assertOk();
        $this->getJson(route('sales.invoice.show', $sales[1]->id))->assertNotFound();
        $this->get(route('quotations'))->assertOk()
            ->assertViewHas('quotations', fn ($quotations) => $quotations->getCollection()->pluck('quotation_id')->all() === ['OWN-QUOTE']);
        $vendors = $this->get(route('vendors.index'))->assertOk()->viewData('vendors');
        $this->assertSame(['Own Vendor'], $vendors->getCollection()->pluck('name')->all());
    }

    public function test_view_all_role_permissions_include_legacy_invoices_and_payment_receipts_for_workspace_staff(): void
    {
        [$user, $company] = $this->workspace('cashier', null);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Invoice Auditor']);
        $permissions = collect([
            'sales.invoices.view_all',
            'finance.payments.view',
        ])->map(fn ($name) => Permission::firstOrCreate(['name' => $name])->id)->all();
        $role->permissions()->sync($permissions);
        $user->update(['role_id' => $role->id, 'permissions_override' => null]);

        $colleague = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);
        $outsideCompany = Company::create(['name' => 'Outside Workspace', 'plan' => 'Enterprise']);
        $outsider = User::factory()->create(['company_id' => $outsideCompany->id, 'role' => 'cashier']);

        $legacySale = Sale::create([
            'company_id' => null,
            'user_id' => $colleague->id,
            'invoice_no' => 'TEAM-LEGACY-INVOICE',
            'subtotal' => 100,
            'total' => 100,
            'balance' => 100,
        ]);
        $outsideSale = Sale::create([
            'company_id' => $outsideCompany->id,
            'user_id' => $outsider->id,
            'invoice_no' => 'OUTSIDE-LEGACY-INVOICE',
            'subtotal' => 100,
            'total' => 100,
            'balance' => 100,
        ]);
        $legacyPayment = Payment::create([
            'company_id' => null,
            'user_id' => $colleague->id,
            'created_by' => $colleague->id,
            'sale_id' => $legacySale->id,
            'amount' => 100,
            'method' => 'Cash',
            'status' => 'Completed',
            'receipt_no' => 'TEAM-LEGACY-RECEIPT',
        ]);
        $outsidePayment = Payment::create([
            'company_id' => $outsideCompany->id,
            'user_id' => $outsider->id,
            'created_by' => $outsider->id,
            'sale_id' => $outsideSale->id,
            'amount' => 100,
            'method' => 'Cash',
            'status' => 'Completed',
            'receipt_no' => 'OUTSIDE-LEGACY-RECEIPT',
        ]);

        config()->set('tenancy.enforce_scopes_in_console', true);
        $this->actingAs($user)->withSession([
            'current_tenant_id' => $company->id,
            'active_branch_scope' => 'all',
        ]);

        $this->get(route('invoices.index'))->assertOk()
            ->assertSee('TEAM-LEGACY-INVOICE')
            ->assertDontSee('OUTSIDE-LEGACY-INVOICE');
        $this->get(route('payments.receipt', $legacyPayment->id))->assertOk()
            ->assertSee('TEAM-LEGACY-RECEIPT');
        $this->getJson(route('payments.receipt', $outsidePayment->id))->assertNotFound();
    }

    public function test_revoked_purchase_permissions_hide_purchase_navigation(): void
    {
        $this->workspace('cashier', ['dashboard.overview.view']);

        foreach (['basic', 'pro', 'enterprise'] as $sidebar) {
            $html = view("layout.partials.sidebars.{$sidebar}")->render();
            $this->assertStringNotContainsString('>Purchases</span>', $html);
            $this->assertStringNotContainsString('Purchase Orders</a>', $html);
            $this->assertStringNotContainsString('>Suppliers</a>', $html);
        }
    }

    public function test_role_permission_revocation_is_effective_on_the_next_request(): void
    {
        [$user] = $this->workspace('cashier', null);
        $role = Role::create(['company_id' => $user->company_id, 'name' => 'Restricted Staff']);
        $permission = Permission::firstOrCreate(['name' => 'inventory.products.create']);
        $role->permissions()->sync([$permission->id]);
        $user->update(['role_id' => $role->id]);
        $this->assertTrue($user->hasPermissionTo('inventory.products.create'));
        $role->permissions()->sync([]);
        $this->postJson(route('inventory.Products.store'))->assertForbidden();
    }

    public function test_both_payment_delete_routes_restore_the_original_customer_opening_debt(): void
    {
        [$user, $company] = $this->workspace('admin', ['finance.payments.edit', 'reports.reports.view']);
        $company->update(['user_id' => $user->id, 'owner_id' => $user->id]);
        foreach (['payments.report-destroy', 'payments.destroy'] as $route) {
            $customer = Customer::create(['company_id' => $company->id, 'user_id' => $user->id, 'customer_name' => 'Opening Customer', 'balance' => 3000000]);
            $sale = Sale::create([
                'company_id' => $company->id, 'user_id' => $user->id, 'customer_id' => $customer->id,
                'invoice_no' => 'OPENING-BAL-'.$customer->id, 'subtotal' => 5000000, 'total' => 5000000,
                'paid' => 2000000, 'amount_paid' => 2000000, 'balance' => 3000000, 'payment_status' => 'partial',
            ]);
            $payment = Payment::create(['company_id' => $company->id, 'user_id' => $user->id, 'created_by' => $user->id,
                'customer_id' => $customer->id, 'sale_id' => $sale->id, 'amount' => 2000000, 'method' => 'Bank Transfer', 'status' => 'Completed']);
            $response = $this->delete(route($route, $payment->id));
            $this->assertContains($response->status(), [200, 302]);
            $this->assertSame(5000000.0, (float) $customer->fresh()->balance);
            $this->assertSame(5000000.0, (float) $sale->fresh()->balance);
            $this->assertSame(0.0, (float) $sale->fresh()->amount_paid);
            $this->get(route('reports.accounts-receivable'))->assertOk()
                ->assertViewHas('receivables', fn ($rows) => (float) $rows->firstWhere('customer_id', $customer->id)->opening_balance === 5000000.0);
        }
    }

    public function test_report_recalculates_a_previously_stale_opening_balance(): void
    {
        [$user, $company] = $this->workspace('admin', ['reports.reports.view']);
        $company->update(['user_id' => $user->id, 'owner_id' => $user->id]);
        $customer = Customer::create(['company_id' => $company->id, 'user_id' => $user->id, 'customer_name' => 'Stale Customer', 'balance' => 3000000]);
        Sale::create(['company_id' => $company->id, 'user_id' => $user->id, 'customer_id' => $customer->id,
            'invoice_no' => 'OPENING-BAL-'.$customer->id, 'total' => 5000000, 'subtotal' => 5000000,
            'paid' => 2000000, 'amount_paid' => 2000000, 'balance' => 3000000]);
        $this->get(route('reports.accounts-receivable'))->assertOk()->assertViewHas('totalDue', 5000000.0);
    }

    public function test_user_edit_can_revoke_every_permission(): void
    {
        [$admin, $company] = $this->workspace('admin', ['user_management.users.edit']);
        $company->update(['user_id' => $admin->id, 'owner_id' => $admin->id]);
        $staff = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier',
            'permissions_override' => ['dashboard.overview.view', 'inventory.products.add_opening_stock']]);
        $this->put(route('users.update', $staff->id), [
            'name' => $staff->name, 'email' => $staff->email, 'role' => 'cashier', 'permissions_submitted' => 1,
        ])->assertSessionHasNoErrors()->assertSessionHas('success')->assertRedirect();
        $this->assertSame([], $staff->fresh()->permissions_override);
        $this->actingAs($staff->fresh())->getJson(route('user.dashboard'))->assertForbidden();
    }

    public function test_receipt_shows_only_mode_while_report_shows_the_bank(): void
    {
        [$user, $company] = $this->workspace('admin', ['finance.payments.view', 'reports.reports.view']);
        $company->update(['user_id' => $user->id, 'owner_id' => $user->id]);
        $account = Account::create(['company_id' => $company->id, 'name' => 'Selected Bank Plc', 'code' => 'BANK-TEST', 'type' => 'Asset', 'is_active' => true]);
        $sale = Sale::create(['company_id' => $company->id, 'user_id' => $user->id, 'invoice_no' => 'TEST-BANK',
            'subtotal' => 200, 'total' => 200, 'paid' => 200, 'amount_paid' => 200, 'balance' => 0,
            'payment_method' => 'card', 'payment_details' => ['card_account_name' => $account->name]]);
        $this->assertSame('Selected Bank Plc', $sale->payment_report_label);
        $payment = Payment::create(['company_id' => $company->id, 'user_id' => $user->id, 'created_by' => $user->id,
            'sale_id' => $sale->id, 'account_id' => $account->id, 'amount' => 200, 'method' => 'POS/Card', 'status' => 'Completed']);
        $this->get(route('payments.receipt', $payment->id))->assertOk()->assertSee('POS/Card')->assertDontSee('Selected Bank Plc');
        $this->get(route('reports.payment'))->assertOk()->assertSee('Selected Bank Plc');
    }
}
