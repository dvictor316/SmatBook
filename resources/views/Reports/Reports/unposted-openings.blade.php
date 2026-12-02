@if($openings->isNotEmpty())
    <div class="alert {{ ($reportBalancesVerified ?? false) ? 'alert-info' : 'alert-warning' }} mt-3">
        @if($reportBalancesVerified ?? false)
            <strong>System verified balanced; no adjustment posted.</strong>
            <p class="mb-1">The posted report balances agree. These saved opening amounts remain excluded until reviewed.</p>
        @else
            <strong>Opening balances awaiting review</strong>
            <p class="mb-1">These saved amounts will enter the report totals when an opening journal is posted.</p>
        @endif
        <ul class="mb-0">
            @foreach($openings as $opening)
                <li>{{ $opening['code'] }} · {{ $opening['name'] }} (account #{{ $opening['id'] }}) · {{ $formatOpening($opening['amount']) }}</li>
            @endforeach
        </ul>
        @unless($reportBalancesVerified ?? false)
            <div class="mt-2 small">
                <strong>Administrator action required</strong>
                <ol class="mb-1 ps-3">
                    <li>Verify each amount against the approved opening trial balance or bank statement.</li>
                    <li>Post a dated opening journal to the account and the correct opening equity account.</li>
                    <li>Review the Balance Sheet again to confirm the opening is included once and the accounting equation remains balanced.</li>
                </ol>
                <a href="{{ route('manual-journal') }}">Post an opening journal</a>
            </div>
        @endunless
    </div>
@endif
