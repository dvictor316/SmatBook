<?php $page = 'inventory-history'; ?>
@extends('layout.mainlayout')
@section('content')
    @php
        $currencyCode = $geoCurrency ?? \App\Support\GeoCurrency::currentCurrency();
        $currencyLocale = $geoCurrencyLocale ?? \App\Support\GeoCurrency::currentLocale();
        $stockUnitLabel = $stockUnitLabel ?? ($product->base_unit_name ?? $product->unit_type ?? 'pcs');
        $currentStock = (float) ($currentStock ?? 0);
        $totalIn = (float) ($totalIn ?? 0);
        $totalOut = (float) ($totalOut ?? 0);
        $totalDamaged = (float) ($totalDamaged ?? 0);
    @endphp
    <div class="page-wrapper">
        <div class="content container-fluid">

            @if(session('success'))<div class="alert alert-success alert-dismissible fade show no-print" role="alert">{{ session('success') }}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>@endif
            @if(session('error'))<div class="alert alert-danger alert-dismissible fade show no-print" role="alert">{{ session('error') }}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>@endif
            @if($errors->any())<div class="alert alert-danger no-print" role="alert">{{ $errors->first() }}</div>@endif

            <div class="page-header mb-4 no-print">
                <div class="row g-3 align-items-start">
                    <div class="col-lg-8">
                        <h4 class="fw-bold mb-1" style="color: #4e5d78;">Inventory History</h4>
                        <p class="text-muted mb-0" style="font-size: 12px;">Detailed log of stock movements</p>
                        <div class="mt-2">
                            <span class="badge bg-light border text-primary px-3 py-2 me-2">
                                <i class="fas fa-code-branch me-2"></i>
                                Active Branch: {{ $activeBranch['name'] ?? 'Workspace Default' }}
                            </span>
                            <span class="badge bg-light border text-dark px-3 py-2">
                                <i class="fas fa-boxes me-2"></i>
                                {{ $product->name ?? 'Product' }} ({{ $product->sku ?? 'No SKU' }})
                            </span>
                        </div>
                    </div>
                    <div class="col-lg-4">
                        <div class="d-flex justify-content-lg-end justify-content-start">
                            <div class="btn-group shadow-sm bg-white inventory-export-group">
                                <button onclick="window.print()" class="btn btn-white border btn-sm px-3">
                                    <i class="feather-printer me-1"></i> Print
                                </button>
                                <button id="export_pdf_btn" class="btn btn-white border text-danger btn-sm px-3">
                                    <i class="feather-file-text me-1"></i> PDF
                                </button>
                                <button id="export_excel_btn" class="btn btn-white border text-success btn-sm px-3">
                                    <i class="feather-file me-1"></i> Excel
                                </button>
                                <a href="{{ route('reports.stock-movements', ['product_id' => $product->id]) }}" class="btn btn-white border text-primary btn-sm px-3">
                                    <i class="feather-activity me-1"></i> Movement Report
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-xl-3 col-md-6">
                    <div class="card border shadow-sm h-100">
                        <div class="card-body py-3 px-4 d-flex align-items-center justify-content-between">
                            <div>
                                <p class="mb-1 text-muted small text-uppercase">Current Stock</p>
                                <h5 class="mb-0">{{ \App\Support\CompactNumber::format($currentStock, 2) }} {{ $stockUnitLabel }}</h5>
                            </div>
                            <span class="badge bg-primary px-3 py-2">Live</span>
                        </div>
                    </div>
                </div>
                <div class="col-xl-3 col-md-6">
                    <div class="card border shadow-sm h-100">
                        <div class="card-body py-3 px-4 d-flex align-items-center justify-content-between">
                            <div>
                                <p class="mb-1 text-muted small text-uppercase">Total Received</p>
                                <h5 class="mb-0">{{ \App\Support\CompactNumber::format($totalIn, 2) }} {{ $stockUnitLabel }}</h5>
                            </div>
                            <span class="badge bg-success px-3 py-2">In</span>
                        </div>
                    </div>
                </div>
                <div class="col-xl-3 col-md-6">
                    <div class="card border shadow-sm h-100">
                        <div class="card-body py-3 px-4 d-flex align-items-center justify-content-between">
                            <div>
                                <p class="mb-1 text-muted small text-uppercase">Total Issued</p>
                                <h5 class="mb-0">{{ \App\Support\CompactNumber::format($totalOut, 2) }} {{ $stockUnitLabel }}</h5>
                            </div>
                            <span class="badge bg-danger px-3 py-2">Out</span>
                        </div>
                    </div>
                </div>
                <div class="col-xl-3 col-md-6">
                    <div class="card border shadow-sm h-100">
                        <div class="card-body py-3 px-4 d-flex align-items-center justify-content-between">
                            <div>
                                <p class="mb-1 text-muted small text-uppercase">Damaged Stock</p>
                                <h5 class="mb-0">{{ \App\Support\CompactNumber::format($totalDamaged, 2) }} {{ $stockUnitLabel }}</h5>
                            </div>
                            <span class="badge bg-warning px-3 py-2">Damage</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="row align-items-center g-3">
                        <div class="col-lg-7">
                            @if($historyReconciles)
                                <h6 class="fw-bold mb-1">Inferred opening balance for this timeline</h6>
                                <div class="fs-5 fw-semibold">{{ \App\Support\CompactNumber::format($openingBalance, 2) }} {{ $stockUnitLabel }}</div>
                                <p class="small text-muted mb-0">Calculated from current stock and the movements shown; it may differ from the original opening entry.</p>
                            @else
                                <h6 class="fw-bold mb-1">Historical balances need review</h6>
                                <p class="small mb-0">Balances and values are estimates calculated from current stock and the recorded movements. A negative balance points to a discrepancy in the history.</p>
                            @endif
                        </div>
                        <div class="col-lg-5 text-lg-end">
                            <div class="small text-muted">Estimated current cost value</div>
                            <div class="fs-5 fw-semibold text-success">{{ \App\Support\GeoCurrency::format((float) ($currentStock * ($product->purchase_price ?? 0)), 'NGN', $currencyCode, $currencyLocale) }}</div>
                            <div class="small text-muted">Uses the current purchase price, not historical valuation.</div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card border-0 shadow-sm">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-center table-hover mb-0" id="inventoryHistoryTable">
                            <thead style="background: #f9fafb;">
                                <tr class="text-uppercase" style="font-size: 10px; letter-spacing: 0.5px;">
                                    <th class="ps-4">#</th>
                                    <th>Date</th>
                                    <th>Item</th>
                                    <th>Code</th>
                                    <th class="text-center">Type</th>
                                    <th>Reference</th>
                                    <th class="text-end">Quantity (transaction unit)</th>
                                    <th class="text-end">Stock change ({{ $stockUnitLabel }})</th>
                                    <th class="text-end">Balance After Movement ({{ $stockUnitLabel }})</th>
                                    <th class="text-end">Estimated Value at Current Cost</th>
                                    <th class="text-end no-print">Action</th>
                                </tr>
                            </thead>
                            <tbody style="font-size: 12px;">
                                @forelse ($inventoryHistories as $history)
                                    <tr>
                                        <td class="ps-4 text-muted">{{ $history->id }}</td>
                                        <td>{{ \Carbon\Carbon::parse($history->created_at)->format('d M Y, H:i') }}</td>
                                        <td class="fw-bold text-dark">{{ $history->name }}</td>
                                        <td class="text-muted">{{ $history->sku }}</td>
                                        <td class="text-center">
                                            @php
                                                $movementType = strtolower((string) $history->type);
                                                $isStockIn = in_array($movementType, ['in', 'stock in']);
                                                $isDamage = in_array($movementType, ['damage', 'damaged', 'waste', 'spoilage', 'write_off']);
                                                $isStockOut = in_array($movementType, ['out', 'stock out']) || $isDamage;
                                                $isStatus = $movementType === 'status';
                                            @endphp
                                            <span class="badge {{ $isStockIn ? 'bg-light-success text-success' : ($isDamage ? 'bg-light-warning text-warning' : ($isStatus ? 'bg-light text-primary' : 'bg-light-danger text-danger')) }} px-2">
                                                {{ $isStockIn ? 'Stock In' : ($isDamage ? 'Damaged' : ($isStatus ? 'Order Status' : ($isStockOut ? 'Stock Out' : ucfirst($movementType)))) }}
                                            </span>
                                        </td>
                                        <td>
                                            <div>{{ $history->reference ?? 'System Movement' }}</div>
                                            @if(filled($history->remarks ?? null))
                                                <div class="small text-muted mt-1">{{ $history->remarks }}</div>
                                            @endif
                                            @if(!empty($history->sale_id))
                                                <div class="d-flex align-items-center gap-2 mt-1">
                                                    @if(!empty($history->source_invoice_url))
                                                        <a class="btn btn-sm btn-outline-primary py-0" href="{{ $history->source_invoice_url }}#activity-timeline">
                                                            Source
                                                        </a>
                                                    @else
                                                        <span class="text-muted small">Source unavailable</span>
                                                    @endif
                                                    @if($history->is_edited_invoice ?? false)
                                                        <span class="badge bg-warning text-dark">Edited invoice</span>
                                                    @endif
                                                </div>
                                            @endif
                                        </td>
                                        <td class="text-end fw-bold {{ $isStockIn ? 'text-success' : ($isStockOut ? 'text-danger' : 'text-muted') }}">
                                            @php
                                                $movementQuantityValue = (float) ($history->display_quantity ?? $history->quantity ?? 0);
                                                $movementQuantity = \App\Support\CompactNumber::format($movementQuantityValue, 2);
                                            @endphp
                                            @if(abs($movementQuantityValue) < 0.000001)
                                                No quantity change
                                            @else
                                                {{ $isStockIn ? '+' : ($isStockOut ? '-' : '') }}{{ $movementQuantity }}
                                                <span class="text-muted text-uppercase ms-1">{{ $history->display_unit_label ?? $stockUnitLabel }}</span>
                                            @endif
                                        </td>
                                        <td class="text-end fw-semibold {{ $isStockIn ? 'text-success' : ($isStockOut ? 'text-danger' : 'text-muted') }}">
                                            @php
                                                $stockChange = (float) ($history->quantity ?? 0);
                                                $stockChangeDisplay = \App\Support\CompactNumber::format($stockChange, 2);
                                            @endphp
                                            @if(abs($stockChange) < 0.000001)
                                                No quantity change
                                            @else
                                                {{ $isStockIn ? '+' : ($isStockOut ? '-' : '') }}{{ $stockChangeDisplay }}
                                                <span class="text-muted text-uppercase ms-1">{{ $stockUnitLabel }}</span>
                                            @endif
                                        </td>
                                        <td class="text-end fw-semibold {{ $history->running_balance < 0 ? 'text-danger' : 'text-primary' }}">
                                            {{ \App\Support\CompactNumber::format((float) $history->running_balance, 2) }} {{ $stockUnitLabel }}
                                        </td>
                                        <td class="text-end {{ $history->stock_value < 0 ? 'text-danger' : '' }}">
                                            {{ \App\Support\GeoCurrency::format((float) $history->stock_value, 'NGN', $currencyCode, $currencyLocale) }}
                                        </td>
                                        <td class="text-end no-print">
                                            @php
                                                $openingWasReversed = is_numeric($history->id) && $inventoryHistories->contains(function ($movement) use ($history) {
                                                    return str_contains((string) ($movement->remarks ?? ''), 'opening_history_id:' . $history->id);
                                                });
                                            @endphp
                                            @if(is_numeric($history->id) && !$openingWasReversed && strtolower((string) $history->type) === 'in' && in_array(strtolower(trim((string) ($history->reference ?? ''))), ['initial stock', 'opening stock', 'opening balance stock'], true))
                                                <form method="POST" action="{{ route('inventory.opening-stock.destroy', $history->id) }}" onsubmit="return confirm('Delete this opening stock only if none of it has been sold or moved. Continue?')">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn btn-sm btn-outline-danger">Delete opening stock</button>
                                                </form>
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="11" class="text-center p-5 text-muted">
                                            No movement history found for this item.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <style>

        .button-debug { display: none !important; }
        .bg-light-success { background-color: #f0fdf4 !important; color: #166534 !important; border: 1px solid #dcfce7; }
        .bg-light-danger { background-color: #fef2f2 !important; color: #991b1b !important; border: 1px solid #fee2e2; }
        .btn-white { background: #fff; color: #666; }
        .inventory-export-group .btn { min-width: 110px; }
        .inventory-section-card {
            height: 100%;
            padding: 1.25rem;
            border: 1px solid #e9edf4;
            border-radius: 8px;
            background: #fff;
        }
        .inventory-metric-card {
            height: 100%;
            padding: 1rem 1.1rem;
            border: 1px solid #edf1f7;
            border-radius: 8px;
            background: #f8fafc;
        }
        .metric-unit { font-size: 12px; }
        .table-responsive { overflow-x: auto; overflow-y: visible; }
        .table { position: relative; }
        tr { position: relative; } 
        .dropdown-action { position: relative; z-index: 100; }
        .dropdown-menu { position: absolute !important; z-index: 1050 !important; min-width: 180px; }
        @media (max-width: 991.98px) {
            .inventory-export-group {
                width: 100%;
            }
            .inventory-export-group .btn {
                flex: 1 1 0;
                min-width: 0;
            }
        }
        @media print { .no-print { display: none !important; } .card { border: none !important; } }
    </style>
@endsection

@push('scripts')
<script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.17.0/xlsx.full.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.5.23/jspdf.plugin.autotable.min.js"></script>

<script>
    $(document).ready(function() {
        // PDF Export
        $('#export_pdf_btn').on('click', function() {
            const { jsPDF } = window.jspdf;
            const doc = new jsPDF('l', 'pt', 'a4');
            doc.text("Inventory Movement History", 40, 40);
            doc.autoTable({ html: '#inventoryHistoryTable', startY: 60 });
            doc.save("Inventory_History.pdf");
        });

        // Excel Export
        $('#export_excel_btn').on('click', function() {
            let table = document.getElementById("inventoryHistoryTable");
            let wb = XLSX.utils.table_to_book(table);
            XLSX.writeFile(wb, "Inventory_History.xlsx");
        });
    });
</script>
@endpush
