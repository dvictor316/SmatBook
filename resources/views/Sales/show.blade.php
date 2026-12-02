@extends('layout.mainlayout')

@section('content')
@php
    $currencySymbol = $currencySymbol ?? ($geoCurrencySymbol ?? \App\Support\GeoCurrency::currentSymbol());
@endphp
<style>
    .pos-content-area {
        padding: 24px;
        background: #f6f8fc;
        min-height: 100vh;
    }

    @media (max-width: 991.98px) {
        .pos-content-area { padding: 16px; }
    }

    .report-header {
        background: linear-gradient(135deg, #ffffff 0%, #f8fbff 100%);
        border: 1px solid #dfe7f3;
        border-radius: 20px;
        padding: 24px;
        margin-bottom: 30px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        box-shadow: 0 10px 30px rgba(15, 23, 42, 0.05);
    }

    .invoice-fit-container {
        width: 100%;
        max-width: 950px; 
        margin: 0 auto; 
    }

    .inv-header {
        background: #f5f8ff;
        padding: 14px 20px;
        border-radius: 12px 12px 0 0;
        display: flex;
        justify-content: space-between;
        align-items: center;
        border-bottom: 1px solid #dfe8f7;
    }

    .inv-header h5, 
    .inv-header .inv-date {
        color: #0f172a !important;
        margin-bottom: 0 !important;
        font-weight: 700;
        font-size: 0.9rem;
    }

    .show-card { 
        border: 1px solid #e3eaf4;
        border-radius: 20px; 
        overflow: hidden;
        box-shadow: 0 10px 30px rgba(15, 23, 42, 0.05);
        background: #fff;
    }

    .stat-box { 
        padding: 15px; 
        border: 1px solid #e6edf7;
        border-radius: 16px;
        text-align: center;
        background: #fff;
    }
    .stat-label { font-size: 10px; font-weight: 800; color: #64748b; text-transform: uppercase; letter-spacing: .04em; }
    .stat-value { font-size: 1.1rem; font-weight: 700; color: #0f172a; }

    .table thead th {
        background-color: #f5f8ff; 
        color: #5b6b87;
        text-transform: uppercase;
        font-size: 11px;
        padding: 12px;
        letter-spacing: .04em;
    }

    .sale-details-items-table { min-width: 700px; }
    .sale-details-items-table .quantity-column { width: 140px; min-width: 140px; white-space: nowrap; }
    .sale-details-items-table .cost-column { width: 160px; min-width: 160px; }

    .badge-soft-branch {
        background: #f8fafc;
        color: #334155;
        border: 1px solid #e2e8f0;
    }

    @media print {
        .no-print { display: none !important; }
        .pos-content-area { padding: 0 !important; background: white !important; }
    }
</style>

<div class="pos-content-area">
    <div class="invoice-fit-container">

        <div class="report-header no-print">
            <div>
                <h3 class="fw-bold mb-0" style="color: #0f172a;">Sale Details</h3>
                <p class="text-muted small mb-0">Invoice Information & Payment Tracking</p>
                <div class="mt-2">
                    <span class="badge badge-soft-branch px-3 py-2">
                        <i class="fas fa-code-branch me-2 text-primary"></i>
                        Active Branch: {{ $sale->branch_label ?? $activeBranch['name'] ?? 'Workspace Default' }}
                    </span>
                </div>
            </div>
            @php
                $appliedAmount = (float) ($sale->amount_paid ?? $sale->paid ?? $sale->payments->sum('amount'));
                $tenderedAmount = $appliedAmount + max(0, (float) ($sale->change_amount ?? 0));
                $displayBalance = max(0, (float) $sale->total - $appliedAmount);
                $isFullyPaid = $displayBalance <= 0.00001;
                $paymentFormHasErrors = $errors->has('amount')
                    || $errors->has('method')
                    || $errors->has('payment_account_id')
                    || $errors->has('sale_id')
                    || $errors->has('reference')
                    || $errors->has('note')
                    || $errors->has('attachment');
            @endphp
            <div class="d-flex flex-wrap justify-content-end gap-2">
                @include('Sales.Invoices.partials.whatsapp-share', ['buttonClass' => 'btn btn-sm btn-success px-3 shadow-sm'])
                <a href="{{ route('sales.invoice.print', $sale->id) }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary px-3 shadow-sm">
                    <i class="fas fa-file-invoice me-1"></i> Standard Receipt
                </a>
                <div class="dropdown">
                    <button type="button" class="btn btn-sm btn-outline-dark px-3 shadow-sm dropdown-toggle" data-bs-toggle="dropdown">
                        <i class="fas fa-receipt me-1"></i> Thermal
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item" target="_blank" rel="noopener" href="{{ route('sales.invoice.print', $sale->id) }}?format=thermal&amp;paper=80">80mm receipt</a></li>
                        <li><a class="dropdown-item" target="_blank" rel="noopener" href="{{ route('sales.invoice.print', $sale->id) }}?format=thermal&amp;paper=58">58mm receipt</a></li>
                    </ul>
                </div>
                <button
                    class="btn btn-sm px-3 shadow-sm {{ $isFullyPaid ? 'btn-outline-success' : 'btn-primary' }}"
                    @if($isFullyPaid)
                        type="button" disabled title="This sale is already fully paid"
                    @else
                        type="button" data-bs-toggle="modal" data-bs-target="#addPaymentModal"
                    @endif
                >
                    <i class="fas fa-money-bill-wave me-1"></i> {{ $isFullyPaid ? 'Paid in Full' : 'Record Pay' }}
                </button>
                <a href="{{ route('sales.index') }}" class="btn btn-sm btn-outline-secondary px-3 shadow-sm">Back</a>
            </div>
        </div>

        <div class="card show-card">

            <div class="inv-header">
                <h5>INVOICE #{{ $sale->invoice_no }}</h5>
                <span class="inv-date">Date: {{ $sale->created_at->format('M d, Y') }}</span>
            </div>

            <div class="card-body p-4">
                <div class="row g-3 mb-4">
                    <div class="col-6 col-md-3">
                        <div class="stat-box">
                            <div class="stat-label">Customer</div>
                            <div class="stat-value text-dark" style="font-size: 0.9rem;">{{ $sale->customer_name }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-box">
                            <div class="stat-label">Branch</div>
                            <div class="stat-value text-dark" style="font-size: 0.9rem;">{{ $sale->branch_label ?? 'Workspace Default' }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-box">
                            <div class="stat-label">Grand Total</div>
                            <div class="stat-value">{{ $currencySymbol }}{{ \App\Support\CompactNumber::format($sale->total, 2) }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-box border-success" style="background-color: #f0fdf4;">
                            <div class="stat-label text-success">Tendered</div>
                            <div class="stat-value text-success">{{ $currencySymbol }}{{ \App\Support\CompactNumber::format($tenderedAmount, 2) }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-box border-success" style="background-color: #ecfdf5;">
                            <div class="stat-label text-success">Applied</div>
                            <div class="stat-value text-success">{{ $currencySymbol }}{{ \App\Support\CompactNumber::format($appliedAmount, 2) }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-box border-danger" style="background-color: #fef2f2;">
                            <div class="stat-label text-danger">Balance</div>
                            <div class="stat-value text-danger">{{ $currencySymbol }}{{ \App\Support\CompactNumber::format($displayBalance, 2) }}</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="stat-box border-info" style="background-color: #eff6ff;">
                            <div class="stat-label text-primary">Change</div>
                            <div class="stat-value text-primary">{{ $currencySymbol }}{{ \App\Support\CompactNumber::format($sale->change_amount ?? 0, 2) }}</div>
                        </div>
                    </div>
                </div>

                <div class="table-responsive mb-4 shadow-sm rounded">
                    <table class="table table-bordered align-middle mb-0 sale-details-items-table">
                        <thead>
                            <tr>
                                <th class="ps-3">Item Name</th>
                                <th class="text-center quantity-column">Qty</th>
                                <th class="text-end cost-column">Cost Price</th>
                                <th class="text-end pe-3">Subtotal</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($sale->items as $item)
                            @php
                                $soldUnitType = strtolower(trim((string) ($item->unit_type ?? 'unit')));
                                $soldUnitLabel = match ($soldUnitType) {
                                    'carton' => 'ctn',
                                    'roll' => 'roll',
                                    'unit', 'pcs', 'piece', 'pieces', 'sachet' => 'pcs',
                                    default => $soldUnitType !== '' ? $soldUnitType : 'pcs',
                                };
                            @endphp
                            <tr>
                                <td class="ps-3 fw-bold text-dark">{{ $item->product->name }}</td>
                                <td class="text-center">
                                    <span class="fw-bold">{{ \App\Support\CompactNumber::format((float) $item->qty, 2) }}</span>
                                    <span class="text-muted text-uppercase ms-1">{{ $soldUnitLabel }}</span>
                                </td>
                                <td class="text-end cost-column">
                                    @if($item->unit_cost !== null)
                                        {{ $currencySymbol }}{{ \App\Support\CompactNumber::format((float) $item->unit_cost, 2) }}
                                    @else
                                        <span class="text-muted">Not recorded</span>
                                    @endif
                                </td>
                                <td class="text-end pe-3 fw-bold">{{ $currencySymbol }}{{ \App\Support\CompactNumber::format($item->total_price, 2) }}</td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="row">
                    <div class="col-md-7">
                        <h6 class="fw-bold text-dark mb-3"><i class="fas fa-history me-2 text-primary"></i>Payment Logs</h6>
                        <div class="ps-3 border-start border-3 border-info">
                            @forelse($sale->payments as $payment)
                            <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom">
                                <div>
                                    <span class="small fw-bold d-block">{{ $payment->created_at->format('d M, Y') }}</span>
                                    <span class="badge bg-light text-muted border" style="font-size: 9px;">{{ strtoupper($payment->method) }}</span>
                                </div>
                                <div class="d-flex align-items-center gap-3">
                                    <span class="text-success fw-bold">{{ $currencySymbol }}{{ \App\Support\CompactNumber::format($payment->amount, 2) }}</span>
                                    <form action="{{ route('payments.destroy', $payment->id) }}" method="POST" class="no-print">
                                        @csrf @method('DELETE')
                                        <button class="btn btn-link text-danger p-0" onclick="return confirm('Delete this log?')"><i class="fas fa-trash-alt fa-xs"></i></button>
                                    </form>
                                </div>
                            </div>
                            @empty
                            <div class="alert alert-light py-2 small border">No history found.</div>
                            @endforelse
                        </div>
                    </div>
                </div>

                <div class="mt-4">
                    <span class="badge {{ $sale->payment_status == 'paid' ? 'bg-success' : 'bg-danger' }} px-3 py-2 text-uppercase shadow-sm">
                        {{ $sale->payment_status }}
                    </span>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="addPaymentModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 12px;">
            <div class="modal-header bg-primary text-white py-2">
                <h6 class="modal-title fw-bold">Record Payment</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form action="{{ route('payments.store') }}" method="POST">
                @csrf
                <input type="hidden" name="sale_id" value="{{ $sale->id }}">
                <div class="modal-body p-4 text-center">
                    <small class="text-muted d-block fw-bold text-uppercase mb-1" style="font-size: 0.65rem;">Remaining Due</small>
                    <h4 class="fw-bold {{ $isFullyPaid ? 'text-success' : 'text-danger' }} mb-4">{{ $currencySymbol }}{{ \App\Support\CompactNumber::format($displayBalance, 2) }}</h4>

                    @if($paymentFormHasErrors)
                        <div class="alert alert-danger text-start py-2 px-3 small mb-3">
                            @foreach ($errors->all() as $error)
                                <div>{{ $error }}</div>
                            @endforeach
                        </div>
                    @endif

                    @if($isFullyPaid)
                        <div class="alert alert-success text-start mb-0">
                            This sale has already been paid in full. There is no remaining balance to record.
                        </div>
                    @else
                        <div class="text-start mb-3">
                            <label class="small fw-bold">Amount</label>
                            <input
                                type="number"
                                name="amount"
                                step="0.01"
                                min="0.01"
                                max="{{ \App\Support\CompactNumber::format($displayBalance, 2, '.', '') }}"
                                value="{{ old('amount', \App\Support\CompactNumber::format($displayBalance, 2, '.', '')) }}"
                                class="form-control @error('amount') is-invalid @enderror"
                                required
                            >
                            @if($errors->has('amount'))
                                <div class="invalid-feedback">{{ $errors->first('amount') }}</div>
                            @else
                                <small class="text-muted">Enter up to {{ $currencySymbol }}{{ \App\Support\CompactNumber::format($displayBalance, 2) }}.</small>
                            @endif
                        </div>
                        <div class="text-start mb-4">
                            <label class="small fw-bold">Method</label>
                            <select name="method" class="form-select @error('method') is-invalid @enderror" required>
                                <option value="cash" {{ old('method', 'cash') === 'cash' ? 'selected' : '' }}>Cash</option>
                                <option value="transfer" {{ old('method') === 'transfer' ? 'selected' : '' }}>Transfer</option>
                                <option value="pos" {{ old('method') === 'pos' ? 'selected' : '' }}>POS</option>
                            </select>
                            @error('method')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        <div class="text-start mb-4">
                            <label class="small fw-bold">Payment Channel</label>
                            <select name="payment_account_id" class="form-select @error('payment_account_id') is-invalid @enderror">
                                <option value="">Auto / Not specified</option>
                                @foreach(($bankAccounts ?? []) as $account)
                                    <option value="{{ $account->id }}" {{ (string) old('payment_account_id') === (string) $account->id ? 'selected' : '' }}>
                                        {{ $account->name }}{{ $account->account_number ? ' - ' . $account->account_number : '' }}
                                    </option>
                                @endforeach
                            </select>
                            @if($errors->has('payment_account_id'))
                                <div class="invalid-feedback">{{ $errors->first('payment_account_id') }}</div>
                            @else
                                <small class="text-muted">Choose the bank, POS terminal, wallet, or other collection channel that received this payment.</small>
                            @endif
                        </div>
                        <button type="submit" class="btn btn-primary w-100 fw-bold">Save Payment</button>
                    @endif
                </div>
            </form>
        </div>
    </div>
</div>

@if($paymentFormHasErrors && !$isFullyPaid)
    @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const paymentModalElement = document.getElementById('addPaymentModal');
                if (!paymentModalElement || typeof bootstrap === 'undefined') {
                    return;
                }

                bootstrap.Modal.getOrCreateInstance(paymentModalElement).show();
            });
        </script>
    @endpush
@endif
@endsection
