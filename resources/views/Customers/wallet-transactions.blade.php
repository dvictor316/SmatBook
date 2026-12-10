@extends('layout.mainlayout')

@section('content')
<div class="page-wrapper">
    <div class="content container-fluid">
        <div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h3 class="page-title">Customer Wallet</h3>
                <p class="text-muted mb-0">{{ $customer->customer_name }} · posted wallet activity</p>
            </div>
            <a href="{{ route('customers.wallet.deposit.form', $customer->id) }}" class="btn btn-success">Receive Advance</a>
            <a href="{{ route('customers.show', $customer->id) }}" class="btn btn-outline-secondary">Back to customer</a>
            @if(auth()->user()?->isSuperAdmin() || auth()->user()?->hasPermissionTo('customers.wallet.view'))<a href="{{ route('customers.wallet.reconciliation') }}" class="btn btn-outline-primary">Company reconciliation</a>@endif
        </div>

        @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif

        @if(abs((float) ($reconciliation['difference'] ?? 0)) >= 0.01)
            <div class="alert alert-warning">Legacy customer balance differs from the posted wallet ledger by {{ \App\Support\GeoCurrency::format(abs((float) $reconciliation['difference'])) }}. Review the records before authorising a refund.</div>
        @endif

        <div class="row g-3 mb-4">
            <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted">Available wallet balance</div><h4 class="mb-0">{{ \App\Support\GeoCurrency::format($availableBalance) }}</h4></div></div></div>
            <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted">Total deposits</div><h4 class="mb-0">{{ \App\Support\GeoCurrency::format((float) ($totals->deposits ?? 0)) }}</h4></div></div></div>
            <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted">Wallet utilisation</div><h4 class="mb-0">{{ \App\Support\GeoCurrency::format((float) ($totals->utilisation ?? 0)) }}</h4></div></div></div>
            <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted">Total refunds</div><h4 class="mb-0">{{ \App\Support\GeoCurrency::format((float) ($totals->refunds ?? 0)) }}</h4></div></div></div>
        </div>

        @if(auth()->user()?->isSuperAdmin() || auth()->user()?->hasPermissionTo('customers.wallet.refund'))
            <div class="card mb-4">
                <div class="card-header"><h5 class="mb-0">Refund wallet balance</h5></div>
                <div class="card-body">
                    <form method="POST" action="{{ route('customers.wallet.refund', $customer->id) }}" class="row g-3">
                        @csrf
                        <div class="col-md-3"><label class="form-label">Amount</label><input name="amount" type="number" min="0.01" step="0.01" max="{{ max(0, $availableBalance) }}" class="form-control" required></div>
                        <div class="col-md-3"><label class="form-label">Refund from account</label><select name="payment_target" class="form-select" required><option value="">Choose account</option>@foreach($accounts as $account)<option value="account:{{ $account->id }}">{{ $account->name }}</option>@endforeach</select></div>
                        <div class="col-md-3"><label class="form-label">Payment method</label><select name="method" class="form-select"><option>Bank Transfer</option><option>Cash</option><option>Cheque</option><option>POS</option><option>Other</option></select></div>
                        <div class="col-md-3"><label class="form-label">Reference</label><input name="reference" class="form-control" maxlength="191" placeholder="Optional; generated if blank"></div>
                        <div class="col-12"><label class="form-label">Reason</label><input name="reason" class="form-control" maxlength="1000" required></div>
                        <div class="col-12"><button class="btn btn-danger" type="submit" @disabled($availableBalance <= 0)>Post refund</button></div>
                    </form>
                </div>
            </div>
        @endif

        @if(auth()->user()?->isSuperAdmin() || auth()->user()?->hasPermissionTo('customers.wallet.settle'))
            <div class="card mb-4"><div class="card-header"><h5 class="mb-0">Apply wallet to an outstanding invoice</h5></div><div class="card-body">
                <form method="POST" action="{{ route('customers.wallet.apply-invoice', $customer->id) }}" class="row g-3">@csrf
                    <div class="col-md-5"><label class="form-label">Invoice</label><select class="form-select" name="sale_id" required><option value="">Select invoice</option>@foreach($openSales as $sale)<option value="{{ $sale->id }}">{{ $sale->invoice_no ?: ('Sale #'.$sale->id) }} · Due {{ \App\Support\GeoCurrency::format((float) $sale->balance) }}</option>@endforeach</select></div>
                    <div class="col-md-3"><label class="form-label">Amount</label><input class="form-control" name="amount" type="number" min="0.01" step="0.01" max="{{ max(0, $availableBalance) }}" required></div>
                    <div class="col-md-3"><label class="form-label">Reference</label><input class="form-control" name="reference" value="WAL-{{ strtoupper(\Illuminate\Support\Str::random(10)) }}" required></div>
                    <div class="col-md-1 d-flex align-items-end"><button class="btn btn-primary" type="submit" @disabled($availableBalance <= 0 || $openSales->isEmpty())>Apply</button></div>
                </form>
            </div></div>
        @endif

        <div class="card">
            <div class="card-header"><h5 class="mb-0">Wallet transactions</h5></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Date</th><th>Reference</th><th>Type</th><th>Description</th><th class="text-end">Amount</th><th class="text-end">Balance after</th><th>Status</th></tr></thead>
                    <tbody>
                    @forelse($transactions as $transaction)
                        <tr>
                            <td>{{ optional($transaction->transaction_date)->format('d M Y H:i') }}</td>
                            <td>{{ $transaction->transaction_reference }}</td>
                            <td>{{ $transaction->transaction_type }}</td>
                            <td>{{ $transaction->description ?: '—' }}</td>
                            <td class="text-end {{ $transaction->direction === 'credit' ? 'text-success' : 'text-danger' }}">{{ $transaction->direction === 'credit' ? '+' : '−' }}{{ \App\Support\GeoCurrency::format((float) $transaction->amount) }}</td>
                            <td class="text-end">{{ \App\Support\GeoCurrency::format((float) $transaction->balance_after) }}</td>
                            <td><span class="badge bg-success">{{ $transaction->status }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted py-4">No posted wallet transactions found.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            <div class="card-body">{{ $transactions->links() }}</div>
        </div>
    </div>
</div>
@endsection
