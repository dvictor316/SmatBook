@extends('layout.mainlayout')

@section('content')
<div class="page-wrapper"><div class="content container-fluid">
    <div class="page-header"><h3 class="page-title">Customer Wallet Reconciliation</h3><p class="text-muted">Company {{ $companyId }} · liability control account compared with posted customer wallet movements.</p></div>
    <form method="GET" class="row g-2 mb-3"><div class="col-auto"><label class="form-label" for="as-of">As of</label><input id="as-of" class="form-control" type="date" name="as_of" value="{{ $asOf->toDateString() }}"></div><div class="col-auto d-flex align-items-end"><button class="btn btn-primary">Reconcile</button></div></form>
    @if($accounts->isEmpty())<div class="alert alert-danger">No customer advance liability control account was found for this company. Reconciliation cannot be confirmed; no balancing journal was created.</div>@elseif(abs($difference) < 0.01)<div class="alert alert-success">The wallet subledger and customer advance liability control account agree.</div>@else<div class="alert alert-warning">Difference found. Review the source postings; this report does not create a balancing journal.</div>@endif
    <div class="card"><div class="table-responsive"><table class="table mb-0"><thead><tr><th>Balance</th><th class="text-end">Amount</th></tr></thead><tbody>
        <tr><td>Posted wallet subledger</td><td class="text-end">{{ \App\Support\GeoCurrency::format($walletBalance) }}</td></tr>
        <tr><td>Customer advance GL control balance</td><td class="text-end">{{ \App\Support\GeoCurrency::format($glBalance) }}</td></tr>
        <tr class="fw-bold"><td>Difference (GL less subledger)</td><td class="text-end">{{ \App\Support\GeoCurrency::format($difference) }}</td></tr>
    </tbody></table></div></div>
    <div class="card mt-3"><div class="card-header"><h5 class="mb-0">Control accounts included</h5></div><div class="card-body">@forelse($accounts as $account)<div>{{ $account->code }} · {{ $account->name }}</div>@empty<div class="text-danger">No customer advance control account was found for this company.</div>@endforelse</div></div>
</div></div>
@endsection
