@php
    $shareButtonClass = $buttonClass ?? 'btn btn-success';
@endphp

<button type="button"
        class="{{ $shareButtonClass }}"
        data-share-receipt-pdf
        data-pdf-url="{{ route('sales.invoice.receipt-pdf', $sale->id) }}"
        data-filename="receipt-{{ $sale->id }}.pdf"
        aria-label="Share receipt PDF on WhatsApp"
        title="Share the receipt as a PDF">
    WhatsApp
</button>
<span class="visually-hidden" data-receipt-share-status role="status" aria-live="polite"></span>

<script>
(() => {
    if (window.receiptPdfShareBound) return;
    window.receiptPdfShareBound = true;

    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-share-receipt-pdf]');
        if (!button || button.disabled) return;

        const status = button.parentElement.querySelector('[data-receipt-share-status]');
        const originalLabel = button.textContent.trim();
        button.disabled = true;
        button.textContent = 'Preparing PDF…';
        if (status) status.textContent = '';

        try {
            const response = await fetch(button.dataset.pdfUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/pdf' },
            });
            if (!response.ok) {
                throw new Error('The receipt PDF could not be generated. Please try again.');
            }

            const pdf = await response.blob();
            if (pdf.type !== 'application/pdf') {
                throw new Error('The server did not return a receipt PDF. Please try again.');
            }

            const file = new File([pdf], button.dataset.filename, { type: 'application/pdf' });
            if (navigator.share && navigator.canShare && navigator.canShare({ files: [file] })) {
                await navigator.share({
                    files: [file],
                    title: 'Sales receipt / invoice',
                });
                if (status) status.textContent = 'Receipt PDF shared.';
            } else {
                const downloadUrl = URL.createObjectURL(pdf);
                const link = document.createElement('a');
                link.href = downloadUrl;
                link.download = button.dataset.filename;
                document.body.appendChild(link);
                link.click();
                link.remove();
                window.setTimeout(() => URL.revokeObjectURL(downloadUrl), 60000);
                if (status) status.textContent = 'Receipt PDF downloaded. Attach it in the customer’s WhatsApp chat.';
                window.alert('Receipt PDF downloaded. Attach it in the customer’s WhatsApp chat.');
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                if (status) status.textContent = error.message || 'Unable to share the receipt PDF.';
                window.alert(error.message || 'Unable to share the receipt PDF.');
            }
        } finally {
            button.disabled = false;
            button.textContent = originalLabel;
        }
    });
})();
</script>
