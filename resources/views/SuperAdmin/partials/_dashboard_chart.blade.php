@php
    $chartValues = collect($values)->map(fn ($value) => (float) $value)->values();
@endphp

<div class="plan-dashboard-chart">
    @if($chartValues->contains(fn ($value) => $value !== 0.0))
        <canvas
            data-dashboard-chart="{{ $type }}"
            data-labels="{{ json_encode(collect($labels)->values(), JSON_INVALID_UTF8_SUBSTITUTE) }}"
            data-values="{{ json_encode($chartValues) }}"
            @if($chartIsCurrency ?? false) data-currency @endif
            role="img"
            aria-label="{{ $heading }}"
        ></canvas>
    @else
        <div class="plan-dashboard-chart-empty">
            <i class="fas {{ in_array($type, ['pie', 'doughnut'], true) ? 'fa-chart-pie' : 'fa-chart-column' }}" aria-hidden="true"></i>
            <p>{{ $emptyMessage }}</p>
        </div>
    @endif
</div>

@once
    @push('scripts')
        <script src="{{ asset('js/plan-dashboard-charts.js') }}?v={{ filemtime(public_path('js/plan-dashboard-charts.js')) }}" defer data-navigate-once></script>
    @endpush
@endonce
