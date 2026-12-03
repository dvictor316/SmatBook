<ul>
    <li class="menu-title"><span>Starter</span></li>

    <li class="{{ Request::is('home', 'dashboard') ? 'active' : '' }}">
        <a href="{{ route('home') }}">
            <i class="fe fe-home"></i>
            <span>Dashboard</span>
        </a>
    </li>

    <li class="{{ Request::routeIs('sales.showPos') ? 'active' : '' }}">
        <a href="{{ route('sales.showPos') }}">
            <i class="fe fe-shopping-cart"></i>
            <span>New Sale</span>
        </a>
    </li>

    <li class="{{ Request::routeIs('pos.reports') ? 'active' : '' }}">
        <a href="{{ route('pos.reports') }}">
            <i class="fe fe-bar-chart-2"></i>
            <span>POS Reports</span>
        </a>
    </li>

    @include('layout.partials.sidebars.pos-credit-approvals-link')
    @include('layout.partials.sidebars.deleted-invoices-link')

    <li class="{{ Request::routeIs('product-list') ? 'active' : '' }}">
        <a href="{{ route('product-list') }}">
            <i class="fe fe-package"></i>
            <span>Products</span>
        </a>
    </li>

    @if(\App\Support\HotelAccess::userIsHotelTenant(auth()->user()))
        <li class="menu-title"><span>Hotel</span></li>
        @include('hotel.partials.tenant-sidebar-menu-flat')
    @endif

    @if(\App\Support\LivestockAccess::userIsLivestockTenant(auth()->user()))
        <li class="menu-title"><span>Livestock Farm</span></li>
        @include('livestock.partials.sidebar-menu')
    @endif

    <li class="{{ Request::routeIs('inventory.Products', 'product-list') ? 'active' : '' }}">
        <a href="{{ route('product-list') }}">
            <i class="fe fe-archive"></i>
            <span>Stock Overview</span>
        </a>
    </li>

    @if(auth()->user()?->isSuperAdmin() || auth()->user()?->hasPermissionTo('user_management.users.view'))
        <li class="{{ Request::routeIs('users.index') ? 'active' : '' }}">
            <a href="{{ route('users.index') }}">
                <i class="fe fe-user-plus"></i>
                <span>Users</span>
            </a>
        </li>
    @endif

    @if(auth()->user()?->isSuperAdmin() || (auth()->user()?->canManageRoles() && auth()->user()?->hasPermissionTo('roles.roles.view')))
        <li class="{{ Request::routeIs('roles.index') ? 'active' : '' }}">
            <a href="{{ route('roles.index') }}">
                <i class="fe fe-shield"></i>
                <span>Roles & Permission</span>
            </a>
        </li>
    @endif

    <li class="submenu {{ Request::routeIs('profile', 'offline-app.settings', 'settings.index') ? 'active subdrop' : '' }}">
        <a href="#"><i class="fe fe-settings"></i><span>Settings</span><span class="menu-arrow"></span></a>
        <ul>
            <li><a href="{{ route('profile') }}">Profile</a></li>
            @if(Route::has('settings.index'))
                <li><a href="{{ route('settings.index') }}">Settings</a></li>
            @endif
            @if(Route::has('offline-app.settings'))
                <li><a href="{{ route('offline-app.settings') }}">Offline App</a></li>
            @endif
        </ul>
    </li>

    <li class="{{ Request::routeIs('membership-plans') ? 'active' : '' }}">
        <a href="{{ route('membership-plans') }}">
            <i class="fe fe-settings"></i>
            <span>Billing & Subscription</span>
        </a>
    </li>
</ul>
