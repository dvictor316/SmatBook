<?php $page = 'purchases-orders'; ?>
@extends('layout.mainlayout')
@section('content')
    <style>
        .purchase-orders-page .card-table {
            container-type: inline-size;
            border: 1px solid #e8eef8;
            border-radius: 18px;
            background: #fff;
            box-shadow: 0 12px 28px rgba(15, 23, 42, 0.05);
        }

        .purchase-orders-page .card-body { padding: 0.9rem !important; }

        .purchase-order-list {
            width: 100% !important;
            table-layout: fixed;
        }

        .purchase-order-list :is(th, td) {
            min-width: 0;
            overflow-wrap: anywhere;
            white-space: normal !important;
        }

        .purchase-order-list th:nth-child(3) { width: 20%; }
        .purchase-order-list th:nth-child(5) { width: 12%; }
        .purchase-order-list th:last-child { width: 18%; }

        .purchase-order-list .badge { max-width: 100%; white-space: normal; }
        .purchase-order-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; }
        .purchase-order-actions .btn { padding: 0.25rem 0.5rem; }
        .purchase-orders-page .btn { white-space: normal; }

        @container (max-width: 825px) {
            .purchase-order-list, .purchase-order-list tbody { display: block; }
            .purchase-order-list thead { position: absolute; inset-inline-start: 0; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
            .purchase-order-list .purchase-order-row {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 8px 12px;
                padding: 10px;
                margin-bottom: 8px;
                border: 1px solid #e8eef8;
                border-radius: 10px;
            }
            .purchase-order-list .purchase-order-row td { display: block; padding: 4px !important; border: 0; }
            .purchase-order-list .purchase-order-row td:last-child { grid-column: 1 / -1; }
            .purchase-order-list td[data-label]::before { content: attr(data-label); display: block; color: #475569; font-size: .78rem; font-weight: 700; }
        }
    </style>
    <div class="page-wrapper">
        <div class="content container-fluid purchase-orders-page">

            @component('components.page-header')
                @slot('title')
                    Purchase Orders
                @endslot
            @endcomponent
            <div class="d-flex flex-wrap gap-2 mb-3">
                <a href="{{ route('reports.outstanding-purchase-orders') }}" class="btn btn-outline-primary">Outstanding Purchase Orders</a>
                <a href="{{ route('reports.received-purchase-orders-by-vendor') }}" class="btn btn-outline-primary">Received Purchase Orders by Vendor</a>
            </div>
            <div class="alert alert-info border-0 shadow-sm">
                Purchase orders are for not-yet-fully-received goods or for businesses that want to track the full procurement chain. If goods already arrived, use <a href="{{ route('purchases.create') }}" class="alert-link">Direct Purchase</a>.
            </div>
            @component('components.search-filter')
            @endcomponent
            <div class="row">
                <div class="col-sm-12">
                    <div class="card-table">
                        <div class="card-body">
                            <table @class(['table table-hover purchase-order-list mb-0', 'datatable' => $purchase_orders->isNotEmpty()]) role="table" aria-label="Purchase orders">
                                <thead class="thead-light" role="rowgroup">
                                    <tr role="row">
                                        <th scope="col" role="columnheader">Purchase Order</th>
                                        <th scope="col" role="columnheader">Supplier</th>
                                        <th scope="col" role="columnheader">Quantities</th>
                                        <th scope="col" role="columnheader">Payment</th>
                                        <th scope="col" role="columnheader">Status</th>
                                        <th scope="col" role="columnheader" class="no-sort">Actions</th>
                                    </tr>
                                </thead>
                                <tbody role="rowgroup">
                                    @forelse ($purchase_orders as $order)
                                        <tr class="purchase-order-row" role="row">
                                            <td role="cell" data-label="Purchase Order">
                                                <strong>{{ $order['PurchaseID'] ?? 'N/A' }}</strong>
                                                <div class="small text-muted">{{ $order['Date'] ?? 'N/A' }} · #{{ $order['Id'] ?? $loop->iteration }}</div>
                                            </td>
                                            <td role="cell" data-label="Supplier">
                                                <a href="{{ url('profile') }}">{{ $order['Vendor'] ?? 'Unknown Supplier' }}</a>
                                                @if(!empty($order['Phone']))
                                                    <div class="small text-muted">{{ $order['Phone'] }}</div>
                                                @endif
                                            </td>
                                            <td role="cell" data-label="Quantities">
                                                <div>Ordered <strong>{{ $order['OrderedQty'] ?? '0.00' }}</strong></div>
                                                <div>Received <strong>{{ $order['ReceivedQty'] ?? '0.00' }}</strong></div>
                                                <div>Outstanding <strong>{{ $order['OutstandingQty'] ?? '0.00' }}</strong></div>
                                            </td>
                                            <td role="cell" data-label="Payment">
                                                <strong>{{ $order['Amount'] ?? '0.00' }}</strong>
                                                <div>{{ $order['PaymentStatus'] ?? 'Unpaid' }}</div>
                                                <div class="small text-muted">{{ $order['PaymentMode'] ?? 'N/A' }}</div>
                                            </td>
                                            <td role="cell" data-label="Status">
                                                <span class="{{ $order['Class'] ?? 'badge bg-secondary' }}">{{ $order['Status'] ?? 'Pending' }}</span>
                                            </td>
                                            <td role="cell">
                                                <div class="purchase-order-actions">
                                                    <a class="btn btn-sm btn-outline-primary" href="{{ route('purchase-details', $order['Id']) }}">View</a>
                                                    <a class="btn btn-sm btn-outline-primary" href="{{ route('grn.create', ['purchase_order_id' => $order['Id']]) }}">Receive Items</a>
                                                    <form action="{{ route('purchase-orders.destroy', $order['Id']) }}" method="POST" class="m-0" onsubmit="return confirm('Delete this purchase order? Orders with received goods or recorded payments cannot be deleted.');">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr role="row">
                                            <td role="cell" colspan="6" class="text-center">No purchase orders found.</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                            @if(isset($orders) && method_exists($orders, 'links'))
                                <div class="mt-3">
                                    {{ $orders->links() }}
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
            </div>
    </div>
    <script>
        function printPage() {
            window.print();
        }
    </script>
@endsection
