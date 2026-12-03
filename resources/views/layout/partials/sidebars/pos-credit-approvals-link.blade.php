@php
    $approvalUser = auth()->user();
    $approvalCompanyId = (int) (session('current_tenant_id') ?? $approvalUser?->company_id);
    $isApprovalsPage = request()->routeIs('pos.credit-approvals.*');
@endphp

@if($approvalCompanyId > 0 && $approvalUser?->canManageRoles() && $approvalUser->hasPermissionTo('approval_queue.approval_queue.view'))
    <li>
        <a href="{{ route('pos.credit-approvals.index') }}" @if($isApprovalsPage) class="active" aria-current="page" @endif>
            POS Credit Approvals
        </a>
    </li>
@endif
