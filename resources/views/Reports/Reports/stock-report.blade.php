<?php $page = 'stock-report'; ?>
@extends('layout.mainlayout')

@section('content')
@php
    $currencyCode = $geoCurrency ?? \App\Support\GeoCurrency::currentCurrency();
    $currencyLocale = $geoCurrencyLocale ?? \App\Support\GeoCurrency::currentLocale();
    $stockUnitView = $stockUnitView ?? request('stock_unit_view', 'base');
@endphp
<div class="page-wrapper">
    <div class="content container-fluid">

        <div class="page-header mb-3 no-print">
            <div class="row align-items-center">
                <div class="col">
                    <h4 class="fw-bold mb-1 report-page-title">Warehouse Stock Report</h4>
                    <p class="text-muted mb-0 report-page-subtitle">Live stock on hand for the active branch warehouse.</p>
                </div>
                <div class="col-auto">
                    <div class="warehouse-report-actions">
                        <button type="button" class="btn btn-primary report-action-btn" data-bs-toggle="modal" data-bs-target="#stock_adjustment_modal">
                            <i class="fas fa-sliders me-1"></i> Adjust Stock
                        </button>
                        <a href="{{ route('reports.stock-movements') }}" class="btn btn-white border text-primary report-action-btn">
                            <i class="feather-activity me-1"></i> Movements
                        </a>
                        <button onclick="window.print()" class="btn btn-white border report-action-btn">
                            <i class="feather-printer me-1"></i> Print
                        </button>
                        <button id="export_pdf" class="btn btn-white border text-danger report-action-btn">
                            <i class="feather-file-text me-1"></i> PDF
                        </button>
                        <button id="export_excel" class="btn btn-white border text-success report-action-btn">
                            <i class="feather-file me-1"></i> Excel
                        </button>
                    </div>
                </div>
            </div>
        </div>
        @if(session('success'))<div class="alert alert-success alert-dismissible fade show no-print" role="alert">{{ session('success') }}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>@endif
        @if(session('error'))<div class="alert alert-danger alert-dismissible fade show no-print" role="alert">{{ session('error') }}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>@endif
        @if($errors->any())<div class="alert alert-danger no-print" role="alert"><strong>Stock adjustment was not saved:</strong> {{ $errors->first() }}</div>@endif
        @include('Reports.partials.context-strip', [
            'reportLabel' => 'Warehouse Inventory Report',
            'periodLabel' => 'Live snapshot as at ' . $toDate,
        ])

        <div class="card shadow-none border mb-3 no-print">
            <div class="card-body p-2">
                <form action="{{ route('reports.stock') }}" method="GET">
                    <div class="row gx-2 align-items-end">
                        <div class="col-md-6">
                            <label class="report-filter-label">Product Filter</label>
                            <select name="product_id" class="form-select form-select-sm border-0 bg-light">
                                <option value="">All Inventory Items</option>
                                @foreach($products as $p)
                                    <option value="{{ $p->id }}" {{ $productId == $p->id ? 'selected' : '' }}>{{ $p->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="report-filter-label">Stock View</label>
                            <select name="stock_unit_view" class="form-select form-select-sm border-0 bg-light">
                                <option value="base" @selected($stockUnitView === 'base')>Base Units</option>
                                <option value="carton" @selected($stockUnitView === 'carton')>Cartons</option>
                                <option value="both" @selected($stockUnitView === 'both')>Base + Carton</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-primary btn-sm w-100 fw-bold report-filter-action">Filter</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        @php
            $stockrows = collect($stockreports)->map(function ($report) {
                $row = is_array($report) ? $report : (array) $report;

                return [
                    'Product' => (string) ($row['Product'] ?? $row['product'] ?? $row['name'] ?? 'Unnamed Product'),
                    'Sku' => (string) ($row['Sku'] ?? $row['sku'] ?? ''),
                    'Unit' => trim((string) ($row['Unit'] ?? $row['unit'] ?? 'pcs')),
                    'QtyOnHand' => (float) ($row['QtyOnHand'] ?? $row['qty_on_hand'] ?? $row['quantity'] ?? 0),
                    'UnitsPerCarton' => (float) ($row['UnitsPerCarton'] ?? $row['units_per_carton'] ?? 0),
                    'CartonsOnHand' => (float) ($row['CartonsOnHand'] ?? $row['cartons_on_hand'] ?? 0),
                    'LooseUnits' => (float) ($row['LooseUnits'] ?? $row['loose_units'] ?? 0),
                    'CartonEquivalent' => $row['CartonEquivalent'] ?? $row['carton_equivalent'] ?? null,
                    'PurchasePrice' => (float) ($row['PurchasePrice'] ?? $row['purchase_price'] ?? 0),
                    'SalesPrice' => (float) ($row['SalesPrice'] ?? $row['sales_price'] ?? 0),
                    'CostValue' => (float) ($row['CostValue'] ?? $row['cost_value'] ?? 0),
                    'SalesValue' => (float) ($row['SalesValue'] ?? $row['sales_value'] ?? 0),
                    'ReorderLevel' => (float) ($row['ReorderLevel'] ?? $row['reorder_level'] ?? 0),
                    'Status' => (string) ($row['Status'] ?? $row['status'] ?? 'In Stock'),
                ];
            });

            $totalUnits = $stockrows->sum('QtyOnHand');
            $totalCartonEquivalent = $stockrows->sum(fn ($row) => is_numeric($row['CartonEquivalent']) ? (float) $row['CartonEquivalent'] : 0);
            $totalCostValue = $stockrows->sum('CostValue');
            $totalSalesValue = $stockrows->sum('SalesValue');
            $lowStockCount = $stockrows->where('Status', 'Low Stock')->count();
        @endphp

        <div class="row g-2 mb-3">
            <div class="col-md-4">
                <div class="card border shadow-none mb-0 report-metric-card"><div class="card-body p-3">
                    <p class="text-muted mb-1 fw-bold uppercase report-metric-label">Products In Warehouse</p>
                    <h4 class="text-success fw-bold mb-0 report-metric-value">{{ number_format($stockrows->count()) }}</h4>
                </div></div>
            </div>
            <div class="col-md-4">
                <div class="card border shadow-none mb-0 report-metric-card"><div class="card-body p-3">
                    <p class="text-muted mb-1 fw-bold uppercase report-metric-label">Base Units On Hand</p>
                    <h4 class="text-danger fw-bold mb-0 report-metric-value">{{ \App\Support\CompactNumber::format($totalUnits, 2) }}</h4>
                </div></div>
            </div>
            <div class="col-md-4">
                <div class="card border shadow-none mb-0 report-metric-card"><div class="card-body p-3">
                    <p class="text-muted mb-1 fw-bold uppercase report-metric-label">Carton Equivalent</p>
                    <h4 class="text-info fw-bold mb-0 report-metric-value">{{ \App\Support\CompactNumber::format($totalCartonEquivalent, 2) }}</h4>
                </div></div>
            </div>
            <div class="col-md-4">
                <div class="card border-0 bg-indigo mb-0 shadow-sm report-metric-card report-metric-card--emphasis">
                    <div class="card-body p-3 text-white">
                        <p class="text-white mb-1 fw-bold uppercase report-metric-label report-metric-label--light">Warehouse Cost Value</p>
                        <h4 class="text-white fw-bold mb-0 report-metric-value">{{ \App\Support\GeoCurrency::format($totalCostValue, 'NGN', $currencyCode, $currencyLocale) }}</h4>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card border shadow-none mb-0 report-metric-card"><div class="card-body p-3">
                    <p class="text-muted mb-1 fw-bold uppercase report-metric-label">Warehouse Selling Value</p>
                    <h4 class="text-primary fw-bold mb-0 report-metric-value">{{ \App\Support\GeoCurrency::format($totalSalesValue, 'NGN', $currencyCode, $currencyLocale) }}</h4>
                </div></div>
            </div>
            <div class="col-md-4">
                <div class="card border shadow-none mb-0 report-metric-card"><div class="card-body p-3">
                    <p class="text-muted mb-1 fw-bold uppercase report-metric-label">Low Stock Items</p>
                    <h4 class="text-warning fw-bold mb-0 report-metric-value">{{ number_format($lowStockCount) }}</h4>
                </div></div>
            </div>
        </div>

        <div class="card border shadow-none overflow-hidden">
            <div class="table-responsive">
                <table class="table table-sm mb-0" id="stockTable">
                    <thead>
                        <tr>
                            <th class="ps-3 py-2 text-muted">Product</th>
                            <th class="py-2 text-muted">SKU</th>
                            <th class="py-2 text-muted">Unit</th>
                            <th class="py-2 text-end text-muted">Qty On Hand</th>
                            @if($stockUnitView !== 'base')
                                <th class="py-2 text-end text-muted">Cartons</th>
                                <th class="py-2 text-end text-muted">Loose Units</th>
                            @endif
                            <th class="py-2 text-end text-muted">Purchase Price</th>
                            <th class="py-2 text-end text-muted">Selling Price</th>
                            <th class="py-2 text-end text-muted">Cost Value</th>
                            <th class="py-2 text-end text-muted">Selling Value</th>
                            <th class="py-2 text-end text-muted">Reorder Level</th>
                            <th class="pe-3 py-2 text-end text-muted">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($stockrows as $report)
                        <tr class="accounting-row">
                            <td class="ps-3 py-2 fw-bold text-dark">{{ $report['Product'] }}</td>
                            <td class="py-2 text-muted">{{ $report['Sku'] ?: 'N/A' }}</td>
                            <td class="py-2 text-muted">{{ $report['Unit'] }}</td>
                            <td class="py-2 text-end fw-bold {{ $report['QtyOnHand'] <= 0 ? 'text-danger' : 'text-dark' }}">
                                @if($stockUnitView === 'carton')
                                    @if(is_numeric($report['CartonEquivalent']))
                                        {{ \App\Support\CompactNumber::format((float) $report['CartonEquivalent'], 2) }} ctn
                                    @else
                                        N/A
                                    @endif
                                @else
                                    {{ \App\Support\CompactNumber::format($report['QtyOnHand'], 2) }} {{ $report['Unit'] }}
                                @endif
                            </td>
                            @if($stockUnitView !== 'base')
                                <td class="py-2 text-end text-dark">
                                    {{ $report['UnitsPerCarton'] > 0 ? number_format($report['CartonsOnHand'], 0) . ' ctn' : 'N/A' }}
                                </td>
                                <td class="py-2 text-end text-muted">
                                    {{ $report['UnitsPerCarton'] > 0 ? \App\Support\CompactNumber::format($report['LooseUnits'], 2) . ' ' . $report['Unit'] : 'Set pcs/ctn' }}
                                </td>
                            @endif
                            <td class="py-2 text-end text-success">{{ \App\Support\GeoCurrency::format($report['PurchasePrice'], 'NGN', $currencyCode, $currencyLocale) }}</td>
                            <td class="py-2 text-end text-primary">{{ \App\Support\GeoCurrency::format($report['SalesPrice'], 'NGN', $currencyCode, $currencyLocale) }}</td>
                            <td class="py-2 text-end text-success">{{ \App\Support\GeoCurrency::format($report['CostValue'], 'NGN', $currencyCode, $currencyLocale) }}</td>
                            <td class="py-2 text-end text-primary">{{ \App\Support\GeoCurrency::format($report['SalesValue'], 'NGN', $currencyCode, $currencyLocale) }}</td>
                            <td class="py-2 text-end text-muted">{{ \App\Support\CompactNumber::format($report['ReorderLevel'], 2) }}</td>
                            <td class="pe-3 py-2 text-end fw-bold {{ $report['Status'] === 'Out of Stock' ? 'text-danger' : ($report['Status'] === 'Low Stock' ? 'text-warning' : 'text-indigo') }}">
                                {{ $report['Status'] }}
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="{{ $stockUnitView !== 'base' ? 12 : 10 }}" class="text-center py-5 text-muted">No stock records found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="modal fade no-print" id="stock_adjustment_modal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content border-0 shadow">
                <div class="modal-header bg-light">
                    <div><h5 class="modal-title mb-1">Stock Adjustment</h5><small class="text-muted">Add multiple items and adjust them together for one branch.</small></div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form action="{{ route('inventory.adjust') }}" method="POST">
                    @csrf
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label fw-semibold" for="stock-adjustment-branch">Branch</label>
                            <select id="stock-adjustment-branch" name="branch_id" class="form-select" required>
                                <option value="">Choose branch</option>
                                @foreach($adjustmentBranches as $branch)
                                    <option value="{{ $branch['id'] }}" @selected((string) old('branch_id', request('branch_id', $activeBranch['id'] ?? '')) === (string) $branch['id'])>{{ $branch['name'] }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="d-flex align-items-center justify-content-between mb-2">
                            <label class="form-label fw-semibold mb-0">Items to adjust</label>
                            <button id="add-stock-adjustment-item" type="button" class="btn btn-sm btn-outline-primary"><i class="fas fa-plus me-1"></i> Add line</button>
                        </div>
                        <div class="stock-adjustment-sheet-head"><span>#</span><span>Product / item</span><span>Count / qty</span><span></span></div>
                        @php($adjustmentRows = old('items', [['product_id' => request('product_id'), 'quantity' => '']]))
                        <div id="stock-adjustment-items" class="d-grid gap-2">
                            @foreach($adjustmentRows as $rowIndex => $adjustmentRow)
                            @php($selectedAdjustmentProduct = $adjustmentProducts->firstWhere('id', $adjustmentRow['product_id'] ?? null))
                            <div class="stock-adjustment-row" data-index="{{ $rowIndex }}">
                                <span class="stock-adjustment-row-number">{{ $rowIndex + 1 }}</span>
                                <input type="search" class="form-control stock-adjustment-product-search" list="stock-adjustment-product-options" autocomplete="off" value="{{ $selectedAdjustmentProduct ? $selectedAdjustmentProduct->name . ($selectedAdjustmentProduct->sku ? ' · ' . $selectedAdjustmentProduct->sku : '') : '' }}" placeholder="Search product or SKU" aria-label="Search item {{ $rowIndex + 1 }}">
                                <input type="hidden" name="items[{{ $rowIndex }}][product_id]" class="stock-adjustment-product-id" value="{{ $adjustmentRow['product_id'] ?? '' }}">
                                <input type="number" name="items[{{ $rowIndex }}][quantity]" class="form-control stock-adjustment-quantity" min="0" step="0.01" value="{{ $adjustmentRow['quantity'] ?? '' }}" placeholder="0" aria-label="Count or quantity for item {{ $rowIndex + 1 }}">
                                <button type="button" class="btn btn-sm btn-link text-danger p-0 remove-stock-adjustment-item" aria-label="Remove item {{ $rowIndex + 1 }}" @disabled(count($adjustmentRows) === 1)><i class="fas fa-times"></i></button>
                            </div>
                            @endforeach
                        </div>
                        <datalist id="stock-adjustment-product-options">
                            @foreach($adjustmentProducts as $product)
                                <option value="{{ $product->name }}{{ $product->sku ? ' · ' . $product->sku : '' }}" data-product-id="{{ $product->id }}"></option>
                            @endforeach
                        </datalist>
                        <div class="mt-3">
                            <label class="form-label fw-semibold" for="stock-adjustment-type">Adjustment method for all items</label>
                            <select id="stock-adjustment-type" name="type" class="form-select" required>
                                <option value="count" @selected(old('type', 'count') === 'count')>Set physical count</option>
                                <option value="in" @selected(old('type') === 'in')>Increase each item by</option>
                                <option value="out" @selected(old('type') === 'out')>Decrease each item by</option>
                            </select>
                        </div>
                        <div class="mt-3">
                            <label class="form-label fw-semibold" for="stock-adjustment-reason">Reason</label>
                            <input id="stock-adjustment-reason" type="text" name="reason" class="form-control" maxlength="120" value="{{ old('reason') }}" placeholder="Physical count, damage, expiry, correction" required>
                        </div>
                        <div class="mt-3">
                            <label class="form-label fw-semibold" for="stock-adjustment-remarks">Notes <span class="text-muted fw-normal">(optional)</span></label>
                            <textarea id="stock-adjustment-remarks" name="remarks" class="form-control" rows="2" maxlength="1000">{{ old('remarks') }}</textarea>
                        </div>
                    </div>
                    <div class="modal-footer bg-light">
                        <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary"><i class="fas fa-check me-1"></i> Save Adjustment</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @if(request()->boolean('adjust') || $errors->any())
        <script>document.addEventListener('DOMContentLoaded', function () { const modal = document.getElementById('stock_adjustment_modal'); if (modal && window.bootstrap) window.bootstrap.Modal.getOrCreateInstance(modal).show(); });</script>
    @endif
    <script>
        (() => {
            const rows = document.getElementById('stock-adjustment-items');
            const addButton = document.getElementById('add-stock-adjustment-item');
            if (!rows || !addButton) return;
            const productIdByLabel = new Map(Array.from(document.querySelectorAll('#stock-adjustment-product-options option'))
                .map((option) => [option.value.trim().toLocaleLowerCase(), option.dataset.productId]));

            const renumberRows = () => {
                Array.from(rows.querySelectorAll('.stock-adjustment-row')).forEach((row, index) => {
                    row.dataset.index = String(index);
                    row.querySelector('.stock-adjustment-row-number').textContent = String(index + 1);
                    row.querySelector('.stock-adjustment-product-search').setAttribute('aria-label', `Search item ${index + 1}`);
                    row.querySelector('.stock-adjustment-product-id').name = `items[${index}][product_id]`;
                    row.querySelector('.stock-adjustment-quantity').name = `items[${index}][quantity]`;
                    row.querySelector('.remove-stock-adjustment-item').disabled = rows.querySelectorAll('.stock-adjustment-row').length === 1;
                });
            };

            const addRow = (focus = true) => {
                const row = rows.querySelector('.stock-adjustment-row').cloneNode(true);
                row.querySelector('.stock-adjustment-product-search').value = '';
                row.querySelector('.stock-adjustment-product-id').value = '';
                row.querySelector('.stock-adjustment-quantity').value = '';
                rows.appendChild(row);
                renumberRows();
                if (focus) row.querySelector('.stock-adjustment-product-search').focus();
            };

            const removeTrailingBlankRows = () => {
                const currentRows = Array.from(rows.querySelectorAll('.stock-adjustment-row'));
                while (currentRows.length > 1) {
                    const last = currentRows[currentRows.length - 1];
                    if (last.querySelector('.stock-adjustment-product-search').value.trim()
                        || last.querySelector('.stock-adjustment-product-id').value
                        || last.querySelector('.stock-adjustment-quantity').value.trim()) break;
                    last.remove();
                    currentRows.pop();
                }
                renumberRows();
            };

            rows.addEventListener('input', (event) => {
                if (!event.target.matches('.stock-adjustment-product-search')) return;
                const row = event.target.closest('.stock-adjustment-row');
                const productId = productIdByLabel.get(event.target.value.trim().toLocaleLowerCase()) || '';
                row.querySelector('.stock-adjustment-product-id').value = productId;
                if (productId && row === rows.lastElementChild) addRow();
            });
            rows.addEventListener('click', (event) => {
                const remove = event.target.closest('.remove-stock-adjustment-item');
                if (remove && rows.querySelectorAll('.stock-adjustment-row').length > 1) {
                    remove.closest('.stock-adjustment-row').remove();
                    renumberRows();
                }
            });
            addButton.addEventListener('click', () => addRow());
            rows.closest('form').addEventListener('submit', (event) => {
                removeTrailingBlankRows();
                const incomplete = Array.from(rows.querySelectorAll('.stock-adjustment-row')).find((row) => (
                    !row.querySelector('.stock-adjustment-product-id').value
                    || row.querySelector('.stock-adjustment-quantity').value.trim() === ''
                ));
                if (incomplete) {
                    event.preventDefault();
                    incomplete.querySelector('.stock-adjustment-product-search').focus();
                    incomplete.querySelector('.stock-adjustment-product-search').setCustomValidity('Select an item from the suggestions.');
                    incomplete.querySelector('.stock-adjustment-product-search').reportValidity();
                    incomplete.querySelector('.stock-adjustment-product-search').addEventListener('input', function clearValidity() {
                        this.setCustomValidity('');
                        this.removeEventListener('input', clearValidity);
                    });
                }
            });
            renumberRows();
            if (rows.lastElementChild?.querySelector('.stock-adjustment-product-id').value) addRow(false);
        })();
    </script>
</div>

<style>
    #stock_adjustment_modal .modal-title { font-size: 1.05rem; }
    #stock_adjustment_modal .modal-body,
    #stock_adjustment_modal .form-label,
    #stock_adjustment_modal .form-control,
    #stock_adjustment_modal .form-select { font-size: 0.88rem; }
    #stock_adjustment_modal .stock-adjustment-sheet-head,
    #stock_adjustment_modal .stock-adjustment-row {
        display: grid;
        grid-template-columns: 1.5rem minmax(0, 1fr) 6rem 1.25rem;
        gap: 0.45rem;
        align-items: center;
    }
    #stock_adjustment_modal .stock-adjustment-sheet-head { padding: 0 0.25rem 0.35rem; color: #64748b; font-size: 0.72rem; font-weight: 700; }
    #stock_adjustment_modal .stock-adjustment-row { padding: 0.35rem 0.25rem; border-bottom: 1px solid #e8edf4; }
    #stock_adjustment_modal .stock-adjustment-row-number { color: #64748b; font-size: 0.78rem; text-align: center; }
    #stock_adjustment_modal .stock-adjustment-row .form-control { min-width: 0; padding: 0.45rem 0.5rem; }
    #stock_adjustment_modal .stock-adjustment-row .btn { line-height: 1; }
    @media (max-width: 575.98px) {
        #stock_adjustment_modal .stock-adjustment-sheet-head,
        #stock_adjustment_modal .stock-adjustment-row { grid-template-columns: 1.25rem minmax(0, 1fr) 5rem 1rem; gap: 0.3rem; }
        #stock_adjustment_modal .stock-adjustment-product-search { font-size: 0.78rem; }
        #stock_adjustment_modal .stock-adjustment-quantity { font-size: 0.8rem; }
    }
    .bg-indigo { background: #1b2559 !important; }
    .text-indigo { color: #1b2559 !important; }
    .accounting-row:hover { background-color: #f8faff !important; cursor: pointer; }
    .report-page-title {
        color: #102a5a;
        font-size: 1.35rem;
        letter-spacing: -0.02em;
    }
    .report-page-subtitle {
        font-size: 0.95rem;
    }
    .report-action-btn {
        font-size: 0.82rem;
    }
    .warehouse-report-actions { display:flex; flex-wrap:wrap; justify-content:flex-end; gap:.45rem; }
    .warehouse-report-actions .report-action-btn { min-height:40px; padding:.5rem .75rem; border-radius:9px !important; white-space:nowrap; }
    .report-filter-label {
        display: block;
        margin-bottom: 0.45rem;
        color: #102a5a;
        font-size: 0.74rem;
        font-weight: 700;
        letter-spacing: 0.08em;
        text-transform: uppercase;
    }
    .report-filter-action {
        min-height: 38px;
    }
    .report-metric-card {
        min-height: 100%;
    }
    .report-metric-label {
        font-size: 0.74rem;
        letter-spacing: 0.08em;
    }
    .report-metric-label--light {
        color: rgba(255, 255, 255, 0.86);
    }
    .report-metric-value {
        font-size: clamp(0.92rem, 1.7vw, 1.05rem);
        letter-spacing: -0.02em;
        line-height: 1.2;
        font-variant-numeric: tabular-nums;
        overflow-wrap: anywhere;
        word-break: break-word;
    }
    #stockTable thead th {
        font-size: 0.74rem;
        letter-spacing: 0.08em;
        text-transform: uppercase;
    }
    #stockTable tbody td {
        font-size: 0.94rem;
    }
    @media (max-width: 767.98px) {
        .warehouse-report-actions { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); width:100%; }
        .warehouse-report-actions .report-action-btn { width:100%; min-width:0; min-height:42px; padding:.45rem .35rem; font-size:.78rem; }
        .report-metric-value {
            font-size: 0.88rem;
        }
    }
    @media print { .no-print { display: none !important; } }
</style>
@endsection

@push('scripts')

<script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.17.0/xlsx.full.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.5.23/jspdf.plugin.autotable.min.js"></script>

<script>
    // Excel Logic
    document.getElementById('export_excel').addEventListener('click', function() {
        const table = document.getElementById("stockTable");
        const wb = XLSX.utils.table_to_book(table, { sheet: "StockValuation" });
        XLSX.writeFile(wb, "Stock_Report_{{ date('Y-m-d') }}.xlsx");
    });

    // PDF Logic
    document.getElementById('export_pdf').addEventListener('click', function() {
        const { jsPDF } = window.jspdf;
        const doc = new jsPDF('p', 'pt', 'a4');

        doc.setFontSize(16);
        doc.text("Warehouse Stock Report", 40, 40);
        doc.setFontSize(10);
        doc.text("As At: {{ $toDate }}", 40, 60);

        doc.autoTable({
            html: '#stockTable',
            startY: 80,
            theme: 'striped',
            headStyles: { fillColor: [27, 37, 89], fontSize: 9 },
            bodyStyles: { fontSize: 8 },
            margin: { left: 40, right: 40 }
        });

        doc.save("Stock_Report_{{ date('Y-m-d') }}.pdf");
    });
</script>
@endpush
