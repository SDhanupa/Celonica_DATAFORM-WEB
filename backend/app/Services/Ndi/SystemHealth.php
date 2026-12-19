<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/** Response time, availability and backup/restore success (Proposal §20), from what was measured; null when nothing was. */
class SystemHealth
{
    private const DAYS = 30;
    /** The slowest response in each bucket of request_metrics, in ms; the last bucket is open. */
    private const BUCKETS_MS = [50, 100, 200, 500, 1000, 2000, 5000, null];
    /** How old the last success of a job may be before something is wrong, in hours. */
    private const JOBS = ['backup' => 26, 'restore_test' => 8 * 24, 'reference_sync' => 26, 'quality_scan' => 26, 'insights' => 26];
    private const PROBE_MINUTES = 5;

    public static function summary(): array
    {
        $days = self::DAYS;
        $m = DB::selectOne("SELECT sum(requests) AS requests, sum(errors) AS errors, sum(total_ms) AS ms, " . implode(', ', array_map(fn ($i) => "sum(buckets[$i]) AS b$i", range(1, 8))) . " FROM ndi.request_metrics WHERE hour >= now() - interval '$days days'");
        $requests = (int) $m->requests;
        $seen = 0;
        $p95 = null;
        $slowest = null;
        foreach (self::BUCKETS_MS as $i => $limit) {
            $seen += (int) $m->{'b' . ($i + 1)};
            if ($requests && $seen >= 0.95 * $requests) { $p95 = $limit; $slowest = $limit === null; break; }
        }
        // A check that never ran counts as down: when the whole server is off, nobody is there to record it.
        $probe = DB::selectOne("SELECT count(*) FILTER (WHERE status = 'ok') AS ok, count(*) AS total, least(extract(epoch FROM interval '$days days'), extract(epoch FROM now() - min(started_at))) AS seconds
            FROM ndi.job_runs WHERE job = 'health' AND started_at >= now() - interval '$days days'");
        $expected = $probe->total ? max((int) $probe->total, (int) floor((float) $probe->seconds / (60 * self::PROBE_MINUTES))) : 0;

        $jobs = [];
        $rows = collect(DB::select("SELECT job, max(finished_at) FILTER (WHERE status = 'ok') AS last_ok, count(*) FILTER (WHERE status = 'ok' AND started_at >= now() - interval '$days days') AS ok,
            count(*) FILTER (WHERE status = 'failed' AND started_at >= now() - interval '$days days') AS failed, (array_agg(status ORDER BY id DESC))[1] AS last_status FROM ndi.job_runs WHERE job <> 'health' GROUP BY job"))->keyBy('job');
        foreach (self::JOBS as $job => $hours) {
            $r = $rows[$job] ?? null;
            $jobs[] = ['job' => $job, 'last_ok' => $r->last_ok ?? null, 'ok' => (int) ($r->ok ?? 0), 'failed' => (int) ($r->failed ?? 0), 'last_status' => $r->last_status ?? null,
                'overdue' => !$r || !$r->last_ok || strtotime($r->last_ok) < time() - $hours * 3600];
        }
        return [
            'days' => $days, 'requests' => $requests, 'avg_ms' => $requests ? (int) round($m->ms / $requests) : null, 'p95_ms' => $p95, 'p95_over_5s' => (bool) $slowest,
            'error_pct' => $requests ? round(100 * $m->errors / $requests, 2) : null, 'availability_pct' => $expected ? round(100 * $probe->ok / $expected, 2) : null, 'probes' => (int) $probe->total, 'jobs' => $jobs,
        ];
    }
}
