@extends('layout.mainlayout')

@section('content')
@php
    $title = $receivedReport ? 'Received Purchase Orders by Vendor' : 'Outstanding Purchase Orders';
    $formatDate = fn ($date) => $date ? \Illuminate\Support\Carbon::parse($date)->format('d M Y') : '—';
    $formatQuantity = fn ($quantity) => rtrim(rtrim(number_format((float) $quantity, 4), '0'), '.');
@endphp

<div class="page-wrapper">
    <div class="content container-fluid">
        <div class="page-header">
            <div class="content-page-header">
                <h5>{{ $title }}</h5>
            </div>
        </div>

        <nav class="nav nav-pills gap-2 mb-3" aria-label="Purchase order reports">
            <a href="{{ route('reports.outstanding-purchase-orders', array_filter($filters)) }}"
               class="nav-link {{ $receivedReport ? '' : 'active' }}"
               @unless($receivedReport) aria-current="page" @endunless>Outstanding orders</a>
            <a href="{{ route('reports.received-purchase-orders-by-vendor', array_filter($filters)) }}"
               class="nav-link {{ $receivedReport ? 'active' : '' }}"
               @if($receivedReport) aria-current="page" @endif>Received by vendor</a>
        </nav>

        <div class="card border shadow-none mb-3">
            <div class="card-body">
                <form method="GET" action="{{ url()->current() }}" class="d-flex flex-wrap align-items-end gap-3">
                    <div>
                        <label for="vendor" class="form-label">Vendor or supplier</label>
                        <input id="vendor" name="vendor" class="form-control" value="{{ old('vendor', $filters['vendor'] ?? '') }}">
                    </div>
                    <div>
                        <label for="from_date" class="form-label">Order date from</label>
                        <input type="date" id="from_date" name="from_date" class="form-control" value="{{ old('from_date', $filters['from_date'] ?? '') }}">
                    </div>
                    <div>
                        <label for="to_date" class="form-label">Order date to</label>
                        <input type="date" id="to_date" name="to_date" class="form-control" value="{{ old('to_date', $filters['to_date'] ?? '') }}">
                    </div>
                    <button type="submit" class="btn btn-primary">Filter</button>
                    <a href="{{ url()->current() }}" class="btn btn-outline-secondary">Reset</a>
                </form>
                @if($errors->any())
                    <ul class="text-danger mb-0 mt-2" role="alert">
                        @foreach($errors->all() as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>

        <div class="card border shadow-none">
            <div class="card-header bg-transparent">
                {{ number_format($orders->total()) }} {{ \Illuminate\Support\Str::plural('order', $orders->total()) }}
            </div>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Vendor / Supplier</th>
                            <th scope="col">PO Number</th>
                            <th scope="col">Order Date</th>
                            @if($receivedReport)
                                <th scope="col">Latest Receipt</th>
                                <th scope="col">Receipt Status</th>
                            @else
                                <th scope="col">Outstanding Products &amp; Qty</th>
                            @endif
                            <th scope="col" class="text-end">Order Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($orders as $order)
                            <tr>
                                <td>{{ $order->vendor_name ?? 'Unassigned' }}</td>
                                <td class="fw-semibold">{{ $order->purchase_no ?? 'PO-'.$order->id }}</td>
                                <td>{{ $formatDate($order->order_date) }}</td>
                                @if($receivedReport)
                                    <td>{{ $formatDate($order->latest_receipt_date) }}</td>
                                    <td>
                                        @if(in_array(strtolower((string) $order->status), ['received', 'completed'], true) || ($order->items_count > 0 && (int) $order->open_lines_count === 0))
                                            <span class="badge bg-success-light text-success">Fully received</span>
                                        @elseif($order->items_count > 0 || strtolower((string) $order->status) === 'partially_received')
                                            <span class="badge bg-warning-light text-warning">Partially received</span>
                                        @else
                                            <span class="badge bg-info-light text-info">Receipt recorded</span>
                                        @endif
                                    </td>
                                @else
                                    <td>
                                        @forelse($order->items as $item)
                                            @php
                                                $outstandingQty = max(0, (float) $item->qty - (float) ($item->received_qty ?? 0));
                                                $productName = $item->product?->name ?: ($item->description ?: ($item->product_id ? 'Product #'.$item->product_id : 'Unspecified product'));
                                            @endphp
                                            <div class="d-flex justify-content-between align-items-center gap-3 {{ !$loop->last ? 'border-bottom pb-1 mb-1' : '' }}">
                                                <span>{{ $productName }}</span>
                                                <span class="badge bg-warning-light text-warning text-nowrap">Outstanding: {{ $formatQuantity($outstandingQty) }}</span>
                                            </div>
                                        @empty
                                            <span class="text-muted">—</span>
                                        @endforelse
                                    </td>
                                @endif
                                <td class="text-end">{{ \App\Support\GeoCurrency::format((float) $order->total_amount, 'NGN', $geoCurrency ?? null, $geoCurrencyLocale ?? null) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ $receivedReport ? 6 : 5 }}" class="text-center text-muted py-4">No purchase orders match this report.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($orders->hasPages())
                <div class="card-footer bg-transparent">
                    {{ $orders->links('pagination::bootstrap-5') }}
                </div>
            @endif
        </div>
    </div>
</div>
@endsection
