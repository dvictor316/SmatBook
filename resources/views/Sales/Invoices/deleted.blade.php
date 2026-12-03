@extends('layout.mainlayout')

@section('content')
<div class="page-wrapper">
    <div class="content">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <h1 class="h4 mb-0">Deleted Invoices</h1>
            <form method="GET" class="d-flex gap-2">
                <input name="invoice_no" value="{{ $invoice }}" class="form-control" aria-label="Invoice number" placeholder="Invoice number">
                <button class="btn btn-primary">Search</button>
                @if($invoice !== '')
                    <a class="btn btn-outline-secondary" href="{{ route('sales.deleted-invoices.index') }}">Clear</a>
                @endif
            </form>
        </div>
        <div class="card">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Invoice</th><th>Customer</th><th>Branch</th><th>Deleted at</th><th>Total</th><th>Action</th></tr></thead>
                    <tbody>
                        @forelse($sales as $sale)
                            <tr>
                                <td>{{ $sale->invoice_no }}</td>
                                <td>{{ $sale->customer_name }}</td>
                                <td>{{ $sale->branch_name ?: 'Unassigned' }}</td>
                                <td>{{ $sale->deleted_at->format('d M Y, H:i') }}</td>
                                <td>{{ $sale->currency }} {{ number_format((float) $sale->total, 2) }}</td>
                                <td><a href="{{ route('sales.deleted-invoices.show', $sale->id) }}">View invoice</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center py-4">No deleted invoices found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($sales->hasPages())
                <div class="card-body">{{ $sales->links() }}</div>
            @endif
        </div>
    </div>
</div>
@endsection
