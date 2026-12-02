@php
    $sharePhone = trim((string) ($sale->customer?->phone ?? ''));
    $hasInternationalPhone = str_starts_with($sharePhone, '+') || str_starts_with($sharePhone, '00');
    $sharePhone = preg_replace('/\D+/', '', $sharePhone) ?? '';
    if (str_starts_with($sharePhone, '00')) {
        $sharePhone = substr($sharePhone, 2);
    }
    if (! $hasInternationalPhone || strlen($sharePhone) < 8 || strlen($sharePhone) > 15) {
        $sharePhone = '';
    }

    $shareCurrency = \App\Support\GeoCurrency::currentSymbol();
    $shareItems = collect($sale->items ?? [])->map(function ($item) use ($shareCurrency) {
        $name = $item->product?->name ?? $item->product_name ?? 'Item';
        $quantity = (float) ($item->qty ?? $item->quantity ?? 0);
        $quantityLabel = rtrim(rtrim(\App\Support\CompactNumber::format($quantity, 2), '0'), '.');
        $amount = (float) ($item->total_price ?? $item->subtotal ?? ($quantity * (float) ($item->unit_price ?? 0)));

        return '• '.$name.' × '.$quantityLabel.' — '.$shareCurrency.\App\Support\CompactNumber::format($amount, 2);
    })->all();

    $sharePaid = (float) ($sale->effective_paid ?? $sale->amount_paid ?? $sale->paid ?? 0);
    $shareTotal = (float) ($sale->total ?? 0);
    $shareMessage = implode("\n", array_merge([
        'Sales receipt / invoice',
        'Invoice: '.($sale->invoice_no ?? $sale->id),
        'Receipt: '.($sale->receipt_no ?? $sale->invoice_no ?? $sale->id),
        'Customer: '.($sale->display_customer_name ?? $sale->customer_name ?? 'Customer'),
        'Date: '.optional($sale->created_at)->format('d M Y'),
        'Items:',
    ], $shareItems ?: ['No item lines recorded.'], [
        'Total: '.$shareCurrency.\App\Support\CompactNumber::format($shareTotal, 2),
        'Paid: '.$shareCurrency.\App\Support\CompactNumber::format($sharePaid, 2),
        'Balance due: '.$shareCurrency.\App\Support\CompactNumber::format(max(0, $shareTotal - $sharePaid), 2),
        'Thank you for your business.',
    ]));
    $shareUrl = 'https://wa.me/'.($sharePhone !== '' ? $sharePhone : '').'?text='.rawurlencode($shareMessage);
    $shareButtonClass = $buttonClass ?? 'btn btn-success';
@endphp

<a href="{{ $shareUrl }}"
   target="_blank"
   rel="noopener noreferrer"
   class="{{ $shareButtonClass }}"
   aria-label="Share receipt with customer on WhatsApp"
   title="{{ $sharePhone !== '' ? 'Open WhatsApp with the saved customer number' : 'Open WhatsApp and choose the customer' }}">
    WhatsApp
</a>
