<div class="table-custom-sapphire">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col">Order</th>
                    <th scope="col">Customer</th>
                    <th scope="col" class="text-end">Total</th>
                    <th scope="col">Processed</th>
                </tr>
            </thead>
            <tbody>
                @forelse($latestInvoices as $invoice)
                <tr>
                    <td>
                        <span class="order-badge">#{{ $invoice->order_number }}</span>
                    </td>
                    <td>
                        <div class="customer-name">{{ $invoice->customer_name }}</div>
                    </td>
                    <td class="amount-bold text-end">
                        ₦{{ \App\Support\CompactNumber::format($invoice->total, 2) }}
                    </td>
                    <td>
                        <div class="text-muted small">
                            <i class="far fa-calendar-alt me-1"></i>
                            {{ ($invoice->order_date ?? $invoice->created_at)?->format('d M, Y') ?? '—' }}
                        </div>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="4" class="text-center text-muted py-4">No recent invoices.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
