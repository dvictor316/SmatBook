@extends('layout.mainlayout')

@section('content')
    <style>
        .statement-summary-card {
            border: 0;
            border-radius: 18px;
            box-shadow: 0 12px 24px rgba(15, 23, 42, 0.06);
        }
        .statement-table-card {
            border: 0;
            border-radius: 20px;
            box-shadow: 0 12px 24px rgba(15, 23, 42, 0.05);
        }
        .statement-table-card .table thead th {
            background: #f8fafc;
            font-size: 0.74rem;
            text-transform: uppercase;
            color: #0f172a;
            letter-spacing: 0.08em;
        }
        .statement-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 1rem;
            flex-wrap: wrap;
        }
    </style>
    @php
        $currencySymbol = $customer->currency ?: '₦';
    @endphp
    <div class="page-wrapper">
        <div class="content container-fluid">
            <div class="page-header">
                <div class="content-page-header statement-header">
                    <div>
                        <h5>{{ __('Customer Statement') }}</h5>
                        <p class="text-muted mb-0">Invoice activity and customer advance wallet movements for {{ $customer->customer_name }}.</p>
                    </div>
                    <div class="list-btn">
                        <ul class="filter-list">
                            <li>
                                <a class="btn btn-secondary w-auto" href="javascript:void(0);" onclick="window.print()">
                                    <i class="feather-printer me-1"></i> {{ __('Print') }}
                                </a>
                            </li>
                            <li>
                                <a class="btn btn-primary w-auto" href="{{ route('reports.accounts-receivable') }}">
                                    <i class="feather-arrow-left me-1"></i> {{ __('Back to Receivables') }}
                                </a>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>

            @include('Reports.partials.context-strip', [
                'reportLabel' => 'Customer Statement'
            ])

            <div class="row">
                <div class="col-xl-3 col-sm-6 col-12">
                    <div class="card statement-summary-card bg-primary-light">
                        <div class="card-body">
                            <div class="inform-item">
                                <h6 class="text-primary">Total Invoiced</h6>
                                <h5>{{ $currencySymbol }}{{ number_format((float) ($totalInvoiced ?? 0), 2) }}</h5>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-3 col-sm-6 col-12">
                    <div class="card statement-summary-card bg-success-light">
                        <div class="card-body">
                            <div class="inform-item">
                                <h6 class="text-success">Total Paid</h6>
                                <h5>{{ $currencySymbol }}{{ number_format((float) ($totalPaid ?? 0), 2) }}</h5>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-3 col-sm-6 col-12">
                    <div class="card statement-summary-card bg-warning-light">
                        <div class="card-body">
                            <div class="inform-item">
                                <h6 class="text-warning">Invoice Balance Due</h6>
                                <h5>{{ $currencySymbol }}{{ number_format((float) ($balanceDue ?? 0), 2) }}</h5>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-3 col-sm-6 col-12">
                    <div class="card statement-summary-card bg-info-light">
                        <div class="card-body">
                            <div class="inform-item">
                                <h6 class="text-info">Advance Balance Available</h6>
                                <h5>{{ $currencySymbol }}{{ number_format((float) ($advanceBalanceDue ?? 0), 2) }}</h5>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row">
                <div class="col-sm-12">
                    <div class="card statement-table-card">
                        <div class="card-body">
                            <form method="GET" action="{{ route('reports.customer-statement', $customer->id) }}" class="row g-3 mb-3">
                                <div class="col-md-4">
                                    <label class="form-label">Filter Type</label>
                                    <select name="type" class="form-select">
                                        <option value="all" {{ ($filters['type'] ?? 'all') === 'all' ? 'selected' : '' }}>All Transactions</option>
                                        <option value="invoice" {{ ($filters['type'] ?? '') === 'invoice' ? 'selected' : '' }}>Invoices Only</option>
                                        <option value="payment" {{ ($filters['type'] ?? '') === 'payment' ? 'selected' : '' }}>Payments Only</option>
                                        <option value="wallet deposit" {{ ($filters['type'] ?? '') === 'wallet deposit' ? 'selected' : '' }}>Advance Deposits Only</option>
                                        <option value="advance credit" {{ ($filters['type'] ?? '') === 'advance credit' ? 'selected' : '' }}>Advance Credits Only</option>
                                        <option value="wallet refund" {{ ($filters['type'] ?? '') === 'wallet refund' ? 'selected' : '' }}>Wallet Debits / Refunds Only</option>
                                        <option value="opening balance" {{ ($filters['type'] ?? '') === 'opening balance' ? 'selected' : '' }}>Opening Balances Only</option>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Start Date</label>
                                    <input type="date" name="start_date" class="form-control" value="{{ $filters['start_date'] ?? '' }}">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">End Date</label>
                                    <input type="date" name="end_date" class="form-control" value="{{ $filters['end_date'] ?? '' }}">
                                </div>
                                <div class="col-md-2 d-flex align-items-end gap-2">
                                    <button type="submit" class="btn btn-primary w-100">Apply</button>
                                </div>
                            </form>
                            <div class="table-responsive">
                                <table class="table table-center table-hover">
                                    <thead class="thead-light">
                                        <tr>
                                            <th>Date</th>
                                            <th>Time</th>
                                            <th>Reference</th>
                                            <th>Type</th>
                                            <th>Description</th>
                                            <th class="text-end">Invoice Debit</th>
                                            <th class="text-end">Invoice Credit</th>
                                            <th class="text-end">Invoice Balance</th>
                                            <th class="text-end">Advance In</th>
                                            <th class="text-end">Advance Used / Refunded</th>
                                            <th class="text-end">Advance Balance</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($entries as $entry)
                                            <tr>
                                                <td>{{ \Carbon\Carbon::parse($entry['entry_at'] ?? $entry['date'])->format('d M Y') }}</td>
                                                <td>{{ \Carbon\Carbon::parse($entry['entry_at'] ?? $entry['date'])->format('h:i:s A') }}</td>
                                                <td class="fw-semibold">{{ $entry['reference'] }}</td>
                                                <td>{{ $entry['type'] }}</td>
                                                <td>{{ $entry['description'] }}</td>
                                                <td class="text-end">{{ $entry['debit'] > 0 ? $currencySymbol . number_format((float) $entry['debit'], 2) : '-' }}</td>
                                                <td class="text-end">{{ $entry['credit'] > 0 ? $currencySymbol . number_format((float) $entry['credit'], 2) : '-' }}</td>
                                                <td class="text-end fw-bold">{{ $currencySymbol }}{{ number_format((float) $entry['balance'], 2) }}</td>
                                                <td class="text-end">{{ ($entry['advance_in'] ?? 0) > 0 ? $currencySymbol . number_format((float) $entry['advance_in'], 2) : '-' }}</td>
                                                <td class="text-end">{{ ($entry['advance_out'] ?? 0) > 0 ? $currencySymbol . number_format((float) $entry['advance_out'], 2) : '-' }}</td>
                                                <td class="text-end fw-bold">{{ $currencySymbol }}{{ number_format((float) ($entry['advance_balance'] ?? 0), 2) }}</td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="11" class="text-center text-muted py-4">No transactions recorded for this customer yet.</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
