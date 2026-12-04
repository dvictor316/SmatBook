@php
    $invoiceCompany = \App\Models\Company::find($sale->company_id)
        ?? optional(auth()->user())->company;
    $invoiceLogoPath = (\App\Models\Setting::businessProfile()['invoice_logo'] ?? null)
        ?: (\App\Models\Setting::businessProfile()['site_logo'] ?? null);
    $invoiceLogoUrl = $invoiceLogoPath ? asset($invoiceLogoPath) : null;
    $brandName = $invoiceCompany?->company_name
        ?: $invoiceCompany?->name
        ?: (\App\Models\Setting::businessProfile()['company_name'] ?? null)
        ?: config('app.name', 'SmartProbook');
    $appliedAmount = (float) ($sale->effective_paid ?? $sale->amount_paid ?? $sale->paid ?? 0);
    $changeAmount = (float) ($sale->change_amount ?? 0);
    $tenderedAmount = $appliedAmount + max(0, $changeAmount);
    $balanceDue = (float) ($sale->effective_balance ?? max(0, (float) ($sale->total ?? 0) - $appliedAmount));
    $previousCustomerBalance = max(0, (float) ($previousCustomerBalance ?? 0));
    $customerBalanceDue = round($previousCustomerBalance + $balanceDue, 2);
    $displayStatus = strtolower((string) ($sale->effective_payment_status ?? $sale->payment_status ?? 'unpaid'));
    $paymentDetails = $sale->payment_details;
    if (is_string($paymentDetails)) {
        $paymentDetails = json_decode($paymentDetails, true);
    }
    $paymentDetails = is_array($paymentDetails) ? $paymentDetails : [];
    $splitDetails = $paymentDetails['split'] ?? [];
    $splitDetails = is_array($splitDetails) ? $splitDetails : [];

    $splitLines = [];
    $cashSplitAmount = (float) ($splitDetails['cash'] ?? 0);
    $transferSplitAmount = (float) ($splitDetails['transfer'] ?? 0);
    $cardSplitAmount = (float) ($splitDetails['card'] ?? $splitDetails['pos'] ?? 0);

    if ($cashSplitAmount > 0) {
        $splitLines[] = ['label' => 'Cash', 'amount' => $cashSplitAmount, 'account' => null];
    }
    if ($transferSplitAmount > 0) {
        $splitLines[] = [
            'label' => 'Transfer',
            'amount' => $transferSplitAmount,
            'account' => $paymentDetails['transfer_account_name'] ?? null,
        ];
    }
    if ($cardSplitAmount > 0) {
        $splitLines[] = [
            'label' => 'POS',
            'amount' => $cardSplitAmount,
            'account' => $paymentDetails['card_account_name'] ?? null,
        ];
    }
@endphp

