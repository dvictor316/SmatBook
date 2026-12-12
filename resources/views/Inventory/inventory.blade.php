<?php $page = 'inventory'; ?>
@extends('layout.mainlayout')
@section('content')
    <div class="page-wrapper">
        <div class="content container-fluid">

            @if ($errors->any())
                <div class="alert alert-danger" role="alert">
                    <div class="fw-semibold">Stock adjustment was not saved:</div>
                    <ul class="mb-0 mt-1">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @if (session('error'))
                <div class="alert alert-danger" role="alert">{{ session('error') }}</div>
            @endif
            @if (session('success'))
                <div class="alert alert-success" role="alert">{{ session('success') }}</div>
            @endif

            <div class="page-header mb-4">
                <div class="row align-items-center">
                    <div class="col">
                        <h4 class="fw-bold mb-1">Inventory Management</h4>
                        <p class="text-muted mb-0">Monitor and manage your current stock levels</p>
                    </div>
                    <div class="col-auto d-flex">

                        <button class="btn btn-primary me-2 shadow-sm" data-bs-toggle="modal" data-bs-target="#stock_adjustment_modal">
                            <i class="feather-plus-circle me-1"></i> Quick Adjustment
                        </button>

                        <a href="{{ url('add-products') }}" class="btn btn-outline-primary shadow-sm">
                            <i class="feather-plus me-1"></i> Add New Product
                        </a>
                    </div>
                </div>
            </div>

            <div class="row">
                <div class="col-sm-12">
                    <div class="card border-0 shadow-sm">
                        <div class="card-body">
                            <div class="table-responsive">
                                <table class="table table-center table-hover datatable" id="inventoryTable">
                                    <thead class="thead-light">
                                        <tr>
                                            <th>#</th>
                                            <th>Item</th>
                                            <th>Code (SKU)</th>
                                            <th>Units</th>
                                            <th>Stock Level</th>
                                            <th>Selling Price</th>
                                            <th>Purchase Price</th>
                                            <th class="text-end">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($products as $product)
                                            <tr>
                                                <td>{{ $product->id }}</td>
                                                <td class="fw-bold text-dark">{{ $product->name }}</td>
                                                <td class="text-muted">{{ $product->sku }}</td>
                                                <td>{{ method_exists($product, 'stockUnitSymbol') ? $product->stockUnitSymbol() : ($product->unit_type ?? 'pcs') }}</td>
                                                <td>
                                                    <span class="badge {{ $product->stock <= 10 ? 'bg-danger-light text-danger' : 'bg-success-light text-success' }}">
                                                        {{ method_exists($product, 'formatStockQuantity') ? $product->formatStockQuantity($product->stock) : (($product->stock ?? 0) . ' ' . ($product->unit_type ?? 'pcs')) }}
                                                    </span>
                                                </td>
                                                <td>{{ \App\Support\CompactNumber::format($product->price, 2) }}</td>
                                                <td>{{ \App\Support\CompactNumber::format($product->purchase_price, 2) }}</td>
                                                <td class="text-end">
                                                    <div class="d-flex justify-content-end align-items-center">
                                                        <a href="{{ route('inventory.history', $product->id) }}" class="btn btn-sm btn-white border me-2" title="View stock history">
                                                            <i class="far fa-eye me-1"></i> History
                                                        </a>
                                                        <div class="dropdown dropdown-action">
                                                            <a href="#" class="btn-action-icon" data-bs-toggle="dropdown"><i class="fas fa-ellipsis-v"></i></a>
                                                            <div class="dropdown-menu dropdown-menu-right">
                                                                <a class="dropdown-item" href="{{ url('edit-products/'.$product->id) }}">
                                                                    <i class="far fa-edit me-2"></i>Edit
                                                                </a>
                                                                <a class="dropdown-item text-danger" href="javascript:void(0);">
                                                                    <i class="far fa-trash-alt me-2"></i>Delete
                                                                </a>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="stock_adjustment_modal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow">
                <div class="modal-header bg-light">
                    <h5 class="modal-title">Stock Adjustment</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form action="{{ url('inventory/adjust') }}" method="POST">
                    @csrf
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Product</label>
                            <select name="product_id" class="form-control" required>
                                <option value="">-- Choose Product --</option>
                                @foreach($products as $product)
                                    <option value="{{ $product->id }}" @selected(old('product_id') == $product->id)>{{ $product->name }}{{ $product->sku ? ' · ' . $product->sku : '' }} ({{ \App\Support\CompactNumber::format((float) $product->stock, 2) }} {{ $product->stockUnitSymbol() }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label fw-semibold">Adjustment method</label>
                                <select name="type" class="form-control" required>
                                    <option value="count" @selected(old('type', 'count') === 'count')>Set physical counted stock</option>
                                    <option value="in" @selected(old('type') === 'in')>Increase stock by</option>
                                    <option value="out" @selected(old('type') === 'out')>Decrease stock by</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label fw-semibold">Count / quantity</label>
                                <input type="number" name="quantity" class="form-control" min="0" step="0.01" value="{{ old('quantity') }}" placeholder="Enter the count or adjustment quantity" required>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Reason</label>
                            <input type="text" name="reason" class="form-control" maxlength="120" value="{{ old('reason') }}" placeholder="e.g. Physical count correction, damage, expiry" required>
                        </div>
                        <div class="mb-0">
                            <label class="form-label fw-semibold">Notes <span class="text-muted fw-normal">(optional)</span></label>
                            <textarea name="remarks" class="form-control" rows="2" maxlength="1000" placeholder="Add a short note for the audit history">{{ old('remarks') }}</textarea>
                        </div>
                    </div>
                    <div class="modal-footer bg-light">
                        <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary px-4">Save Adjustment</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    @if ($errors->any())
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const modal = document.getElementById('stock_adjustment_modal');
                if (modal && window.bootstrap) {
                    window.bootstrap.Modal.getOrCreateInstance(modal).show();
                }
            });
        </script>
    @endif

    <style>
        .bg-danger-light { background-color: #fee2e2; border: 1px solid #fecaca; }
        .bg-success-light { background-color: #dcfce7; border: 1px solid #bbf7d0; }
        .btn-white { background-color: #fff; color: #334155; }
        .table thead th { font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 600; }
    </style>
@endsection
