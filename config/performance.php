<?php

return [
    // Keep per-query request profiling opt-in. When enabled, Laravel attaches
    // a QueryExecuted listener for every database statement in every request.
    'slow_request_ms' => (int) env('SPB_SLOW_REQUEST_MS', 0),
    'server_timing_enabled' => (bool) env('SPB_SERVER_TIMING_ENABLED', false),
    'slow_query_summary' => (bool) env('SPB_SLOW_QUERY_SUMMARY', false),
];
