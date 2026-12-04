<?php $page = 'add-purchases-order'; ?>
@extends('layout.mainlayout')

@section('content')
@php
    $orderItems = old('items', isset($order)
        ? $order->items->map(fn ($item) => [
            'product_id' => $item->product_id,
            'description' => $item->description ?? '',
            'quantity' => $item->qty,
            'rate' => $item->unit_price,
        ])->all()
        : [['product_id' => '', 'description' => '', 'quantity' => 1, 'rate' => 0]]);
    $productsData = ($products ?? collect())->map(fn ($p) => [
        'id'   => (int) $p->id,
        'name' => (string) ($p->name ?? ''),
        'rate' => (float) ($p->purchase_rate ?? $p->purchase_price ?? $p->cost_price ?? 0),
    ])->values();
@endphp

<style>
    .po-workspace { display: grid; grid-template-columns: minmax(0, 1fr); gap: 18px; }
    .po-panel { background: #fff; border: 1px solid #e5edf7; border-radius: 12px; box-shadow: 0 10px 26px rgba(15,23,42,.05); overflow: hidden; }
    .po-panel-head { padding: 16px 18px; border-bottom: 1px solid #edf2f7; background: linear-gradient(180deg,#ffffff 0%,#f8fbff 100%); }
    .po-panel-body { padding: 18px; }
    .po-items-panel { container-type: inline-size; }
    .po-items-table { width: 100%; table-layout: fixed; }
    .po-items-table th { font-size: 12px; color: #475569; text-transform: uppercase; letter-spacing: .03em; white-space: normal !important; }
    .po-items-table td { min-width: 0; overflow-wrap: anywhere; vertical-align: middle; }
    .po-items-table :is(.quantity-input, .rate-input) { padding-inline: 0.4rem; }
    .po-items-table th:first-child { width: 27%; }
    .po-items-table th:nth-child(2) { width: 24%; }
    .po-items-table th:nth-child(3) { width: 11%; }
    .po-items-table th:nth-child(4), .po-items-table th:nth-child(5) { width: 15%; }
    .po-items-table th:last-child { width: 8%; }
    .po-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr)); align-items: start; gap: 12px; }
    .po-summary .btn { white-space: normal; }
    .po-total-row { display: flex; justify-content: space-between; gap: 12px; padding: 10px 0; border-bottom: 1px solid #eef2f7; }
    .po-total-row.total { border-bottom: 0; font-size: 18px; font-weight: 800; color: #0f172a; }
    @container (max-width: 690px) {
        .po-items-table, .po-items-table tbody { display: block; }
        .po-items-table thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
        .po-items-table .po-item-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px 12px; padding: 12px; }
        .po-items-table .po-item-row + .po-item-row { border-top: 1px solid #e5edf7; }
        .po-items-table .po-item-row td { display: block; padding: 0 !important; border: 0; }
        .po-items-table .po-item-row td:nth-child(-n+2) { grid-column: 1 / -1; }
        .po-items-table td[data-label]::before { content: attr(data-label); display: block; margin-bottom: 4px; color: #475569; font-size: .78rem; font-weight: 700; text-align: start; }
        .po-items-table .line-total-cell { text-align: start !important; }
        .po-items-table .po-item-actions { align-self: end; text-align: end !important; }
    }
</style>

<div class="page-wrapper">
    <div class="content container-fluid">
        <div class="page-header">
            <div class="row align-items-center">
                <div class="col-lg-8">
                    <h3 class="page-title">{{ isset($order) ? 'Edit Purchase Order' : 'New Purchase Order' }}</h3>
                    <p class="text-muted mb-0">Use this when goods are not yet received. Inventory stays unchanged until a Goods Received Note is created against this order.</p>
                </div>
                <div class="col-lg-4 text-lg-end mt-3 mt-lg-0">
                    <a href="{{ route('purchases.create') }}" class="btn btn-outline-primary">
                        <i class="fe fe-file-text me-1"></i> Goods Already Received? Direct Purchase
                    </a>
                </div>
            </div>
        </div>

        @if($errors->any())
            <div class="alert alert-danger alert-dismissible fade show">
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                <ul class="mb-0">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form action="{{ isset($order) ? route('purchase-orders.update', $order->id) : route('purchase-orders.store') }}" method="POST" id="po-form">
            @csrf
            @if(isset($order))
                @method('PUT')
            @endif
            <div class="po-workspace">

                {{-- Order details and items --}}
                <div>
                    <div class="po-panel mb-3">
                        <div class="po-panel-head">
                            <h5 class="mb-1">Order Details</h5>
                            <div class="text-muted small">Supplier, dates, and reference for this purchase order.</div>
                        </div>
                        <div class="po-panel-body">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label">Purchase Order ID</label>
                                    <input type="text" class="form-control" name="purchase_id" value="{{ old('purchase_id', $order->purchase_no ?? '') }}" placeholder="Auto-generated if empty">
                                    @error('purchase_id') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Supplier <span class="text-danger">*</span></label>
                                    <div class="input-group">
                                        <select class="form-select" name="supplier_id" id="po-supplier-id" required>
                                            <option value="">Select supplier</option>
                                            @foreach(($suppliers ?? collect()) as $supplier)
                                                <option value="{{ $supplier->id }}" @selected((string) old('supplier_id', $order->supplier_id ?? '') === (string) $supplier->id)>
                                                    {{ $supplier->name ?: ($supplier->supplier_name ?: ($supplier->company_name ?: 'Supplier #' . $supplier->id)) }}
                                                </option>
                                            @endforeach
                                        </select>
                                        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#poSupplierModal" title="Add supplier" aria-label="Add supplier without leaving this purchase order">
                                            <i class="fas fa-plus-circle" aria-hidden="true"></i>
                                        </button>
                                    </div>
                                    @error('supplier_id') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Order Date <span class="text-danger">*</span></label>
                                    <input type="date" class="form-control" name="purchase_date" value="{{ old('purchase_date', isset($order) && $order->purchase_date ? \Carbon\Carbon::parse($order->purchase_date)->toDateString() : now()->toDateString()) }}" required>
                                    @error('purchase_date') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Reference</label>
                                    <input type="text" class="form-control" name="reference_no" value="{{ old('reference_no', $order->reference_no ?? '') }}" placeholder="Supplier quote, email, or internal reference">
                                    @error('reference_no') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Legacy Vendor Link</label>
                                    <select class="form-select" name="vendor_id">
                                        <option value="">Optional vendor mapping</option>
                                        @foreach(($vendors ?? collect()) as $vendor)
                                            <option value="{{ $vendor->id }}" @selected((string) old('vendor_id', $order->vendor_id ?? '') === (string) $vendor->id)>
                                                {{ $vendor->name }}
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('vendor_id') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                </div>
                                <div class="col-12">
                                    <label class="form-label">Notes</label>
                                    <textarea name="notes" rows="3" class="form-control" placeholder="Delivery expectations, supplier commitments, or internal instructions">{{ old('notes', $order->notes ?? '') }}</textarea>
                                    @error('notes') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Items table --}}
                    <div class="po-panel po-items-panel">
                        <div class="po-panel-head">
                            <div>
                                <h5 class="mb-1">Order Items</h5>
                                <div class="text-muted small">Select a product to open the next line. Lines stay outstanding until received through a Goods Received Note.</div>
                            </div>
                        </div>
                        <table class="table align-middle po-items-table mb-0" id="po-items-table" role="table" aria-label="Order items">
                            <thead class="table-light" role="rowgroup">
                                <tr role="row">
                                    <th scope="col" role="columnheader" class="product-cell ps-3">Product</th>
                                    <th scope="col" role="columnheader">Description</th>
                                    <th scope="col" role="columnheader" class="text-end">Qty</th>
                                    <th scope="col" role="columnheader" class="text-end">Cost Price</th>
                                    <th scope="col" role="columnheader" class="text-end pe-3">Line Total</th>
                                    <th scope="col" role="columnheader" class="text-center"><span class="visually-hidden">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody id="po-items-body" role="rowgroup">
                                @foreach($orderItems as $index => $item)
                                    <tr class="po-item-row" role="row">
                                        <td class="product-cell ps-3" role="cell" data-label="Product">
                                            <select class="form-select product-select" name="items[{{ $index }}][product_id]" aria-label="Product" required>
                                                <option value="">Select product</option>
                                                @foreach(($products ?? collect()) as $product)
                                                    <option value="{{ $product->id }}"
                                                        data-name="{{ $product->name }}"
                                                        data-rate="{{ (float) ($product->purchase_rate ?? $product->purchase_price ?? $product->cost_price ?? 0) }}"
                                                        @selected((string) ($item['product_id'] ?? '') === (string) $product->id)>
                                                        {{ $product->name }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </td>
                                        <td role="cell" data-label="Description">
                                            <input type="text" class="form-control description-input" name="items[{{ $index }}][description]" value="{{ $item['description'] ?? '' }}" aria-label="Description" placeholder="Optional line note">
                                        </td>
                                        <td role="cell" data-label="Quantity">
                                            <input type="number" step="0.01" min="0.01" class="form-control text-end quantity-input" name="items[{{ $index }}][quantity]" value="{{ $item['quantity'] ?? 1 }}" aria-label="Quantity" required>
                                        </td>
                                        <td role="cell" data-label="Cost Price">
                                            <input type="number" step="0.01" min="0" class="form-control text-end rate-input" name="items[{{ $index }}][rate]" value="{{ $item['rate'] ?? 0 }}" aria-label="Cost Price" required>
                                        </td>
                                        <td class="text-end fw-semibold line-total-cell pe-3" role="cell" data-label="Line Total">0.00</td>
                                        <td class="text-center po-item-actions" role="cell">
                                            <button type="button" class="btn btn-sm btn-outline-danger po-remove-row" aria-label="Remove item" title="Remove item"><i class="fe fe-trash-2" aria-hidden="true"></i></button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>

                <aside class="po-summary">
                    <div class="po-panel mb-3">
                        <div class="po-panel-head">
                            <h6 class="mb-1">Order Summary</h6>
                            <div class="text-muted small">Calculated from item rows.</div>
                        </div>
                        <div class="po-panel-body">
                            <div class="po-total-row">
                                <span class="text-muted">Line items</span>
                                <strong><span id="summary-lines">0</span></strong>
                            </div>
                            <div class="po-total-row">
                                <span class="text-muted">Ordered qty</span>
                                <strong><span id="summary-qty">0.00</span></strong>
                            </div>
                            <div class="po-total-row total">
                                <span>Order value</span>
                                <span id="summary-total">0.00</span>
                            </div>
                        </div>
                    </div>

                    <div class="po-panel mb-3">
                        <div class="po-panel-body">
                            <div class="alert alert-info mb-2 py-2 small">
                                Inventory stays unchanged until items are received via the GRN flow.
                            </div>
                            <div class="alert alert-warning mb-0 py-2 small">
                                Partial deliveries leave remaining quantities open on this order for later receipt.
                            </div>
                        </div>
                    </div>

                    <div class="d-grid gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="fe fe-check me-1"></i> {{ isset($order) ? 'Update Purchase Order' : 'Save Purchase Order' }}
                        </button>
                        <a href="{{ route('purchase-orders') }}" class="btn btn-outline-secondary">Cancel</a>
                    </div>
                </aside>

            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="poSupplierModal" tabindex="-1" aria-labelledby="poSupplierModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <form id="poSupplierForm" action="{{ route('suppliers.store') }}" method="POST">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title" id="poSupplierModalTitle">Add supplier</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small">The purchase order and its items will stay open.</p>
                <div id="poSupplierErrors" class="alert alert-danger" role="alert" hidden></div>
                <div class="mb-3"><label for="poSupplierName" class="form-label">Supplier / business name *</label><input id="poSupplierName" name="name" class="form-control" required maxlength="191"></div>
                <div class="mb-3"><label for="poSupplierPhone" class="form-label">Phone</label><input id="poSupplierPhone" name="phone" type="tel" class="form-control" maxlength="191"></div>
                <div class="mb-3"><label for="poSupplierEmail" class="form-label">Email</label><input id="poSupplierEmail" name="email" type="email" class="form-control" maxlength="191"></div>
                <div><label for="poSupplierAddress" class="form-label">Address</label><textarea id="poSupplierAddress" name="address" class="form-control" maxlength="255" rows="2"></textarea></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save supplier &amp; continue order</button>
            </div>
        </form>
    </div></div>
</div>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const supplierForm = document.getElementById('poSupplierForm');
    const supplierModal = document.getElementById('poSupplierModal');
    const supplierSelect = document.getElementById('po-supplier-id');
    const supplierErrors = document.getElementById('poSupplierErrors');

    supplierForm?.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (!supplierForm.reportValidity()) return;
        const submitButton = supplierForm.querySelector('[type="submit"]');
        submitButton.disabled = true;
        supplierErrors.hidden = true;

        try {
            const response = await fetch(supplierForm.action, {
                method: 'POST',
                body: new FormData(supplierForm),
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(Object.values(data.errors || {}).flat().join(' ') || data.message || 'Could not save supplier.');
            }
            if (!data.supplier?.id || !data.supplier?.name) {
                throw new Error('Could not confirm the new supplier. Please try again.');
            }

            supplierSelect.add(new Option(data.supplier.name, data.supplier.id, true, true));
            supplierSelect.dispatchEvent(new Event('change', { bubbles: true }));
            bootstrap.Modal.getOrCreateInstance(supplierModal).hide();
            supplierForm.reset();
        } catch (error) {
            supplierErrors.textContent = error.message || 'Could not save supplier. Your purchase order is still open.';
            supplierErrors.hidden = false;
        } finally {
            submitButton.disabled = false;
        }
    });

    const products = @json($productsData);
    const tbody    = document.getElementById('po-items-body');
    const form     = document.getElementById('po-form');
    let rowIndex   = {{ count($orderItems) }};

    function initializeProductSelect(select) {
        if (!select) { return; }
        if (!window.jQuery || !window.jQuery.fn || !window.jQuery.fn.select2) {
            if (!select.dataset.poSelectionBound) {
                select.addEventListener('change', handleProductSelection);
                select.dataset.poSelectionBound = 'true';
            }
            return;
        }
        const $select = window.jQuery(select);
        if (!$select.hasClass('select2-hidden-accessible')) {
            $select.select2({
                width: '100%',
                placeholder: 'Type product name...',
                allowClear: true,
                minimumResultsForSearch: 0,
                dropdownParent: window.jQuery(document.body)
            });
        }
        if (!select.dataset.poSelectionBound) {
            $select.on('change.poAutoRow select2:select.poAutoRow', handleProductSelection);
            select.dataset.poSelectionBound = 'true';
        }
    }

    function initializeProductSelects(root) {
        (root || tbody).querySelectorAll('.product-select').forEach(initializeProductSelect);
    }

    function escapeHtml(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (character) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'}[character];
        });
    }

    function productOptions(selectedId) {
        selectedId = selectedId || '';
        let html = '<option value="">Search product by name...</option>';
        products.forEach(function (p) {
            const sel = String(p.id) === String(selectedId) ? ' selected' : '';
            const name = escapeHtml(p.name);
            const rate = Number(p.rate || 0);
            html += '<option value="' + escapeHtml(p.id) + '" data-name="' + name + '" data-rate="' + escapeHtml(rate) + '"' + sel + '>' + name + ' — ₦' + rate.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) + '</option>';
        });
        return html;
    }

    function buildRow(index) {
        return '<tr class="po-item-row" role="row">'
            + '<td class="product-cell ps-3" role="cell" data-label="Product"><select class="form-select product-select" name="items[' + index + '][product_id]" aria-label="Product" required>' + productOptions() + '</select></td>'
            + '<td role="cell" data-label="Description"><input type="text" class="form-control description-input" name="items[' + index + '][description]" aria-label="Description" placeholder="Optional line note"></td>'
            + '<td role="cell" data-label="Quantity"><input type="number" step="0.01" min="0.01" class="form-control text-end quantity-input" name="items[' + index + '][quantity]" value="1" aria-label="Quantity" required></td>'
            + '<td role="cell" data-label="Cost Price"><input type="number" step="0.01" min="0" class="form-control text-end rate-input" name="items[' + index + '][rate]" value="0" aria-label="Cost Price" required></td>'
            + '<td class="text-end fw-semibold line-total-cell pe-3" role="cell" data-label="Line Total">0.00</td>'
            + '<td class="text-center po-item-actions" role="cell"><button type="button" class="btn btn-sm btn-outline-danger po-remove-row" aria-label="Remove item" title="Remove item"><i class="fe fe-trash-2" aria-hidden="true"></i></button></td>'
            + '</tr>';
    }

    function isBlankRow(row) {
        const select = row.querySelector('.product-select');
        return !select || !select.value;
    }

    function appendBlankRow() {
        tbody.insertAdjacentHTML('beforeend', buildRow(rowIndex++));
        const row = tbody.lastElementChild;
        initializeProductSelect(row.querySelector('.product-select'));
        setRowRequiredState(row);
        return row;
    }

    function setRowRequiredState(row) {
        const selected = !isBlankRow(row);
        const product = row.querySelector('.product-select');
        const quantity = row.querySelector('.quantity-input');
        const rate = row.querySelector('.rate-input');
        if (product) { product.required = selected; }
        if (quantity) { quantity.required = selected; }
        if (rate) { rate.required = selected; }
    }

    function handleProductSelection(event) {
        const select = event.target;
        const row = select.closest('.po-item-row');
        if (!row) { return; }
        setRowRequiredState(row);
        if (!isBlankRow(row)) {
            applyProductDefaults(row, true);
            if (row === tbody.lastElementChild) { appendBlankRow(); }
        }
        recalculate();
    }

    function applyProductDefaults(row, forceRate) {
        var sel  = row.querySelector('.product-select');
        var opt  = sel ? sel.options[sel.selectedIndex] : null;
        var product = sel ? products.find(function (item) { return String(item.id) === String(sel.value); }) : null;
        var desc = row.querySelector('.description-input');
        var rate = row.querySelector('.rate-input');

        if (opt && opt.dataset.name && desc && !desc.value.trim()) {
            desc.value = opt.dataset.name;
        }
        if (opt && rate && (forceRate || !rate.value || parseFloat(rate.value) === 0)) {
            const cost = product ? Number(product.rate || 0) : Number(opt.dataset.rate || 0);
            rate.value = cost.toFixed(2);
        }
    }

    function recalculate() {
        var lineCount = 0, totalQty = 0, grandTotal = 0;
        tbody.querySelectorAll('.po-item-row').forEach(function (row) {
            var qty  = parseFloat(row.querySelector('.quantity-input') ? row.querySelector('.quantity-input').value : 0) || 0;
            var rate = parseFloat(row.querySelector('.rate-input') ? row.querySelector('.rate-input').value : 0) || 0;
            var line = qty * rate;
            row.querySelector('.line-total-cell').textContent = window.formatCompactAmount(line);
            if (row.querySelector('.product-select') && row.querySelector('.product-select').value) { lineCount++; }
            totalQty   += qty;
            grandTotal += line;
        });
        document.getElementById('summary-lines').textContent = String(lineCount);
        document.getElementById('summary-qty').textContent   = totalQty.toFixed(2);
        document.getElementById('summary-total').textContent = window.formatCompactAmount(grandTotal);
    }

    tbody.addEventListener('click', function (e) {
        const removeButton = e.target.closest('.po-remove-row');
        if (!removeButton || !tbody.contains(removeButton)) { return; }
        const row = removeButton.closest('.po-item-row');
        if (!row) { return; }

        const select = row.querySelector('.product-select');
        if (select && window.jQuery && window.jQuery.fn && window.jQuery.fn.select2 && window.jQuery(select).hasClass('select2-hidden-accessible')) {
            window.jQuery(select).select2('destroy');
        }
        row.remove();
        // Keep one editable row so a user can continue when they remove the last item.
        if (!tbody.lastElementChild || !isBlankRow(tbody.lastElementChild)) { appendBlankRow(); }
        recalculate();
    });

    tbody.addEventListener('input', recalculate);

    tbody.querySelectorAll('.po-item-row').forEach(function (row) {
        applyProductDefaults(row, false);
        setRowRequiredState(row);
    });
    initializeProductSelects(tbody);
    if (!tbody.querySelector('.po-item-row') || !isBlankRow(tbody.lastElementChild)) { appendBlankRow(); }

    form.addEventListener('submit', function (event) {
        const rows = Array.from(tbody.querySelectorAll('.po-item-row'));
        const selectedRows = rows.filter(function (row) { return !isBlankRow(row); });
        if (selectedRows.length === 0) {
            event.preventDefault();
            const firstRow = rows[0] || appendBlankRow();
            const product = firstRow.querySelector('.product-select');
            if (product) {
                product.required = true;
                window.jQuery && window.jQuery.fn && window.jQuery.fn.select2
                    ? window.jQuery(product).select2('open')
                    : product.focus();
            }
            return;
        }

        rows.filter(isBlankRow).forEach(function (row) {
            const select = row.querySelector('.product-select');
            if (select && window.jQuery && window.jQuery.fn && window.jQuery.fn.select2 && window.jQuery(select).hasClass('select2-hidden-accessible')) {
                window.jQuery(select).select2('destroy');
            }
            row.remove();
        });
        tbody.querySelectorAll('.po-item-row').forEach(function (row, index) {
            row.querySelector('.product-select').name = 'items[' + index + '][product_id]';
            row.querySelector('.description-input').name = 'items[' + index + '][description]';
            row.querySelector('.quantity-input').name = 'items[' + index + '][quantity]';
            row.querySelector('.rate-input').name = 'items[' + index + '][rate]';
        });
    });
    recalculate();
});
</script>
@endpush
@endsection
