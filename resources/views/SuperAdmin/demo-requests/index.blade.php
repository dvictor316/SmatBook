@extends('layout.mainlayout')

@section('style')
<style>
    .demo-list-page .page-header { margin-bottom: 12px; padding-bottom: 8px; }
    .demo-list-page .page-title { margin-bottom: 2px; font-size: 1.35rem; }
    .demo-list-page .breadcrumb { margin-bottom: 0; }
    .demo-list-page .demo-summary-row { margin-bottom: 8px; }
    .demo-list-page .demo-summary-row .card { margin-bottom: 8px; }
    .demo-list-page .demo-summary-row .card-body { padding: 10px 14px; }
    .demo-list-page .demo-summary-row .db-info h6 { margin-bottom: 2px; font-size: .8rem; }
    .demo-list-page .demo-summary-row .db-info h3 { margin-bottom: 0; font-size: 1.25rem; }
    .demo-list-page .demo-summary-row .db-icon { width: 38px; height: 38px; }
    .demo-list-page .demo-settings-card { margin-bottom: 10px; }
    .demo-list-page .demo-settings-card > summary { display: flex; align-items: center; justify-content: space-between; gap: 12px; cursor: pointer; list-style: none; }
    .demo-list-page .demo-settings-card > summary::-webkit-details-marker { display: none; }
    .demo-list-page .demo-settings-card > summary::after { content: '+'; color: #1755a1; font-size: 1.25rem; font-weight: 700; }
    .demo-list-page .demo-settings-card[open] > summary::after { content: '−'; }
    .demo-list-page .demo-settings-card .card-body { padding-top: 12px; padding-bottom: 12px; }
    .demo-list-page .demo-settings-card .form-group { margin-bottom: 10px; }
    @media (max-width: 575px) {
        .demo-list-page .demo-settings-card > summary { align-items: flex-start; }
        .demo-list-page .demo-settings-card > summary small { display: none; }
    }
</style>
@endsection

@section('content')
@php $page = 'demo_requests'; @endphp

<div class="page-wrapper">
    <div class="content container-fluid demo-list-page">

        <div class="page-header d-print-none">
            <div class="row align-items-center">
                <div class="col">
                    <h3 class="page-title">Demo Requests</h3>
                    <ul class="breadcrumb">
                        <li class="breadcrumb-item"><a href="{{ route('super_admin.dashboard') }}">Dashboard</a></li>
                        <li class="breadcrumb-item active">Demo Requests</li>
                    </ul>
                </div>
            </div>
        </div>

        {{-- Flash messages --}}
        @if (session('success'))
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                {{ session('success') }}
                <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
            </div>
        @endif
        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                {{ session('error') }}
                <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
            </div>
        @endif
        @if ($errors->any())
            <div class="alert alert-danger" role="alert">
                {{ $errors->first() }}
            </div>
        @endif

        {{-- Summary cards --}}
        <div class="row demo-summary-row">
            <div class="col-xl-3 col-sm-6 col-12">
                <div class="card bg-comman w-100">
                    <div class="card-body">
                        <div class="db-widgets d-flex justify-content-between align-items-center">
                            <div class="db-info">
                                <h6>Pending</h6>
                                <h3 class="text-warning">{{ $counts['pending'] }}</h3>
                            </div>
                            <div class="db-icon bg-warning-light">
                                <i class="fas fa-hourglass-half text-warning"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl-3 col-sm-6 col-12">
                <div class="card bg-comman w-100">
                    <div class="card-body">
                        <div class="db-widgets d-flex justify-content-between align-items-center">
                            <div class="db-info">
                                <h6>Approved</h6>
                                <h3 class="text-success">{{ $counts['approved'] }}</h3>
                            </div>
                            <div class="db-icon bg-success-light">
                                <i class="fas fa-check-circle text-success"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl-3 col-sm-6 col-12">
                <div class="card bg-comman w-100">
                    <div class="card-body">
                        <div class="db-widgets d-flex justify-content-between align-items-center">
                            <div class="db-info">
                                <h6>Rejected</h6>
                                <h3 class="text-danger">{{ $counts['rejected'] }}</h3>
                            </div>
                            <div class="db-icon bg-danger-light">
                                <i class="fas fa-times-circle text-danger"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl-3 col-sm-6 col-12">
                <div class="card bg-comman w-100">
                    <div class="card-body">
                        <div class="db-widgets d-flex justify-content-between align-items-center">
                            <div class="db-info">
                                <h6>Expired</h6>
                                <h3 class="text-secondary">{{ $counts['expired'] }}</h3>
                            </div>
                            <div class="db-icon bg-secondary-light">
                                <i class="fas fa-calendar-times text-secondary"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <details class="card demo-settings-card">
            <summary class="card-header">
                <span>
                    <strong>Demo Mode Controls</strong>
                    <small class="d-block text-muted">Expand to change demo access and route restrictions.</small>
                </span>
            </summary>
            <div class="card-body">
                <form method="POST" action="{{ route('super_admin.demo_requests.settings.update') }}">
                    @csrf
                    <div class="row">
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="d-block">Availability</label>
                                <div class="custom-control custom-switch">
                                    <input type="hidden" name="enabled" value="0">
                                    <input type="checkbox" class="custom-control-input" id="demo_enabled" name="enabled" value="1" {{ !empty($demoConfig['enabled']) ? 'checked' : '' }}>
                                    <label class="custom-control-label" for="demo_enabled">Accept demo requests</label>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label class="d-block">Auto Reset</label>
                                <div class="custom-control custom-switch">
                                    <input type="hidden" name="auto_reset_on_session_start" value="0">
                                    <input type="checkbox" class="custom-control-input" id="demo_auto_reset" name="auto_reset_on_session_start" value="1" {{ !empty($demoConfig['auto_reset_on_session_start']) ? 'checked' : '' }}>
                                    <label class="custom-control-label" for="demo_auto_reset">Reset on new session</label>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Blocked Route Prefixes</label>
                                <input type="text" name="blocked_route_prefixes" class="form-control" value="{{ implode(',', $demoConfig['blocked_route_prefixes'] ?? []) }}">
                                <small class="text-muted">Comma-separated route prefixes blocked in demo mode.</small>
                            </div>
                        </div>
                        <div class="col-md-8">
                            <div class="form-group mb-0">
                                <label>Blocked Route Names</label>
                                <input type="text" name="blocked_routes" class="form-control" value="{{ implode(',', $demoConfig['blocked_routes'] ?? []) }}">
                            </div>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <button type="submit" class="btn btn-primary w-100">Save Demo Settings</button>
                        </div>
                    </div>
                </form>
            </div>
        </details>

        {{-- Filter tabs --}}
        <div class="card mb-0">
            <div class="card-header pt-3 pb-0">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <ul class="nav nav-tabs nav-tabs-bottom">
                        @foreach(['', 'pending', 'approved', 'rejected', 'expired'] as $tab)
                            @php
                                $label = $tab === '' ? 'All' : ucfirst($tab);
                                $active = request('status', '') === $tab;
                                $url = $tab === '' ? route('super_admin.demo_requests.index') : route('super_admin.demo_requests.index', ['status' => $tab]);
                            @endphp
                            <li class="nav-item">
                                <a class="nav-link {{ $active ? 'active' : '' }}" href="{{ $url }}">
                                    {{ $label }}
                                    @if($tab !== '' && $counts[$tab] > 0)
                                        <span class="badge badge-pill
                                            {{ $tab === 'pending' ? 'badge-warning' : ($tab === 'approved' ? 'badge-success' : ($tab === 'rejected' ? 'badge-danger' : 'badge-secondary')) }}
                                            ml-1">{{ $counts[$tab] }}</span>
                                    @endif
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    <form id="demo-bulk-delete-form" method="POST" action="{{ route('super_admin.demo_requests.bulk-destroy') }}" onsubmit="return confirm('Permanently delete all selected demo requests and their linked demo workspace data? This cannot be undone.');">
                        @csrf
                        @method('DELETE')
                        <button id="demo-bulk-delete-button" type="submit" class="btn btn-sm btn-danger" disabled>
                            <i class="fas fa-trash-alt" aria-hidden="true"></i>
                            Delete selected (<span id="demo-selected-count">0</span>)
                        </button>
                    </form>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-center mb-0">
                        <thead>
                            <tr>
                                <th><input type="checkbox" id="demo-select-all" aria-label="Select up to 25 demo requests on this page"></th>
                                <th>#</th>
                                <th>Full Name</th>
                                <th>Company</th>
                                <th>Email</th>
                                <th>Phone</th>
                                <th>Country</th>
                                <th>Status</th>
                                <th>Submitted</th>
                                <th>Access</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($demoRequests as $req)
                                <tr>
                                    <td><input type="checkbox" class="demo-request-checkbox" form="demo-bulk-delete-form" name="ids[]" value="{{ $req->id }}" aria-label="Select demo request for {{ $req->full_name }}"></td>
                                    <td>{{ $loop->iteration }}</td>
                                    <td>{{ $req->full_name }}</td>
                                    <td>{{ $req->company_name }}</td>
                                    <td>{{ $req->email }}</td>
                                    <td>{{ $req->phone }}</td>
                                    <td>{{ $req->country }}</td>
                                    <td>
                                        <span class="badge {{ $req->statusBadgeClass() }}">{{ ucfirst($req->status) }}</span>
                                    </td>
                                    <td>{{ $req->created_at->format('d M Y') }}</td>
                                    <td>
                                        @if($req->status === 'approved')
                                            No scheduled expiry
                                        @elseif($req->status === 'expired')
                                            Deactivated
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td>
                                        <a href="{{ route('super_admin.demo_requests.show', $req->id) }}" class="btn btn-sm btn-info">
                                            <i class="fas fa-eye"></i> View
                                        </a>
                                        <form method="POST" action="{{ route('super_admin.demo_requests.destroy', $req->id) }}" class="d-inline" onsubmit="return confirm('Permanently delete this demo request and its demo workspace data? This cannot be undone.');">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger">
                                                <i class="fas fa-trash-alt" aria-hidden="true"></i> Delete
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="11" class="text-center text-muted py-4">No demo requests found.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="p-3">
                    {{ $demoRequests->appends(request()->query())->links() }}
                </div>
            </div>
        </div>

    </div>
</div>
<script>
    (function () {
        const selectAll = document.getElementById('demo-select-all');
        const rows = Array.from(document.querySelectorAll('.demo-request-checkbox'));
        const button = document.getElementById('demo-bulk-delete-button');
        const count = document.getElementById('demo-selected-count');
        if (!selectAll || !button || !count) return;

        function updateSelection() {
            const selected = rows.filter((checkbox) => checkbox.checked).length;
            count.textContent = String(selected);
            button.disabled = selected === 0 || selected > 25;
            button.title = selected > 25 ? 'Select no more than 25 demo requests at a time.' : '';
            selectAll.checked = rows.length > 0 && selected === rows.length;
            selectAll.indeterminate = selected > 0 && selected < rows.length;
        }

        selectAll.addEventListener('change', function () {
            rows.forEach((checkbox, index) => { checkbox.checked = selectAll.checked && index < 25; });
            updateSelection();
        });
        rows.forEach((checkbox) => checkbox.addEventListener('change', updateSelection));
        updateSelection();
    })();
</script>
@endsection
