@extends('layout.mainlayout')

@section('content')
<div class="page-wrapper"><div class="content container-fluid">
    <div class="page-header"><h3 class="page-title">Receive Customer Advance</h3><p class="text-muted">Funds are posted to the customer deposit liability and wallet. No invoice or sales revenue is created.</p></div>
    @if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <div class="card"><div class="card-body"><form method="POST" enctype="multipart/form-data" action="{{ route('customers.wallet.deposit', $customer->id) }}" class="row g-3">
        @csrf
        <div class="col-md-6"><label class="form-label">Customer</label><input class="form-control" value="{{ $customer->customer_name }}" readonly></div>
        <div class="col-md-6"><label class="form-label">Date</label><input class="form-control" type="date" name="payment_date" value="{{ old('payment_date', now()->toDateString()) }}" required></div>
        <div class="col-md-6"><label class="form-label">Amount received</label><input class="form-control" type="number" min="0.01" step="0.01" name="amount" value="{{ old('amount') }}" required></div>
        <div class="col-md-6"><label class="form-label">Received into</label><select class="form-select" name="payment_target" required><option value="">Select cash or bank account</option>@foreach($accounts as $account)<option value="account:{{ $account->id }}" @selected(old('payment_target') === 'account:'.$account->id)>{{ $account->name }}</option>@endforeach</select></div>
        <div class="col-md-6"><label class="form-label">Payment method</label><select class="form-select" name="method" required>@foreach(['Cash','Bank Transfer','POS','Cheque','Other'] as $method)<option @selected(old('method', 'Cash') === $method)>{{ $method }}</option>@endforeach</select></div>
        <div class="col-md-6"><label class="form-label">Payment reference</label><input class="form-control" name="reference" maxlength="191" value="{{ old('reference') }}" placeholder="Optional; generated if blank"></div>
        <div class="col-12"><label class="form-label">Description</label><textarea class="form-control" name="note" rows="2" maxlength="1000">{{ old('note') }}</textarea></div>
        <div class="col-12"><label class="form-label">Supporting document (PDF, JPG, PNG; max 10 MB)</label><input class="form-control" type="file" name="attachment" accept=".pdf,.jpg,.jpeg,.png"></div>
        <div class="col-12 d-flex gap-2"><button class="btn btn-success">Post advance deposit</button><a class="btn btn-outline-secondary" href="{{ route('customers.wallet.transactions', $customer->id) }}">Cancel</a></div>
    </form></div></div>
</div></div>
@endsection
