@extends('layout.mainlayout')
@section('content')
@php
    $currencyCode   = $geoCurrency       ?? \App\Support\GeoCurrency::currentCurrency();
    $currencyLocale = $geoCurrencyLocale ?? \App\Support\GeoCurrency::currentLocale();
    $fmt = fn($n) => \App\Support\GeoCurrency::format((float)$n, 'NGN', $currencyCode, $currencyLocale);
@endphp
<style>
.sbp-table thead th{font-size:.67rem;text-transform:uppercase;letter-spacing:.07em;background:#f8fafc;}
.sbp-table tbody td{font-size:.8rem;vertical-align:middle;}
.sbp-bar{height:8px;border-radius:4px;background:#8b5cf6;min-width:4px;}
@media(max-width:768px){.content-page-header{flex-direction:column;align-items:flex-start;gap:.5rem;}.list-btn{width:100%;}.list-btn .filter-list{flex-wrap:wrap;}}
@media(max-width:576px){.sbp-table thead th,.sbp-table tbody td{font-size:.65rem;}}
@media print{.no-print{display:none!important;}}
</style>

<div class="page-wrapper">
<div class="content container-fluid">
    <div class="page-header no-print">
        <div class="content-page-header">
            <div>
                <h5>Sales by Product</h5>
                <p class="text-muted mb-0">Compare quantities, revenue, cost, and gross profit by product, sales rep, or customer.</p>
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
                <div><label for="salesRepSearch" class="form-label small fw-bold mb-1">Sales rep</label><input id="salesRepSearch" type="search" name="sales_rep" class="form-control form-control-sm" value="{{ $salesRepSearch }}" placeholder="Rep name"></div>
                <div><label for="salesCustomerSearch" class="form-label small fw-bold mb-1">Customer</label><input id="salesCustomerSearch" type="search" name="customer" class="form-control form-control-sm" value="{{ $customerSearch }}" placeholder="Customer name"></div>
                <div><label for="salesProductSearch" class="form-label small fw-bold mb-1">Product</label><input id="salesProductSearch" type="search" name="product" class="form-control form-control-sm" value="{{ $productSearch }}" placeholder="Product name or SKU"></div>
                <div>
                    <label for="salesGroupBy" class="form-label small fw-bold mb-1">Group by</label>
                    <select id="salesGroupBy" name="group_by" class="form-select form-select-sm">
                        <option value="product" @selected($groupBy === 'product')>Product</option>
                        <option value="sales_rep" @selected($groupBy === 'sales_rep')>Sales rep and product</option>
                        <option value="customer" @selected($groupBy === 'customer')>Customer and product</option>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                <a href="{{ url()->current() }}" class="btn btn-secondary btn-sm">Reset</a>
            </form>
        </div>
    </div>

    <div class="alert alert-info py-2 small">
        Gross profit is sales after discounts (tax excluded) minus recorded cost. Older sales without a saved cost use the product's current cost; lines with no cost are excluded.
        @if($estimatedCostLines > 0) {{ number_format($estimatedCostLines) }} line(s) use estimated current costs.@endif
        @if($missingCostLines > 0) {{ number_format($missingCostLines) }} line(s) have no cost and are excluded from profit.@endif
    </div>

    <div class="card shadow-none border">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm sbp-table mb-0">
                    <thead><tr>
                        <th>#</th>
                        @if($groupBy !== 'product')
                            <th>{{ $groupBy === 'sales_rep' ? 'Sales rep' : 'Customer' }}</th>
                        @endif
                        <th>Product</th>
                        <th class="text-end">Qty Sold</th>
                        <th class="text-end">Revenue</th>
                        <th class="text-end">Cost</th>
                        <th class="text-end">Gross Profit</th>
                        <th style="min-width:120px">Revenue Share</th>
                        <th class="no-print">Trace</th>
                    </tr></thead>
                    <tbody>
                        @forelse($rows as $i => $row)
                        @php $pct = $grandTotal > 0 ? round(($row->revenue / $grandTotal) * 100, 1) : 0; @endphp
                        <tr>
                            <td>{{ $i + 1 }}</td>
                            @if($groupBy !== 'product')
                                <td>{{ $row->report_person }}</td>
                            @endif
                            <td class="fw-bold">{{ $row->product ?? 'Unknown' }}</td>
                            <td class="text-end">{{ \App\Support\CompactNumber::format($row->qty_sold, 4) }}</td>
                            <td class="text-end fw-bold text-success">{{ $fmt($row->revenue) }}</td>
                            <td class="text-end">{{ $fmt($row->cost) }}</td>
                            <td class="text-end fw-bold {{ $row->gross_profit >= 0 ? 'text-success' : 'text-danger' }}">{{ $fmt($row->gross_profit) }}</td>
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <div class="sbp-bar" style="width:{{ $pct }}%"></div>
                                    <span class="small">{{ $pct }}%</span>
                                </div>
                            </td>
                            <td class="no-print">
                                @if(!empty($row->product_id))
                                    <a class="btn btn-sm btn-outline-primary" href="{{ route('reports.sales-by-product.trace', [
                                        'product' => $row->product_id,
                                        'from_date' => $from,
                                        'to_date' => $to,
                                        'branch_scope' => request('branch_scope'),
                                        'branch_id' => request('branch_id'),
                                        'all_branches' => request('all_branches'),
                                    ]) }}">Trace sales</a>
                                @else
                                    <span class="text-muted">Unavailable</span>
                                @endif
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="{{ $groupBy === 'product' ? 8 : 9 }}" class="text-center text-muted small py-3">
                            @if($customerSearch !== '')
                                No sales found for customer "{{ $customerSearch }}" with the selected filters.
                            @else
                                No sales data available for the selected filters.
                            @endif
                        </td></tr>
                        @endforelse
                    </tbody>
                    @if(count($rows))
                    <tfoot><tr class="table-active fw-bold">
                        <td colspan="{{ $groupBy === 'product' ? 2 : 3 }}" class="text-end">Total</td>
                        <td class="text-end">{{ \App\Support\CompactNumber::format(collect($rows)->sum('qty_sold'), 4) }}</td>
                        <td class="text-end text-success">{{ $fmt($grandTotal) }}</td>
                        <td class="text-end">{{ $fmt($grandCost) }}</td>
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
