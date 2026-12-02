<?php

namespace App\Providers;

use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    protected $policies = [
        // 'Model' => 'Policy',
    ];

    public function boot()
    {
        $this->registerPolicies();
        $hasAnyPermission = static function ($user, array $permissions): bool {
            if ($user->isSuperAdmin()) {
                return true;
            }

            foreach ($permissions as $permission) {
                if ($user->hasPermissionTo($permission)) {
                    return true;
                }
            }

            return false;
        };

        Gate::define('view_financial_metrics', function ($user) use ($hasAnyPermission) {
            return $hasAnyPermission($user, ['reports.reports.view', 'finance.accounts.view', 'finance.payments.view']);
        });

        Gate::define('view_sales_metrics', function ($user) use ($hasAnyPermission) {
            return $hasAnyPermission($user, [
                'sales.invoices.view_all', 'sales.invoices.view_own', 'sales.invoices.view', 'sales.pos.view',
            ]);
        });

        Gate::define('view_inventory_metrics', function ($user) use ($hasAnyPermission) {
            return $hasAnyPermission($user, ['inventory.products.view', 'inventory.stock.view']);
        });

        Gate::define('view_company_metrics', function ($user) use ($hasAnyPermission) {
            return $hasAnyPermission($user, ['reports.reports.view']);
        });

        // ROLE-BASED GATES
        Gate::define('is_super_admin', function ($user) {
            return $user->isSuperAdmin();
        });

        Gate::define('is_administrator', function ($user) {
            return $user->hasRole('administrator');
        });

        Gate::define('is_store_manager', function ($user) {
            return $user->hasRole('store_manager');
        });

        Gate::define('is_accountant', function ($user) {
            return $user->hasRole('accountant');
        });

        Gate::define('is_cashier', function ($user) {
            return $user->hasRole('cashier');
        });

        Gate::define('is_deployment_manager', function ($user) {
            return $user->hasRole('state_manager')
                || $user->hasRole('deployment_manager')
                || $user->hasRole('manager');
        });

        // COMBINED PERMISSIONS
        Gate::define('manage_users', function ($user) use ($hasAnyPermission) {
            return $hasAnyPermission($user, [
                'user_management.users.view', 'user_management.users.create',
                'user_management.users.edit', 'user_management.users.delete',
            ]);
        });

        Gate::define('manage_invoices', function ($user) use ($hasAnyPermission) {
            return $hasAnyPermission($user, [
                'sales.invoices.view_all', 'sales.invoices.view_own', 'sales.invoices.view',
                'sales.invoices.create', 'sales.invoices.edit',
            ]);
        });

        Gate::define('manage_products', function ($user) use ($hasAnyPermission) {
            return $hasAnyPermission($user, [
                'inventory.products.view', 'inventory.products.create', 'inventory.products.edit',
            ]);
        });

        Gate::define('manage_reports', function ($user) use ($hasAnyPermission) {
            return $hasAnyPermission($user, ['reports.reports.view']);
        });

        Gate::define('delete-goods-received-notes', fn ($user) => $user->hasRole('administrator')
            || $hasAnyPermission($user, ['purchase_orders.purchase_orders.delete']));
    }
}
