<?php

namespace App\Support;

final class PermissionCatalog
{
    public static function matrix(): array
    {
        return [
            'dashboard' => ['overview' => ['view']],
            'user_management' => ['users' => ['view', 'create', 'edit', 'delete']],
            'roles' => ['roles' => ['view', 'create', 'edit', 'delete']],
            'customers' => [
                'customers' => [
                    'view', 'view_all', 'view_own',
                    'view_no_sell_1month', 'view_no_sell_3months', 'view_no_sell_6months',
                    'view_no_sell_1year', 'view_irrespective', 'create', 'edit', 'delete',
                ],
                'wallet' => ['view', 'deposit', 'refund', 'settle', 'adjust'],
            ],
            'vendors' => [
                'vendors' => ['view', 'view_all', 'view_own', 'create', 'edit', 'delete'],
            ],
            'inventory' => [
                'products' => ['view', 'create', 'edit', 'delete', 'add_opening_stock', 'view_purchase_price'],
                'categories' => ['view', 'create', 'edit', 'delete'],
                'stock' => ['view', 'edit'],
            ],
            'sales' => [
                'invoices' => ['view', 'view_all', 'view_own', 'create', 'edit', 'delete'],
                'pos' => ['view', 'create'],
                'pricing' => ['select_retail', 'select_list', 'select_wholesale', 'select_special'],
                'quotations' => ['view', 'view_all', 'view_own', 'create', 'edit', 'delete'],
            ],
            'purchases' => [
                'purchases' => ['view', 'view_all', 'view_own', 'create', 'edit', 'delete', 'add_payment', 'edit_payment', 'delete_payment'],
            ],
            'finance' => [
                'expenses' => ['view', 'create', 'edit', 'delete'],
                'payments' => ['view', 'create', 'edit'],
                'accounts' => ['view', 'create', 'edit'],
            ],
            'reports' => array_merge(
                ['reports' => ['view']],
                ReportPermissionCatalog::permissionMatrix()
            ),
            'payroll' => ['payroll' => ['view', 'create', 'edit']],
            'tax' => ['filings' => ['view', 'create', 'edit']],
            'settings' => ['settings' => ['view', 'edit']],
            'projects' => ['projects' => ['view', 'create', 'edit', 'delete']],
            'deployment' => ['managers' => ['view', 'create', 'edit']],
            'recurring_invoices' => ['recurring_invoices' => ['view', 'create', 'edit', 'delete']],
            'estimates' => ['estimates' => ['view', 'create', 'edit', 'delete']],
            'purchase_orders' => ['purchase_orders' => ['view', 'create', 'edit', 'delete']],
            'applications' => [
                'chat' => ['view'],
                'calendar' => ['view'],
                'messages' => ['view'],
            ],
            'recurring_transactions' => ['recurring_transactions' => ['view', 'create', 'edit', 'delete']],
            'approval_queue' => ['approval_queue' => ['view', 'edit']],
            'expense_claims' => ['expense_claims' => ['view', 'create', 'edit', 'delete']],
            'collections_hub' => ['collections_hub' => ['view', 'create', 'edit']],
            'follow_ups' => ['follow_ups' => ['view', 'create', 'edit', 'delete']],
            'fixed_assets' => ['fixed_assets' => ['view', 'create', 'edit', 'delete']],
            'budgets' => ['budgets' => ['view', 'create', 'edit', 'delete']],
            'branches' => ['branches' => ['view', 'create', 'edit', 'delete']],
            'accounting' => [
                'chart_of_accounts' => ['view', 'create', 'edit', 'delete'],
                'bank_reconciliation' => ['view', 'edit'],
                'manual_journal' => ['view', 'create', 'edit', 'delete'],
            ],
            'activity_log' => ['activity_log' => ['view']],
            'period_close' => ['period_close' => ['view', 'execute']],
            'payment_summary' => ['payment_summary' => ['view']],
            'hotel' => [
                'frontdesk' => ['manage'],
                'cashier' => ['manage'],
                'housekeeping' => ['manage'],
                'maintenance' => ['manage'],
                'night_audit' => ['manage'],
                'commercial' => ['manage'],
            ],
        ];
    }

    public static function names(): array
    {
        $names = [];

        foreach (self::matrix() as $module => $subModules) {
            foreach ($subModules as $subModule => $actions) {
                foreach ($actions as $action) {
                    $names[] = "{$module}.{$subModule}.{$action}";
                }
            }
        }

        return $names;
    }
}
