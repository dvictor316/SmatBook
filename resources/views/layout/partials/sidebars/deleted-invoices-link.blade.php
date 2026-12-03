@if(auth()->user()?->canManageRoles() && (int) (session('current_tenant_id') ?: auth()->user()?->company_id) > 0)
    <li>
        <a href="{{ route('sales.deleted-invoices.index') }}" @if(request()->routeIs('sales.deleted-invoices.*')) class="active" aria-current="page" @endif>Deleted Invoices</a>
    </li>
@endif
