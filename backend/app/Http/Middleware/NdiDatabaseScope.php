<?php

namespace App\Http\Middleware;

use App\Services\Ndi\NdiAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs an NDI request's database work as the role ndi_web, with the caller's grants in session settings, so the
 * row-level security policies (migration 2026_12_18_000002) check every NDI read and write a second time.
 * Must run after authentication. Settings are session-level and cleared afterwards.
 * "Today" is the Sri Lankan day, in PHP and in the database alike: on UTC, every date entered before 05:30 was refused as future.
 */
class NdiDatabaseScope
{
    private const ZONE = 'Asia/Colombo';

    public function handle(Request $request, Closure $next): Response
    {
        $access = NdiAccess::fromRequest($request);
        $scope = array_map(fn ($g) => ['level' => $g->geo_level, 'code' => $g->geo_code, 'rank' => NdiAccess::ACCESS_RANK[$g->max_access_level] ?? 0], $access->grants());
        DB::select("SELECT set_config('ndi.steward', ?, false), set_config('ndi.scope', ?, false), set_config('ndi.sub', ?, false)", [$access->steward ? '1' : '0', json_encode(array_values($scope)), $access->sub ?? '']);
        date_default_timezone_set(self::ZONE);
        DB::statement("SET TIME ZONE '" . self::ZONE . "'");
        DB::statement('SET ROLE ndi_web');
        // Roll back only what this request left open, never a transaction that was already running.
        $level = DB::transactionLevel();
        try {
            return $next($request);
        } finally {
            date_default_timezone_set(config('app.timezone'));
            try {
                if (DB::transactionLevel() > $level) DB::rollBack($level);
                DB::statement('RESET ROLE');
                DB::statement('RESET TIME ZONE');
                DB::select("SELECT set_config('ndi.steward', '', false), set_config('ndi.scope', '', false), set_config('ndi.sub', '', false)");
            } catch (\Throwable $e) {
                // A broken connection is closed with the request; never mask the original response or error.
                report($e);
            }
        }
    }
}
