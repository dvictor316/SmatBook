@extends('layout.mainlayout')

@section('title', 'New Goods Received Note')

@section('content')
@php
    $canEditSellingPrice = \App\Support\ReceivingSellingPrice::canEdit(auth()->user());
    $grnItems = is_array(old('items')) && old('items') ? array_values(old('items')) : [[]];
@endphp
<div class="page-wrapper">
<div class="content container-fluid">
    <div class="page-header">
        <div class="row align-items-center">
            <div class="col">
                <h3 class="page-title">New Goods Received Note (GRN)</h3>
                <ul class="breadcrumb">
                    <li class="breadcrumb-item"><a href="{{ route('home') }}">Dashboard</a></li>
                    <li class="breadcrumb-item"><a href="{{ route('grn.index') }}">GRNs</a></li>
                    <li class="breadcrumb-item active">New</li>
                </ul>
            </div>
        </div>
    </div>

    <div class="row justify-content-center">
        <div class="col-lg-11">
            <div class="card">
                <div class="card-body">
                    @if($errors->any())
                        <div class="alert alert-danger">
                            <ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
                        </div>
                    @endif

                    <form action="{{ route('grn.store') }}" method="POST">
                        @csrf
                        {{-- Header --}}
                        <div class="row g-3 mb-4">
                            <div class="col-md-4">
                                <label class="form-label fw-semibold">Supplier <span class="text-danger">*</span></label>
                                <select name="supplier_id" class="form-select @error('supplier_id') is-invalid @enderror" required>
                                    <option value="">-- Select Supplier --</option>
                                    @foreach($suppliers as $s)
                                        <option value="{{ $s->id }}" @selected(old('supplier_id') == $s->id)>{{ $s->name }}</option>
                                    @endforeach
                                </select>
                                @error('supplier_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold">Purchase Order # (optional)</label>
                                <select name="purchase_order_id" class="form-select @error('purchase_order_id') is-invalid @enderror">
                                    <option value="">-- Select Purchase Order --</option>
                                    @foreach($purchaseOrders as $purchaseOrder)
                                        <option value="{{ $purchaseOrder->id }}" @selected(old('purchase_order_id', request('purchase_order_id')) == $purchaseOrder->id)>
                                            {{ $purchaseOrder->purchase_no ?? ('PO #' . $purchaseOrder->id) }} - {{ $purchaseOrder->supplier->name ?? 'No Supplier' }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('purchase_order_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold">Received Date <span class="text-danger">*</span></label>
                                <input type="date" name="received_date" class="form-control @error('received_date') is-invalid @enderror"
                                       value="{{ old('received_date', now()->toDateString()) }}" required>
                                @error('received_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-12">
                                <label class="form-label fw-semibold">Notes</label>
                                <textarea name="notes" class="form-control" rows="2">{{ old('notes') }}</textarea>
                            </div>
                        </div>

                        {{-- Items --}}
                        <h6 class="fw-bold mb-2">Received Items <span class="text-danger">*</span></h6>
                        <div class="table-responsive">
                            <table class="table table-bordered" id="itemsTable">
                                <thead class="table-light">
                                    <tr>
                                        <th>Product <span class="text-danger">*</span></th>
                                        <th>Product Name</th>
                                        <th>Outstanding Qty</th>
                                        <th>Received Qty <span class="text-danger">*</span></th>
                                        <th>Unit Cost</th>
                                        @if($canEditSellingPrice)
                                            <th>Selling Price <small class="d-block text-muted fw-normal">Per stock unit</small></th>
                                        @endif
                                        <th>Lot #</th>
                                        <th>Serial #</th>
                                        <th>Expiry Date</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody id="itemsBody">
                                    @foreach($grnItems as $i => $item)
                                    <tr class="item-row">
                                        <td>
                                            <input type="hidden" name="items[{{ $i }}][purchase_item_id]" value="{{ $item['purchase_item_id'] ?? '' }}">
                                            <select name="items[{{ $i }}][product_id]" class="form-select form-select-sm product-select" required>
                                                <option value="">-- Select --</option>
                                                @foreach($products as $p)
                                                    <option value="{{ $p->id }}" data-name="{{ $p->name }}"
                                                        @if($canEditSellingPrice) data-price="{{ $p->retail_price ?? $p->price }}" data-stock-unit="{{ $p->stockUnitSymbol() }}" @endif
                                                        @selected(($item['product_id'] ?? '') == $p->id)>{{ $p->name }}</option>
                                                @endforeach
                                            </select>
                                        </td>
                                        <td><input type="text" name="items[{{ $i }}][product_name]" class="form-control form-control-sm product-name" value="{{ $item['product_name'] ?? '' }}" placeholder="Or type name"></td>
                                        <td><input type="number" name="items[{{ $i }}][ordered_quantity]" class="form-control form-control-sm" value="{{ $item['ordered_quantity'] ?? '' }}" step="0.01" min="0"></td>
                                        <td><input type="number" name="items[{{ $i }}][received_quantity]" class="form-control form-control-sm" value="{{ $item['received_quantity'] ?? '' }}" step="0.01" min="0.01" required></td>
                                        <td><input type="number" name="items[{{ $i }}][unit_cost]" class="form-control form-control-sm" value="{{ $item['unit_cost'] ?? '' }}" step="0.01" min="0"></td>
                                        @if($canEditSellingPrice)
                                            <td style="min-width: 9rem">
                                                <input type="number" name="items[{{ $i }}][sales_price]" class="form-control form-control-sm sales-price-input" value="{{ $item['sales_price'] ?? '' }}" aria-label="Selling price per stock unit" placeholder="Unchanged" step="0.01" min="0" max="999999999999.99">
                                                <small class="sales-price-unit text-muted"></small>
                                            </td>
                                        @endif
                                        <td><input type="text" name="items[{{ $i }}][lot_number]" class="form-control form-control-sm" value="{{ $item['lot_number'] ?? '' }}"></td>
                                        <td><input type="text" name="items[{{ $i }}][serial_number]" class="form-control form-control-sm" value="{{ $item['serial_number'] ?? '' }}"></td>
                                        <td><input type="date" name="items[{{ $i }}][expiry_date]" class="form-control form-control-sm" value="{{ $item['expiry_date'] ?? '' }}"></td>
                                        <td class="text-center"><button type="button" class="btn btn-sm btn-outline-danger remove-row">&times;</button></td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <button type="button" id="addRow" class="btn btn-sm btn-outline-secondary mb-4">
                            <i class="fe fe-plus me-1"></i> Add Item
                        </button>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">Save GRN</button>
                            <a href="{{ route('grn.index') }}" class="btn btn-outline-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
</div>

@php
    $purchaseOrderPayload = $purchaseOrders->mapWithKeys(function ($purchaseOrder) {
        return [
            $purchaseOrder->id => [
                'supplier_id' => $purchaseOrder->supplier_id,
                'items' => $purchaseOrder->items->map(function ($item) {
                    $ordered = (float) ($item->qty ?? 0);
                    $received = (float) ($item->received_qty ?? 0);

                    return [
                        'purchase_item_id' => $item->id,
                        'product_id' => $item->product_id,
                        'product_name' => optional($item->product)->name ?? '',
                        'ordered_quantity' => $ordered,
                        'received_so_far' => $received,
                        'outstanding_quantity' => max(0, $ordered - $received),
                        'unit_cost' => (float) ($item->unit_price ?? 0),
                        'description' => $item->description ?? '',
                    ];
                })->values()->all(),
            ],
        ];
    });
@endphp

@push('scripts')
<script>
(function () {
    const purchaseOrders = @json($purchaseOrderPayload);
    let rowIndex = {{ count($grnItems) }};
    const hasOldItems = {{ old('items') ? 'true' : 'false' }};
    const purchaseOrderSelect = document.querySelector('select[name="purchase_order_id"]');
    const supplierSelect = document.querySelector('select[name="supplier_id"]');
    const itemsBody = document.getElementById('itemsBody');
    const productOptions = itemsBody.querySelector('.product-select').innerHTML;

    function updateSellingPriceHint(row) {
        const hint = row.querySelector('.sales-price-unit');
        const selected = row.querySelector('.product-select').selectedOptions[0];
        if (hint) {
            hint.textContent = selected?.value ? `Current: ${Number(selected.dataset.price || 0).toFixed(2)} per ${selected.dataset.stockUnit}` : '';
        }
    }

    function appendRow(item = {}) {
        const idx = rowIndex++;
        itemsBody.insertAdjacentHTML('beforeend', `<tr class="item-row">
            <td><input type="hidden" name="items[${idx}][purchase_item_id]" value="${item.purchase_item_id || ''}"><select name="items[${idx}][product_id]" class="form-select form-select-sm product-select" required>${productOptions}</select></td>
            <td><input type="text" name="items[${idx}][product_name]" class="form-control form-control-sm product-name" placeholder="Or type name"></td>
            <td><input type="number" name="items[${idx}][ordered_quantity]" class="form-control form-control-sm ordered-qty" value="${item.outstanding_quantity || item.ordered_quantity || ''}" step="0.01" min="0"></td>
            <td><input type="number" name="items[${idx}][received_quantity]" class="form-control form-control-sm received-qty" value="${item.received_quantity || ''}" step="0.01" min="0.01" max="${item.outstanding_quantity || ''}" required></td>
            <td><input type="number" name="items[${idx}][unit_cost]" class="form-control form-control-sm" value="${item.unit_cost || ''}" step="0.01" min="0"></td>
            @if($canEditSellingPrice)
                <td style="min-width: 9rem">
                    <input type="number" name="items[${idx}][sales_price]" class="form-control form-control-sm sales-price-input" aria-label="Selling price per stock unit" placeholder="Unchanged" step="0.01" min="0" max="999999999999.99">
                    <small class="sales-price-unit text-muted"></small>
                </td>
            @endif
            <td><input type="text" name="items[${idx}][lot_number]" class="form-control form-control-sm" value="${item.lot_number || ''}"></td>
            <td><input type="text" name="items[${idx}][serial_number]" class="form-control form-control-sm" value="${item.serial_number || ''}"></td>
            <td><input type="date" name="items[${idx}][expiry_date]" class="form-control form-control-sm" value="${item.expiry_date || ''}"></td>
            <td class="text-center"><button type="button" class="btn btn-sm btn-outline-danger remove-row">&times;</button></td>
        </tr>`);
        const row = itemsBody.lastElementChild;
        row.querySelector('.product-select').value = String(item.product_id || '');
        row.querySelector('.product-name').value = item.product_name || '';
        updateSellingPriceHint(row);
    }

    function populateFromPurchaseOrder(purchaseOrderId) {
        const purchaseOrder = purchaseOrders[String(purchaseOrderId)];
        if (!purchaseOrder) {
            if (!hasOldItems) {
                itemsBody.replaceChildren();
                appendRow();
            }
            return;
        }

        if (supplierSelect && purchaseOrder.supplier_id) {
            supplierSelect.value = String(purchaseOrder.supplier_id);
        }

        const outstandingItems = (purchaseOrder.items || []).filter((item) => Number(item.outstanding_quantity || 0) > 0);
        itemsBody.replaceChildren();
        (outstandingItems.length ? outstandingItems : [{}]).forEach(appendRow);
    }

    document.getElementById('addRow').addEventListener('click', function () {
        appendRow();
    });

    document.getElementById('itemsBody').addEventListener('click', function (e) {
        if (e.target.classList.contains('remove-row')) {
            const rows = document.querySelectorAll('.item-row');
            if (rows.length > 1) e.target.closest('tr').remove();
        }
    });

    // Auto-fill product name when product is selected
    document.getElementById('itemsBody').addEventListener('change', function (e) {
        if (e.target.classList.contains('product-select')) {
            const row = e.target.closest('tr');
            const nameInput = row.querySelector('.product-name');
            const selected = e.target.options[e.target.selectedIndex];
            if (selected && selected.dataset.name && !nameInput.value) {
                nameInput.value = selected.dataset.name;
            }
            const priceInput = row.querySelector('.sales-price-input');
            if (priceInput) {
                priceInput.value = '';
            }
            updateSellingPriceHint(row);
        }
    });

    itemsBody.querySelectorAll('.item-row').forEach(updateSellingPriceHint);

    if (purchaseOrderSelect) {
        purchaseOrderSelect.addEventListener('change', function () {
            populateFromPurchaseOrder(this.value);
        });

        if (purchaseOrderSelect.value && !hasOldItems) {
            populateFromPurchaseOrder(purchaseOrderSelect.value);
        }
    }
})();
</script>
@endpush
@endsection
