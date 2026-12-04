@if($openings->isNotEmpty())
    <div class="alert alert-warning mt-3">
        <strong>Opening balances awaiting review</strong>
        <p class="mb-1">These saved amounts are excluded from report totals until verified and posted.</p>
        <details class="small">
            <summary>View opening balances</summary>
            <ul class="mb-1">
                @foreach($openings as $opening)
                    <li>{{ $opening['code'] }} · {{ $opening['name'] }} (account #{{ $opening['id'] }}) · {{ $formatOpening($opening['amount']) }}</li>
                @endforeach
            </ul>
            <p class="mb-1">Verify each amount against approved records, then post a dated opening journal once.</p>
            <a href="{{ route('manual-journal') }}">Review opening balances</a>
        </details>
    </div>
@endif
