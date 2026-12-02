@php
    $user = Auth::user();
    $headerCanAccessPermission = static function (...$permissions) use ($user): bool {
        if (!$user) {
            return false;
        }
        if ($user->isSuperAdmin()
            || ($user->permissions_override === null && ($user->hasRole('administrator') || $user->hasRole('admin')))) {
            return true;
        }

        foreach ($permissions as $permission) {
            if ($user->hasPermissionTo($permission)) {
                return true;
            }
        }

        return false;
    };
    $notifications = [];
    $unreadNotificationCount = 0;
    $unreadChatCount = 0;
    $unreadMailCount = 0;

    if ($user && Schema::hasTable('notifications')) {
        $notifications = \Illuminate\Support\Facades\Cache::remember(
            'ui:header:notifications:' . $user->id,
            now()->addSeconds(30),
            function () use ($user) {
                return DB::table('notifications')
                    ->where('notifiable_id', $user->id)
                    ->where('notifiable_type', 'App\\Models\\User')
                    ->orderByDesc('created_at')
                    ->limit(5)
                    ->get();
            }
        );

        $unreadNotificationCount = \Illuminate\Support\Facades\Cache::remember(
            'ui:header:notifications:count:' . $user->id,
            now()->addSeconds(30),
            function () use ($user) {
                return (int) DB::table('notifications')
                    ->where('notifiable_id', $user->id)
                    ->where('notifiable_type', 'App\\Models\\User')
                    ->whereNull('read_at')
                    ->count();
            }
        );
    }

    if ($user && Schema::hasTable('chats')) {
        $unreadChatCount = \Illuminate\Support\Facades\Cache::remember(
            'ui:header:chats:count:' . $user->id,
            now()->addSeconds(15),
            function () use ($user) {
                return (int) \App\Models\Chat::query()
                    ->where('receiver_id', $user->id)
                    ->where(function ($query) {
                        $query->whereNull('meta')
                            ->orWhere('meta->read', '!=', true)
                            ->orWhere('meta->read', '!=', 'true');
                    })
                    ->count();
            }
        );
    }

    if ($user && Schema::hasTable('messages')) {
        $unreadMailCount = \Illuminate\Support\Facades\Cache::remember(
            'ui:header:mail:count:' . $user->id,
            now()->addSeconds(15),
            fn () => (int) $user->unreadCount()
        );
    }

    $defaultAvatar    = asset('assets/img/profiles/avatar-07.jpg');
    $profileImagePath = $user?->avatar_url ?: $defaultAvatar;
    $isAgentHeader = $user && strtolower((string) ($user->role ?? '')) === 'agent';
    $isDeploymentManagerHeader = $user && in_array(strtolower((string) ($user->role ?? '')), ['state_manager', 'deployment_manager', 'manager'], true);
    $profileUrl = $isAgentHeader && Route::has('agent.profile')
        ? route('agent.profile')
        : ($isDeploymentManagerHeader && Route::has('deployment.profile')
            ? route('deployment.profile')
            : url('profile'));
    $settingsUrl = $isAgentHeader && Route::has('agent.settings')
        ? route('agent.settings')
        : ($isDeploymentManagerHeader && Route::has('deployment.settings')
            ? route('deployment.settings')
            : url('settings'));

    $currentSubdomain = request()->route('subdomain')
        ?? optional($user?->company)->subdomain
        ?? 'admin';
    $routeParams = ['subdomain' => $currentSubdomain];
    $headerLogoUrl = asset('assets/img/logos.png');
    $isWorkspaceSwitcherVisible = $user && (
        $user->isSuperAdmin()
        || $user->email === 'donvictorlive@gmail.com'
    );
    $workspaceContext = session('workspace_context', 'platform');
    $isBusinessWorkspace = $workspaceContext === 'business';
    $headerHomeUrl = $isWorkspaceSwitcherVisible
        ? ($isBusinessWorkspace && Route::has('workspace.business.dashboard')
            ? route('workspace.business.dashboard')
            : route('super_admin.dashboard', $routeParams))
        : route('home');
    $headerBranchOptions = collect();
    $headerBusinessWorkspaces = collect();
    $headerCanAddBusiness = false;
    $activeBusinessId = (int) session('current_tenant_id', $user?->company_id ?? 0);
    if ($user && Schema::hasTable('companies')) {
        $headerBusinessWorkspaces = app(\App\Support\BusinessWorkspaceResolver::class)->accessibleCompanies($user);
        $headerCanAddBusiness = $headerBusinessWorkspaces->contains(
            fn ($workspace) => (int) $workspace->user_id === (int) $user->id
                || (int) $workspace->owner_id === (int) $user->id
        );
    }
    $isBusinessOwnerHeader = $user
        && !$user->isSuperAdmin()
        && !$isDeploymentManagerHeader
        && !$isAgentHeader
        && $headerCanAddBusiness;
    $desktopAppReleaseUrl = 'https://github.com/dvictor316/SmatBook/releases/latest';
    $activeBranchId = session('active_branch_id');
    $activeBranchName = session('active_branch_name');
    $headerAllBranchesSelected = request()->boolean('all_branches')
        || strtolower(trim((string) request()->get('branch_scope', ''))) === 'all'
        || strtolower(trim((string) request()->get('branch_id', ''))) === 'all'
        || session('active_branch_scope') === 'all';
    $headerDashboardBaseUrl = Route::has('workspace.business.dashboard')
        ? route('workspace.business.dashboard')
        : url('/workspace/business/dashboard');
    $headerAllBranchesQuery = array_merge(request()->query(), [
        'all_branches' => 1,
        'branch_scope' => 'all',
        'branch_id' => 'all',
    ]);
    $headerAllBranchesUrl = $headerDashboardBaseUrl . '?all_branches=1&branch_scope=all';

    if (request()->routeIs('balance-sheet*')) {
        $headerAllBranchesUrl = url()->current() . '?' . http_build_query($headerAllBranchesQuery);
    }

    if ($user && !empty($user->company_id)) {
        $branchKey = 'branches_json_company_' . $user->company_id;
        $headerBranchOptions = \Illuminate\Support\Facades\Cache::remember(
            'ui:header:branches:v2:' . $user->company_id,
            now()->addMinutes(5),
            function () use ($branchKey) {
                $branches = json_decode((string) \App\Models\Setting::where('key', $branchKey)->value('value'), true) ?: [];

                return collect(\App\Support\BranchDirectory::unique($branches));
            }
        );

        if (!$activeBranchName && $headerBranchOptions->isNotEmpty()) {
            $matchedBranch = $headerBranchOptions->firstWhere('id', $activeBranchId) ?: $headerBranchOptions->first();
            $activeBranchId = $matchedBranch['id'] ?? null;
            $activeBranchName = $matchedBranch['name'] ?? null;
        }
    }

    if ($headerAllBranchesSelected) {
        $activeBranchId = null;
        $activeBranchName = 'All Branches';
    }

    $normalizedHeaderPlan = strtolower(trim((string) (
        session('user_plan')
        ?: ($user?->company?->plan ?? 'basic')
    )));
    $headerIsSuperAdmin = $user && (
        $user->isSuperAdmin()
        || strtolower((string) ($user->email ?? '')) === 'donvictorlive@gmail.com'
    );
    $headerHasProfessional = $headerIsSuperAdmin
        || str_contains($normalizedHeaderPlan, 'professional')
        || str_contains($normalizedHeaderPlan, 'pro')
        || str_contains($normalizedHeaderPlan, 'enterprise');
    $headerHasEnterprise = $headerIsSuperAdmin || str_contains($normalizedHeaderPlan, 'enterprise');
    $headerIsHotelTenant = $user && !$headerIsSuperAdmin && \App\Support\HotelAccess::userIsHotelTenant($user);

    $headerSearchPlaceholder = 'Search customers, invoices, products...';

    if ($headerIsHotelTenant || request()->routeIs('hotel.*')) {
        $headerSearchPlaceholder = 'Search rooms, guests, folios, bookings...';
    } elseif (request()->routeIs('customers.*') || request()->is('customers*', 'suppliers*')) {
        $headerSearchPlaceholder = 'Search customers, suppliers, ledgers...';
    } elseif (request()->routeIs('invoices.*') || request()->routeIs('sales.*') || request()->is('pos*')) {
        $headerSearchPlaceholder = 'Search invoices, POS, receipts, customers...';
    } elseif (request()->routeIs('products.*') || request()->is('products*', 'inventory*')) {
        $headerSearchPlaceholder = 'Search products, inventory, stock, shelves...';
    } elseif (request()->routeIs('purchases.*') || request()->routeIs('expenses.*')) {
        $headerSearchPlaceholder = 'Search purchases, expenses, suppliers...';
    } elseif (request()->routeIs('quotations*') || request()->is('quotations*', 'add-quotations*', 'edit-quotations*')) {
        $headerSearchPlaceholder = 'Search quotations, proposals, customers...';
    } elseif (request()->routeIs('payroll.*') || request()->is('payroll*')) {
        $headerSearchPlaceholder = 'Search payroll, staff, salary runs...';
    } elseif (request()->routeIs('notifications.*')) {
        $headerSearchPlaceholder = 'Search notifications, alerts, updates...';
    } elseif (request()->routeIs('settings*') || request()->is('settings*')) {
        $headerSearchPlaceholder = 'Search settings, company profile, templates...';
    } elseif (request()->routeIs('finance.*') || request()->is('finance/*')) {
        $headerSearchPlaceholder = $headerHasEnterprise
            ? 'Search recurring items, approvals, assets, budgets...'
            : 'Search recurring items, approvals, expenses...';
    }

    $headerSearchItems = array_values(array_filter([
        [
            'title' => 'Dashboard',
            'subtitle' => 'Workspace overview and analytics',
            'url' => url('/'),
            'icon' => 'fa-th-large',
            'keywords' => ['dashboard', 'home', 'overview', 'analytics'],
        ],
        Route::has('customers.index') ? [
            'title' => 'Customers',
            'subtitle' => 'Customer list and relationships',
            'url' => route('customers.index'),
            'icon' => 'fa-users',
            'keywords' => ['customers', 'clients', 'accounts', 'crm'],
        ] : null,
        Route::has('suppliers.index') ? [
            'title' => 'Suppliers',
            'subtitle' => 'Supplier directory and procurement contacts',
            'url' => route('suppliers.index'),
            'icon' => 'fa-warehouse',
            'keywords' => ['suppliers', 'procurement'],
        ] : null,
        Route::has('product-list') ? [
            'title' => 'Products',
            'subtitle' => 'Products, stock, and shelves',
            'url' => route('product-list'),
            'icon' => 'fa-box-open',
            'keywords' => ['products', 'inventory', 'stock', 'items'],
        ] : null,
        Route::has('invoices.index') ? [
            'title' => 'Invoices',
            'subtitle' => 'Invoice list and receivables',
            'url' => route('invoices.index'),
            'icon' => 'fa-file-invoice',
            'keywords' => ['invoices', 'billing', 'receipts', 'sales'],
        ] : null,
        Route::has('sales.showPos') ? [
            'title' => 'POS',
            'subtitle' => 'Point of sale terminal',
            'url' => route('sales.showPos'),
            'icon' => 'fa-cash-register',
            'keywords' => ['pos', 'terminal', 'checkout', 'cashier'],
        ] : null,
        Route::has('purchases.index') && $headerCanAccessPermission('purchases.purchases.view_all', 'purchases.purchases.view_own', 'purchases.purchases.view') ? [
            'title' => 'Purchases',
            'subtitle' => 'Purchase orders and procurement',
            'url' => route('purchases.index'),
            'icon' => 'fa-shopping-bag',
            'keywords' => ['purchases', 'procurement', 'orders', 'supply'],
        ] : null,
        Route::has('expenses.index') ? [
            'title' => 'Expenses',
            'subtitle' => 'Expense tracking and payments',
            'url' => route('expenses.index'),
            'icon' => 'fa-receipt',
            'keywords' => ['expenses', 'costs', 'spend', 'payments'],
        ] : null,
        Route::has('purchase-orders') && $headerCanAccessPermission('purchase_orders.purchase_orders.view') ? [
            'title' => 'Purchase Orders',
            'subtitle' => 'Purchase order workflow and procurement planning',
            'url' => route('purchase-orders'),
            'icon' => 'fa-file-import',
            'keywords' => ['purchase orders', 'po', 'procurement', 'ordering'],
        ] : null,
        Route::has('quotations') ? [
            'title' => 'Quotations',
            'subtitle' => 'Quotes and proposals',
            'url' => route('quotations'),
            'icon' => 'fa-file-signature',
            'keywords' => ['quotations', 'quotes', 'proposals'],
        ] : null,
        Route::has('payroll.index') ? [
            'title' => 'Payroll',
            'subtitle' => 'Salary runs and staff payments',
            'url' => route('payroll.index'),
            'icon' => 'fa-money-check-alt',
            'keywords' => ['payroll', 'salary', 'staff', 'wages'],
        ] : null,
        Route::has('notifications.index') ? [
            'title' => 'Notifications',
            'subtitle' => 'System alerts and updates',
            'url' => route('notifications.index'),
            'icon' => 'fa-bell',
            'keywords' => ['notifications', 'alerts', 'updates', 'messages'],
        ] : null,
        $headerHasProfessional && Route::has('finance.recurring.index') ? [
            'title' => 'Recurring Transactions',
            'subtitle' => 'Scheduled purchase and expense automation',
            'url' => route('finance.recurring.index'),
            'icon' => 'fa-repeat',
            'keywords' => ['recurring', 'templates', 'automation', 'finance'],
        ] : null,
        $headerHasProfessional && Route::has('finance.approvals.index') ? [
            'title' => 'Approval Queue',
            'subtitle' => 'Finance approvals and review decisions',
            'url' => route('finance.approvals.index'),
            'icon' => 'fa-check-square',
            'keywords' => ['approvals', 'approval queue', 'review', 'finance'],
        ] : null,
        $headerHasProfessional && Route::has('finance.expense-claims.index') ? [
            'title' => 'Expense Claims',
            'subtitle' => 'Staff claims, reimbursement requests, and project-linked spending',
            'url' => route('finance.expense-claims.index'),
            'icon' => 'fa-wallet',
            'keywords' => ['expense claims', 'reimbursements', 'staff claims', 'claims'],
        ] : null,
        $headerHasProfessional && Route::has('finance.collections.index') ? [
            'title' => 'Collections Hub',
            'subtitle' => 'Receivables and payables ageing across customers and suppliers',
            'url' => route('finance.collections.index'),
            'icon' => 'fa-hand-holding-dollar',
            'keywords' => ['collections', 'receivables', 'payables', 'ageing', 'aging'],
        ] : null,
        $headerHasProfessional && Route::has('finance.follow-ups.index') ? [
            'title' => 'Collections Follow-Ups',
            'subtitle' => 'Track customer and supplier callbacks, reminders, and next actions',
            'url' => route('finance.follow-ups.index'),
            'icon' => 'fa-calendar-check',
            'keywords' => ['follow up', 'collections follow up', 'supplier follow up', 'customer follow up', 'reminder'],
        ] : null,
        $headerHasProfessional && Route::has('inventory.transfer-audit') ? [
            'title' => 'Transfer Audit',
            'subtitle' => 'Branch stock movement history and accountability',
            'url' => route('inventory.transfer-audit'),
            'icon' => 'fa-right-left',
            'keywords' => ['transfer audit', 'stock transfer', 'branch transfer', 'inventory movement'],
        ] : null,
        $headerHasEnterprise && Route::has('activity-log.index') ? [
            'title' => 'Activity Log',
            'subtitle' => 'Audit trail of user and system actions',
            'url' => route('activity-log.index'),
            'icon' => 'fa-clipboard-list',
            'keywords' => ['activity log', 'audit trail', 'audit', 'user actions'],
        ] : null,
        $headerHasEnterprise && Route::has('close.index') ? [
            'title' => 'Period Close',
            'subtitle' => 'Period-end tasks, approvals, and close controls',
            'url' => route('close.index'),
            'icon' => 'fa-lock',
            'keywords' => ['period close', 'month end', 'close books', 'close approvals'],
        ] : null,
        $headerHasEnterprise && Route::has('finance.fixed-assets.index') ? [
            'title' => 'Fixed Assets',
            'subtitle' => 'Asset register and depreciation runs',
            'url' => route('finance.fixed-assets.index'),
            'icon' => 'fa-archive',
            'keywords' => ['fixed assets', 'depreciation', 'asset register'],
        ] : null,
        $headerHasEnterprise && Route::has('finance.budgets.index') ? [
            'title' => 'Budgets',
            'subtitle' => 'Budget planning and budget vs actual',
            'url' => route('finance.budgets.index'),
            'icon' => 'fa-bullseye',
            'keywords' => ['budgets', 'budgeting', 'variance', 'actuals'],
        ] : null,
        Route::has('settings.index') ? [
            'title' => 'Settings',
            'subtitle' => 'Workspace and company configuration',
            'url' => route('settings.index'),
            'icon' => 'fa-cog',
            'keywords' => ['settings', 'configuration', 'company', 'profile'],
        ] : [
            'title' => 'Settings',
            'subtitle' => 'Workspace and company configuration',
            'url' => url('/settings'),
            'icon' => 'fa-cog',
            'keywords' => ['settings', 'configuration', 'company', 'profile'],
        ],
    ]));

    if ($headerIsHotelTenant) {
        $headerSearchItems = array_values(array_filter([
            Route::has('hotel.dashboard') ? [
                'title' => 'Hotel Dashboard',
                'subtitle' => 'Tenant PMS overview and occupancy KPIs',
                'url' => route('hotel.dashboard'),
                'icon' => 'fa-hotel',
                'keywords' => ['hotel dashboard', 'pms', 'overview', 'occupancy'],
            ] : null,
            Route::has('hotel.frontdesk') ? [
                'title' => 'Front Desk',
                'subtitle' => 'Room board, guest movement, and front office actions',
                'url' => route('hotel.frontdesk'),
                'icon' => 'fa-concierge-bell',
                'keywords' => ['front desk', 'room board', 'rooms', 'desk'],
            ] : null,
            Route::has('hotel.reservations.index') ? [
                'title' => 'Reservations',
                'subtitle' => 'Bookings, arrivals, stays, and reservation register',
                'url' => route('hotel.reservations.index'),
                'icon' => 'fa-calendar-check',
                'keywords' => ['reservations', 'bookings', 'arrival', 'guest booking'],
            ] : null,
            Route::has('hotel.rooms.index') ? [
                'title' => 'Rooms',
                'subtitle' => 'Rooms, rates, media, housekeeping and room status',
                'url' => route('hotel.rooms.index'),
                'icon' => 'fa-bed',
                'keywords' => ['rooms', 'room gallery', 'rates', 'housekeeping'],
            ] : null,
            Route::has('hotel.folios.index') ? [
                'title' => 'Guest Folios',
                'subtitle' => 'Hotel charges, payments, receipts and balances',
                'url' => route('hotel.folios.index'),
                'icon' => 'fa-file-invoice-dollar',
                'keywords' => ['folios', 'charges', 'payments', 'receipts', 'guest balance'],
            ] : null,
            Route::has('hotel.room_service.index') ? [
                'title' => 'Room Service',
                'subtitle' => 'In-room dining charges and service holds',
                'url' => route('hotel.room_service.index'),
                'icon' => 'fa-concierge-bell',
                'keywords' => ['room service', 'dining', 'tray', 'service sale'],
            ] : null,
            Route::has('hotel.reports.index') ? [
                'title' => 'Hotel Reports',
                'subtitle' => 'Hotel-only revenue, occupancy and cashier reports',
                'url' => route('hotel.reports.index'),
                'icon' => 'fa-chart-line',
                'keywords' => ['hotel reports', 'revenue', 'occupancy', 'cashier'],
            ] : null,
            Route::has('hotel.settings') ? [
                'title' => 'Hotel Settings',
                'subtitle' => 'Hotel tenant settings and PMS configuration',
                'url' => route('hotel.settings'),
                'icon' => 'fa-cog',
                'keywords' => ['hotel settings', 'pms setup', 'configuration'],
            ] : null,
        ]));
    }
