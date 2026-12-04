<?php $page = 'online-store'; ?>
@extends('layout.mainlayout')

@section('content')
<link rel="stylesheet" href="{{ asset('assets/css/online-store-settings.css') }}?v={{ filemtime(public_path('assets/css/online-store-settings.css')) }}">
<div class="page-wrapper"><div class="content container-fluid online-store-page">
    <div class="online-store-layout">
    @component('components.page-header') @slot('title') Online Store @endslot @endcomponent

    <div class="online-store-panels">
    <section class="online-store-settings border rounded bg-white shadow-sm" aria-labelledby="online-store-settings-heading">
        <div class="online-store-settings-heading">
            <h2 id="online-store-settings-heading" class="h5 mb-0">Store Settings</h2>
            <span class="badge {{ $setting->is_enabled ? 'bg-success' : 'bg-secondary' }}">{{ $setting->is_enabled ? 'Live' : 'Offline' }}</span>
        </div>
        <form class="online-store-settings-form" method="POST" action="{{ route('online-store.settings.update') }}">
            @csrf
            @method('PUT')
            <div class="online-store-settings-body" tabindex="0" role="region" aria-label="Store settings fields">
                @if($invalidStockBranch)
                    <div class="alert alert-warning">The saved stock branch is no longer active. Select an active branch and save the store settings.</div>
                @endif
                <div class="online-store-fields">
                    <div class="mb-3"><label class="form-label" for="storeTheme">Store theme</label><select class="form-select" name="store_theme" id="storeTheme" required>@foreach($storeThemes as $themeKey => $theme)<option value="{{ $themeKey }}" @selected(old('store_theme', $setting->store_theme ?: 'classic') === $themeKey)>{{ $theme['label'] }}</option>@endforeach</select></div>
                    <div class="mb-3"><label class="form-label" for="onlineStoreName">Store Name *</label><input class="form-control" name="store_name" id="onlineStoreName" value="{{ old('store_name', $setting->store_name) }}" required></div>
                    @if($branches->isNotEmpty())
                        <div class="mb-3">
                            <label class="form-label" for="storeStockBranch">Stock branch *</label>
                            <select class="form-select" name="stock_branch_id" id="storeStockBranch" required>
                                <option value="">Select a branch</option>
                                @foreach($branches as $branch)
                                    <option value="{{ $branch['id'] }}" @selected(old('stock_branch_id', $setting->stock_branch_id) === $branch['id'])>{{ $branch['name'] }}</option>
                                @endforeach
                            </select>
                            <small class="form-text text-muted">Online orders and available quantities use this branch's inventory. Saving assigns existing non-cancelled, unassigned online orders to this branch.</small>
                            @error('stock_branch_id')<div class="text-danger small">{{ $message }}</div>@enderror
                        </div>
                    @else
                        <input type="hidden" name="stock_branch_id" value="">
                        <div class="small text-muted mb-3">No branches are configured; the store uses the product's shared stock.</div>
                    @endif
                    <div class="mb-3"><label class="form-label">SmartProbook Store URL *</label><div class="input-group"><span class="input-group-text">{{ url('/shop') }}/</span><input class="form-control" name="slug" value="{{ old('slug', $setting->slug) }}" required></div></div>
                    <div class="mb-3"><label class="form-label">Custom Domain</label><input class="form-control" name="custom_domain" value="{{ old('custom_domain', $setting->custom_domain) }}" placeholder="shop.yourbusiness.com"></div>
                    <div class="mb-3"><label class="form-label">Store Description</label><textarea class="form-control" name="description" rows="3">{{ old('description', $setting->description) }}</textarea></div>
                    <div class="row g-3 mb-3"><div class="col-6"><label class="form-label">Phone</label><input class="form-control" name="contact_phone" value="{{ old('contact_phone', $setting->contact_phone) }}"></div><div class="col-6"><label class="form-label">Email</label><input class="form-control" type="email" name="contact_email" value="{{ old('contact_email', $setting->contact_email) }}"></div></div>
                    <div class="mb-3"><label class="form-label">WhatsApp number for order messages</label><input class="form-control" type="tel" name="owner_whatsapp_number" value="{{ old('owner_whatsapp_number', $setting->owner_whatsapp_number) }}" placeholder="+2348012345678"></div>
                    <div class="mb-3"><label class="form-label">Fulfilment Note</label><input class="form-control" name="fulfilment_note" value="{{ old('fulfilment_note', $setting->fulfilment_note) }}" placeholder="Orders confirmed within one business day"></div>
                </div>
                @if($stockSummary !== null && !$invalidStockBranch)
                    <div class="alert alert-info small">
                        <strong>{{ $stockSummary['active'] }} active product records listed in the online store</strong>
                        <div>Stock source: {{ $selectedBranch['name'] ?? 'Shared stock' }}. Variants are counted separately. Products with a stock quantity of zero stay visible. Customers can order them once stock is replenished.</div>
                    </div>
                @elseif(!$invalidStockBranch)
                    <p class="small text-muted">All active products are listed. Orders require available stock in the selected branch.</p>
                @endif
                <div class="form-check form-switch mb-3"><input type="hidden" name="is_enabled" value="0"><input class="form-check-input" type="checkbox" role="switch" name="is_enabled" value="1" id="storeEnabled" @checked(old('is_enabled', $setting->is_enabled))><label class="form-check-label fw-bold" for="storeEnabled">Publish store</label></div>
                <div class="online-store-actions">
                    <button class="btn btn-primary" type="submit"><i class="fas fa-floppy-disk me-1" aria-hidden="true"></i> Save Store</button>
                    @if(auth()->user()->isSuperAdmin() || (auth()->user()->permissions_override === null && auth()->user()->hasRole('administrator')) || auth()->user()->hasPermissionTo('inventory.products.edit'))
                        <a class="btn btn-outline-primary" href="{{ route('online-store.media') }}">Manage product media</a>
                    @endif
                </div>
            </div>
        </form>
        @if($setting->exists && $setting->is_enabled)
            <div class="online-store-settings-footer">
                <a class="btn btn-primary" href="{{ route('storefront.catalogue', $setting->slug) }}" target="_blank" rel="noopener"><i class="fas fa-arrow-up-right-from-square me-1" aria-hidden="true"></i> Open Store</a>
            </div>
        @endif
    </section>

    <section class="online-store-orders border rounded bg-white shadow-sm" aria-labelledby="online-orders-heading">
        <div class="online-store-orders-heading d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <h2 id="online-orders-heading" class="h5 mb-0">Online Orders</h2>
            <span class="badge bg-primary">{{ $orders->total() }} {{ \Illuminate\Support\Str::plural('order', $orders->total()) }}</span>
        </div>
        <div class="online-store-orders-body" tabindex="0" role="region" aria-label="Online order list">
        <table class="table align-middle mb-0 online-store-order-table" role="table" aria-labelledby="online-orders-heading">
            <thead role="rowgroup">
                <tr role="row">
                    <th scope="col" role="columnheader">Order</th>
                    <th scope="col" role="columnheader">Customer &amp; payment</th>
                    <th scope="col" role="columnheader">Total &amp; status</th>
                    <th scope="col" role="columnheader">Actions</th>
                </tr>
            </thead>
            <tbody role="rowgroup">
                @forelse($orders as $order)
                    @php($statusClass = match($order->status){'fulfilled'=>'bg-success','cancelled'=>'bg-danger','confirmed','ready'=>'bg-primary',default=>'bg-warning text-dark'})
                    <tr role="row" class="online-store-order-row">
                        <td role="cell">
                            <strong>{{ $order->order_number }}</strong>
                            <div class="small text-muted">{{ $order->created_at->format('d M Y H:i') }}</div>
                            <details class="mt-1">
                                <summary class="small text-primary" aria-label="View ordered items for {{ $order->order_number }}">View ordered items ({{ (float) $order->items->sum('quantity') }})</summary>
                                <div class="mt-2 p-2 bg-light rounded">
                                    @forelse($order->items as $item)
                                        <div @class(['py-2', 'border-top' => !$loop->first])>
                                            <div class="fw-semibold">{{ $item->product_name }}</div>
                                            @if($item->sku)<div class="small text-muted">SKU: {{ $item->sku }}</div>@endif
                                            <div class="small">Quantity: {{ (float) $item->quantity }}</div>
                                            <div class="small text-muted">Unit price: {{ \App\Support\GeoCurrency::format((float) $item->unit_price) }}</div>
                                            <div class="small fw-semibold">Line total: {{ \App\Support\GeoCurrency::format((float) $item->line_total) }}</div>
                                        </div>
                                    @empty
                                        <span class="small text-muted">No item details available.</span>
                                    @endforelse
                                </div>
                            </details>
                        </td>
                        <td role="cell">
                            <div>{{ $order->customer_name }}</div>
                            <div class="small text-muted">{{ $order->customer_phone }}</div>
                            <div class="small">{{ str($order->payment_method)->replace('_', ' ')->title() }}</div>
                        </td>
                        <td role="cell">
                            <div class="fw-bold mb-1">{{ \App\Support\GeoCurrency::format((float) $order->total_amount) }}</div>
                            <span class="badge {{ $statusClass }}">{{ str($order->status)->replace('_', ' ')->title() }}</span>
                            @if($order->status === 'fulfilled')
                                <div class="small {{ $order->sale ? 'text-success' : 'text-danger' }} mt-1">
                                    @if($order->sale)
                                        Paid · Sale {{ $order->sale->invoice_no }}
                                    @else
                                        Sale not posted
                                    @endif
                                </div>
                            @endif
                        </td>
                        <td role="cell">
                            @if(in_array($order->status, ['fulfilled', 'cancelled'], true))
                                <span class="text-muted small">Closed</span>
                            @else
                                <form class="online-store-order-actions" method="POST" action="{{ route('online-store.orders.update', $order) }}">
                                    @csrf
                                    @method('PATCH')
                                    <select class="form-select form-select-sm" name="status" aria-label="Order status for {{ $order->order_number }}">
                                        @foreach(['confirmed' => 'Confirmed', 'ready' => 'Ready', 'fulfilled' => 'Fulfilled', 'cancelled' => 'Cancelled'] as $value => $label)
                                            <option value="{{ $value }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <button class="btn btn-sm btn-outline-primary" type="submit">Update</button>
                                </form>
                            @endif
                            <div class="small mt-2">
                                WhatsApp
                                <span class="badge {{ $order->whatsapp_notification_status === 'sent' ? 'bg-success' : ($order->whatsapp_notification_status === 'failed' ? 'bg-danger' : 'bg-secondary') }}">{{ str($order->whatsapp_notification_status ?: 'pending')->replace('_', ' ')->title() }}</span>
                            </div>
                            @if($order->whatsapp_notification_error)
                                <div class="small text-danger" title="{{ $order->whatsapp_notification_error }}">Delivery failed</div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr role="row"><td role="cell" colspan="4" class="text-center text-muted py-4">No online orders have been placed.</td></tr>
                @endforelse
            </tbody>
        </table>
        @if($orders->hasPages() || $orders->total() > \App\Support\PageSize::OPTIONS[0])
            <div class="mt-3">{{ $orders->links() }}</div>
        @endif
        </div>
    </section>
    </div>
    </div>
</div></div>
@endsection
