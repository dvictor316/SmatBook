@php
    $dashboardBusinessName = trim((string) ($company?->company_name ?? ''))
        ?: trim((string) ($company?->name ?? ''))
        ?: trim((string) session('current_tenant_name', ''))
        ?: trim((string) (auth()->user()?->company?->company_name ?? ''))
        ?: trim((string) (auth()->user()?->company?->name ?? ''))
        ?: trim((string) (\App\Models\Setting::businessProfile()['company_name'] ?? ''));
@endphp

@if($dashboardBusinessName !== '')
    <h1 class="plan-dashboard-business-name">{{ $dashboardBusinessName }}</h1>
@endif
<div class="plan-dashboard-view-label">{{ $dashboardViewLabel }}</div>
