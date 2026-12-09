<?php

namespace App\Support;

final class ReportPermissionCatalog
{
    public static function definitions(): array
    {
        return [
            'profit_loss' => ['label' => 'Profit & Loss', 'routes' => ['reports.profit-loss']],
            'income_report' => ['label' => 'Income Report', 'routes' => ['reports.income']],
            'expense_report' => ['label' => 'Expense Report', 'routes' => ['reports.expense']],
            'profit_loss_comparison' => ['label' => 'Profit & Loss Comparison', 'routes' => ['reports.profit-loss-comparison']],
            'profit_loss_by_month' => ['label' => 'Profit & Loss by Month', 'routes' => ['reports.profit-loss-by-month']],
            'profit_loss_detail' => ['label' => 'Profit & Loss Detail', 'routes' => ['reports.profit-loss-detail']],
            'expense_by_category' => ['label' => 'Expenses by Category', 'routes' => ['reports.expense-by-category']],
            'expense_trend' => ['label' => 'Expense Trend', 'routes' => ['reports.expense-trend']],
            'accounts_receivable' => ['label' => 'Accounts Receivable', 'routes' => ['reports.accounts-receivable']],
            'payment_report' => ['label' => 'Payment Report', 'routes' => ['reports.payment']],
            'payment_summary' => [
                'label' => 'Payment Summary',
                'permission' => 'payment_summary.payment_summary.view',
                'routes' => ['reports.payment-summary'],
            ],
            'sales_report' => ['label' => 'Sales Report', 'routes' => ['reports.sales']],
            'ar_ageing_detail' => ['label' => 'AR Ageing Detail', 'routes' => ['reports.ar-ageing-detail']],
            'open_invoices' => ['label' => 'Open Invoices', 'routes' => ['reports.open-invoices']],
            'purchase_report' => ['label' => 'Purchase Report', 'routes' => ['reports.purchase']],
            'quotation_report' => ['label' => 'Quotation Report', 'routes' => ['reports.quotation']],
            'sales_return_report' => ['label' => 'Sales Return Report', 'routes' => ['reports.sales-return']],
            'purchase_return_report' => ['label' => 'Purchase Return Report', 'routes' => ['reports.purchase-return']],
            'pos_reports' => ['label' => 'POS Sales and Stock Reports', 'routes' => ['pos.reports']],
            'tax_sales' => ['label' => 'Tax on Sales', 'routes' => ['reports.tax-sales']],
            'tax_purchase' => ['label' => 'Tax on Purchases', 'routes' => ['reports.tax-purchase']],
            'sales_by_customer' => ['label' => 'Sales by Customer', 'routes' => ['reports.sales-by-customer']],
            'sales_by_product' => [
                'label' => 'Sales by Product',
                'routes' => ['reports.sales-by-product', 'reports.sales-by-product.trace'],
            ],
            'sales_summary' => ['label' => 'Sales Summary', 'routes' => ['reports.sales-summary']],
            'purchase_by_supplier' => ['label' => 'Purchases by Supplier', 'routes' => ['reports.purchase-by-supplier']],
            'purchase_summary' => ['label' => 'Purchase Summary', 'routes' => ['reports.purchase-summary']],
            'outstanding_purchase_orders' => [
                'label' => 'Outstanding Purchase Orders',
                'routes' => ['reports.outstanding-purchase-orders'],
            ],
            'received_purchase_orders_by_vendor' => [
                'label' => 'Received Purchase Orders by Vendor',
                'routes' => ['reports.received-purchase-orders-by-vendor'],
            ],
            'stock_report' => ['label' => 'Stock Report', 'routes' => ['reports.stock']],
            'low_stock_report' => ['label' => 'Low Stock Report', 'routes' => ['reports.low-stock']],
            'stock_valuation' => ['label' => 'Stock Valuation', 'routes' => ['reports.stock-valuation']],
            'expected_stock_profit' => ['label' => 'Expected Stock Profit', 'routes' => ['reports.expected-stock-profit']],
            'stock_by_category' => ['label' => 'Stock by Category', 'routes' => ['reports.stock-by-category']],
            'stock_movements' => ['label' => 'Stock Movements', 'routes' => ['reports.stock-movements']],
            'balance_sheet' => [
                'label' => 'Balance Sheet',
                'routes' => ['balance-sheet', 'balance-sheet.export'],
            ],
            'balance_sheet_summary' => ['label' => 'Balance Sheet Summary', 'routes' => ['balance-sheet-summary']],
            'balance_sheet_comparison' => ['label' => 'Balance Sheet Comparison', 'routes' => ['balance-sheet-comparison']],
            'trial_balance' => [
                'label' => 'Trial Balance',
                'routes' => ['trial-balance', 'trial-balance.export'],
            ],
            'cash_flow' => [
                'label' => 'Cash Flow',
                'routes' => ['reports.cash-flow', 'reports.cash-flow.export'],
            ],
            'chart_of_accounts' => ['label' => 'Chart of Accounts Report', 'routes' => ['reports.chart-of-accounts']],
            'tax_summary' => ['label' => 'Tax Summary', 'routes' => ['reports.tax-summary']],
            'general_ledger' => ['label' => 'General Ledger', 'routes' => ['general-ledger']],
            'customer_statement' => ['label' => 'Customer Statement', 'routes' => ['reports.customer-statement']],
            'expiry_report' => ['label' => 'Expiry Report', 'routes' => ['reports.expiry-report']],
        ];
    }

    public static function permissionMatrix(): array
    {
        $matrix = [];

        foreach (self::definitions() as $key => $definition) {
            if (!isset($definition['permission'])) {
                $matrix[$key] = ['view'];
            }
        }

        return $matrix;
    }

    public static function permissionName(string $key): string
    {
        $definition = self::definitions()[$key] ?? null;

        return $definition['permission'] ?? "reports.{$key}.view";
    }

    public static function permissionsForRoute(string $routeName): array
    {
        foreach (self::definitions() as $key => $definition) {
            if (in_array($routeName, $definition['routes'], true)) {
                return [self::permissionName($key)];
            }
        }

        return [];
    }

    public static function permissionsForHub(): array
    {
        return array_values(array_unique(array_merge(
            ['reports.reports.view'],
            array_map(
                fn (string $key) => self::permissionName($key),
                array_keys(self::definitions())
            )
        )));
    }
}
