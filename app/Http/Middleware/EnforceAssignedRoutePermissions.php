<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;
use App\Support\ReportPermissionCatalog;

class EnforceAssignedRoutePermissions
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? $request->user('sanctum');
        $route = $request->route();

        if (!$user || !$route instanceof Route || $user->isSuperAdmin()) {
            return $next($request);
        }

        $routeName = strtolower((string) $route->getName());
        $reportPermissions = $routeName === 'reports.hub'
            ? ReportPermissionCatalog::permissionsForHub()
            : ReportPermissionCatalog::permissionsForRoute($routeName);
        if ($reportPermissions !== []) {
            $reportPermissions = array_merge($reportPermissions, $this->legacyReportPermissions($routeName));
            $canViewReport = false;
            foreach (array_unique($reportPermissions) as $permission) {
                if ($user->hasPermissionTo($permission, $request->isMethodSafe())) {
                    $canViewReport = true;
                    break;
                }
            }
            abort_unless($canViewReport, 403, 'You do not have permission to access this report.');
        }

        if ($this->hasExplicitPermissionMiddleware($route)) {
            return $next($request);
        }

        $requiredPermissions = $this->requiredPermissions($route);
        if ($requiredPermissions === []) {
            return $next($request);
        }

        foreach ($requiredPermissions as $permission) {
            if ($user->hasPermissionTo($permission, $request->isMethodSafe())) {
                return $next($request);
            }
        }

        abort(403, 'You do not have permission to access this resource.');
    }

    private function hasExplicitPermissionMiddleware(Route $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (str_contains($middleware, CheckPermission::class) || str_starts_with($middleware, 'permission:')) {
                return true;
            }
        }

        return false;
    }

    private function requiredPermissions(Route $route): array
    {
        $uri = strtolower(trim($route->uri(), '/'));
        $name = strtolower((string) $route->getName());
        $methods = $route->methods();
        $path = explode('/', $uri);
        $first = $path[0] ?? '';
        $second = $path[1] ?? '';

        if ($name === 'reports.hub') {
            return ReportPermissionCatalog::permissionsForHub();
        }
        $reportPermissions = ReportPermissionCatalog::permissionsForRoute($name);
        if ($reportPermissions !== []) {
            return array_values(array_unique(array_merge($reportPermissions, $this->legacyReportPermissions($name))));
        }

        $specialPermission = match (true) {
            $uri === 'api/user' => [],
            $name === 'sales.store' => ['sales.pos.create', 'sales.invoices.create'],
            $name === 'sales.returnToPos' => ['sales.pos.view'],
            in_array($name, ['sales.show', 'sales.invoice.show', 'sales.invoice.print', 'sales.invoice.receipt-pdf'], true) => [
                'sales.invoices.view_all', 'sales.invoices.view_own', 'sales.invoices.view', 'sales.pos.view',
            ],
            $name === 'pos.return.store' => ['sales.invoices.edit'],
            str_starts_with($name, 'pos.suspense.') => [
                str_ends_with($name, '.index') ? 'sales.pos.view' : 'sales.pos.create',
            ],
            $name === 'grn.destroy' => ['purchase_orders.purchase_orders.delete'],
            $name === 'expenses.quick-add-supplier' => ['vendors.vendors.create'],
            $name === 'finance.approvals.from-purchase',
            $name === 'finance.recurring.from-purchase' => ['purchase_orders.purchase_orders.edit'],
            $name === 'roles.delete-user' => ['user_management.users.delete'],
            $name === 'roles.permissions.json' => ['user_management.users.create', 'user_management.users.edit'],
            str_contains($name, 'receive-payment'), str_ends_with($name, '.pay') => ['finance.payments.create'],
            $name === 'customers.export' => ['customers.customers.view_all', 'customers.customers.view_own', 'customers.customers.view'],
            $name === 'reports.payment-summary' => ['payment_summary.payment_summary.view'],
            $name === 'pos.price-edit-setting' => ['inventory.products.edit'],
            str_starts_with($name, 'sales.deleted-invoices.') => [], // The controller requires workspace management access.
            str_starts_with($name, 'pos.credit-approvals.') => [
                str_ends_with($name, '.index') ? 'approval_queue.approval_queue.view' : 'approval_queue.approval_queue.edit',
            ],
            str_starts_with($name, 'finance.approvals.') => [
                in_array('GET', $methods, true) ? 'approval_queue.approval_queue.view' : 'approval_queue.approval_queue.edit',
            ],
            str_starts_with($name, 'reports.payments.') => [
                in_array('GET', $methods, true) ? 'finance.payments.view' : 'finance.payments.edit',
            ],
            $name === 'reports.credit-notes-store' => ['sales.invoices.create'],
            str_starts_with($name, 'sales.items.') => ['sales.invoices.delete'],
            str_starts_with($name, 'reports.') => ['reports.reports.view'],
            str_starts_with($name, 'activity-log.') => ['activity_log.activity_log.view'],
            default => null,
        };
        if ($specialPermission !== null) {
            return $specialPermission;
        }

        $hotelPermission = $this->hotelPermissionForRoute($uri);
        if ($hotelPermission !== null) {
            return [$hotelPermission];
        }

        if ($first === 'deployment' && in_array($second, ['agents', 'users'], true)) {
            $action = $this->actionForRoute($route, $uri, $name, $methods);
            if (str_contains($uri, '/invite')) {
                $action = 'create';
            }
            return ['deployment.managers.'.($action === 'delete' ? 'edit' : $action)];
        }

        $resource = $this->resourceForRoute($uri, $name);
        if ($resource === null) {
            return [];
        }
        if ($resource[0] === '__deny__') {
            abort(403, 'This route has no configured permission.');
        }

        [$module, $subModule] = $resource;
        $action = $this->actionForRoute($route, $uri, $name, $methods, $module === 'reports');
        if ($module === 'reports') {
            return ['reports.reports.view'];
        }
        if (in_array($module.'.'.$subModule, [
            'dashboard.overview', 'activity_log.activity_log', 'applications.chat',
            'applications.calendar', 'applications.messages', 'payment_summary.payment_summary',
        ], true)) {
            return ["{$module}.{$subModule}.view"];
        }
        if ($module === 'period_close') {
            return [in_array('GET', $methods, true) ? 'period_close.period_close.view' : 'period_close.period_close.execute'];
        }
        if ($module === 'sales' && $subModule === 'pos' && !in_array('GET', $methods, true)) {
            return ['sales.pos.create'];
        }
        if ($module === 'inventory' && $subModule === 'stock' && in_array($action, ['create', 'delete'], true)) {
            $action = 'edit';
        }
        if ($module === 'finance' && $subModule === 'payments' && $action === 'delete') {
            $action = 'edit';
        }

        $permission = "{$module}.{$subModule}.{$action}";
        if ($action === 'view' && in_array($module.'.'.$subModule, [
            'customers.customers', 'sales.invoices', 'sales.quotations', 'vendors.vendors',
        ], true)) {
            return [
                "{$module}.{$subModule}.view_all",
                "{$module}.{$subModule}.view_own",
                $permission,
            ];
        }

        return [$permission];
    }

    private function legacyReportPermissions(string $routeName): array
    {
        return match ($routeName) {
            'pos.reports' => ['sales.pos.view'],
            'reports.outstanding-purchase-orders',
            'reports.received-purchase-orders-by-vendor' => ['purchase_orders.purchase_orders.view'],
            default => [],
        };
    }

    private function resourceForRoute(string $uri, string $name): ?array
    {
        $path = explode('/', $uri);
        $first = $path[0] ?? '';
        $second = $path[1] ?? '';
        $third = $path[2] ?? '';

        if (in_array($first, ['home', 'dashboard'], true) || $name === 'user.dashboard') {
            return ['dashboard', 'overview'];
        }
        if ($first === 'calendar') {
            return ['applications', 'calendar'];
        }
        if ($first === 'compliance') {
            return ['tax', 'filings'];
        }
        if ($first === 'v1' || ($first === 'api' && $second === 'v1')) {
            $v1Resource = $first === 'v1' ? $second : $third;

            return match ($v1Resource) {
                'products' => ['inventory', 'products'],
                'customers' => ['customers', 'customers'],
                'invoices' => ['sales', 'invoices'],
                'workspace' => ['dashboard', 'overview'],
                default => null,
            };
        }
        if ($first === 'api' && $second === 'withdrawals') {
            return ['finance', 'accounts'];
        }
        if ($first === 'chat') {
            return ['applications', 'chat'];
        }
        if ($first === 'messages') {
            return ['applications', 'messages'];
        }
        if (in_array($first, ['customers', 'add-customer', 'active-customers', 'deactive-customers'], true)
            || str_starts_with($uri, 'api/customers')) {
            return ['customers', 'customers'];
        }

        if ($first === 'users') {
            return ['user_management', 'users'];
        }
        if ($first === 'roles') {
            return ['roles', 'roles'];
        }
        if (in_array($first, ['activity-log'], true)) {
            return ['activity_log', 'activity_log'];
        }
        if ($first === 'reports' || $first === 'report-schedules') {
            return ['reports', 'reports'];
        }
        if (in_array($first, [
            'add-invoice', 'edit-invoice', 'invoices', 'invoices-list', 'invoices-paid', 'invoices-unpaid',
            'invoices-cancelled', 'invoices-draft', 'invoices-overdue', 'invoices-refunded',
            'invoice-details-admin', 'invoice-details',
            'clone-invoice', 'send-invoice', 'cashreceipt-4', 'get-invoice-items',
            'add-delivery-challans', 'edit-delivery-challans', 'delivery-challans',
        ], true)
            || in_array($first, ['sales', 'quotations', 'add-quotations', 'edit-quotations'], true)) {
            return in_array($first, ['quotations', 'add-quotations', 'edit-quotations'], true)
                ? ['sales', 'quotations']
                : ['sales', 'invoices'];
        }
        if ($first === 'pos') {
            return ['sales', 'pos'];
        }
        if ($first === 'estimates') {
            return ['estimates', 'estimates'];
        }
        if (in_array($first, ['recurring-invoices', 'recuring-invoices'], true)) {
            return ['recurring_invoices', 'recurring_invoices'];
        }
        if (in_array($first, ['vendors', 'suppliers'], true)) {
            return ['vendors', 'vendors'];
        }
        if (in_array($first, ['purchases', 'purchase-add'], true)) {
            return ['purchases', 'purchases'];
        }
        if (in_array($first, ['purchase-orders', 'purchase-requisitions', 'rfq', 'grn', 'landed-costs', 'add-purchases-order'], true)) {
            return ['purchase_orders', 'purchase_orders'];
        }
        if (in_array($first, ['products', 'product-list', 'price-lists'], true) || str_starts_with($uri, 'api/products')) {
            return str_contains($uri, '/sales') ? ['sales', 'invoices'] : ['inventory', 'products'];
        }
        if (in_array($first, ['inventory-history', 'inventory-transfer-audit'], true)) {
            return ['inventory', 'stock'];
        }
        if ($first === 'cost-centers') {
            return ['accounting', 'chart_of_accounts'];
        }
        if ($first === 'exchange-rates') {
            return ['finance', 'accounts'];
        }
        if ($first === 'api') {
            return match ($second) {
                'recent-invoices', 'invoice-analytics', 'sales-analytics', 'sales-data' => ['sales', 'invoices'],
                'company-stats' => ['reports', 'reports'],
                'estimates' => ['estimates', 'estimates'],
                'events' => ['applications', 'calendar'],
                'withdrawals' => ['finance', 'accounts'],
                default => ['__deny__', '__route__'],
            };
        }
        if (in_array($first, ['categories'], true) || ($first === 'inventory' && str_contains($uri, 'categories'))) {
            return ['inventory', 'categories'];
        }
        if ($first === 'inventory') {
            if (in_array($second, ['stock', 'stock-valuation', 'damages', 'adjust', 'adjustment', 'transfers', 'stock-transfers'], true)) {
                return ['inventory', 'stock'];
            }
            if (in_array($second, ['products', 'barcodes', 'lots', 'serials'], true)) {
                return ['inventory', 'products'];
            }
            return ['__deny__', '__route__'];
        }
        if ($first === 'inventory-damages') {
            return ['inventory', 'stock'];
        }
        if ($first === 'units') {
            return ['inventory', 'products'];
        }
        if ($first === 'expenses') {
            return ['finance', 'expenses'];
        }
        if ($first === 'payments') {
            return ['finance', 'payments'];
        }
        if ($first === 'withdrawals') {
            return ['finance', 'accounts'];
        }
        if ($first === 'finance') {
            return match ($second) {
                'accounts' => ['finance', 'accounts'],
                'approvals' => ['approval_queue', 'approval_queue'],
                'budgets' => ['budgets', 'budgets'],
                'collections' => ['collections_hub', 'collections_hub'],
                'expense-claims' => ['expense_claims', 'expense_claims'],
                'fixed-assets' => ['fixed_assets', 'fixed_assets'],
                'follow-ups' => ['follow_ups', 'follow_ups'],
                'recurring-transactions' => ['recurring_transactions', 'recurring_transactions'],
                default => ['__deny__', '__route__'],
            };
        }
        if (in_array($first, ['chart-of-accounts'], true)
            || ($first === 'settings' && $second === 'chart-of-accounts')) {
            return ['accounting', 'chart_of_accounts'];
        }
        if ($first === 'bank-account' || ($first === 'settings' && $second === 'bank-account')) {
            return ['finance', 'accounts'];
        }
        if ($first === 'bank-reconciliation' || ($first === 'settings' && $second === 'bank-reconciliation')) {
            return ['accounting', 'bank_reconciliation'];
        }
        if ($first === 'manual-journal' || ($first === 'settings' && $second === 'manual-journal')) {
            return ['accounting', 'manual_journal'];
        }
        if ($first === 'branches' || ($first === 'settings' && $second === 'branches')) {
            return ['branches', 'branches'];
        }
        if ($first === 'settings' || $first === 'account-settings') {
            if ($second === 'two-factor') {
                return null;
            }
            return ['settings', 'settings'];
        }
        if ($first === 'budgets') {
            return ['budgets', 'budgets'];
        }
        if ($first === 'fixed-assets') {
            return ['fixed_assets', 'fixed_assets'];
        }
        if ($first === 'expense-claims') {
            return ['expense_claims', 'expense_claims'];
        }
        if ($first === 'follow-ups') {
            return ['follow_ups', 'follow_ups'];
        }
        if ($first === 'collections') {
            return ['collections_hub', 'collections_hub'];
        }
        if ($first === 'period-close') {
            return ['period_close', 'period_close'];
        }
        if ($first === 'payment-summary') {
            return ['payment_summary', 'payment_summary'];
        }
        if ($first === 'close') {
            return ['period_close', 'period_close'];
        }
        if ($first === 'projects') {
            return ['projects', 'projects'];
        }
        if ($first === 'payroll') {
            return ['payroll', 'payroll'];
        }
        if ($first === 'tax') {
            return ['tax', 'filings'];
        }
        if (in_array($first, [
            'users', 'roles', 'customers', 'active-customers', 'deactive-customers', 'sales', 'quotations',
            'add-invoice', 'edit-invoice', 'invoices', 'pos', 'estimates', 'recurring-invoices',
            'add-quotations', 'edit-quotations', 'add-delivery-challans', 'edit-delivery-challans', 'delivery-challans',
            'vendors', 'suppliers', 'products', 'categories', 'expenses', 'payments', 'finance',
            'chart-of-accounts', 'bank-reconciliation', 'manual-journal', 'branches', 'settings',
            'budgets', 'fixed-assets', 'expense-claims', 'follow-ups', 'collections', 'close',
            'payment-summary', 'projects', 'payroll', 'tax', 'report-schedules', 'reports',
            'activity-log', 'home', 'dashboard', 'chat', 'messages', 'calendar',
        ], true)) {
            return ['__deny__', '__route__'];
        }

        return null;
    }

    private function hotelPermissionForRoute(string $uri): ?string
    {
        if (!str_starts_with($uri, 'hotel/')) {
            return null;
        }

        $section = explode('/', $uri)[1] ?? '';

        return match ($section) {
            'front-desk', 'availability', 'checkin', 'checkout', 'reservations', 'guests',
            'group-bookings', 'in-house', 'walkin', 'search' => 'hotel.frontdesk.manage',
            'folios', 'deposits', 'minibar', 'restaurant-pos', 'room-service' => 'hotel.cashier.manage',
            'housekeeping', 'laundry' => 'hotel.housekeeping.manage',
            'maintenance', 'operations' => 'hotel.maintenance.manage',
            'night-audit' => 'hotel.night_audit.manage',
            'booking-sources', 'conference-events', 'corporate-accounts', 'rate-plans',
            'rate-restrictions', 'reports', 'room-types', 'rooms', 'rooms-calendar',
            'rooms-status', 'settings', 'service-center-charges', 'service-centers',
            'setup' => 'hotel.commercial.manage',
            'dashboard' => 'hotel.frontdesk.manage',
            default => '__deny__',
        };
    }

    private function actionForRoute(Route $route, string $uri, string $name, array $methods, bool $viewOnly = false): string
    {
        if ($viewOnly) {
            return 'view';
        }
        if (in_array('DELETE', $methods, true)) {
            return 'delete';
        }
        if (in_array('PUT', $methods, true) || in_array('PATCH', $methods, true)) {
            return 'edit';
        }

        if (in_array('POST', $methods, true)) {
            if (preg_match('/(^|[.\\/])(store|create|import|from-[a-z-]+)([.\\/]|$)/', $name.'/'.$uri)) {
                return 'create';
            }

            return 'edit';
        }

        if (preg_match('/(^|[.\\/])(create|add)([.\\/]|$)/', $name.'/'.$uri)) {
            return 'create';
        }
        if (preg_match('/(^|[.\\/])edit([.\\/]|$)/', $name.'/'.$uri)) {
            return 'edit';
        }

        return 'view';
    }
}
