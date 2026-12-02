<?php $page = 'users'; ?>
@extends('layout.mainlayout')

@section('page-title', 'Users & Roles')

@push('styles')
<style>
    /* ── Page Header ── */
    .users-page-title { font-size: 1.6rem; font-weight: 700; color: #1a2236; margin-bottom: 2px; }
    .users-page-sub { font-size: 0.88rem; color: #7a869a; }

    /* ── Add button ── */
    .btn-add-user {
        background: #d4a017;
        border: none;
        color: #fff;
        padding: 10px 22px;
        border-radius: 8px;
        font-weight: 700;
        font-size: 0.9rem;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        transition: background 0.2s;
    }
    .btn-add-user:hover { background: #b88b12; color: #fff; }

    /* ── Table ──  */
    .users-table thead th {
        background: #f4f6fb;
        color: #7a869a;
        font-size: 0.72rem;
        font-weight: 700;
        letter-spacing: 0.07em;
        text-transform: uppercase;
        border-bottom: 1px solid #e4e8f0;
    }
    .users-table tbody tr:hover { background: #fafbff; }
    .users-table .user-username { font-weight: 600; color: #1a2236; font-size: 0.88rem; }

    /* ── Avatar ── */
    .user-avatar-circle {
        width: 36px; height: 36px; border-radius: 50%;
        background: linear-gradient(135deg, #1a2236, #2d3a57);
        color: #d4a017; font-weight: 700; font-size: 0.88rem;
        display: flex; align-items: center; justify-content: center;
        flex-shrink: 0;
    }
    .user-avatar-img {
        width: 36px; height: 36px; border-radius: 50%; object-fit: cover; flex-shrink: 0;
    }
    td.td-avatar { width: 52px; padding-right: 4px !important; }

    /* ── Status badge ── */
    .badge-active   { background: #dcfce7; color: #16a34a; border-radius: 20px; padding: 3px 10px; font-size: 0.72rem; font-weight: 700; }
    .badge-inactive { background: #fee2e2; color: #dc2626; border-radius: 20px; padding: 3px 10px; font-size: 0.72rem; font-weight: 700; }

    /* ── Manage dropdown ── */
    .btn-manage-user {
        border: 1px solid #d7dcea;
        background: #fff;
        color: #1a2236;
        border-radius: 8px;
        padding: 6px 11px;
        font-size: 0.78rem;
        font-weight: 700;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .btn-manage-user:hover,
    .btn-manage-user:focus { background: #f8fafc; border-color: #c4ccda; color: #1a2236; }
    .user-action-menu { min-width: 150px; border: 1px solid #e4e8f0; border-radius: 8px; box-shadow: 0 12px 28px rgba(15,23,42,.12); padding: 6px; }
    .user-action-menu .dropdown-item { border-radius: 6px; font-size: 0.82rem; display: flex; align-items: center; gap: 8px; padding: 7px 9px; }
    .user-action-menu .dropdown-item.text-danger:hover { background: #fff1f2; color: #b91c1c !important; }

    /* ── Modal collapsible sections ── */
    .section-toggle {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 14px 20px;
        background: #f4f6fb;
        border-radius: 8px;
        cursor: pointer;
        font-weight: 600;
        font-size: 0.92rem;
        color: #1a2236;
        user-select: none;
        border: none;
        width: 100%;
        text-align: left;
    }
    .section-toggle .chevron { transition: transform 0.2s; }
    .section-toggle[aria-expanded="false"] .chevron { transform: rotate(-90deg); }

    /* ── Toggle switch ── */
    .toggle-wrap { display: flex; align-items: center; gap: 10px; }
    .toggle-switch { position: relative; display: inline-block; width: 44px; height: 24px; }
    .toggle-switch input { opacity: 0; width: 0; height: 0; }
    .toggle-slider {
        position: absolute; inset: 0;
        background: #ccc; border-radius: 24px; cursor: pointer;
        transition: background 0.2s;
    }
    .toggle-slider:before {
        content: ''; position: absolute;
        width: 18px; height: 18px;
        left: 3px; top: 3px;
        background: #fff; border-radius: 50%;
        transition: transform 0.2s;
    }
    .toggle-switch input:checked + .toggle-slider { background: #d4a017; }
    .toggle-switch input:checked + .toggle-slider:before { transform: translateX(20px); }

    /* ── Username preview ── */
    .username-preview {
        font-size: 0.82rem;
        color: #5b5b8b;
        margin-top: 4px;
    }
    .username-input-group {
        display: flex;
        border: 1px solid #d0d5e0;
        border-radius: 8px;
        overflow: hidden;
    }
    .username-input-group input {
        border: none !important;
        border-radius: 0 !important;
        flex: 1;
        box-shadow: none !important;
    }
    .username-suffix {
        background: #f4f6fb;
        border-left: 1px solid #d0d5e0;
        padding: 8px 14px;
        font-size: 0.88rem;
        color: #7a869a;
        white-space: nowrap;
        display: flex;
        align-items: center;
    }

    /* ── Show entries / search row ── */
    .table-toolbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 14px;
        flex-wrap: wrap;
        gap: 10px;
    }
    .table-toolbar .show-entries { display: flex; align-items: center; gap: 8px; font-size: 0.88rem; color: #555; }
    .table-toolbar .search-box input { border-radius: 8px; border: 1px solid #d0d5e0; padding: 7px 14px; font-size: 0.88rem; }
    .table-toolbar .search-box .btn-manage-user { flex: 0 0 auto; min-width: 80px; justify-content: center; white-space: nowrap; }
    .user-categories { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 20px; }
    .user-category { display: inline-flex; align-items: center; gap: 7px; padding: 8px 12px; border: 1px solid #cad6e8; border-radius: 8px; color: #173a70; font-weight: 700; text-decoration: none; background: #f6f9ff; }
    .user-category:hover, .user-category:focus, .user-category:active, .user-category.active { background: #f6f9ff; color: #173a70; border-color: #cad6e8; opacity: 1; }
    .user-category.active { border-color: #173e79; box-shadow: inset 0 -3px 0 #173e79; }
    .user-category:hover { background: #e8f3ff; color: #173a70; border-color: #b7d5f5; }
    .user-category-count { font-size: .75rem; padding: 1px 6px; border-radius: 12px; background: rgba(128,150,180,.2); }
    @media (max-width: 575px) { .user-categories { flex-wrap: nowrap; overflow-x: auto; padding-bottom: 8px; } .user-category { white-space: nowrap; } }
</style>
@endpush

@section('content')
@php
    $isSuperAdminRoute = request()->routeIs('super_admin.*');
    $storeRouteName = $isSuperAdminRoute && app('router')->has('super_admin.users.store') ? 'super_admin.users.store' : 'users.store';
    $showRouteName  = $isSuperAdminRoute && app('router')->has('super_admin.users.show')  ? 'super_admin.users.show'  : 'users.show';
    $editRouteName  = $isSuperAdminRoute && app('router')->has('super_admin.users.edit')  ? 'super_admin.users.edit'  : 'users.edit';
    $deleteRouteName = $isSuperAdminRoute && app('router')->has('super_admin.users.destroy') ? 'super_admin.users.destroy' : 'users.destroy';
    $suffix = $companySuffix ?? '';
@endphp

<div class="page-wrapper">
    <div class="content container-fluid">

        <div class="d-flex align-items-start justify-content-between mb-4 flex-wrap gap-3">
            <div>
                <div class="users-page-title">Users &amp; Roles</div>
                <div class="users-page-sub">Users</div>
            </div>
            <a href="{{ route('users.create') }}" class="btn-add-user">
                <i class="fas fa-plus"></i> Add User
            </a>
        </div>

        @if(session('success'))
            <div class="alert alert-success alert-dismissible fade show">{{ session('success') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
        @endif
        @if(session('error'))
            <div class="alert alert-danger alert-dismissible fade show">{{ session('error') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
        @endif

        <div class="card border-0 shadow-sm">
            <div class="card-body">

                <nav class="user-categories" aria-label="User categories">
                    <a data-spb-no-loading class="user-category {{ $category === 'all' ? 'active' : '' }}" @if($category === 'all') aria-current="page" @endif href="{{ request()->fullUrlWithQuery(['category' => 'all', 'page' => null]) }}">All users <span class="user-category-count">{{ collect($categories)->sum('count') }}</span></a>
                    @foreach($categories as $key => $item)
                        <a data-spb-no-loading class="user-category {{ $category === $key ? 'active' : '' }}" @if($category === $key) aria-current="page" @endif href="{{ request()->fullUrlWithQuery(['category' => $key, 'page' => null]) }}">{{ $item['label'] }} <span class="user-category-count">{{ $item['count'] }}</span></a>
                    @endforeach
                </nav>
                <h2 class="h5 mb-3">{{ $category === 'all' ? 'All users' : $categories[$category]['label'] }}</h2>
                <form class="table-toolbar" method="GET" action="{{ request()->url() }}">
                    <input type="hidden" name="category" value="{{ $category }}">
                    <div class="show-entries">
                        <label for="entriesCount">Show</label>
                        <select class="form-select form-select-sm d-inline-block w-auto" id="entriesCount" name="per_page">
                            @foreach([10, 25, 50, 100, 200, 500] as $size)
                                <option value="{{ $size }}" @selected($users->perPage() === $size)>{{ $size }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="search-box d-flex gap-2">
                        <input type="search" name="search" value="{{ $search }}" placeholder="Search users" aria-label="Search users" class="form-control form-control-sm">
                        <button type="submit" class="btn-manage-user">Apply</button>
                    </div>
                </form>

                <div class="table-responsive">
                    <table class="table table-hover users-table" id="usersTable">
                        <thead>
                            <tr>
                                <th class="td-avatar"></th>
                                <th>Username</th>
                                <th>Name</th>
                                <th>Role</th>
                                <th>Email</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($users as $user)
                            @php
                                $roleName   = $user->role_display_name;
                                $isActive   = ($user->is_active ?? $user->status ?? true);
                                $initials   = strtoupper(substr($user->name ?? $user->first_name ?? '?', 0, 1));
                                $actor = auth()->user();
                                $canDeleteUser = $actor
                                    && (int) $actor->id !== (int) $user->id
                                    && !$user->isProtectedSuperAdmin()
                                    && (
                                        $actor->isSuperAdmin()
                                        || (
                                            $actor->hasRole('administrator')
                                            && (int) ($actor->company_id ?? session('current_tenant_id') ?? 0) > 0
                                            && (int) ($actor->company_id ?? session('current_tenant_id') ?? 0) === (int) ($user->company_id ?? 0)
                                        )
                                    );
                            @endphp
                            <tr>
                                <td class="td-avatar">
                                    @if($user->profile_photo)
                                        <img src="{{ asset('storage/'.$user->profile_photo) }}" alt="" class="user-avatar-img">
                                    @else
                                        <div class="user-avatar-circle">{{ $initials }}</div>
                                    @endif
                                </td>
                                <td><span class="user-username">{{ $user->username ?? $user->name }}</span></td>
                                <td>{{ $user->name }}</td>
                                <td>{{ $roleName }}</td>
                                <td>{{ $user->email }}</td>
                                <td>
                                    @if($isActive)
                                        <span class="badge-active">Active</span>
                                    @else
                                        <span class="badge-inactive">Inactive</span>
                                    @endif
                                </td>
                                <td>
                                    <div class="dropdown">
                                        <button class="btn-manage-user dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                            Manage
                                        </button>
                                        <div class="dropdown-menu dropdown-menu-end user-action-menu">
                                            <a href="{{ route($showRouteName, $user->id) }}" class="dropdown-item">
                                                <i class="far fa-eye"></i> View
                                            </a>
                                            @if(!$user->isProtectedSuperAdmin() && (!$user->isSuperAdmin() || $actor?->isSuperAdmin()))
                                            <a href="{{ route($editRouteName, $user->id) }}" class="dropdown-item">
                                                <i class="far fa-edit"></i> Edit
                                            </a>
                                            @endif
                                            @if($canDeleteUser)
                                            <form action="{{ route($deleteRouteName, $user->id) }}" method="POST" onsubmit="return confirm('Delete this user?');">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="dropdown-item text-danger">
                                                    <i class="far fa-trash-alt"></i> Delete
                                                </button>
                                            </form>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="7" class="text-center py-5 text-muted">No users found.</td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if(method_exists($users, 'links'))
                <div class="d-flex align-items-center justify-content-between mt-3 flex-wrap gap-2">
                    <div class="text-muted small">
                        Showing {{ $users->firstItem() ?? 0 }} to {{ $users->lastItem() ?? 0 }} of {{ $users->total() }} entries
                    </div>
                    {{ $users->links() }}
                </div>
                @endif

            </div>
        </div>

    </div>
</div>

@push('scripts')
<script>
document.querySelector('.user-categories')?.addEventListener('click', function (event) {
    const link = event.target.closest('a.user-category');
    if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    this.querySelectorAll('.user-category').forEach(function (item) {
        item.classList.remove('active');
        item.removeAttribute('aria-current');
    });
    link.classList.add('active');
    link.setAttribute('aria-current', 'page');
});
</script>
@endpush
@endsection
