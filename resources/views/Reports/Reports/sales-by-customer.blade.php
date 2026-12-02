@extends('layout.mainlayout')
@section('content')
@php
    $currencyCode   = $geoCurrency       ?? \App\Support\GeoCurrency::currentCurrency();
    $currencyLocale = $geoCurrencyLocale ?? \App\Support\GeoCurrency::currentLocale();
    $fmt = fn($n) => \App\Support\GeoCurrency::format((float)$n, 'NGN', $currencyCode, $currencyLocale);
@endphp
<style>
.sbc-table thead th{font-size:.67rem;text-transform:uppercase;letter-spacing:.07em;background:#f8fafc;}
.sbc-table tbody td{font-size:.8rem;vertical-align:middle;}
.sbc-bar{height:8px;border-radius:4px;background:#3b82f6;min-width:4px;transition:width .4s ease;}
.sbc-detail-table thead th{font-size:.65rem;text-transform:uppercase;letter-spacing:.05em;background:#f8fafc;white-space:nowrap;}
.sbc-detail-table tbody td{font-size:.76rem;vertical-align:middle;}
.sbc-details summary{cursor:pointer;list-style:none;}
.sbc-details summary::-webkit-details-marker{display:none;}
.sbc-item-table thead th{font-size:.62rem;text-transform:uppercase;letter-spacing:.05em;white-space:nowrap;}
.sbc-item-table tbody td{font-size:.72rem;vertical-align:middle;}
.sbc-category-summary{display:flex;justify-content:space-between;align-items:center;gap:.75rem;padding:.45rem .65rem;background:#f8fafc;border:1px solid #e2e8f0;border-radius:.35rem;font-size:.78rem;font-weight:600;}
@media(max-width:768px){.content-page-header{flex-direction:column;align-items:flex-start;gap:.5rem;}.list-btn{width:100%;}.list-btn .filter-list{flex-wrap:wrap;}}
@media(max-width:576px){.sbc-table thead th,.sbc-table tbody td{font-size:.65rem;}}
@media print{.no-print{display:none!important;}}
</style>

<div class="page-wrapper">
<div class="content container-fluid">
    <div class="page-header no-print">
        <div class="content-page-header">
            <div>
                <h5>Sales by Customer</h5>
                <p class="text-muted mb-0">Review customer sales, payment status, and invoice history for the selected period.</p>
            </div>
            <div class="list-btn"><ul class="filter-list">
                <li><a class="btn btn-secondary w-auto" href="javascript:void(0);" onclick="window.print()"><i class="feather-printer me-1"></i> Print</a></li>
            </ul></div>
        </div>
    </div>

    <div class="card shadow-none border mb-3 no-print">
        <div class="card-body p-2">
            <form action="{{ url()->current() }}" method="GET" class="d-flex flex-wrap align-items-end gap-2">
                <div><label class="form-label small fw-bold mb-1">From</label><input type="date" name="from_date" class="form-control form-control-sm" value="{{ $from }}"></div>
                <div><label class="form-label small fw-bold mb-1">To</label><input type="date" name="to_date" class="form-control form-control-sm" value="{{ $to }}"></div>
                <div>
                    <label for="salesByCustomerSearch" class="form-label small fw-bold mb-1">Customer</label>
                    <input id="salesByCustomerSearch" type="search" name="customer" class="form-control form-control-sm" value="{{ $customerSearch }}" placeholder="Name or phone">
                </div>
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <a href="{{ url()->current() }}" class="btn btn-secondary btn-sm">Reset</a>
            </form>
        </div>
    </div>

    <div class="alert alert-info py-2 small">
        Gross profit uses product sales after discounts and excludes tax. Older sales without a saved cost use the product's current cost; lines with no cost are excluded.
        @if($estimatedCostLines > 0) {{ number_format($estimatedCostLines) }} line(s) use estimated current costs.@endif
        @if($missingCostLines > 0) {{ number_format($missingCostLines) }} line(s) have no cost and are excluded from profit.@endif
    </div>

    <div class="row g-2 mb-3">
        <div class="col-6 col-md-4 col-xl">
            <div class="card shadow-none border mb-0"><div class="card-body py-2">
                <div class="small text-muted">Sales total</div>
                <div class="fw-bold">{{ $fmt($grandTotal) }}</div>
            </div></div>
        </div>
        <div class="col-6 col-md-4 col-xl">
            <div class="card shadow-none border mb-0"><div class="card-body py-2">
                <div class="small text-muted">Items total</div>
                <div class="fw-bold">{{ $fmt(collect($rows)->sum('items_total')) }}</div>
            </div></div>
        </div>
        <div class="col-6 col-md-4 col-xl">
            <div class="card shadow-none border mb-0"><div class="card-body py-2">
                <div class="small text-muted">Payments received</div>
                <div class="fw-bold text-success">{{ $fmt(collect($rows)->sum('total_paid')) }}</div>
            </div></div>
        </div>
        <div class="col-6 col-md-4 col-xl">
            <div class="card shadow-none border mb-0"><div class="card-body py-2">
                <div class="small text-muted">Outstanding</div>
                <div class="fw-bold text-danger">{{ $fmt(collect($rows)->sum('total_balance')) }}</div>
            </div></div>
        </div>
        <div class="col-6 col-md-4 col-xl">
            <div class="card shadow-none border mb-0"><div class="card-body py-2">
                <div class="small text-muted">Customers</div>
                <div class="fw-bold">{{ number_format($rows->count()) }}</div>
            </div></div>
        </div>
    </div>

    <div class="card shadow-none border">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm sbc-table mb-0">
                    <thead><tr>
                        <th>#</th>
                        <th>Customer</th>
                        <th class="text-center">Invoices</th>
                        <th class="text-end">Total Amount</th>
                        <th class="text-end">Items Total</th>
                        <th class="text-end">Paid</th>
                        <th class="text-end">Balance</th>
                        <th class="text-end">Gross Profit</th>
                        <th style="min-width:100px">Share</th>
                        <th class="no-print">Invoices</th>
                    </tr></thead>
                    <tbody>
                        @forelse($rows as $i => $row)
                        @php $pct = $grandTotal > 0 ? round(($row->total_amount / $grandTotal) * 100, 1) : 0; @endphp
                        <tr>
                            <td>{{ $i + 1 }}</td>
                            <td class="fw-bold">
                                {{ $row->customer ?? 'Walk-in' }}
                                @if($row->phone)<small class="d-block text-muted fw-normal">{{ $row->phone }}</small>@endif
                            </td>
                            <td class="text-center">{{ number_format($row->invoice_count) }}</td>
                            <td class="text-end fw-bold">{{ $fmt($row->total_amount) }}</td>
                            <td class="text-end">{{ $fmt($row->items_total) }}</td>
                            <td class="text-end text-success">{{ $fmt($row->total_paid) }}</td>
                            <td class="text-end text-danger">{{ $fmt($row->total_balance) }}</td>
                            <td class="text-end fw-bold {{ $row->gross_profit >= 0 ? 'text-success' : 'text-danger' }}">{{ $fmt($row->gross_profit) }}</td>
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <div class="sbc-bar" style="width:{{ $pct }}%"></div>
                                    <span class="small">{{ $pct }}%</span>
                                </div>
                            </td>
                            <td class="no-print">
                                <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#customer-invoices-{{ $loop->index }}" aria-expanded="false" aria-controls="customer-invoices-{{ $loop->index }}">
                                    View invoices
                                </button>
                            </td>
                        </tr>
                        <tr class="collapse no-print" id="customer-invoices-{{ $loop->index }}">
                            <td colspan="10" class="bg-light p-2">
                                        <div class="table-responsive">
                                            <table class="table table-sm sbc-detail-table mb-0">
                                                <thead><tr>
                                                    <th>Date</th>
                                                    <th>Invoice / receipt</th>
                                                    <th class="text-end">Total</th>
                                                    <th class="text-end">Items total</th>
                                                    <th class="text-end">Paid</th>
                                                    <th class="text-end">Balance</th>
                                                    <th>Status</th>
                                                    <th></th>
                                                </tr></thead>
                                                <tbody>
                                                    @foreach($row->invoices as $invoice)
                                                        <tr>
                                                            <td>{{ $invoice['date'] ? \Illuminate\Support\Carbon::parse($invoice['date'])->format('d M Y') : '—' }}</td>
                                                            <td>
                                                                {{ $invoice['invoice_no'] !== '' ? $invoice['invoice_no'] : '—' }}
                                                                @if($invoice['receipt_no'] !== '')<small class="d-block text-muted">{{ $invoice['receipt_no'] }}</small>@endif
                                                            </td>
                                                            <td class="text-end">{{ $fmt($invoice['total']) }}</td>
                                                            <td class="text-end">{{ $fmt($invoice['items_total']) }}</td>
                                                            <td class="text-end text-success">{{ $fmt($invoice['paid']) }}</td>
                                                            <td class="text-end text-danger">{{ $fmt($invoice['balance']) }}</td>
                                                            <td><span class="badge {{ $invoice['status'] === 'paid' ? 'bg-success' : ($invoice['status'] === 'partial' ? 'bg-warning text-dark' : 'bg-secondary') }}">{{ ucfirst($invoice['status']) }}</span></td>
                                                            <td><a class="btn btn-sm btn-outline-primary" href="{{ route('sales.show', $invoice['id']) }}">View</a></td>
                                                        </tr>
                                                        <tr class="table-light">
                                                            <td colspan="8" class="py-1">
                                                                <details class="sbc-details">
                                                                    <summary class="small text-primary">View products by category ({{ number_format($invoice['items']->count()) }})</summary>
                                                                    @if($invoice['items']->isNotEmpty())
                                                                        @foreach($invoice['items']->groupBy('category_name') as $categoryName => $categoryItems)
                                                                            <details class="sbc-details mt-2">
                                                                                <summary class="sbc-category-summary">
                                                                                    <span>{{ $categoryName }}</span>
                                                                                    <span class="text-muted">{{ number_format($categoryItems->count()) }} product(s) · {{ $fmt($categoryItems->sum('line_total')) }}</span>
                                                                                </summary>
                                                                                <div class="table-responsive mt-1">
                                                                                    <table class="table table-sm sbc-item-table mb-0">
                                                                                        <thead><tr>
                                                                                            <th>Product</th>
                                                                                            <th>SKU</th>
                                                                                            <th class="text-end">Quantity</th>
                                                                                            <th class="text-end">Unit price</th>
                                                                                            <th class="text-end">Line total</th>
                                                                                        </tr></thead>
                                                                                        <tbody>
                                                                                            @foreach($categoryItems as $item)
                                                                                                <tr>
                                                                                                    <td class="fw-semibold">{{ $item['product_name'] }}</td>
                                                                                                    <td>{{ $item['sku'] !== '' ? $item['sku'] : '—' }}</td>
                                                                                                    <td class="text-end">{{ \App\Support\CompactNumber::format($item['quantity'], 2) }}{{ $item['unit_type'] !== '' ? ' '.$item['unit_type'] : '' }}</td>
                                                                                                    <td class="text-end">{{ $fmt($item['unit_price']) }}</td>
                                                                                                    <td class="text-end fw-semibold">{{ $fmt($item['line_total']) }}</td>
                                                                                                </tr>
                                                                                            @endforeach
                                                                                        </tbody>
                                                                                    </table>
                                                                                </div>
                                                                            </details>
                                                                        @endforeach
                                                                    @else
                                                                        <div class="small text-muted mt-1">No product lines are recorded for this invoice.</div>
                                                                    @endif
                                                                </details>
                                                            </td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="10" class="text-center text-muted py-4">
                            @if($customerSearch !== '')
                                No sales found for customer "{{ $customerSearch }}" with the selected filters.
                            @else
                                No data available for this period.
                            @endif
                        </td></tr>
                        @endforelse
                    </tbody>
                    @if(count($rows))
                    <tfoot><tr class="table-active fw-bold">
                        <td colspan="3" class="text-end">Grand Total</td>
                        <td class="text-end">{{ $fmt($grandTotal) }}</td>
                        <td class="text-end">{{ $fmt(collect($rows)->sum('items_total')) }}</td>
                        <td class="text-end text-success">{{ $fmt(collect($rows)->sum('total_paid')) }}</td>
                        <td class="text-end text-danger">{{ $fmt(collect($rows)->sum('total_balance')) }}</td>
                        <td class="text-end text-success">{{ $fmt($grandProfit) }}</td>
                        <td></td>
                        <td class="no-print"></td>
                    </tr></tfoot>
                    @endif
                </table>
            </div>
        </div>
    </div>
</div>
</div>
@endsection
