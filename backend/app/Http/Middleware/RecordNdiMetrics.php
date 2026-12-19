<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Counts every NDI request and how long it took, per hour (Proposal §20 System Performance). Runs after the response is sent. */
class RecordNdiMetrics
{
    private const LIMITS_MS = [50, 100, 200, 500, 1000, 2000, 5000];

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $ms = (int) round((microtime(true) - (float) $request->server('REQUEST_TIME_FLOAT', microtime(true))) * 1000);
        $bucket = 1;
        foreach (self::LIMITS_MS as $limit) if ($ms > $limit) $bucket++;
        $buckets = array_fill(1, 8, 0);
        $buckets[$bucket] = 1;
        try {
            DB::insert("INSERT INTO ndi.request_metrics (hour, requests, errors, total_ms, buckets) VALUES (date_trunc('hour', now()), 1, ?, ?, ?)
                ON CONFLICT (hour) DO UPDATE SET requests = request_metrics.requests + 1, errors = request_metrics.errors + excluded.errors,
                    total_ms = request_metrics.total_ms + excluded.total_ms, buckets[$bucket] = request_metrics.buckets[$bucket] + 1",
                [$response->getStatusCode() >= 500 ? 1 : 0, $ms, '{' . implode(',', $buckets) . '}']);
        } catch (\Throwable $e) {
            // Measuring must never turn a served request into an error.
            report($e);
        }
    }
}
