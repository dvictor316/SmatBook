<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class MeasureRequestPerformance
{
    public const STARTED_AT = 'spb.performance.started_at';

    public const QUERY_COUNT = 'spb.performance.query_count';

    public const QUERY_TIME = 'spb.performance.query_time';

    public const QUERY_GROUPS = 'spb.performance.query_groups';

    public function handle(Request $request, Closure $next)
    {
        $serverTiming = config('performance.server_timing_enabled', false);
        $slowRequestThreshold = (int) config('performance.slow_request_ms', 0);
        if (!$serverTiming && $slowRequestThreshold <= 0) {
            return $next($request);
        }

        $request->attributes->set(self::STARTED_AT, hrtime(true));
        $request->attributes->set(self::QUERY_COUNT, 0);
        $request->attributes->set(self::QUERY_TIME, 0.0);
        $request->attributes->set(self::QUERY_GROUPS, []);

        $response = $next($request);

        $appMilliseconds = (hrtime(true) - $request->attributes->get(self::STARTED_AT)) / 1_000_000;
        $databaseMilliseconds = (float) $request->attributes->get(self::QUERY_TIME, 0);
        $queryCount = (int) $request->attributes->get(self::QUERY_COUNT, 0);

        if ($slowRequestThreshold > 0 && $appMilliseconds >= $slowRequestThreshold && $request->route()?->getName()) {
            $context = [
                'route' => $request->route()->getName(),
                'duration_ms' => round($appMilliseconds, 2),
                'database_ms' => round($databaseMilliseconds, 2),
                'database_queries' => $queryCount,
            ];
            if (config('performance.slow_query_summary', false)) {
                $groups = $request->attributes->get(self::QUERY_GROUPS, []);
                uasort($groups, fn ($a, $b) => $b['count'] <=> $a['count']);
                $context['query_groups'] = array_slice($groups, 0, 12, true);
            }
            Log::warning('Slow request', $context);
        }

        if ($serverTiming && $response instanceof Response) {
            $response->headers->set(
                'Server-Timing',
                sprintf(
                    'app;dur=%.2f, db;dur=%.2f, dbq;desc="%d"',
                    $appMilliseconds,
                    $databaseMilliseconds,
                    $queryCount
                )
            );
        }

        return $response;
    }
}
