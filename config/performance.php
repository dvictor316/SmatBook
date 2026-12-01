<?php

return [
    'slow_request_ms' => (int) env('SPB_SLOW_REQUEST_MS', env('APP_ENV', 'production') === 'production' ? 1500 : 0),
    'server_timing_enabled' => (bool) env('SPB_SERVER_TIMING_ENABLED', false),
    'slow_query_summary' => (bool) env('SPB_SLOW_QUERY_SUMMARY', false),
];
