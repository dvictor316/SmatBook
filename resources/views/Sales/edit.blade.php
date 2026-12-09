@extends('layout.mainlayout')

@php
    $saleCanSelectRetail = \App\Support\SalesPriceLevelAccess::canSelect(auth()->user(), 'retail');
    $saleCanSelectWholesale = \App\Support\SalesPriceLevelAccess::canSelect(auth()->user(), 'wholesale');
    $saleCanSelectSpecial = \App\Support\SalesPriceLevelAccess::canSelect(auth()->user(), 'special');
    $saleDefaultPriceLevel = collect(['retail', 'wholesale', 'special'])
        ->first(fn ($level) => \App\Support\SalesPriceLevelAccess::canSelect(auth()->user(), $level)) ?? 'retail';
@endphp

@section('content')
<style>
    .pos-content-area {
        padding: 24px;
        background: #f6f8fc;
        min-height: 100vh;
    }
    @media (max-width: 991.98px) {
        .pos-content-area { padding: 16px; }
    }
    .edit-card { border: 1px solid #e3eaf4; border-radius: 20px; box-shadow: 0 10px 30px rgba(15, 23, 42, 0.05); background: #fff; }
    .section-title { color: #0f172a; font-weight: 700; border-bottom: 1px solid #dfe8f7; padding-bottom: 10px; margin-bottom: 25px; }
    .table-thead-blue th { background-color: #f5f8ff !important; color: #5b6b87 !important; text-transform: uppercase; font-size: 11px; letter-spacing: .04em; }
    .pos-content-area .rate { min-width: 200px; width: 100%; font-variant-numeric: tabular-nums; }
    .grand-total-box { background: #f8fafc; border: 1px solid #dbe4f0; padding: 20px; border-radius: 16px; }
    .form-control-sm, .form-select-sm { border: 1px solid #ced4da; }
</style>

<div class="pos-content-area">
    <div class="container-fluid">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h3 class="fw-bold mb-0" style="color: #0f172a;">Edit Sale Transaction</h3>
                <p class="text-muted small">Invoice: <span class="fw-bold text-dark">#{{ $sale->invoice_no }}</span></p>
            </div>
            <a href="{{ route('sales.index') }}" class="btn btn-outline-secondary btn-sm"><i class="fas fa-arrow-left me-1"></i> Back</a>
        </div>

        <div class="card edit-card">
            <div class="card-body p-4">
                @if($errors->any())
                    <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
                @endif
                <form id="edit-sale-form" method="POST" action="{{ route('sales.update', $sale->id) }}">
                    @csrf 
                    @method('PUT')

                    <h5 class="section-title"><i class="fas fa-file-invoice me-2"></i>General Details</h5>
                    <div class="row g-3 mb-5">
                        <div class="col-md-4">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <label class="form-label fw-bold small mb-0">Customer</label>
                                    <a href="{{ url('/customers/create') }}" class="small fw-semibold" target="_blank" rel="noopener">
                                        <i class="fas fa-plus-circle me-1"></i>Add Customer
                                    </a>
                                </div>
                            <select class="form-select" name="customer_id" required>
                                <option value="">Select customer</option>
                                @foreach($customers as $customer)
                                    <option value="{{ $customer->id }}" {{ $sale->customer_id == $customer->id ? 'selected' : '' }}>{{ $customer->customer_name ?? $customer->name }}</option>
                                @endforeach
                            </select>
                            <small class="text-muted">If the customer is missing, add one first, then return and save this sale.</small>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold small">Sale Date</label>
                            <input type="date" class="form-control" name="sale_date" value="{{ $sale->created_at->format('Y-m-d') }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-bold small">Reference No</label>
                            <input type="text" class="form-control" name="reference_no" value="{{ $sale->reference_no ?: ('REF-' . now()->format('ymd') . '-' . strtoupper(\Illuminate\Support\Str::random(4))) }}">
                        </div>
                    </div>

                    <h5 class="section-title"><i class="fas fa-shopping-cart me-2"></i>Items List</h5>
                    <div class="table-responsive mb-3">
                        <table class="table table-hover align-middle">
                            <thead class="table-thead-blue">
                                <tr>
                                    <th style="width: 35%;">Product</th>
                                    <th style="width: 18%;">Price Level</th>
                                    <th style="width: 15%;">Qty</th>
                                    <th style="min-width: 224px; width: 224px;">Rate (₦)</th>
                                    <th style="width: 15%;">Disc (%)</th>
                                    <th class="text-end" style="width: 15%;">Total</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody id="table-body">
                                @foreach($sale->items as $index => $item)
                                <tr class="item-row">
                                    <td>
                                        <select name="items[{{ $index }}][product_id]" class="form-select form-select-sm product-select" required>
                                            @foreach($products as $product)
                                                <option
                                                    value="{{ $product->id }}"
                                                    data-price="{{ $product->retail_price ?? $product->price ?? 0 }}"
                                                    data-retail="{{ $product->retail_price ?? $product->price ?? 0 }}"
                                                    data-wholesale="{{ $product->wholesale_price ?? 0 }}"
                                                    data-special="{{ $product->special_price ?? 0 }}"
                                                    data-name="{{ $product->name }}"
                                                    data-unit-type="{{ $product->unit_type ?? 'unit' }}"
                                                    {{ $item->product_id == $product->id ? 'selected' : '' }}>
                                                    {{ $product->name }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td>
                                        @php
                                            $matchedProduct = $products->firstWhere('id', $item->product_id);
                                            $selectedPriceLevel = in_array($item->price_level ?? '', ['retail', 'wholesale', 'special'], true)
                                                ? $item->price_level
                                                : 'retail';
                                            if ($matchedProduct) {
                                                if (empty($item->price_level) && !is_null($matchedProduct->special_price) && (float) $item->unit_price == (float) $matchedProduct->special_price) {
                                                    $selectedPriceLevel = 'special';
                                                } elseif (empty($item->price_level) && !is_null($matchedProduct->wholesale_price) && (float) $item->unit_price == (float) $matchedProduct->wholesale_price) {
                                                    $selectedPriceLevel = 'wholesale';
                                                }
                                            }
                                        @endphp
                                        <select name="items[{{ $index }}][price_level]" class="form-select form-select-sm price-level-select">
                                            <option value="retail" {{ $selectedPriceLevel === 'retail' ? 'selected' : '' }} @disabled(!$saleCanSelectRetail && $selectedPriceLevel !== 'retail')>Retail</option>
                                            <option value="wholesale" {{ $selectedPriceLevel === 'wholesale' ? 'selected' : '' }} @disabled(!$saleCanSelectWholesale && $selectedPriceLevel !== 'wholesale')>Wholesale</option>
                                            <option value="special" {{ $selectedPriceLevel === 'special' ? 'selected' : '' }} @disabled(!$saleCanSelectSpecial && $selectedPriceLevel !== 'special')>Special</option>
                                        </select>
                                        <input type="hidden" name="items[{{ $index }}][unit_type]" class="unit-type-input" value="{{ $item->unit_type ?? $matchedProduct?->unit_type ?? 'unit' }}">
                                    </td>
                                    <td><input type="number" name="items[{{ $index }}][quantity]" class="form-control form-control-sm qty" value="{{ $item->qty }}" min="1"></td>
                                    <td><input type="number" name="items[{{ $index }}][rate]" class="form-control form-control-sm rate" value="{{ $item->unit_price }}"></td>
                                    <td><input type="number" name="items[{{ $index }}][discount]" class="form-control form-control-sm discount" value="{{ $item->discount }}"></td>
                                    <td class="text-end fw-bold text-dark row-total">₦{{ \App\Support\CompactNumber::format($item->total_price, 2) }}</td>
                                    <td class="text-center"><button type="button" class="btn btn-sm text-danger remove-row"><i class="fas fa-trash-alt"></i></button></td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <button type="button" id="add-row" class="btn btn-sm btn-primary mb-5 shadow-sm"><i class="fas fa-plus me-1"></i> Add Item</button>

                    <div class="row justify-content-end">
                        <div class="col-md-4">
                            <div class="grand-total-box">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="fw-bold text-muted">Grand Total:</span>
                                <h3 class="fw-bold text-dark mb-0" id="grand-total">₦{{ \App\Support\CompactNumber::format($sale->total, 2) }}</h3>
                                </div>
                                <input type="hidden" name="final_total" id="final_total_input" value="{{ $sale->total }}">
                            </div>
                        </div>
                    </div>

                    <div class="d-flex justify-content-end gap-2 mt-4 border-top pt-4">
                        <a href="{{ route('sales.index') }}" class="btn btn-light border px-4">Cancel</a>
                        <button type="submit" class="btn btn-primary px-5 shadow">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script>
const salePriceLevelAccess = {
    retail: @json($saleCanSelectRetail),
    wholesale: @json($saleCanSelectWholesale),
    special: @json($saleCanSelectSpecial),
    default: @json($saleDefaultPriceLevel),
};
$(document).ready(function() {
    let rowCount = {{ $sale->items->count() }};

    $('#add-row').click(function() {
        let row = `<tr class="item-row">
            <td>
                <select name="items[${rowCount}][product_id]" class="form-select form-select-sm product-select" required>
                    <option value="">Select Item</option>
                    @foreach($products as $p)
                        <option
                            value="{{$p->id}}"
                            data-price="{{ $p->retail_price ?? $p->price ?? 0 }}"
                            data-retail="{{ $p->retail_price ?? $p->price ?? 0 }}"
                            data-wholesale="{{ $p->wholesale_price ?? 0 }}"
                            data-special="{{ $p->special_price ?? 0 }}"
                            data-name="{{$p->name}}"
                            data-unit-type="{{ $p->unit_type ?? 'unit' }}">
                            {{$p->name}}
                        </option>
                    @endforeach
                </select>
            </td>
            <td>
                <select name="items[${rowCount}][price_level]" class="form-select form-select-sm price-level-select">
                    <option value="retail" ${salePriceLevelAccess.retail ? '' : 'disabled'} ${salePriceLevelAccess.default === 'retail' ? 'selected' : ''}>Retail</option>
                    <option value="wholesale" ${salePriceLevelAccess.wholesale ? '' : 'disabled'} ${salePriceLevelAccess.default === 'wholesale' ? 'selected' : ''}>Wholesale</option>
                    <option value="special" ${salePriceLevelAccess.special ? '' : 'disabled'} ${salePriceLevelAccess.default === 'special' ? 'selected' : ''}>Special</option>
                </select>
                <input type="hidden" name="items[${rowCount}][unit_type]" class="unit-type-input" value="unit">
            </td>
            <td><input type="number" name="items[${rowCount}][quantity]" class="form-control form-control-sm qty" value="1" min="1"></td>
            <td><input type="number" name="items[${rowCount}][rate]" class="form-control form-control-sm rate" value="0"></td>
            <td><input type="number" name="items[${rowCount}][discount]" class="form-control form-control-sm discount" value="0"></td>
            <td class="text-end fw-bold text-dark row-total">₦0.00</td>
            <td class="text-center"><button type="button" class="btn btn-sm text-danger remove-row"><i class="fas fa-trash-alt"></i></button></td>
        </tr>`;
        $('#table-body').append(row); 
        rowCount++;
    });

    $(document).on('click', '.remove-row', function() { 
        $(this).closest('tr').remove(); 
        calculateGrandTotal(); 
    });

    function resolveSelectedRate(row) {
        const productOption = row.find('.product-select option:selected');
        const level = row.find('.price-level-select').val() || 'retail';
        const retail = parseFloat(productOption.data('retail')) || parseFloat(productOption.data('price')) || 0;
        const wholesale = parseFloat(productOption.data('wholesale')) || 0;
        const special = parseFloat(productOption.data('special')) || 0;

        if (level === 'wholesale' && wholesale > 0) return wholesale;
        if (level === 'special' && special > 0) return special;
        return retail;
    }

    $(document).on('change', '.product-select, .price-level-select', function() { 
        const row = $(this).closest('tr');
        let price = resolveSelectedRate(row);
        row.find('.rate').val(price);
        calculateRowTotal(row); 
    });

    $(document).on('change', '.product-select', function() {
        const selectedUnit = $(this).find('option:selected').attr('data-unit-type') || 'unit';
        $(this).closest('tr').find('.unit-type-input').val(selectedUnit);
    });

    $(document).on('input', '.qty, .rate, .discount', function() { 
        calculateRowTotal($(this).closest('tr')); 
    });

    function calculateRowTotal(row) {
        let q = parseFloat(row.find('.qty').val()) || 0;
        let r = parseFloat(row.find('.rate').val()) || 0;
        let d = parseFloat(row.find('.discount').val()) || 0;

        let subtotal = q * r;
        let total = subtotal - (subtotal * (d / 100));

        row.find('.row-total').text('₦' + window.formatCompactAmount(total));
        calculateGrandTotal();
    }

    function calculateGrandTotal() {
        let gt = 0; 
        $('.row-total').each(function() { 
            let val = $(this).text().replace('₦', '').replace(/,/g, '');
            gt += parseFloat(val) || 0; 
        });
        $('#grand-total').text('₦' + window.formatCompactAmount(gt));
        $('#final_total_input').val(gt);
    }
});
</script>
@endsection
