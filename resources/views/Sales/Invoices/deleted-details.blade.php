@extends('layout.mainlayout')

@section('content')
<div class="page-wrapper">
    <div class="content">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <h1 class="h4 mb-0">Deleted invoice {{ $sale->invoice_no }}</h1>
            <div class="d-flex flex-wrap align-items-center gap-2 d-print-none">
                <a class="btn btn-outline-secondary text-nowrap" href="{{ route('sales.deleted-invoices.index') }}">Deleted Invoices</a>
                <button class="btn btn-outline-primary text-nowrap" type="button" onclick="window.print()">Print copy</button>
                @if($snapshot && $snapshot['stock'] !== null)
                    <form method="POST" action="{{ route('sales.deleted-invoices.restore', $sale->id) }}" onsubmit="return confirm('Restore this invoice and its linked records?');">
                        @csrf
                        <button type="submit" class="btn btn-primary text-nowrap">Restore invoice</button>
                    </form>
                @endif
            </div>
        </div>
        @error('invoice')
            <div class="alert alert-warning">{{ $message }}</div>
        @enderror
        @if(!$snapshot || $snapshot['stock'] === null)
            <div class="alert alert-warning">This invoice requires a stock and accounting review before restoration.</div>
        @elseif($snapshot['stock'])
            <div class="alert alert-info d-print-none">Restoring this invoice will deduct the stock returned when it was deleted.</div>
        @endif
        <div class="card">
            <div class="card-body">
                <div><strong>Customer</strong> {{ $sale->customer_name }}</div>
                <div><strong>Branch</strong> {{ $sale->branch_name ?: 'Unassigned' }}</div>
                <div><strong>Invoice date</strong> {{ ($sale->order_date ?? $sale->created_at)?->format('d M Y') }}</div>
                <div><strong>Deleted at</strong> {{ $sale->deleted_at->format('d M Y, H:i') }}</div>
            </div>
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead><tr><th>Item</th><th>Quantity</th><th>Unit</th><th>Unit price</th><th>Line total</th></tr></thead>
                    <tbody>
                        @forelse($items as $item)
                            <tr>
                                <td>{{ ($item->product_name ?? null) ?: ($names[$item->product_id] ?? 'Item') }}</td>
                                <td>{{ rtrim(rtrim(number_format((float) ($item->qty ?? $item->quantity ?? 0), 2), '0'), '.') }}</td>
                                <td>{{ $item->unit_type ?? 'unit' }}</td>
                                <td>{{ number_format((float) ($item->unit_price ?? 0), 2) }}</td>
                                <td>{{ number_format((float) ($item->total_price ?? 0), 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center py-4">No line items are available for this invoice.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="card-body text-end">
                <div><strong>Total</strong> {{ $sale->currency }} {{ number_format((float) $sale->total, 2) }}</div>
                <div><strong>Paid</strong> {{ $sale->currency }} {{ number_format(max((float) $sale->amount_paid, (float) $sale->paid), 2) }}</div>
                <div><strong>Balance</strong> {{ $sale->currency }} {{ number_format((float) $sale->balance, 2) }}</div>
            </div>
        </div>
    </div>
</div>
@endsection