<div class="invoice-card border-0">
    <div class="card-body p-0">
        <div class="invoice-item invoice-item-one pb-3">
            <div class="row align-items-center">
                <div class="col-md-6">
                    <div class="invoice-logo">
                        @if(!empty($sale->company_logo))
                            <img src="{{ asset('storage/' . $sale->company_logo) }}" alt="logo" style="max-height: 70px;">
                        @elseif($invoiceLogoUrl)
                            <img src="{{ $invoiceLogoUrl }}" alt="logo" style="max-height: 70px;">
                        @else
                            <h2 class="text-primary fw-bold mb-0">{{ $brandName }}</h2>
                        @endif
                    </div>
                </div>
                <div class="col-md-6 text-md-end">
                    <div class="invoice-info">
                        <h1 class="{{ ($displayStatus == 'paid') ? 'text-success' : (($displayStatus == 'partial') ? 'text-info' : 'text-danger') }} fw-bold mb-1">
                            {{ strtoupper($displayStatus) }}
                        </h1>
                        <p class="text-muted mb-0">Invoice #{{ $sale->invoice_no ?? $sale->id }}</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="invoice-item invoice-item-date border-top border-bottom py-3 my-4 bg-light-soft">
            <div class="row text-center text-md-start">
                <div class="col-md-4">
                    <p class="mb-0 text-muted small text-uppercase">Issue Date</p>
                    <p class="mb-0 fw-bold">{{ $sale->created_at ? $sale->created_at->format('d M Y') : '---' }}</p>
                </div>
                <div class="col-md-4 text-md-center">
                    <p class="mb-0 text-muted small text-uppercase">Reference</p>
                    <p class="mb-0 fw-bold">{{ $sale->order_number ?? 'N/A' }}</p>
                </div>
                <div class="col-md-4 text-md-end">
                    <p class="mb-0 text-muted small text-uppercase">Customer</p>
                    <p class="mb-0 fw-bold">{{ $sale->display_customer_name }}</p>
                </div>
            </div>
        </div>

        @if(!empty($splitLines))
            <div class="invoice-item border rounded px-3 py-3 mb-4" style="background: #fbfcff;">
                <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
                    <div>
                        <p class="mb-1 text-muted small text-uppercase">Payment Breakdown</p>
                        <h6 class="fw-bold mb-0">Channels used for this receipt</h6>
                    </div>
                    <div class="text-end">
                        <p class="mb-1 text-muted small text-uppercase">Total Applied</p>
                        <h5 class="fw-bold mb-0">₦{{ \App\Support\CompactNumber::format($appliedAmount, 2) }}</h5>
                    </div>
                </div>
                <div class="row mt-3">
                    @foreach($splitLines as $splitLine)
                        <div class="col-md-4 mb-2">
                            <div class="border rounded p-3 h-100 bg-white">
                                <p class="mb-1 text-muted small text-uppercase">{{ $splitLine['label'] }}</p>
                                <h6 class="fw-bold mb-1">₦{{ \App\Support\CompactNumber::format((float) $splitLine['amount'], 2) }}</h6>
                                @if(!empty($splitLine['account']))
                                    <p class="mb-0 text-muted small">{{ $splitLine['account'] }}</p>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="invoice-add-table mt-4">
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr style="background-color: #f8f9fa;">
                            <th style="color: #4b308b; font-weight: 700;">Description</th>
                            <th style="color: #4b308b; font-weight: 700;">Unit Price</th>
                            <th style="color: #4b308b; font-weight: 700;">Qty</th>
                            <th style="color: #4b308b; font-weight: 700;">Discount</th>
                            <th style="color: #4b308b; font-weight: 700;" class="text-end">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($sale->items as $item)
                            @php
                                $soldUnitType = strtolower(trim((string) ($item->unit_type ?? 'unit')));
                                $soldUnitLabel = match ($soldUnitType) {
                                    'carton' => 'ctn',
                                    'roll' => 'roll',
                                    'unit', 'pcs', 'piece', 'pieces', 'sachet' => 'pcs',
                                    default => $soldUnitType !== '' ? $soldUnitType : 'pcs',
                                };
                                $soldQuantity = rtrim(rtrim(number_format((float) ($item->qty ?? $item->quantity ?? 0), 2), '0'), '.');
                            @endphp
                            <tr style="background-color: #fcfcfc;">
                                <td class="text-dark fw-bold">{{ $item->product->name ?? 'Product/Service' }}</td>
                                <td>{{ \App\Support\CompactNumber::format($item->unit_price, 2) }}</td>
                                <td>
                                    <span class="fw-bold">{{ $soldQuantity }}</span>
                                    <span class="text-muted text-uppercase ms-1">{{ $soldUnitLabel }}</span>
                                </td>
                                <td>{{ \App\Support\CompactNumber::format($item->discount, 2) }}%</td>
                                <td class="text-end fw-bold text-dark">{{ \App\Support\CompactNumber::format($item->subtotal, 2) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="text-center text-muted p-4">No items listed.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="row mt-5 align-items-end">
            <div class="col-lg-7">
                <div class="invoice-notes p-3 bg-light rounded border-start border-primary border-4">
                    <h6 class="fw-bold">Notes:</h6>
                    <p class="text-muted small mb-0">{{ $sale->notes ?? 'Thank you for your business.' }}</p>
                </div>
                <div class="mt-4 pt-4">
                    <p class="mb-0 text-muted">Authorised Signature</p>
                    <div class="mt-2" style="border-bottom: 1px solid #ddd; width: 200px;"></div>
                </div>
            </div>

            <div class="col-lg-5">
                <div class="invoice-total-card p-3 border rounded bg-white shadow-sm">
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">Subtotal</span>
                        <span class="fw-bold">{{ \App\Support\CompactNumber::format($sale->items->sum('subtotal'), 2) }}</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2 text-muted">
                        <span>Tax</span>
                        <span>{{ \App\Support\CompactNumber::format($sale->tax ?? 0, 2) }}</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2 text-muted">
                        <span>Amount Tendered</span>
                        <span>{{ \App\Support\CompactNumber::format($tenderedAmount, 2) }}</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2 text-muted">
                        <span>Applied to Sale</span>
                        <span>{{ \App\Support\CompactNumber::format($appliedAmount, 2) }}</span>
                    </div>
                    @foreach($splitLines as $splitLine)
                        <div class="d-flex justify-content-between mb-2 text-muted">
                            <span>
                                {{ $splitLine['label'] }}
                                @if(!empty($splitLine['account']))
                                    <small class="d-block">{{ $splitLine['account'] }}</small>
                                @endif
                            </span>
                            <span>{{ \App\Support\CompactNumber::format((float) $splitLine['amount'], 2) }}</span>
                        </div>
                    @endforeach
                    <div class="d-flex justify-content-between mb-2 text-muted">
                        <span>Change</span>
                        <span>{{ \App\Support\CompactNumber::format($changeAmount, 2) }}</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2 text-muted">
                        <span>Balance Due</span>
                        <span>{{ \App\Support\CompactNumber::format($balanceDue, 2) }}</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2 text-muted">
                        <span>Previous Customer Balance</span>
                        <span>{{ \App\Support\CompactNumber::format($previousCustomerBalance, 2) }}</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2 text-muted">
                        <span>Current Invoice Balance</span>
                        <span>{{ \App\Support\CompactNumber::format($balanceDue, 2) }}</span>
                    </div>
                    <div class="d-flex justify-content-between mb-2 fw-bold">
                        <span>Customer Balance Due</span>
                        <span>{{ \App\Support\CompactNumber::format($customerBalanceDue, 2) }}</span>
                    </div>
                    <hr class="my-2">
                    <div class="d-flex justify-content-between align-items-center">
                        <h4 class="text-primary fw-bold mb-0">Total</h4>
                        <h4 class="text-primary fw-bold mb-0">{{ \App\Support\CompactNumber::format($sale->total, 2) }}</h4>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