@endphp

<style>
    :root {
        --spb-header-offset: 76px;
    }

    /* ============================================
       HEADER
       ============================================ */
    .header {
        --header-item-gap: 12px;
        --header-action-gap: 10px;
        display: flex;
        align-items: center;
        justify-content: flex-start;
        padding: 0 12px;
        background: #fff;
        border-bottom: 1px solid #e2e8f0;
        height: 76px;
        position: sticky;
        top: 0;
        z-index: 1040;
        gap: var(--header-item-gap);
        margin-bottom: 14px;
        min-width: 0;
        overflow-x: clip;
    }

    .header-logo {
        display: flex;
        align-items: center;
        justify-content: flex-start;
        flex-shrink: 0;
        order: 1;
        gap: 8px;
        min-width: 0;
        flex: 0 0 auto;
        min-width: 0;
    }
    .header-logo a {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        line-height: 0;
        flex-shrink: 0;
    }

    .header-logo img { height: 52px; width: auto; aspect-ratio: 76 / 52; }
    .spb-wordmark {
        font-size: 1.12rem;
        font-weight: 800;
        letter-spacing: -0.3px;
        line-height: 1;
        color: #0b2a63;
        white-space: nowrap;
        flex: 0 1 auto;
    }
    .spb-wordmark .book { color: #dc2626; }

    /* ── Mobile Hamburger ── */
    #mobile_btn {
        display: none !important;
        align-items: center;
        justify-content: center;
        width: 40px;
        height: 40px;
        color: #64748b;
        font-size: 22px;
        cursor: pointer;
        margin: 0;
        background: none;
        border: none;
        padding: 0;
        border-radius: 8px;
        transition: background 0.2s;
        flex-shrink: 0;
        position: relative;
        z-index: 1042;
        align-self: center;
        top: 0;
        order: 2;
    }
    #mobile_btn:hover { background: #f1f5f9; }

    /* ── Desktop Sidebar Toggle ── */
    .header-toggle {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 40px;
        height: 40px;
        border-radius: 8px;
        color: #64748b;
        background: linear-gradient(135deg, #f8fbff 0%, #eef4ff 100%);
        border: 1px solid #dbe7ff;
        flex-shrink: 0;
        cursor: pointer;
        text-decoration: none;
        margin: 0;
        transform: none;
        transition: all 0.2s;
        order: 2;
        position: relative;
        top: 0;
    }
    /* Override theme #toggle_btn spacing so the icon sits near sidebar edge line */
    #toggle_btn.header-toggle {
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        width: 40px !important;
        height: 40px !important;
        margin: 0 !important;
        padding: 0 !important;
        line-height: 0 !important;
        font-size: inherit !important;
        position: relative !important;
        left: auto !important;
        top: 0 !important;
        transform: none !important;
        z-index: 1041;
    }
    body.sidebar-collapsed #toggle_btn.header-toggle,
    body.mini-sidebar #toggle_btn.header-toggle {
        left: auto !important;
    }
    .header-toggle:hover { background: linear-gradient(135deg, #eff6ff 0%, #dbeafe 100%); color: #1e293b; }
    body.sidebar-collapsed #toggle_btn,
    body.mini-sidebar #toggle_btn {
        background: linear-gradient(135deg, #ef4444 0%, #b91c1c 100%);
        border-color: #b91c1c;
        color: #fff;
        box-shadow: 0 10px 22px rgba(220, 38, 38, 0.22);
    }

    #mobile_btn.is-open {
        background: #fff1f2;
        border-color: #fecaca;
        color: #dc2626;
    }

    .toggle-bars {
        display: flex;
        flex-direction: column;
        justify-content: center;
        align-items: center;
        gap: 5px;
        width: 22px;
        height: 22px;
        position: static !important;
        top: auto !important;
        pointer-events: none;
    }

    #toggle_btn .toggle-bars,
    #mobile_btn .toggle-bars {
        margin: 0 !important;
        transform: none !important;
    }

    .bar-icon {
        width: 100%;
        height: 2.5px;
        background: currentColor;
        border-radius: 3px;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        transform-origin: center;
        display: block;
    }

    body.sidebar-collapsed #toggle_btn .bar-icon:nth-child(1) { transform: translateY(7.5px) rotate(45deg); }
    body.sidebar-collapsed #toggle_btn .bar-icon:nth-child(2) { opacity: 0; transform: scaleX(0); }
    body.sidebar-collapsed #toggle_btn .bar-icon:nth-child(3) { transform: translateY(-7.5px) rotate(-45deg); }

    #mobile_btn.is-open .bar-icon:nth-child(1) { transform: translateY(7.5px) rotate(45deg); }
    #mobile_btn.is-open .bar-icon:nth-child(2) { opacity: 0; transform: scaleX(0); }
    #mobile_btn.is-open .bar-icon:nth-child(3) { transform: translateY(-7.5px) rotate(-45deg); }

    /* ── Search ── */
    .header-search-container {
        flex: 1 1 280px;
        display: flex;
        justify-content: flex-start;
        max-width: 300px;
        min-width: 210px;
        margin: 0;
        order: 3;
    }

    .header-search {
        position: relative;
        width: 100%;
        max-width: 600px;
        min-width: 0;
    }

    .header-search input {
        width: 100%;
        min-width: 0;
        padding: 10px 40px 10px 16px;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        font-size: 13px;
        background: #f8fafc;
        color: #64748b;
        transition: all 0.3s;
    }
    .header-search input:focus {
        outline: none;
        border-color: #3b82f6;
        background: white;
        box-shadow: 0 0 0 3px rgba(59,130,246,0.1);
    }

    .header-search .search-icon {
        position: absolute;
        right: 14px;
        top: 50%;
        transform: translateY(-50%);
        color: #94a3b8;
        pointer-events: none;
    }

    .search-results {
        position: absolute;
        top: calc(100% + 8px);
        left: 0; right: 0;
        background: white;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        box-shadow: 0 10px 25px rgba(0,0,0,0.1);
        max-height: 400px;
        overflow-y: auto;
        display: none;
        z-index: 1100;
    }
    .search-results.show { display: block; }
    .search-result-item {
        display: flex;
        align-items: flex-start;
        gap: 12px;
        padding: 12px 14px;
        text-decoration: none;
        color: #0f172a;
        border-bottom: 1px solid #eef2f7;
        transition: background 0.2s ease;
    }
    .search-result-item:last-child { border-bottom: 0; }
    .search-result-item:hover {
        background: #f8fbff;
        color: #0b2a63;
    }
    .search-result-icon {
        width: 34px;
        height: 34px;
        border-radius: 10px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: rgba(59, 130, 246, 0.1);
        color: #2f56ff;
        flex-shrink: 0;
        margin-top: 1px;
    }
    .search-result-body {
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 2px;
    }
    .search-result-title {
        font-size: 13px;
        font-weight: 700;
        color: inherit;
        line-height: 1.3;
    }
    .search-result-subtitle {
        font-size: 11px;
        color: #64748b;
        line-height: 1.35;
    }
    .search-no-results {
        padding: 16px;
        text-align: center;
        font-size: 12px;
        color: #64748b;
    }

    /* ── Right Actions ── */
    .header-actions {
        display: flex;
        align-items: center;
        gap: var(--header-action-gap);
        flex: 1 1 0;
        justify-content: flex-end;
        min-width: 0;
        margin-left: auto;
        order: 4;
    }
    .header-actions > * {
        flex-shrink: 0;
    }
    .header-actions > .dropdown:last-child:not(.profile-dropdown) {
        min-width: 0;
        flex: 0 0 clamp(138px, 11vw, 180px);
        margin-left: 0;
        max-width: clamp(138px, 11vw, 180px);
        overflow: visible;
    }

    .workspace-switcher {
        display: flex;
        align-items: center;
        gap: 5px;
        padding: 4px;
        border-radius: 999px;
        background: linear-gradient(135deg, #eff6ff 0%, #e0e7ff 100%);
        border: 1px solid #c7d2fe;
    }

    .workspace-switcher a {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 34px;
        padding: 0 10px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 800;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        text-decoration: none;
        color: #475569;
    }

    .workspace-switcher a.is-active {
        background: linear-gradient(135deg, #2563eb 0%, #4f46e5 100%);
        color: #fff;
        box-shadow: 0 10px 22px rgba(37, 99, 235, 0.22);
    }

    .desktop-app-download {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 7px;
        min-height: 38px;
        padding: 0 12px;
        border: 1px solid #bfdbfe;
        border-radius: 10px;
        background: #eff6ff;
        color: #1d4ed8;
        font-size: 12px;
        font-weight: 700;
        text-decoration: none;
        white-space: nowrap;
        transition: background-color 0.15s ease, border-color 0.15s ease;
    }

    .desktop-app-download:hover {
        border-color: #93c5fd;
        background: #dbeafe;
        color: #1e40af;
    }

    .branch-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        min-height: 40px;
        padding: 0 10px;
        border-radius: 999px;
        text-decoration: none;
        border: 1px solid #dbe7ff;
        background: linear-gradient(135deg, #fff 0%, #f8fbff 100%);
        color: #1e293b;
        font-size: 12px;
        font-weight: 700;
        max-width: 190px;
    }

    .branch-pill span {
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .branch-pill small {
        display: block;
        font-size: 9px;
        color: #64748b;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        line-height: 1.1;
    }

    .branch-pill-mobile {
        display: none;
    }

    .country-selector {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        padding: 8px 8px;
        border-radius: 8px;
        color: #64748b;
        font-size: 13px;
        text-decoration: none;
    }
    .country-selector img { height: 18px; width: 27px; border-radius: 3px; }
    .country-currency {
        font-size: 11px;
        font-weight: 700;
        color: #94a3b8;
        letter-spacing: 0.2px;
    }

    #geoCountryMenu {
        width: 300px;
        min-width: 280px;
        max-width: calc(100vw - 20px);
        max-height: min(420px, calc(100dvh - var(--spb-header-offset, 76px) - 20px));
        overflow-x: hidden;
        overflow-y: auto;
        overscroll-behavior: contain;
        -webkit-overflow-scrolling: touch;
    }

    #geoCountryMenu .geo-country-item {
        display: flex;
        align-items: center;
        min-height: 42px;
        white-space: normal;
        line-height: 1.25;
    }

    .notification-bell {
        position: relative;
        display: flex;
        align-items: center;
        justify-content: center;
        width: 36px;
        height: 40px;
        border-radius: 8px;
        color: #64748b;
        font-size: 19px;
    }
    .header-indicator {
        position: relative;
        display: flex;
        align-items: center;
        justify-content: center;
        width: 36px;
        height: 40px;
        border-radius: 8px;
        color: #64748b;
        font-size: 18px;
        text-decoration: none;
        transition: background 0.2s ease, color 0.2s ease, transform 0.2s ease;
    }
    .header-indicator:hover,
    .notification-bell:hover {
        background: #f8fafc;
        color: #1e293b;
        transform: translateY(-1px);
    }
    .header-indicator.has-alert,
    .notification-bell.has-alert {
        color: #0f172a;
    }
    .header-indicator .badge,
    .notification-bell .badge {
        position: absolute;
        top: 7px; right: 7px;
        font-size: 9px;
        min-width: 18px;
        height: 18px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 10px;
    }
    .header-indicator .badge {
        background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
        color: #fff;
        box-shadow: 0 4px 12px rgba(239, 68, 68, 0.28);
    }
    .header-indicator::after,
    .notification-bell::after {
        content: '';
        position: absolute;
        top: 7px;
        right: 8px;
        width: 8px;
        height: 8px;
        border-radius: 999px;
        background: #ef4444;
        border: 2px solid #fff;
        box-shadow: 0 0 0 4px rgba(239, 68, 68, 0.12);
        opacity: 0;
        transform: scale(0.75);
        transition: opacity 0.2s ease, transform 0.2s ease;
    }
    .header-indicator.has-alert::after,
    .notification-bell.has-alert::after {
        opacity: 1;
        transform: scale(1);
    }

    .user-profile {
        display: flex;
        align-items: center;
        justify-content: flex-start;
        gap: 8px;
        padding: 6px 8px 6px 6px;
        border-radius: 8px;
        color: inherit;
        text-decoration: none;
        min-width: 0;
        max-width: 190px;
        width: 100%;
        overflow: hidden;
    }
    .user-avatar {
        width: 36px; height: 36px;
        border-radius: 50%;
        border: 2px solid #e2e8f0;
        object-fit: cover;
    }
    .user-info  { display: flex; flex: 1 1 0; flex-direction: column; min-width: 0; max-width: 100%; overflow: hidden; }
    .user-role  { font-size: 9px; color: #94a3b8; font-weight: 700; text-transform: uppercase; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .user-name  { font-size: 13px; font-weight: 600; color: #1e293b; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 100%; }

    @media (max-width: 1440px) {
        .header {
            --header-item-gap: 10px;
            --header-action-gap: 8px;
            padding: 0 10px;
        }
        .header-logo {
            flex-basis: auto;
        }
        .spb-wordmark {
            font-size: 1.05rem;
        }
        .header-search-container {
            flex-basis: 190px;
            max-width: 230px;
            min-width: 160px;
            margin-left: 0;
        }
        .workspace-switcher a {
            padding: 0 8px;
        }
        .branch-pill {
            padding: 0 8px;
            max-width: 172px;
        }
        .user-profile {
            max-width: 100%;
        }
        .user-name {
            max-width: 100%;
        }
    }

    @media (max-width: 1280px) {
        .header {
            --header-item-gap: 12px;
            --header-action-gap: 8px;
        }
        .header-logo {
            flex-basis: auto;
        }
        .header-search-container {
            flex-basis: 160px;
            max-width: 190px;
            min-width: 120px;
            margin-left: 0;
        }
        .country-name,
        .country-currency {
            display: none;
        }
        .user-profile {
            max-width: 100%;
            padding-right: 4px;
        }
        .user-name {
            max-width: 100%;
        }
    }

    @media (min-width: 1024px) {
        .header {
            padding-left: clamp(8px, 1.2vw, 20px);
            padding-right: clamp(8px, 1.2vw, 20px);
            --header-item-gap: clamp(10px, 1vw, 18px);
            --header-action-gap: clamp(8px, 0.8vw, 14px);
        }

        .header-search-container {
            flex: 0 1 clamp(240px, 18vw, 340px);
            max-width: 340px;
            min-width: 0;
        }

        .header-search {
            max-width: 340px;
        }

        .header-actions {
            flex: 0 0 auto;
            margin-left: auto;
            margin-right: 0;
        }

        .header-actions > .dropdown:last-child:not(.profile-dropdown) {
            min-width: 0;
            flex: 0 0 clamp(138px, 11vw, 180px);
            max-width: clamp(138px, 11vw, 180px);
        }

        .user-profile {
            max-width: 100%;
            min-width: 0;
        }

        body.pos-terminal-workspace .header-actions > .profile-dropdown {
            flex: 0 0 48px;
            width: 48px;
            min-width: 48px;
            max-width: 48px;
        }

        body.pos-terminal-workspace .profile-dropdown .user-profile {
            width: 48px;
            padding: 6px;
            justify-content: center;
        }

        body.pos-terminal-workspace .profile-dropdown .user-info {
            display: none;
        }
    }

    @media (min-width: 992px) and (max-width: 1440px) {
        .header-search-container {
            display: flex !important;
            flex: 0 1 clamp(170px, 20vw, 280px);
            max-width: 280px;
            min-width: 0;
        }

        .header-search {
            max-width: none;
        }

        .mobile-search-btn {
            display: none !important;
        }
    }

    .mobile-search-btn {
        display: none;
        width: 40px; height: 40px;
        align-items: center;
        justify-content: center;
        color: #64748b;
        font-size: 17px;
        cursor: pointer;
        background: none;
        border: none;
    }

    /* ============================================
       MOBILE SIDEBAR OVERLAY + SLIDE-IN
       ============================================ */

    /* Dark overlay behind the open sidebar */
    #sidebar-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(0, 0, 0, 0.45);
        z-index: 1035;
        transition: opacity 0.3s;
    }
    #sidebar-overlay.active { display: block; }

    /* On mobile: sidebar starts off-screen left, slides in when .mobile-open */
    @media (max-width: 1023.98px) {

        /* ── Header layout ── */
        .header {
            --header-item-gap: 10px;
            --header-action-gap: 6px;
        }
        .header-logo    { width: auto; margin-right: 0; max-width: 196px; order: 1; }
        .header-toggle,
        #toggle_btn.header-toggle,
        #toggle_btn     { display: none !important; }
        #mobile_btn     { display: inline-flex !important; order: 0; }
        .dm-hamburger { display: none !important; }
        .header-search-container { display: none; }
        .mobile-search-btn       { display: flex; }
        .user-info, .country-name { display: none; }
        .country-currency { display: none; }
        .header-actions { margin-left: auto; gap: var(--header-action-gap); order: 4; }
        .workspace-switcher { display: none; }
        .desktop-app-download { display: none; }
        .branch-pill { display: none; }
        .branch-pill-mobile {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 32px;
            height: 32px;
            padding: 0;
            border-radius: 10px;
            border: 1px solid #dbe7ff;
            background: linear-gradient(135deg, #fff 0%, #f8fbff 100%);
            color: #1e293b;
            text-decoration: none;
            flex-shrink: 0;
        }
        .branch-pill-mobile i {
            font-size: 14px;
        }
        .country-selector {
            padding: 4px 6px;
            gap: 3px;
        }
        .country-selector img {
            height: 16px;
            width: 24px;
        }
        .notification-bell,
        .mobile-search-btn {
            width: 32px;
            height: 32px;
            font-size: 14px;
        }
        .user-profile {
            gap: 0;
            padding: 1px;
            min-width: 32px;
        }
        .user-avatar {
            width: 32px;
            height: 32px;
        }

        /* ── Regular sidebar (#sidebar) ── */
        #sidebar {
            position: fixed !important;
            top: var(--spb-header-offset) !important;
            left: -280px !important;   /* off-screen by default */
            margin-top: 0 !important;
            margin-left: 0 !important; /* cancel theme mobile -575px offset */
            width: 280px !important;
            height: calc(100vh - var(--spb-header-offset)) !important;
            height: calc(100dvh - var(--spb-header-offset)) !important;
            z-index: 1045 !important;
            overflow: hidden !important;
            -webkit-overflow-scrolling: touch !important;
            overscroll-behavior: contain;
            transition: left 0.3s cubic-bezier(0.4, 0, 0.2, 1) !important;
            box-shadow: none;
            transform: none !important;
        }

        #sidebar.mobile-open {
            left: 0 !important;
            box-shadow: 4px 0 24px rgba(0,0,0,0.18) !important;
        }

        /* ── Deployment manager sidebar (#deploymentSidebar) ── */
        #deploymentSidebar,
        .deployment-sidebar {
            position: fixed !important;
            top: var(--spb-header-offset) !important;
            left: -280px !important;
            margin-top: 0 !important;
            margin-left: 0 !important;
            width: 280px !important;
            height: calc(100vh - var(--spb-header-offset)) !important;
            height: calc(100dvh - var(--spb-header-offset)) !important;
            z-index: 1045 !important;
            overflow: hidden !important;
            -webkit-overflow-scrolling: touch !important;
            overscroll-behavior: contain;
            transition: left 0.3s cubic-bezier(0.4, 0, 0.2, 1) !important;
            box-shadow: none;
            transform: none !important;
        }

        #deploymentSidebar.mobile-open,
        .deployment-sidebar.mobile-open {
            left: 0 !important;
            box-shadow: 4px 0 24px rgba(0,0,0,0.18) !important;
        }

        /* Keep dashboards full width while the mobile navigation stays tucked away. */
        #sidebar:not(.mobile-open),
        #deploymentSidebar:not(.mobile-open),
        .deployment-sidebar:not(.mobile-open) {
            left: min(-280px, -90vw) !important;
        }
        #sidebar.mobile-open,
        #deploymentSidebar.mobile-open,
        .deployment-sidebar.mobile-open {
            left: 0 !important;
        }
        body:not(.login-body):not(.landing-page-body) .page-wrapper,
        body:not(.login-body):not(.landing-page-body) .page-wrapper > .content,
        body:not(.login-body):not(.landing-page-body) .page-wrapper > .content.container-fluid {
            margin-left: 0 !important;
            width: 100% !important;
            max-width: 100% !important;
            box-sizing: border-box !important;
        }

        /* Prevent body scroll when sidebar open */
        body.sidebar-mobile-open {
            overflow: hidden;
        }

        /* Reset the body-level sidebar-icon-only that desktop uses */
        body.sidebar-icon-only #sidebar,
        body.sidebar-icon-only #deploymentSidebar,
        body.sidebar-icon-only .deployment-sidebar {
            left: -280px !important;
        }
        body.sidebar-icon-only #sidebar.mobile-open,
        body.sidebar-icon-only #deploymentSidebar.mobile-open,
        body.sidebar-icon-only .deployment-sidebar.mobile-open {
            left: 0 !important;
        }
    }



    @media (min-width: 768px) and (max-width: 1023.98px) {
        .header {
            --header-item-gap: 14px;
            --header-action-gap: 10px;
            padding: 0 clamp(14px, 2.5vw, 28px);
            justify-content: flex-start;
        }

        #mobile_btn {
            width: 40px;
            height: 40px;
        }

        .header-logo {
            max-width: 220px;
            gap: 10px;
        }

        .header-logo img {
            height: 46px;
        }

        .spb-wordmark {
            font-size: clamp(1rem, 1.8vw, 1.18rem);
            letter-spacing: -0.25px;
        }

        .header-actions {
            flex: 1 1 auto;
            justify-content: flex-end;
            gap: clamp(10px, 1.6vw, 18px);
            margin-left: 0;
        }

        .header-indicator,
        .notification-bell,
        .mobile-search-btn {
            width: 40px;
            height: 40px;
            font-size: 17px;
        }

        .user-profile {
            min-width: 40px;
            padding: 2px;
        }

        .user-avatar {
            width: 38px;
            height: 38px;
        }
    }



    /* Mobile search overlay */
    .mobile-search-overlay {
        position: fixed;
        top: var(--spb-header-offset); left: 0; right: 0;
        background: white;
        border-bottom: 1px solid #e2e8f0;
        padding: 15px 20px;
        z-index: 1050;
        display: none;
    }
    .mobile-search-overlay.active { display: block; }

    /* Desktop collapsed state */
    body.sidebar-collapsed .header-logo,
    body.mini-sidebar .header-logo {
        width: 80px;
        flex: 0 0 80px;
    }
    body.sidebar-collapsed .spb-wordmark,
    body.mini-sidebar .spb-wordmark { display: none; }

    @media (max-width: 1023.98px) {
        :root {
            --spb-header-offset: 70px;
        }

        .header {
            display: flex;
            align-items: center;
            gap: 6px;
            width: 100%;
            padding: 0 10px;
            margin-bottom: 0;
            height: 70px;
            overflow: visible;
        }
        .header-logo {
            order: 1;
            justify-content: flex-start;
            gap: 0;
            min-width: 0;
            max-width: none;
        }
        .header-logo img { height: 42px; }
        .spb-wordmark {
            position: absolute;
            left: 50%;
            transform: translateX(-50%);
            font-size: 0.96rem;
            letter-spacing: -0.24px;
            white-space: nowrap;
            line-height: 1;
            z-index: 1;
            pointer-events: none;
        }
        #mobile_btn {
            order: 0;
            top: 0;
        }

        .header-actions {
            order: 2;
            display: flex;
            flex: 0 0 44px;
            width: 44px;
            min-width: 44px;
            margin: 0 0 0 auto;
            overflow: visible;
            justify-content: flex-end;
        }

        .header-actions > :not(.profile-dropdown) {
            display: none !important;
        }

        .header-actions > .profile-dropdown {
            display: block;
            flex: 0 0 40px;
            width: 40px;
            min-width: 40px;
            max-width: 40px;
            position: relative;
        }

        .profile-dropdown .user-profile {
            display: flex;
            width: 40px;
            min-width: 40px;
            height: 40px;
            padding: 1px;
            overflow: visible;
        }

        .profile-dropdown .dropdown-menu {
            z-index: 1060;
        }
    }

    @media (max-width: 767px) {
        :root {
            --spb-header-offset: 68px;
        }

        .header {
            padding: 0 8px;
            height: 68px;
        }
        .header-logo {
            max-width: 172px;
            gap: 6px;
        }
        .header-logo img { height: 38px; }
        .spb-wordmark {
            font-size: 0.88rem;
            letter-spacing: -0.22px;
        }
        .header-actions {
            gap: 0;
            margin: 0;
            overflow: visible;
        }
        .header-actions .country-selector { display: none; }
        .country-selector {
            padding: 3px 5px;
        }
        .country-selector img {
            height: 15px;
            width: 22px;
        }
        .notification-bell,
        .mobile-search-btn,
        .user-avatar {
            width: 31px;
            height: 31px;
        }
        .user-profile {
            min-width: 31px;
        }
    }

    @media (max-width: 480px) {
        .header {
            padding: 0 8px;
        }
        .header-logo {
            gap: 5px;
            width: auto;
            max-width: 154px;
        }
        .header-logo img { height: 34px; }
        .spb-wordmark {
            display: block;
            font-size: 0.78rem;
            letter-spacing: -0.18px;
            overflow: visible;
            text-overflow: clip;
            max-width: none;
        }
        .header-actions { gap: 0; margin: 0 0 0 auto; }
        #mobile_btn {
            width: 34px;
            height: 34px;
            margin: 0;
            top: 0;
        }
        .country-selector {
            padding: 3px 4px;
        }
        .country-selector img {
            height: 14px;
            width: 20px;
        }
        .notification-bell,
        .mobile-search-btn,
        .user-avatar {
            width: 29px;
            height: 29px;
        }
        .notification-bell,
        .mobile-search-btn {
            font-size: 13px;
        }
        .user-profile {
            min-width: 29px;
            padding: 1px;
        }
    }

    @media (max-width: 430px) {
        :root {
            --spb-header-offset: 66px;
        }

        .header {
            padding: 0 7px;
            height: 66px;
        }
        .header-logo {
            max-width: 144px;
            gap: 4px;
        }
        .header-logo img { height: 31px; }
        .spb-wordmark {
            font-size: 0.69rem;
            letter-spacing: -0.16px;
        }
        .header-actions { gap: 0; margin: 0 0 0 auto; }
        #mobile_btn {
            width: 32px;
            height: 32px;
            margin: 0;
            top: 0;
        }
        .notification-bell,
        .mobile-search-btn,
        .user-avatar {
            width: 28px;
            height: 28px;
        }
        .notification-bell,
        .mobile-search-btn {
            font-size: 12px;
        }
        .user-profile {
            min-width: 28px;
        }
    }

    @media (max-width: 389px) {
        .header-logo {
            max-width: 124px;
            gap: 3px;
        }
        .header-logo img { height: 28px; }
        .spb-wordmark {
            font-size: 0.6rem;
            letter-spacing: -0.1px;
        }
        .country-selector {
            padding: 3px;
        }
        .country-selector img {
            height: 13px;
            width: 18px;
        }
        .mobile-search-btn {
            display: none;
        }
    }

    @media (max-width: 360px) {
        .header {
            padding: 0 6px;
        }
        .header-logo {
            gap: 2px;
            max-width: 132px;
        }
        .header-logo img { height: 29px; }
        .spb-wordmark {
            font-size: 0.62rem;
            letter-spacing: -0.1px;
        }
        .header-actions { gap: 0; margin: 0 0 0 auto; }
        #mobile_btn {
            top: 0;
        }
        .country-selector {
            padding: 3px 4px;
        }
        .country-selector img {
            height: 12px;
            width: 17px;
        }
        .mobile-search-btn {
            display: none;
        }
        .notification-bell,
        .user-avatar {
            width: 28px;
            height: 28px;
        }
        .user-profile {
            min-width: 28px;
        }
    }

    @media (max-width: 1023.98px) {
        :root { --spb-header-offset: 70px; }

        .header {
            display: flex;
            height: 70px;
            align-items: center;
            gap: clamp(6px, 1vw, 12px);
            padding: 0 12px;
            margin-bottom: 0;
            overflow: visible;
        }

        #mobile_btn {
            position: relative !important;
            top: 0 !important;
            left: auto !important;
            order: 0;
            flex: 0 0 44px;
            width: 44px;
            height: 44px;
        }

        .header-logo {
            position: static;
            display: flex;
            order: 1;
            flex: 0 0 auto;
            align-items: center;
            gap: 5px;
            width: auto;
            min-width: 0;
            max-width: min(220px, 34vw);
            overflow: hidden;
        }
        .header-logo img { height: 40px; }

        .header-actions {
            order: 4;
            position: static;
            display: flex;
            flex: 0 0 auto;
            width: auto;
            min-width: 0;
            height: auto;
            padding: 0;
            margin: 0 0 0 auto;
            transform: none;
            align-items: center;
            justify-content: flex-end;
            gap: clamp(5px, 0.8vw, 10px);
            border: 0;
            background: transparent;
        }

        .header-search-container {
            display: none !important;
            order: 3;
            flex: 1 1 auto;
            max-width: none;
            min-width: 0;
            margin: 0;
        }

        .header-actions > .profile-dropdown {
            position: relative;
            top: auto;
            right: auto;
            margin: 0;
            transform: none;
            flex: 0 0 36px;
            width: 36px;
            min-width: 36px;
            max-width: 36px;
        }

        .header-actions > * {
            display: none !important;
        }

        .header-actions > .mobile-country-dropdown,
        .header-actions > #headerChatIndicator,
        .header-actions > .mobile-notification-dropdown,
        .header-actions > .mobile-search-btn,
        .header-actions > .profile-dropdown {
            display: flex !important;
        }

        .header-actions .country-selector,
        .header-actions #headerChatIndicator,
        .header-actions .notification-bell,
        .header-actions .mobile-search-btn {
            display: inline-flex !important;
            align-items: center;
            justify-content: center;
            width: 36px;
            height: 36px;
            min-width: 36px;
            padding: 0;
            font-size: 14px;
        }

        .header-actions > #headerMailIndicator {
            display: none !important;
        }

        .header-actions .country-selector img {
            width: 20px;
            height: 14px;
        }

        .header-actions .user-profile,
        .header-actions .user-avatar {
            width: 34px;
            height: 34px;
            min-width: 34px;
        }

        body.sidebar-collapsed .spb-wordmark,
        body.mini-sidebar .spb-wordmark {
            display: block;
        }

        .spb-wordmark {
            position: static;
            min-width: 0;
            font-size: 0.88rem;
            font-weight: 800;
            letter-spacing: 0;
            transform: none;
            pointer-events: auto;
            overflow: hidden;
            text-overflow: ellipsis;
        }
    }

    @media (min-width: 768px) and (max-width: 1023.98px) {
        .header {
            padding: 0 clamp(14px, 2.5vw, 28px);
            gap: clamp(8px, 1.2vw, 14px);
        }
        .header-search-container {
            display: flex !important;
            min-width: 140px;
            flex: 1 1 220px;
        }
        .header-search {
            max-width: none;
        }
        .header-search input {
            height: 42px;
            border-radius: 999px;
            background: #f5f7fa;
        }
        .header-actions > .mobile-search-btn {
            display: none !important;
        }
    }

    @media (min-width: 768px) and (max-width: 991.98px) {
        .header-actions {
            gap: 7px;
        }
        .header-actions > .mobile-branch-dropdown,
        .header-actions > #headerMailIndicator {
            display: flex !important;
        }
        .header-actions .branch-pill-mobile,
        .header-actions #headerMailIndicator {
            display: inline-flex !important;
            align-items: center;
            justify-content: center;
            width: 32px;
            height: 32px;
            min-width: 32px;
            padding: 0;
        }
    }

    @media (max-width: 767px) {
        :root { --spb-header-offset: 68px; }
        .header {
            height: 68px;
            padding: 0 10px;
            gap: 5px;
        }
        .header-logo {
            max-width: min(220px, 40vw);
            gap: 4px;
        }
        body.sidebar-collapsed .header-logo,
        body.mini-sidebar .header-logo {
            width: auto;
            flex: 0 0 auto;
        }
        .header-logo img { height: 36px; }
        .header-actions {
            gap: clamp(4px, 1.2vw, 8px);
        }
        .header-actions > .mobile-country-dropdown {
            display: none !important;
        }
        .header-actions .mobile-search-btn,
        .header-actions #headerChatIndicator,
        .header-actions .notification-bell {
            width: 32px;
            height: 32px;
            min-width: 32px;
        }
    }

    @media (min-width: 600px) and (max-width: 767px) {
        .header-search-container {
            display: flex !important;
            order: 3;
            flex: 1 1 130px;
            min-width: 100px;
            max-width: none;
            margin: 0;
        }
        .header-search,
        .header-search input {
            min-width: 0;
            max-width: none;
        }
        .header-search input {
            height: 38px;
            padding: 8px 34px 8px 12px;
            font-size: 12px;
        }
        .header-actions {
            flex: 0 0 auto;
            width: auto;
            min-width: 0;
            margin: 0 0 0 auto;
            gap: 4px;
        }
        .header-actions > .mobile-search-btn {
            display: none !important;
        }
        .header-actions > .mobile-country-dropdown,
        .header-actions > .mobile-branch-dropdown,
        .header-actions > #headerMailIndicator {
            display: flex !important;
        }
        .header-actions .branch-pill-mobile,
        .header-actions #headerMailIndicator {
            display: inline-flex !important;
            align-items: center;
            justify-content: center;
            width: 30px;
            height: 30px;
            min-width: 30px;
            padding: 0;
        }
    }

    @media (max-width: 480px) {
        .header {
            padding: 0 8px;
            gap: 4px;
        }
        .header-logo {
            max-width: min(180px, 40vw);
        }
        .header-logo img { height: 32px; }
        .spb-wordmark {
            font-size: 0.76rem;
            letter-spacing: -0.15px;
        }
        .header-actions {
            gap: 4px;
        }
        .header-actions > .profile-dropdown {
            flex-basis: 32px;
            width: 32px;
            min-width: 32px;
            max-width: 32px;
        }
        .header-actions .mobile-search-btn,
        .header-actions #headerChatIndicator,
        .header-actions .notification-bell,
        .header-actions .user-profile,
        .header-actions .user-avatar {
            width: 30px;
            height: 30px;
            min-width: 30px;
        }
    }

    @media (max-width: 380px) {
        .header {
            padding: 0 6px;
            gap: 3px;
        }
        .header-logo {
            max-width: min(150px, 34vw);
            gap: 3px;
        }
        .header-logo img { height: 28px; }
        .spb-wordmark {
            font-size: 0.62rem;
            letter-spacing: -0.1px;
        }
        .header-actions {
            gap: 2px;
        }
        .header-actions > .profile-dropdown {
            flex-basis: 30px;
            width: 30px;
            min-width: 30px;
            max-width: 30px;
        }
        .header-actions .mobile-search-btn,
        .header-actions #headerChatIndicator,
        .header-actions .notification-bell,
        .header-actions .user-profile,
        .header-actions .user-avatar {
            width: 28px;
            height: 28px;
            min-width: 28px;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        #sidebar, #deploymentSidebar, .deployment-sidebar { transition: none !important; }
    }

    @media print { .header { display: none !important; } }
</style>

<div id="sidebar-overlay"></div>

<div class="header d-print-none">

    <button id="mobile_btn" type="button" aria-label="Open menu" aria-expanded="false">
        <div class="toggle-bars">
            <span class="bar-icon"></span>
            <span class="bar-icon"></span>
            <span class="bar-icon"></span>
        </div>
    </button>

    <div class="header-logo">
        <a href="{{ $headerHomeUrl }}">
            <img src="{{ $headerLogoUrl }}" alt="Logo" width="76" height="52" decoding="async" fetchpriority="high">
        </a>
        <span class="spb-wordmark">SmartPro<span class="book">book</span></span>
    </div>

    <a href="javascript:void(0);" id="toggle_btn" class="header-toggle">
        <span class="toggle-bars">
            <span class="bar-icon"></span>
            <span class="bar-icon"></span>
            <span class="bar-icon"></span>
        </span>
    </a>

    <div class="header-search-container">
        <div class="header-search">
            <input type="text" id="globalSearch"
                placeholder="{{ $headerSearchPlaceholder }}"
                autocomplete="off">
            <i class="fas fa-search search-icon"></i>
            <div class="search-results" id="searchResults"></div>
        </div>
    </div>

    <div class="header-actions">
        @if($isWorkspaceSwitcherVisible)
            <div class="workspace-switcher">
                <a href="{{ route('workspace.platform') }}" class="{{ !$isBusinessWorkspace ? 'is-active' : '' }}">Platform</a>
                <a href="{{ Route::has('workspace.business.dashboard') ? route('workspace.business.dashboard') : route('workspace.business') }}" class="{{ $isBusinessWorkspace ? 'is-active' : '' }}">Business</a>
            </div>
        @endif

        @if($isBusinessOwnerHeader)
            <a
                href="{{ $desktopAppReleaseUrl }}"
                class="desktop-app-download"
                target="_blank"
                rel="noopener noreferrer"
                aria-label="Download SmartProbook Desktop for Windows"
                title="Download SmartProbook Desktop for Windows"
            >
                <i class="fas fa-download" aria-hidden="true"></i>
                <span>Download Desktop</span>
            </a>
        @endif

        @if($headerBusinessWorkspaces->isNotEmpty() && !$isDeploymentManagerHeader && !$isAgentHeader)
            <div class="dropdown mobile-branch-dropdown">
                @php
                    $activeBusiness = $headerBusinessWorkspaces->firstWhere('id', $activeBusinessId)
                        ?: $headerBusinessWorkspaces->first();
                    $activeBusinessName = $activeBusiness?->name ?: $activeBusiness?->company_name ?: 'Business';
                @endphp
                @if($headerBusinessWorkspaces->count() > 1)
                    <a href="#" class="branch-pill" data-bs-toggle="dropdown" aria-label="Switch business">
                        <i class="fe fe-briefcase"></i>
                        <span>
                            <small>Active Business</small>
                            {{ \Illuminate\Support\Str::limit($activeBusinessName, 22) }}
                        </span>
                    </a>
                    <a href="#" class="branch-pill-mobile" data-bs-toggle="dropdown" aria-label="Switch business" title="{{ $activeBusinessName }}">
                        <i class="fe fe-briefcase"></i>
                    </a>
                    <div class="dropdown-menu dropdown-menu-end">
                        <h6 class="dropdown-header">Business Workspaces</h6>
                        @foreach($headerBusinessWorkspaces as $businessWorkspace)
                            <form method="POST" action="{{ route('workspace.businesses.activate', ['companyId' => $businessWorkspace->id]) }}">
                                @csrf
                                <button type="submit" class="dropdown-item d-flex justify-content-between align-items-center">
                                    <span>{{ $businessWorkspace->name ?: $businessWorkspace->company_name }}</span>
                                    @if((int) $businessWorkspace->id === $activeBusinessId)
                                        <i class="fe fe-check text-success"></i>
                                    @endif
                                </button>
                            </form>
                        @endforeach
                        @if($headerCanAddBusiness)
                            <div class="dropdown-divider"></div>
                            <a class="dropdown-item text-primary" href="{{ route('workspace.businesses.create') }}">
                                <i class="fe fe-plus-circle me-2"></i>Add another business
                            </a>
                        @endif
                    </div>
                @else
                    <span class="branch-pill" aria-label="Active business">
                        <i class="fe fe-briefcase"></i>
                        <span>
                            <small>Active Business</small>
                            {{ \Illuminate\Support\Str::limit($activeBusinessName, 22) }}
                        </span>
                    </span>
                    <span class="branch-pill-mobile" aria-label="Active business" title="{{ $activeBusinessName }}">
                        <i class="fe fe-briefcase"></i>
                    </span>
                @endif
            </div>
        @endif

        @if($headerBranchOptions->isNotEmpty())
            <div class="dropdown mobile-branch-dropdown">
                <a href="#" class="branch-pill" data-bs-toggle="dropdown">
                    <i class="fe fe-git-branch"></i>
                    <span>
                        <small>Active Branch</small>
                        {{ $activeBranchName ?: 'Select Branch' }}
                    </span>
                </a>
                <a href="#"
                   class="branch-pill-mobile"
                   data-bs-toggle="dropdown"
                   aria-label="Switch active branch"
                    title="{{ $activeBranchName ?: 'Select Branch' }}">
                    <i class="fe fe-git-branch"></i>
                </a>
                <div class="dropdown-menu dropdown-menu-end">
                    <form method="POST" action="{{ route('settings.branches.activate') }}" style="display:contents;">
                        @csrf
                        <input type="hidden" name="branch_id" value="all">
                        <input type="hidden" name="redirect_to" value="{{ url()->current() }}">
                        <button type="submit" class="dropdown-item d-flex justify-content-between align-items-center">
                            <span>All Branches</span>
                            @if($headerAllBranchesSelected)
                                <i class="fe fe-check text-success"></i>
                            @endif
                        </button>
                    </form>
                    <div class="dropdown-divider"></div>
                    @foreach($headerBranchOptions as $branch)
                        <form method="POST" action="{{ route('settings.branches.activate') }}">
                            @csrf
                            <input type="hidden" name="branch_id" value="{{ $branch['id'] }}">
                            <input type="hidden" name="redirect_to" value="{{ url()->full() }}">
                            <button type="submit" class="dropdown-item d-flex justify-content-between align-items-center">
                                <span>{{ $branch['name'] }}</span>
                                @if(($activeBranchId ?? null) === ($branch['id'] ?? null))
                                    <i class="fe fe-check text-success"></i>
                                @endif
                            </button>
                        </form>
                    @endforeach
                    <div class="dropdown-divider"></div>
                    <a href="{{ route('branches.index') }}" class="dropdown-item">Manage Branches</a>
                </div>
            </div>
        @endif

        <button class="mobile-search-btn" id="mobileSearchToggle" aria-label="Search">
            <i class="fas fa-search"></i>
        </button>

        <div class="dropdown mobile-country-dropdown">
            <a href="#" class="country-selector" data-bs-toggle="dropdown" id="geoCountryToggle">
                <img id="geoCountryFlag" src="{{ asset('assets/img/flags/ng.png') }}" alt="NG" width="20" height="14" decoding="async">
                <span class="country-name" id="geoCountryCode">NG</span>
                <span class="country-currency" id="geoCurrencyCode">{{ $geoCurrency ?? 'NGN' }}</span>
            </a>
            <div class="dropdown-menu dropdown-menu-end" id="geoCountryMenu">
                <a href="javascript:void(0);" class="dropdown-item geo-country-item" data-country="NG"><img class="me-2" src="{{ asset('assets/img/flags/ng.png') }}" alt="NG" width="18" height="12" loading="lazy" decoding="async">Nigeria (NGN)</a>
                <a href="javascript:void(0);" class="dropdown-item geo-country-item" data-country="US"><img class="me-2" src="{{ asset('assets/img/flags/us.png') }}" alt="US" width="18" height="12" loading="lazy" decoding="async">United States (USD)</a>
                <a href="javascript:void(0);" class="dropdown-item geo-country-item" data-country="CN"><img class="me-2" src="{{ asset('assets/img/flags/cn.png') }}" alt="CN" width="18" height="12" loading="lazy" decoding="async">China (CNY)</a>
                <a href="javascript:void(0);" class="dropdown-item geo-country-item" data-country="GB"><img class="me-2" src="{{ asset('assets/img/flags/gb.png') }}" alt="GB" width="18" height="12" loading="lazy" decoding="async">United Kingdom (GBP)</a>
                <a href="javascript:void(0);" class="dropdown-item geo-country-item" data-country="EU"><img class="me-2" src="{{ asset('assets/img/flags/eu.svg') }}" alt="EU" width="18" height="12" loading="lazy" decoding="async">Europe (EUR)</a>
                <a href="javascript:void(0);" class="dropdown-item geo-country-item" data-country="CA"><img class="me-2" src="{{ asset('assets/img/flags/ca.png') }}" alt="CA" width="18" height="12" loading="lazy" decoding="async">Canada (CAD)</a>
                <a href="javascript:void(0);" class="dropdown-item geo-country-item" data-country="IN"><img class="me-2" src="{{ asset('assets/img/flags/in.png') }}" alt="IN" width="18" height="12" loading="lazy" decoding="async">India (INR)</a>
                <a href="javascript:void(0);" class="dropdown-item geo-country-item" data-country="AE"><img class="me-2" src="{{ asset('assets/img/flags/ae.png') }}" alt="AE" width="18" height="12" loading="lazy" decoding="async">UAE (AED)</a>
                <a href="javascript:void(0);" class="dropdown-item geo-country-item" data-country="ZA"><img class="me-2" src="{{ asset('assets/img/flags/za.png') }}" alt="ZA" width="18" height="12" loading="lazy" decoding="async">South Africa (ZAR)</a>
                <a href="javascript:void(0);" class="dropdown-item geo-country-item" data-country="KE"><img class="me-2" src="{{ asset('assets/img/flags/ke.png') }}" alt="KE" width="18" height="12" loading="lazy" decoding="async">Kenya (KES)</a>
                <a href="javascript:void(0);" class="dropdown-item geo-country-item" data-country="GH"><img class="me-2" src="{{ asset('assets/img/flags/gh.png') }}" alt="GH" width="18" height="12" loading="lazy" decoding="async">Ghana (GHS)</a>
            </div>
        </div>

        @if(Route::has('chat.index'))
            <a
                href="{{ route('chat.index') }}"
                class="header-indicator {{ $unreadChatCount > 0 ? 'has-alert' : '' }}"
                id="headerChatIndicator"
                aria-label="Chat messages"
                title="Chat messages"
            >
                <i class="fas fa-comments"></i>
                <span
                    class="badge rounded-pill"
                    id="headerChatBadge"
                    @if($unreadChatCount <= 0) hidden @endif
                >{{ $unreadChatCount }}</span>
            </a>
        @endif

        @if(Route::has('inbox'))
            <a
                href="{{ route('inbox') }}"
                class="header-indicator {{ $unreadMailCount > 0 ? 'has-alert' : '' }}"
                id="headerMailIndicator"
                aria-label="Inbox mail"
                title="Inbox mail"
            >
                <i class="fas fa-envelope"></i>
                <span
                    class="badge rounded-pill"
                    id="headerMailBadge"
                    @if($unreadMailCount <= 0) hidden @endif
                >{{ $unreadMailCount }}</span>
            </a>
        @endif

        <div class="dropdown mobile-notification-dropdown">
            <a href="#" class="notification-bell {{ $unreadNotificationCount > 0 ? 'has-alert' : '' }}" id="headerNotificationIndicator" data-bs-toggle="dropdown">
                <i class="fas fa-bell"></i>
                <span
                    class="badge rounded-pill bg-danger"
                    id="headerNotificationBadge"
                    @if($unreadNotificationCount <= 0) hidden @endif
                >{{ $unreadNotificationCount }}</span>
            </a>
            <div class="dropdown-menu dropdown-menu-end" style="min-width:320px">
                <div class="p-3 border-bottom d-flex justify-content-between align-items-center">
                    <span class="fw-bold">Notifications</span>
                    <a href="javascript:void(0)" class="small text-primary text-decoration-none" id="markAllNotificationsRead">
                        Mark all as read
                    </a>
                </div>
                <div style="max-height: 300px;overflow-y:auto">
                    @forelse($notifications as $notification)
                        @php $data = json_decode($notification->data, true); @endphp
                        <a href="{{ route('notifications.index') }}" class="dropdown-item p-3 border-bottom header-notification-item" data-notification-id="{{ $notification->id }}">
                            <div class="small text-wrap">
                                {{ $data['message'] ?? 'New system update available' }}
                            </div>
                            <div class="text-muted" style="font-size:10px">
                                {{ \Carbon\Carbon::parse($notification->created_at)->diffForHumans() }}
                            </div>
                        </a>
                    @empty
                        <div class="p-4 text-center text-muted">No new notifications</div>
                    @endforelse
                </div>
            </div>
        </div>

        @auth
        <div class="dropdown profile-dropdown">
            <a href="#" class="user-profile" id="headerProfileMenu" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Open profile menu">
                <img src="{{ $profileImagePath }}" alt="{{ $user->name }}" class="user-avatar" width="36" height="36" decoding="async" onerror="this.onerror=null;this.src='{{ $defaultAvatar }}';">
                <div class="user-info">
                    <div class="user-role">{{ $user->role ?? 'Staff' }}</div>
                    <div class="user-name">{{ $user->name }}</div>
                </div>
            </a>
            <div class="dropdown-menu dropdown-menu-end" aria-labelledby="headerProfileMenu">
                <a class="dropdown-item" href="{{ $profileUrl }}">
                    <i class="fas fa-user me-2"></i> My Profile
                </a>
                <a class="dropdown-item" href="{{ $settingsUrl }}">
                    <i class="fas fa-cog me-2"></i> Settings
                </a>
                @if($isBusinessOwnerHeader)
                    <a class="dropdown-item" href="{{ $desktopAppReleaseUrl }}" target="_blank" rel="noopener noreferrer">
                        <i class="fas fa-download me-2"></i> Download Windows Desktop
                    </a>
                @endif
                @if($headerCanAddBusiness && $headerBusinessWorkspaces->count() <= 1 && !$isDeploymentManagerHeader && !$isAgentHeader)
                    <a class="dropdown-item" href="{{ route('workspace.businesses.create') }}">
                        <i class="fe fe-plus-circle me-2"></i>Add another business
                    </a>
                @endif
                @if(Route::has('remote-support'))
                    <a class="dropdown-item" href="{{ route('remote-support') }}">
                        <i class="fas fa-headset me-2"></i> Remote Support
                    </a>
                @endif
                <div class="dropdown-divider"></div>
                <a class="dropdown-item text-danger" href="javascript:void(0);"
                    onclick="document.getElementById('logout-form-header').submit();">
                    <i class="fas fa-sign-out-alt me-2"></i> Log Out
                </a>
            </div>
        </div>
        @endauth

    </div>
</div>

<div class="mobile-search-overlay" id="mobileSearchOverlay">
    <div class="header-search" style="max-width:100%">
        <input type="text" id="mobileGlobalSearch" placeholder="{{ $headerSearchPlaceholder }}" autocomplete="off">
        <i class="fas fa-search search-icon"></i>
        <div class="search-results" id="mobileSearchResults"></div>
    </div>
</div>

<form id="logout-form-header" action="{{ route('emergency.logout') }}" method="POST" class="d-none">
    @csrf
</form>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const compactSidebar = window.matchMedia('(max-width: 1023.98px)');
    const readPreference = (key) => { try { return localStorage.getItem(key); } catch (_) { return null; } };
    const writePreference = (key, value) => { try { localStorage.setItem(key, value); } catch (_) {} };

    const geoFlag = document.getElementById('geoCountryFlag');
    const geoCode = document.getElementById('geoCountryCode');
    const geoCurrencyCode = document.getElementById('geoCurrencyCode');
    const geoItems = document.querySelectorAll('.geo-country-item');
    const geoFlags = {
        NG: @json(asset('assets/img/flags/ng.png')),
        US: @json(asset('assets/img/flags/us.png')),
        CN: @json(asset('assets/img/flags/cn.png')),
        GB: @json(asset('assets/img/flags/gb.png')),
        EU: @json(asset('assets/img/flags/eu.svg')),
        CA: @json(asset('assets/img/flags/ca.png')),
        IN: @json(asset('assets/img/flags/in.png')),
        AE: @json(asset('assets/img/flags/ae.png')),
        ZA: @json(asset('assets/img/flags/za.png')),
        KE: @json(asset('assets/img/flags/ke.png')),
        GH: @json(asset('assets/img/flags/gh.png'))
    };
    const geoCurrencies = {
        NG: 'NGN',
        US: 'USD',
        CN: 'CNY',
        GB: 'GBP',
        EU: 'EUR',
        CA: 'CAD',
        IN: 'INR',
        AE: 'AED',
        ZA: 'ZAR',
        KE: 'KES',
        GH: 'GHS'
    };

    const euRegions = ['FR', 'DE', 'ES', 'IT', 'PT', 'NL', 'BE', 'AT', 'IE', 'FI', 'SE', 'DK', 'PL', 'CZ', 'GR', 'RO', 'HU'];
    const normalizeGeoCountry = (rawCode) => {
        const code = String(rawCode || '').toUpperCase();
        if (euRegions.includes(code)) return 'EU';
        return geoFlags[code] ? code : 'NG';
    };

    const timezoneCountry = () => {
        try {
            const tz = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
            if (tz.includes('Lagos')) return 'NG';
            if (tz.includes('Nairobi')) return 'KE';
            if (tz.includes('Accra')) return 'GH';
            if (tz.includes('Johannesburg')) return 'ZA';
            if (tz.includes('Dubai')) return 'AE';
            if (tz.includes('Kolkata')) return 'IN';
            if (tz.includes('London')) return 'GB';
            if (tz.includes('Toronto') || tz.includes('Vancouver')) return 'CA';
            if (tz.includes('New_York') || tz.includes('Chicago') || tz.includes('Los_Angeles')) return 'US';
            if (tz.includes('Shanghai') || tz.includes('Hong_Kong')) return 'CN';
            if (tz.includes('Paris') || tz.includes('Berlin') || tz.includes('Rome') || tz.includes('Madrid')) return 'EU';
        } catch (e) {}

        return '';
    };

    const localeCountry = () => {
        try {
            const locale = Intl.DateTimeFormat().resolvedOptions().locale || navigator.language || 'en-NG';
            const region = locale.split('-').pop();
            if (region && region.length >= 2) {
                return normalizeGeoCountry(region);
            }
        } catch (e) {}

        return '';
    };

    const setGeoCookie = (country) => {
        const oneYear = 60 * 60 * 24 * 365;
        document.cookie = `smat_country=${country}; path=/; max-age=${oneYear}; SameSite=Lax`;
    };

    const applyGeoCountryUi = (country) => {
        const code = normalizeGeoCountry(country);
        if (geoFlag) geoFlag.src = geoFlags[code] || geoFlags.NG;
        if (geoCode) geoCode.textContent = code;
        if (geoCurrencyCode) geoCurrencyCode.textContent = geoCurrencies[code] || 'NGN';
        writePreference('smat_country', code);
        setGeoCookie(code);
        document.dispatchEvent(new CustomEvent('smat:geo-change', {
            detail: {
                country: code,
                currency: geoCurrencies[code] || 'NGN'
            }
        }));
    };

    const cookieMatch = document.cookie.match(/(?:^|;\s*)smat_country=([^;]+)/);
    const cookieCountry = cookieMatch ? decodeURIComponent(cookieMatch[1]) : '';
    const geoSaved = readPreference('smat_country');
    const serverDefault = @json($geoCountry ?? 'NG');
    const detectedCountry = timezoneCountry() || localeCountry();
    const persistedCountry = geoSaved || cookieCountry || '';
    const initialCountry = persistedCountry || detectedCountry || serverDefault || 'NG';
    applyGeoCountryUi(initialCountry);

    geoItems.forEach((item) => {
        item.addEventListener('click', function () {
            const country = this.getAttribute('data-country');
            applyGeoCountryUi(country);
        });
    });

    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    const markAllRead = document.getElementById('markAllNotificationsRead');
    const notificationItems = document.querySelectorAll('.header-notification-item');
    const headerSummaryUrl = @json(Route::has('notifications.summary') ? route('notifications.summary') : null);
    const notificationBadge = document.getElementById('headerNotificationBadge');
    const notificationIndicator = document.getElementById('headerNotificationIndicator');
    const chatBadge = document.getElementById('headerChatBadge');
    const chatIndicator = document.getElementById('headerChatIndicator');
    const mailBadge = document.getElementById('headerMailBadge');
    const mailIndicator = document.getElementById('headerMailIndicator');

    const applyHeaderBadge = (badgeEl, indicatorEl, count) => {
        if (!badgeEl || !indicatorEl) return;
        const value = Number(count || 0);
        badgeEl.textContent = String(value);
        badgeEl.hidden = value <= 0;
        indicatorEl.classList.toggle('has-alert', value > 0);
    };

    const refreshHeaderAttention = async () => {
        if (!headerSummaryUrl || document.hidden) return;

        try {
            const response = await fetch(headerSummaryUrl, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                credentials: 'same-origin'
            });

            if (!response.ok) return;

            const data = await response.json();
            applyHeaderBadge(notificationBadge, notificationIndicator, data.notification_count);
            applyHeaderBadge(chatBadge, chatIndicator, data.chat_count);
            applyHeaderBadge(mailBadge, mailIndicator, data.mail_count);
        } catch (error) {
            console.error('Header attention refresh failed', error);
        }
    };

    if (markAllRead) {
        markAllRead.addEventListener('click', async function (e) {
            e.preventDefault();
            try {
                const response = await fetch(@json(route('notifications.mark-all-read')), {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken,
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    },
                    credentials: 'same-origin'
                });
                if (!response.ok) {
                    throw new Error(`Mark-all-read failed with HTTP ${response.status}`);
                }
                await refreshHeaderAttention();
                window.location.reload();
            } catch (error) {
                console.error('Notification mark-all-read failed', error);
            }
        });
    }

    notificationItems.forEach((item) => {
        item.addEventListener('click', async function (event) {
            const notificationId = this.getAttribute('data-notification-id');
            if (!notificationId) return;

            event.preventDefault();
            const destination = this.href;
            try {
                const response = await fetch(@json(url('/notifications/mark-read')) + '/' + notificationId, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken,
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    },
                    credentials: 'same-origin'
                });
                if (!response.ok) {
                    throw new Error(`Mark-read failed with HTTP ${response.status}`);
                }
                await refreshHeaderAttention();
            } catch (error) {
                console.error('Notification mark-read failed', error);
            } finally {
                window.location.assign(destination);
            }
        });
    });

    refreshHeaderAttention();
    window.setInterval(refreshHeaderAttention, 60000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) refreshHeaderAttention();
    });

    /* ════════════════════════════════════════════
       SIDEBAR DETECTION
       Supports both sidebar types:
         - Regular:    #sidebar  (div.sidebar)
         - Deployment: #deploymentSidebar  (aside.deployment-sidebar)
       ════════════════════════════════════════════ */
    function getSidebar() {
        return document.getElementById('sidebar')
            || document.getElementById('deploymentSidebar')
            || document.querySelector('.deployment-sidebar')
            || document.querySelector('.sidebar');
    }

    const SIDEBAR_SCROLL_KEY = 'smartprobook.sidebar.scrollTop';
    let sidebarScrollRestoreLocked = false;

    function getSidebarScrollContainers() {
        const sidebar = getSidebar();
        if (!sidebar) return [];

        const containers = [];
        const slimScrollWrapper = sidebar.querySelector('.slimScrollDiv');
        const sidebarInner = sidebar.querySelector('.sidebar-inner');
        const sidebarBody = sidebar.querySelector('.sidebar-body');
        const sidebarContent = sidebar.querySelector('.sidebar-content');

        if (slimScrollWrapper) {
            containers.push(slimScrollWrapper);
        }

        if (sidebarInner?.parentElement?.classList.contains('slimScrollDiv')) {
            containers.push(sidebarInner.parentElement);
        }

        if (sidebarInner) {
            containers.push(sidebarInner);
        }

        if (sidebarBody) {
            containers.push(sidebarBody);
        }

        if (sidebarContent) {
            containers.push(sidebarContent);
        }

        containers.push(sidebar);

        return Array.from(new Set(containers.filter(Boolean)));
    }

    function getSidebarScrollPosition() {
        const containers = getSidebarScrollContainers();
        if (!containers.length) return 0;

        return containers.reduce(function (currentScrollTop, container) {
            return Math.max(currentScrollTop, Math.round(container.scrollTop || 0));
        }, 0);
    }

    function applySidebarScrollPosition(nextScrollTop) {
        getSidebarScrollContainers().forEach(function (container) {
            container.scrollTop = nextScrollTop;
        });
    }

    function saveSidebarScrollPosition() {
        const nextScrollTop = getSidebarScrollPosition();
        try {
            sessionStorage.setItem(SIDEBAR_SCROLL_KEY, String(nextScrollTop));
        } catch (error) {
            // Ignore storage failures and keep the sidebar usable.
        }
    }

    function restoreSidebarScrollPosition() {
        if (sidebarScrollRestoreLocked) return;

        if (!getSidebarScrollContainers().length) return;

        let storedScrollTop = null;

        try {
            storedScrollTop = sessionStorage.getItem(SIDEBAR_SCROLL_KEY);
        } catch (error) {
            storedScrollTop = null;
        }

        if (storedScrollTop === null || storedScrollTop === '') {
            return;
        }

        const nextScrollTop = parseInt(storedScrollTop, 10);
        if (Number.isNaN(nextScrollTop)) {
            return;
        }

        sidebarScrollRestoreLocked = true;

        applySidebarScrollPosition(nextScrollTop);

        window.requestAnimationFrame(function () {
            applySidebarScrollPosition(nextScrollTop);
            window.setTimeout(function () {
                applySidebarScrollPosition(nextScrollTop);
                window.setTimeout(function () {
                    applySidebarScrollPosition(nextScrollTop);
                    sidebarScrollRestoreLocked = false;
                }, 180);
            }, 120);
        });
    }

    function bindSidebarScrollPersistence() {
        getSidebarScrollContainers().forEach(function (container) {
            if (container.dataset.scrollPersistenceBound === 'true') {
                return;
            }

            container.dataset.scrollPersistenceBound = 'true';
            container.addEventListener('scroll', saveSidebarScrollPosition, { passive: true });
        });
    }

    function refreshSidebarScrollPersistence() {
        bindSidebarScrollPersistence();
        restoreSidebarScrollPosition();
    }

    const desktopBtn   = document.getElementById('toggle_btn');

    /* ── Open sidebar on mobile ── */
    function openMobileSidebar() {
        const sb = getSidebar();
        if (!sb) return;
        sb.classList.add('mobile-open');
        document.getElementById('sidebar-overlay')?.classList.add('active');
        document.body.classList.add('sidebar-mobile-open');
        document.querySelector('.main-wrapper')?.classList.add('slide-nav');
        document.documentElement.classList.add('menu-opened');
        document.querySelector('.sidebar-overlay')?.classList.add('opened');
        const mobileBtn = document.getElementById('mobile_btn');
        mobileBtn?.setAttribute('aria-expanded', 'true');
        mobileBtn?.setAttribute('aria-label', 'Close menu');
        // Animate hamburger → X
        mobileBtn?.classList.add('is-open');
    }

    /* ── Close sidebar on mobile ── */
    function closeMobileSidebar() {
        const sb = getSidebar();
        if (!sb) return;
        sb.classList.remove('mobile-open');
        document.getElementById('sidebar-overlay')?.classList.remove('active');
        document.body.classList.remove('sidebar-mobile-open');
        document.querySelector('.main-wrapper')?.classList.remove('slide-nav');
        document.documentElement.classList.remove('menu-opened');
        document.querySelector('.sidebar-overlay')?.classList.remove('opened');
        const mobileBtn = document.getElementById('mobile_btn');
        mobileBtn?.setAttribute('aria-expanded', 'false');
        mobileBtn?.setAttribute('aria-label', 'Open menu');
        mobileBtn?.classList.remove('is-open');
    }

    if (document.documentElement.dataset.sidebarControlsBound !== 'true') {
        document.documentElement.dataset.sidebarControlsBound = 'true';

        document.addEventListener('click', function (event) {
            const target = event.target instanceof Element ? event.target : null;
            target?.closest('#mobile_btn, #toggle_btn')?.setAttribute('data-sidebar-managed', 'true');
        }, true);

        document.addEventListener('click', function (event) {
            const target = event.target instanceof Element ? event.target : null;
            const mobileBtn = target?.closest('#mobile_btn');
            const desktopBtn = target?.closest('#toggle_btn');
            const button = mobileBtn || desktopBtn;
            if (!button) return;

            event.preventDefault();
            event.stopPropagation();
            event.stopImmediatePropagation();

            if (mobileBtn) {
                const sidebar = getSidebar();
                if (!sidebar) return;
                sidebar.classList.contains('mobile-open') ? closeMobileSidebar() : openMobileSidebar();
                return;
            }

            if (compactSidebar.matches) {
                openMobileSidebar();
                return;
            }

            const isCollapsed = document.body.classList.contains('sidebar-collapsed');
            if (isCollapsed) {
                document.body.classList.remove('sidebar-collapsed', 'mini-sidebar', 'sidebar-icon-only', 'expand-menu');
                writePreference('sidebarCollapsed', 'false');
            } else {
                document.body.classList.add('sidebar-collapsed');
                document.body.classList.remove('mini-sidebar', 'sidebar-icon-only', 'expand-menu');
                writePreference('sidebarCollapsed', 'true');
            }
        });

        document.addEventListener('click', function (event) {
            const target = event.target instanceof Element ? event.target : null;
            if (target?.closest('#sidebar-overlay')) closeMobileSidebar();
        });
    }

    /* ── Close on ESC ── */
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeMobileSidebar();
    });

    /* ── Close sidebar when a nav link is tapped on mobile ── */
    // This prevents the sidebar staying open after navigation
    document.addEventListener('click', function (e) {
        const sb = getSidebar();
        if (!sb || !sb.classList.contains('mobile-open')) return;
        const link = e.target.closest('a[href]');
        if (link && sb.contains(link) && link.getAttribute('href') !== '#'
            && link.getAttribute('href') !== 'javascript:void(0);'
            && !link.querySelector('.menu-arrow')) {
            // Small delay so the page starts navigating before sidebar closes
            setTimeout(closeMobileSidebar, 80);
        }
    });

    /* ════════════════════════════════════════════
       DESKTOP SIDEBAR COLLAPSE TOGGLE
       ════════════════════════════════════════════ */
    if (desktopBtn) {
        // Restore desktop collapsed state on load
        if (!compactSidebar.matches && readPreference('sidebarCollapsed') === 'true') {
            document.body.classList.add('sidebar-collapsed');
        }
    }

    function normalizeSidebarState() {
        // Always clear any stale mobile-open state first
        closeMobileSidebar();
        document.body.classList.remove('expand-menu');
        if (compactSidebar.matches) {
            document.body.classList.remove('sidebar-collapsed', 'mini-sidebar', 'sidebar-icon-only');
        } else {
            if (readPreference('sidebarCollapsed') === 'true') {
                document.body.classList.add('sidebar-collapsed');
                document.body.classList.remove('mini-sidebar', 'sidebar-icon-only');
            } else {
                document.body.classList.remove('sidebar-collapsed', 'mini-sidebar', 'sidebar-icon-only');
            }
        }
    }

    compactSidebar.addEventListener('change', normalizeSidebarState);

    normalizeSidebarState();
    refreshSidebarScrollPersistence();

    document.addEventListener('DOMContentLoaded', refreshSidebarScrollPersistence);
    window.addEventListener('load', refreshSidebarScrollPersistence);
    window.addEventListener('pageshow', refreshSidebarScrollPersistence);
    window.addEventListener('pagehide', saveSidebarScrollPosition);
    window.addEventListener('beforeunload', saveSidebarScrollPosition);

    // Close mobile sidebar if user clicks anywhere outside it (e.g., branch dropdown)
    document.addEventListener('click', function (e) {
        const sb = getSidebar();
        if (!sb || !sb.classList.contains('mobile-open')) return;
        const mobileBtn = document.getElementById('mobile_btn');
        if (mobileBtn && (e.target === mobileBtn || mobileBtn.contains(e.target))) return;
        if (sb.contains(e.target)) return;
        closeMobileSidebar();
    });

    // Disable legacy jQuery mini-sidebar toggle to avoid stuck state.
    if (window.jQuery) {
        window.jQuery(document).off('click', '#toggle_btn');
    }

    document.addEventListener('click', function (e) {
        const link = e.target.closest('a[href]');
        const sidebar = getSidebar();
        if (!link || !sidebar || !sidebar.contains(link)) return;
        const href = (link.getAttribute('href') || '').trim();
        if (href === '' || href === '#' || href.toLowerCase() === 'javascript:void(0);') return;
        saveSidebarScrollPosition();
    }, true);

    /* ════════════════════════════════════════════
       SEARCH
       ════════════════════════════════════════════ */
    const searchConfig = { minChars: 1 };
    const searchableData = @json($headerSearchItems);

    function renderSearchResults(query, container) {
        if (!container) return;

        const trimmedQuery = String(query || '').trim().toLowerCase();
        if (trimmedQuery.length < searchConfig.minChars) {
            container.classList.remove('show');
            container.innerHTML = '';
            return;
        }

        const results = searchableData.filter((item) => {
            const haystack = [
                item.title || '',
                item.subtitle || '',
                ...(item.keywords || [])
            ].join(' ').toLowerCase();

            return haystack.includes(trimmedQuery);
        }).slice(0, 8);

        if (!results.length) {
            container.innerHTML = '<div class="search-no-results">No matching pages found</div>';
            container.classList.add('show');
            return;
        }

        container.innerHTML = results.map((item) => `
            <a href="${item.url}" class="search-result-item">
                <span class="search-result-icon"><i class="fas ${item.icon}"></i></span>
                <span class="search-result-body">
                    <span class="search-result-title">${item.title}</span>
                    <span class="search-result-subtitle">${item.subtitle || ''}</span>
                </span>
            </a>
        `).join('');
        container.classList.add('show');
    }

    function bindSearchInput(inputId, resultsId) {
        const input = document.getElementById(inputId);
        const results = document.getElementById(resultsId);
        if (!input || !results) return;

        input.addEventListener('input', function () {
            renderSearchResults(this.value, results);
        });

        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                const firstResult = results.querySelector('.search-result-item');
                if (firstResult) {
                    window.location.href = firstResult.getAttribute('href');
                }
            }
        });

        document.addEventListener('click', function (e) {
            if (!input.closest('.header-search')?.contains(e.target) && !results.contains(e.target)) {
                results.classList.remove('show');
            }
        });
    }

    bindSearchInput('globalSearch', 'searchResults');
    bindSearchInput('mobileGlobalSearch', 'mobileSearchResults');

    /* ── Mobile search overlay toggle ── */
    const mSearchBtn = document.getElementById('mobileSearchToggle');
    const mOverlay   = document.getElementById('mobileSearchOverlay');
    if (mSearchBtn && mOverlay) {
        mSearchBtn.addEventListener('click', function () {
            mOverlay.classList.toggle('active');
            if (mOverlay.classList.contains('active')) {
                document.getElementById('mobileGlobalSearch')?.focus();
            }
        });
    }
});
</script>
