@php
    $issues = $imbalancedEntries ?? collect();
    $unmapped = $unmappedPostings ?? collect();
    $ledgerGap = abs($ledgerDifference ?? 0);
@endphp

@if($ledgerGap >= 0.01 || $issues->isNotEmpty())
    <div class="alert alert-danger mb-3">
        <div class="fw-semibold">Ledger imbalance detected</div>
        <p class="mb-2">Total debit {{ $formatAmount($ledgerDebits ?? 0) }} · Total credit {{ $formatAmount($ledgerCredits ?? 0) }} · Net difference {{ $formatAmount($ledgerGap) }}</p>
        @if($ledgerGap < 0.01)
            <p class="mb-2">The report totals agree because individual posting differences offset each other. Review the entries below.</p>
        @endif
        @if($issues->isNotEmpty())
            <ul class="mb-2 ps-3">
                @foreach($issues as $entry)
                    @php
                        $entryDate = $entry->transaction_date?->toDateString();
                        $source = array_filter([
                            'reference' => $entry->reference,
                            'transaction_type' => $entry->transaction_type,
                            'source_id' => $entry->related_type ? $entry->related_id : null,
                            'source_type' => $entry->related_id ? $entry->related_type : null,
                        ]);
                        if (!isset($source['reference']) && !isset($source['source_id'])) {
                            $source['entry_id'] = $entry->transaction_id;
                        }
                        $sourceUrl = route('general-ledger', array_merge($ledgerContext, $source, ['start_date' => $entryDate, 'end_date' => $entryDate]));
                    @endphp
                    <li>
                        <a href="{{ $sourceUrl }}">{{ $entry->reference ?: 'Posting #'.$entry->transaction_id }}</a>
                        · {{ $entryDate }} · {{ $entry->description ?: $entry->transaction_type }}
                        · Difference {{ $formatAmount(abs((float) $entry->total_debit - (float) $entry->total_credit)) }}
                    </li>
                @endforeach
            </ul>
        @endif
        <details class="small no-print">
            <summary class="fw-semibold">Step-by-step: resolve this imbalance</summary>
            <ol class="mt-2 mb-2 ps-3">
                <li>Open the affected posting and compare its debits, credits, date and branch with the original document.</li>
                <li>Correct the original sale, purchase, payment or opening record. Use Manual Journal for a documented accounting correction.</li>
                <li>Run both reports again for the same date and branch.</li>
            </ol>
            <a href="{{ route('general-ledger', $ledgerContext) }}">Open General Ledger</a>
            · <a href="{{ route('manual-journal') }}">Open Manual Journal</a>
        </details>
    </div>
@endif

@if($unmapped->isNotEmpty())
    <div class="alert alert-warning mb-3">
        <strong>Postings are missing an account assignment</strong>
        <p class="mb-2">These postings are excluded from the account balances. Review each posting against its source document and correct its account assignment in the original screen.</p>
        <a href="{{ route('general-ledger', $ledgerContext + ['account_issue' => 'unmapped']) }}">Review unmapped postings in General Ledger</a>
        · <a href="{{ route('chart-of-accounts') }}">Open Chart of Accounts</a>
    </div>
@endif
