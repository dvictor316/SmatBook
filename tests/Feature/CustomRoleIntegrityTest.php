<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckRole;
use App\Http\Middleware\RoleMiddleware;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CustomRoleIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(): array
    {
        $company = Company::create(['name' => 'Role Test Business', 'plan' => 'Enterprise']);
        $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
        $company->update(['user_id' => $admin->id]);
        $this->actingAs($admin)->withoutMiddleware()->withSession(['current_tenant_id' => $company->id]);
        view()->share('errors', new ViewErrorBag);

        return [$company, $admin];
    }

    public function test_workspaces_can_reuse_role_names_and_cannot_access_each_others_roles(): void
    {
        [$company] = $this->workspace();
        $other = Company::withoutGlobalScopes()->create(['name' => 'Other Business']);
        $foreignRole = Role::create(['company_id' => $other->id, 'name' => 'Other Business Sales']);
        $permission = Permission::create(['name' => 'inventory.products.view']);
        $foreignRole->permissions()->attach($permission);

        $this->get(route('roles.index'))->assertOk()->assertDontSee($foreignRole->name);
        $this->get(route('users.create'))->assertOk()->assertDontSee($foreignRole->name);
        $this->getJson(route('roles.permissions.json', ['role' => $foreignRole->name]))
            ->assertExactJson(['permissions' => []]);
        $this->getJson(route('roles.permissions', $foreignRole))->assertNotFound();
        $this->putJson(route('roles.update', $foreignRole), ['name' => 'Changed'])->assertNotFound();
        $this->postJson(route('roles.permissions.update'), ['role_id' => $foreignRole->id])->assertNotFound();
        $this->deleteJson(route('roles.destroy', $foreignRole))->assertNotFound();

        $staff = User::factory()->create([
            'company_id' => $company->id, 'role_id' => $foreignRole->id, 'role' => 'user',
        ]);
        $this->assertFalse($staff->hasPermissionTo($permission->name));

        $this->postJson(route('roles.store'), ['name' => $foreignRole->name])->assertCreated();
        $this->assertDatabaseHas('roles', ['company_id' => $company->id, 'name' => $foreignRole->name]);
        $this->assertTrue($foreignRole->fresh()->permissions()->whereKey($permission->id)->exists());
    }

    public function test_custom_role_stays_selected_and_survives_editing_staff_details(): void
    {
        [$company] = $this->workspace();
        Role::create(['company_id' => $company->id, 'name' => 'Account Officer']);
        $custom = Role::create(['company_id' => $company->id, 'name' => 'Front Counter Supervisor']);
        $staff = User::factory()->create(['company_id' => $company->id, 'role' => 'front_counter_supervisor', 'role_id' => $custom->id]);
        $response = $this->get(route('users.edit', $staff->id));
        $response->assertOk()->assertSee('<option value="Front Counter Supervisor" selected', false);
        $this->put(route('users.update', $staff->id), [
            'name' => 'Updated Staff Name', 'email' => $staff->email, 'role' => 'Front Counter Supervisor',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $staff->refresh();
        $this->assertSame($custom->id, $staff->role_id);
        $this->assertSame('front_counter_supervisor', $staff->role);
        $this->assertSame('Front Counter Supervisor', $staff->role_display_name);
        $this->get(route('users.index', ['category' => 'front_counter_supervisor']))->assertOk()->assertSee('Front Counter Supervisor');
    }

    public function test_role_permissions_include_owner_controlled_sales_price_groups(): void
    {
        [$company] = $this->workspace();
        $role = Role::create(['company_id' => $company->id, 'name' => 'Counter Staff']);

        $this->get(route('roles.permissions', $role))->assertOk()
            ->assertSee('Choose Retail / Default Price')
            ->assertSee('Choose Selected Price List')
            ->assertSee('Choose Wholesale Price')
            ->assertSee('Choose Special Discount Price')
            ->assertSee('Open Reports Hub')
            ->assertSee('Sales Report');

        $this->assertDatabaseHas('permissions', ['name' => 'sales.pricing.select_retail']);
        $this->assertDatabaseHas('permissions', ['name' => 'sales.pricing.select_list']);
        $this->assertDatabaseHas('permissions', ['name' => 'sales.pricing.select_wholesale']);
        $this->assertDatabaseHas('permissions', ['name' => 'sales.pricing.select_special']);
        $role->permissions()->attach(Permission::where('name', 'sales.pricing.select_retail')->firstOrFail());
        $role->permissions()->attach(Permission::where('name', 'sales.pricing.select_list')->firstOrFail());
        $role->permissions()->attach(Permission::where('name', 'sales.pricing.select_wholesale')->firstOrFail());
        $staff = User::factory()->create([
            'company_id' => $company->id,
            'role_id' => $role->id,
            'role' => 'counter_staff',
        ]);
        $this->assertTrue(\App\Support\SalesPriceLevelAccess::canSelect($staff, 'retail'));
        $this->assertTrue(\App\Support\SalesPriceLevelAccess::canSelect($staff, 'list'));
        $this->assertTrue(\App\Support\SalesPriceLevelAccess::canSelect($staff, 'wholesale'));
        $this->assertFalse(\App\Support\SalesPriceLevelAccess::canSelect($staff, 'special'));
        $role->permissions()->attach(Permission::where('name', 'sales.pricing.select_special')->firstOrFail());
        $this->assertTrue(\App\Support\SalesPriceLevelAccess::canSelect($staff->fresh(), 'special'));
        $cashierDefaults = \App\Support\DefaultRolePermissions::forRole('cashier', [
            'sales.pos.create',
            'sales.pricing.select_retail',
            'sales.pricing.select_list',
            'sales.pricing.select_wholesale',
            'sales.pricing.select_special',
        ]);
        $this->assertContains('sales.pricing.select_retail', $cashierDefaults);
        $this->assertContains('sales.pricing.select_list', $cashierDefaults);
    }

    public function test_legacy_report_access_is_backfilled_into_individual_report_permissions(): void
    {
        [$company] = $this->workspace();
        $legacyReport = Permission::firstOrCreate(['name' => 'reports.reports.view']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Legacy Reporting']);
        $role->permissions()->attach($legacyReport);
        $roleUser = User::factory()->create([
            'company_id' => $company->id,
            'role_id' => $role->id,
            'role' => 'legacy_reporting',
        ]);
        $overrideUser = User::factory()->create([
            'company_id' => $company->id,
            'role' => 'cashier',
            'permissions_override' => ['reports.reports.view'],
        ]);

        $migration = require database_path('migrations/2026_12_09_000001_add_retail_and_price_list_role_permissions.php');
        $migration->up();

        $this->assertTrue($roleUser->fresh()->hasPermissionTo('reports.sales_report.view'));
        $overrideUser = $overrideUser->fresh();
        $this->assertContains(
            'reports.purchase_report.view',
            array_map('strtolower', $overrideUser->permissions_override ?? [])
        );
        $this->assertTrue($overrideUser->hasPermissionTo('reports.purchase_report.view'));
    }

    public function test_user_list_categories_and_search_are_scoped_to_the_business(): void
    {
        [$company] = $this->workspace();
        $role = Role::create(['company_id' => $company->id, 'name' => 'Cashier']);
        User::factory()->create(['company_id' => $company->id, 'role_id' => $role->id, 'role' => 'user', 'name' => 'Local Cashier']);
        User::factory()->create(['company_id' => $company->id, 'role' => 'agent', 'name' => 'Local Agent']);
        $other = Company::create(['name' => 'Other Business']);
        User::factory()->create(['company_id' => $other->id, 'role' => 'cashier', 'name' => 'Foreign Cashier']);

        $this->get(route('users.index', ['category' => 'cashier']))->assertOk()
            ->assertSee('Local Cashier')->assertDontSee('Local Agent')->assertDontSee('Foreign Cashier');
        $this->get(route('users.index', ['category' => 'agent', 'search' => 'Local Agent']))->assertOk()
            ->assertSee('Local Agent')->assertDontSee('Local Cashier')->assertDontSee('Foreign Cashier');
        $this->get(route('users.index', ['category' => 'all', 'search' => 'Foreign Cashier']))->assertOk()
            ->assertSee('No users found.');
    }

    public function test_business_owner_with_custom_role_is_grouped_as_administrator_without_reclassifying_staff(): void
    {
        [$company, $owner] = $this->workspace();
        $role = Role::create(['company_id' => $company->id, 'name' => 'Business Sales']);
        $owner->update(['role_id' => $role->id, 'role' => 'business_sales', 'name' => 'Business Owner']);
        User::factory()->create(['company_id' => $company->id, 'role_id' => $role->id,
            'role' => 'business_sales', 'name' => 'Sales Staff']);

        $this->get(route('users.index', ['category' => 'administrator']))->assertOk()
            ->assertViewHas('users', fn ($users) => $users->pluck('name')->all() === ['Business Owner']);
        $this->get(route('users.index', ['category' => 'business_sales']))->assertOk()
            ->assertViewHas('users', fn ($users) => $users->pluck('name')->all() === ['Sales Staff']);
    }

    public function test_business_specific_sales_roles_appear_under_administrators_without_changing_permissions(): void
    {
        [$company] = $this->workspace();
        $permission = Permission::create(['name' => 'inventory.products.view']);
        foreach (['Bilga Sales', 'Blinqit Sales'] as $name) {
            $role = Role::create(['company_id' => $company->id, 'name' => $name]);
            $role->permissions()->attach($permission);
            User::factory()->create(['company_id' => $company->id, 'role_id' => $role->id,
                'role' => \Illuminate\Support\Str::snake($name), 'name' => $name.' Staff']);
        }

        $response = $this->get(route('users.index', ['category' => 'administrator']))->assertOk();
        $response->assertViewHas('categories', fn ($categories) => !array_key_exists('bilga_sales', $categories)
            && !array_key_exists('blinqit_sales', $categories));
        $response->assertViewHas('users', fn ($users) => $users->pluck('name')->contains('Bilga Sales Staff')
            && $users->pluck('name')->contains('Blinqit Sales Staff'));
        $staff = User::where('name', 'Bilga Sales Staff')->firstOrFail();
        $this->assertSame('Bilga Sales', $staff->role_display_name);
        $this->assertTrue($staff->hasPermissionTo($permission->name));
    }

    public function test_creating_staff_with_a_custom_role_keeps_the_exact_role_assignment(): void
    {
        [$company] = $this->workspace();
        $custom = Role::create(['company_id' => $company->id, 'name' => 'Warehouse Assistant']);
        $this->post(route('users.store'), [
            'first_name' => 'New Staff', 'email' => 'custom.staff@example.test', 'role' => $custom->name,
            'password' => 'test-password', 'confirm_password' => 'test-password',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('users', ['email' => 'custom.staff@example.test', 'role_id' => $custom->id,
            'role' => 'warehouse_assistant', 'company_id' => $company->id]);
    }

    public function test_staff_can_follow_role_changes_without_creating_a_separate_company(): void
    {
        [$company] = $this->workspace();
        $role = Role::create(['company_id' => $company->id, 'name' => 'Stock Clerk']);
        $permission = Permission::create(['name' => 'inventory.products.view']);

        $this->post(route('users.store'), [
            'first_name' => 'Stock', 'email' => 'stock.staff@example.test', 'role' => $role->name,
            'password' => 'test-password', 'confirm_password' => 'test-password',
            'permissions_submitted' => '1', 'permission_mode' => 'role',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $staff = User::where('email', 'stock.staff@example.test')->firstOrFail();
        $this->assertNull($staff->permissions_override);
        $this->assertFalse($staff->hasPermissionTo($permission->name));
        $role->permissions()->attach($permission);
        $this->assertTrue($staff->fresh()->hasPermissionTo($permission->name));
        $this->assertSame(0, Company::withoutGlobalScopes()->where('user_id', $staff->id)->count());
    }

    public function test_existing_custom_restrictions_are_preserved_until_role_inheritance_is_selected(): void
    {
        [$company] = $this->workspace();
        $role = Role::create(['company_id' => $company->id, 'name' => 'Limited Clerk']);
        $permission = Permission::create(['name' => 'inventory.products.view']);
        $role->permissions()->attach($permission);
        $staff = User::factory()->create([
            'company_id' => $company->id, 'role_id' => $role->id,
            'role' => 'limited_clerk', 'permissions_override' => [],
        ]);
        $payload = ['name' => $staff->name, 'email' => $staff->email, 'role' => $role->name,
            'permissions_submitted' => '1', 'permission_mode' => 'custom'];
        $this->put(route('users.update', $staff->id), $payload)->assertSessionHasNoErrors();
        $this->assertFalse($staff->fresh()->hasPermissionTo($permission->name));
        $payload['permission_mode'] = 'role';
        $this->put(route('users.update', $staff->id), $payload)->assertSessionHasNoErrors();
        $this->assertTrue($staff->fresh()->hasPermissionTo($permission->name));
    }

    public function test_assigned_role_is_authoritative_even_when_legacy_role_string_or_loaded_relation_disagrees(): void
    {
        [$company] = $this->workspace();
        $custom = Role::create(['company_id' => $company->id, 'name' => 'Dispatch Clerk']);
        $permission = Permission::create(['name' => 'inventory.products.view']);
        $custom->permissions()->attach($permission);
        $staff = User::factory()->create(['company_id' => $company->id, 'role' => 'admin', 'role_id' => $custom->id]);
        $staff->load('role');
        $this->assertTrue($staff->hasRole('dispatch_clerk'));
        $this->assertFalse($staff->hasRole('administrator'));
        $this->assertTrue($staff->hasPermissionTo('inventory.products.view'));
        $this->assertSame('Dispatch Clerk', $staff->role_display_name);
        $this->actingAs($staff);
        try {
            app(CheckRole::class)->handle(Request::create('/protected'), fn () => response('allowed'), 'administrator');
            $this->fail('The stale legacy admin string must not grant admin access.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $response = app(RoleMiddleware::class)->handle(Request::create('/protected'), fn () => response('allowed'), 'administrator');
        $this->assertSame(302, $response->getStatusCode());
    }

    public function test_role_aliases_and_legacy_permission_inheritance_work_consistently(): void
    {
        [$company] = $this->workspace();
        $role = Role::create(['company_id' => $company->id, 'name' => 'Account Officer']);
        $permission = Permission::create(['name' => 'finance.payments.view']);
        $role->permissions()->attach($permission);
        $staff = User::factory()->create(['company_id' => $company->id, 'role' => 'accountant', 'role_id' => null]);
        $this->assertTrue($staff->hasRole('Account Officer'));
        $this->assertTrue($staff->hasPermissionTo('finance.payments.view'));
        $this->assertSame('Account Officer', $staff->role_display_name);
        $staff->update(['role_id' => $role->id]);
        $this->actingAs($staff);
        foreach ([CheckRole::class, RoleMiddleware::class] as $middleware) {
            $response = app($middleware)->handle(Request::create('/protected'), fn () => response('allowed'), 'account_officer');
            $this->assertSame('allowed', $response->getContent());
        }
    }

    public function test_empty_saved_role_permissions_are_not_replaced_with_default_grants(): void
    {
        [$company] = $this->workspace();
        Role::create(['company_id' => $company->id, 'name' => 'Account Officer']);
        $this->getJson(route('roles.permissions.json', ['role' => 'accountant']))->assertOk()->assertExactJson(['permissions' => []]);
    }

    public function test_role_editor_exposes_catalog_permissions_and_preserves_legacy_invoice_view(): void
    {
        [$company] = $this->workspace();
        $role = Role::create(['company_id' => $company->id, 'name' => 'Invoice Clerk']);
        $legacyView = Permission::firstOrCreate(['name' => 'sales.invoices.view']);
        $posCreate = Permission::firstOrCreate(['name' => 'sales.pos.create']);
        $role->permissions()->sync([$legacyView->id, $posCreate->id]);

        $response = $this->get(route('roles.permissions', $role))->assertOk();
        $editorHtml = $response->getContent();
        foreach (PermissionCatalog::names() as $permissionName) {
            $inputName = 'permissions['.str_replace('.', '][', $permissionName).']';
            $this->assertTrue(
                str_contains($editorHtml, $permissionName) || str_contains($editorHtml, $inputName),
                "The role editor does not expose {$permissionName}."
            );
        }
        $this->post(route('roles.permissions.update'), [
            'role_id' => $role->id,
            'permissions' => [
                'sales' => [
                    'invoices' => ['view' => '1'],
                    'pos' => ['create' => '1'],
                ],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('role_has_permissions', [
            'role_id' => $role->id,
            'permission_id' => $legacyView->id,
        ]);
        $this->assertDatabaseHas('role_has_permissions', [
            'role_id' => $role->id,
            'permission_id' => $posCreate->id,
        ]);
    }

    public function test_renaming_a_custom_role_preserves_assigned_users_and_permissions(): void
    {
        [$company] = $this->workspace();
        $role = Role::create(['company_id' => $company->id, 'name' => 'Dispatch Clerk']);
        $permission = Permission::create(['name' => 'customers.customers.view']);
        $role->permissions()->attach($permission);
        $staff = User::factory()->create(['company_id' => $company->id, 'role' => 'dispatch_clerk', 'role_id' => $role->id]);
        $legacy = User::factory()->create(['company_id' => $company->id, 'role' => 'dispatch_clerk', 'role_id' => null]);
        $this->put(route('roles.update', $role->id), ['name' => 'Dispatch Supervisor'])->assertSessionHasNoErrors();
        foreach ([$staff->fresh(), $legacy->fresh()] as $assigned) {
            $this->assertSame($role->id, $assigned->role_id);
            $this->assertSame('dispatch_supervisor', $assigned->role);
            $this->assertTrue($assigned->hasPermissionTo('customers.customers.view'));
        }
    }

    public function test_assigned_roles_cannot_be_deleted_or_duplicated_under_another_alias(): void
    {
        [$company] = $this->workspace();
        $role = Role::create(['company_id' => $company->id, 'name' => 'Front Desk']);
        User::factory()->create(['company_id' => $company->id, 'role_id' => $role->id, 'role' => 'front_desk']);
        $this->delete(route('roles.destroy', $role->id))->assertSessionHas('error');
        $this->assertDatabaseHas('roles', ['id' => $role->id]);
        $roleCount = Role::count();
        $this->post(route('roles.store'), ['name' => 'front-desk'])->assertSessionHasErrors('name');
        $this->assertDatabaseCount('roles', $roleCount);
    }

    public function test_core_role_rename_is_rejected_without_changing_assignments(): void
    {
        [$company] = $this->workspace();
        $role = Role::create(['company_id' => $company->id, 'name' => 'Account Officer', 'is_system_role' => true]);
        $staff = User::factory()->create(['company_id' => $company->id, 'role_id' => $role->id, 'role' => 'accountant']);
        $this->put(route('roles.update', $role->id), ['name' => 'Different Identity'])->assertSessionHasErrors('name');
        $this->assertSame('Account Officer', $role->fresh()->name);
        $this->assertSame($role->id, $staff->fresh()->role_id);
        $this->assertTrue($staff->fresh()->hasRole('account-officer'));
    }

    public function test_changing_role_id_does_not_reuse_a_previously_loaded_role(): void
    {
        [$company] = $this->workspace();
        $first = Role::create(['company_id' => $company->id, 'name' => 'Receiving Clerk']);
        $second = Role::create(['company_id' => $company->id, 'name' => 'Dispatch Clerk']);
        $staff = User::factory()->create(['company_id' => $company->id, 'role_id' => $first->id, 'role' => 'receiving_clerk']);
        $staff->load('roleModel');
        $staff->role_id = $second->id;
        $this->assertFalse($staff->hasRole('Receiving Clerk'));
        $this->assertTrue($staff->hasRole('Dispatch Clerk'));
    }

    public function test_invalid_old_role_input_never_defaults_to_account_officer(): void
    {
        [$company, $admin] = $this->workspace();
        $company->update(['owner_id' => $admin->id]);
        $admin->update(['permissions_override' => ['user_management.users.edit']]);
        $this->withMiddleware()->withoutMiddleware([
            \App\Http\Middleware\CheckPlanAccess::class,
            \App\Http\Middleware\SubscriptionActive::class,
            \App\Http\Middleware\RequireActiveBranch::class,
            \App\Http\Middleware\ForceLogoutExpiredSession::class,
            \App\Http\Middleware\EnforceDeviceSessionLimit::class,
            \App\Http\Middleware\VerifyTenantSession::class,
        ]);
        Role::create(['company_id' => $company->id, 'name' => 'Account Officer']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Dispatch Clerk']);
        $staff = User::factory()->create(['company_id' => $company->id, 'role_id' => $role->id, 'role' => 'dispatch_clerk']);
        $response = $this->withSession(['_old_input' => ['role' => 'Deleted Role']])->get(route('users.edit', $staff->id));
        $response->assertOk();
        preg_match('/<select[^>]*id="roleSelect".*?<\/select>/s', $response->getContent(), $matches);
        $this->assertStringContainsString('<option value="" disabled selected', $matches[0] ?? 'Role selector missing');
        $this->assertStringNotContainsString('<option value="Account Officer" selected', $matches[0]);
    }

    public function test_tenant_admin_cannot_demote_an_existing_super_admin(): void
    {
        [$company] = $this->workspace();
        $superAdmin = User::factory()->create(['company_id' => $company->id, 'role' => 'super_admin']);
        $this->putJson(route('users.update', $superAdmin->id), ['name' => $superAdmin->name,
            'email' => $superAdmin->email, 'role' => 'cashier'])->assertForbidden();
        $this->assertTrue($superAdmin->fresh()->isSuperAdmin());
    }

    public function test_unknown_roles_and_tenant_super_admin_assignment_are_rejected(): void
    {
        [$company] = $this->workspace();
        $staff = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);
        $this->put(route('users.update', $staff->id), ['name' => $staff->name, 'email' => $staff->email, 'role' => 'Missing Custom Role'])
            ->assertSessionHasErrors('role');
        $this->assertSame('cashier', $staff->fresh()->role);
        $this->putJson(route('users.update', $staff->id), ['name' => $staff->name, 'email' => $staff->email, 'role' => 'super_admin'])->assertForbidden();
        $this->postJson(route('roles.store'), ['name' => 'Super Admin'])->assertForbidden();
    }

    public function test_super_admin_bypasses_workspace_role_middleware(): void
    {
        [, $superAdmin] = $this->workspace();
        $superAdmin->update(['role' => 'super_admin', 'permissions_override' => []]);
        $this->actingAs($superAdmin->fresh());

        foreach (['administrator', 'cashier'] as $requiredRole) {
            $response = app(RoleMiddleware::class)->handle(
                Request::create('/protected'),
                fn () => response('allowed'),
                $requiredRole
            );
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame('allowed', $response->getContent());
        }
    }

    public function test_workspace_administrator_has_full_access_only_in_the_assigned_tenant(): void
    {
        [$company, $owner] = $this->workspace();
        $administrator = Role::firstOrCreate(['name' => 'Administrator']);
        $permission = Permission::create(['name' => 'roles.roles.delete']);
        $administrator->permissions()->attach($permission);

        $this->assertTrue($owner->fresh()->hasRole('administrator'));
        $owner->forceFill(['role_id' => $administrator->id, 'role' => 'administrator'])->save();
        $this->assertTrue($owner->fresh()->hasRole('administrator'));
        $this->assertTrue($owner->fresh()->hasPermissionTo('roles.roles.delete'));

        $staff = User::factory()->create([
            'company_id' => $company->id,
            'role' => 'administrator',
            'role_id' => $administrator->id,
            'permissions_override' => [],
        ]);
        $this->assertTrue($staff->hasRole('administrator'));
        $this->assertTrue($staff->canManageRoles());
        $this->assertTrue($staff->hasPermissionTo('user_management.users.delete'));

        $this->actingAs($staff);
        $response = app(RoleMiddleware::class)->handle(
            Request::create('/protected'),
            fn () => response('allowed'),
            'administrator'
        );
        $this->assertSame(200, $response->getStatusCode());

        $otherCompany = Company::withoutGlobalScopes()->create(['name' => 'Other Role Workspace']);
        $this->withSession(['current_tenant_id' => $otherCompany->id]);
        $this->assertFalse($staff->canManageRoles());
        $this->assertFalse($staff->hasPermissionTo('roles.roles.delete'));
    }

    public function test_staff_cannot_be_created_or_changed_to_administrator(): void
    {
        [$company] = $this->workspace();
        $staff = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);

        $this->put(route('users.update', $staff->id), [
            'name' => $staff->name,
            'email' => $staff->email,
            'role' => 'Administrator',
        ])->assertSessionHasErrors('role');
        $this->assertSame('cashier', $staff->fresh()->role);

        $this->post(route('users.store'), [
            'first_name' => 'Blocked',
            'email' => 'blocked.admin@example.test',
            'role' => 'Administrator',
            'password' => 'test-password',
            'confirm_password' => 'test-password',
        ])->assertSessionHasErrors('role');
        $this->assertDatabaseMissing('users', ['email' => 'blocked.admin@example.test']);
    }
}
