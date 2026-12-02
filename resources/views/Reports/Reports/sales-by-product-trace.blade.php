@extends('layout.mainlayout')
@section('content')
@php
    $currencyCode = $geoCurrency ?? \App\Support\GeoCurrency::currentCurrency();
    $currencyLocale = $geoCurrencyLocale ?? \App\Support\GeoCurrency::currentLocale();
    $fmt = fn($amount) => \App\Support\GeoCurrency::format((float) $amount, 'NGN', $currencyCode, $currencyLocale);
@endphp
<style>
.trace-table thead th{font-size:.68rem;text-transform:uppercase;letter-spacing:.06em;background:#f8fafc;white-space:nowrap;}
.trace-table tbody td{font-size:.82rem;vertical-align:middle;}
@media print{.no-print{display:none!important;}}
</style>

<div class="page-wrapper">
<div class="content container-fluid">
    <div class="page-header no-print">
        <div class="content-page-header">
            <div>
                <h5>Item Sales Trace</h5>
                <p class="text-muted mb-0">
                    {{ $product->name }}
                    @if($product->sku) <span class="ms-1">SKU: {{ $product->sku }}</span> @endif
                </p>
            </div>
            <div class="list-btn">
                <a class="btn btn-outline-secondary" href="{{ route('reports.sales-by-product', ['from_date' => $from, 'to_date' => $to]) }}">Back to Sales by Product</a>
                <button class="btn btn-secondary" type="button" onclick="window.print()"><i class="feather-printer me-1"></i> Print</button>
            </div>
        </div>
    </div>

    <details class="alert alert-info py-2 mb-3">
        <summary class="fw-semibold">How to trace an item to its customer</summary>
        <ol class="mb-0 mt-2">
            <li>Open <strong>Reports → Sales by Product</strong>.</li>
            <li>Set the date range and search for the product name or SKU, then select <strong>Filter</strong>.</li>
            <li>Select <strong>Trace sales</strong> beside that product to see each matching sale and its customer.</li>
            <li>Use the customer or invoice/receipt filters to narrow the results. Select <strong>View sale</strong> to open the invoice and full sale details.</li>
        </ol>
    </details>

    <div class="row g-2 mb-3">
        <div class="col-sm-6 col-lg-3">
            <div class="card border shadow-none mb-0"><div class="card-body py-2">
                <div class="small text-muted">Matching sale lines</div>
                <div class="fw-bold">{{ number_format($rows->total()) }}</div>
            </div></div>
        </div>
        <div class="col-sm-6 col-lg-3">
            <div class="card border shadow-none mb-0"><div class="card-body py-2">
                <div class="small text-muted">Total quantity sold</div>
                <div class="fw-bold">{{ \App\Support\CompactNumber::format($totalQuantity, 4) }}</div>
            </div></div>
        </div>
    </div>

    <div class="card shadow-none border mb-3 no-print">
        <div class="card-body p-2">
            <form action="{{ url()->current() }}" method="GET" class="d-flex flex-wrap align-items-end gap-2">
                <div><label class="form-label small fw-bold mb-1">From</label><input type="date" name="from_date" class="form-control form-control-sm" value="{{ $from }}"></div>
                <div><label class="form-label small fw-bold mb-1">To</label><input type="date" name="to_date" class="form-control form-control-sm" value="{{ $to }}"></div>
                <div><label for="traceCustomer" class="form-label small fw-bold mb-1">Customer</label><input id="traceCustomer" type="search" name="customer" class="form-control form-control-sm" value="{{ $customerSearch }}" placeholder="Customer name"></div>
                <div><label for="traceInvoice" class="form-label small fw-bold mb-1">Invoice / receipt</label><input id="traceInvoice" type="search" name="invoice" class="form-control form-control-sm" value="{{ $invoiceSearch }}" placeholder="Reference number"></div>
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <a href="{{ route('reports.sales-by-product.trace', ['product' => $product->id, 'from_date' => $from, 'to_date' => $to]) }}" class="btn btn-secondary btn-sm">Reset</a>
            </form>
        </div>
    </div>

    <div class="card shadow-none border">
        <div class="table-responsive">
            <table class="table table-sm trace-table mb-0">
                <thead><tr>
                    <th>Date</th>
                    <th>Customer</th>
                    <th>Invoice / receipt</th>
                    <th class="text-end">Quantity</th>
                    <th class="text-end">Unit price</th>
                    <th>Sales rep</th>
                    <th class="no-print">Sale details</th>
                </tr></thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($row->sale_date)->format('d M Y') }}</td>
                            <td class="fw-semibold">{{ $row->customer_name ?: 'Walk-in Customer' }}</td>
                            <td>
                                <div>{{ $row->invoice_no ?: '—' }}</div>
                                @if($row->receipt_no)<small class="text-muted">{{ $row->receipt_no }}</small>@endif
                            </td>
                            <td class="text-end">{{ \App\Support\CompactNumber::format($row->quantity, 4) }}</td>
                            <td class="text-end">{{ $fmt($row->unit_price) }}</td>
                            <td>{{ $row->sales_rep ?: '—' }}</td>
                            <td class="no-print"><a class="btn btn-sm btn-outline-primary" href="{{ route('sales.show', $row->sale_id) }}">View sale</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted small py-3">
                            @if($customerSearch !== '')
                                No sales found for customer "{{ $customerSearch }}" for this product and selected filters.
                            @else
                                No sales found for this product and selected filters.
                            @endif
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($rows->hasPages())
            <div class="card-body border-top">{{ $rows->links() }}</div>
        @endif
    </div>
</div>
</div>
@endsection
