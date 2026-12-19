<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;
use Throwable;

/** Records when a background job ran and whether it worked, for the System Performance measures (Proposal §20). */
class JobRun
{
    /** Runs $work and returns its detail array; a failure is recorded and thrown again. */
    public static function record(string $job, callable $work): array
    {
        $id = DB::table('ndi.job_runs')->insertGetId(['job' => $job]);
        try {
            $detail = $work() ?? [];
            DB::table('ndi.job_runs')->where('id', $id)->update(['status' => 'ok', 'finished_at' => now(), 'detail' => json_encode((object) $detail)]);
            return $detail;
        } catch (Throwable $e) {
            DB::table('ndi.job_runs')->where('id', $id)->update(['status' => 'failed', 'finished_at' => now(), 'detail' => json_encode(['error' => mb_substr($e->getMessage(), 0, 500)])]);
            throw $e;
        }
    }
}
