<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/** The approved versions of a Village Development Plan, kept when the plan is reopened after its annual review. */
class PlanVersions
{
    /** An annual report written since the last approval: the review that the next update answers. */
    public static function reviewed(object $plan): bool
    {
        return DB::table('ndi.plan_reports')->where(['plan_id' => $plan->id, 'kind' => 'annual'])->where('created_at', '>=', $plan->approved_at)->exists();
    }

    /** @param array $content the plan as somebody without an account reads it */
    public static function keep(NdiAccess $access, object $plan, array $content, string $reason): void
    {
        // Reports and feedback go on with the plan, so they are read from their own records.
        unset($content['reports'], $content['feedback']);
        $content['plan'] = array_filter((array) $plan, fn ($key) => !str_ends_with($key, '_sub'), ARRAY_FILTER_USE_KEY);
        DB::table('ndi.plan_versions')->insert(['plan_id' => $plan->id, 'version' => $plan->version, 'content' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'approved_by_name' => $plan->approved_by_name, 'approved_at' => $plan->approved_at, 'reason' => $reason, 'replaced_by_sub' => $access->sub, 'replaced_by_name' => $access->name]);
    }

    public static function list(int $planId): array
    {
        return DB::select('SELECT version, approved_by_name, approved_at, reason, replaced_by_name, replaced_at FROM ndi.plan_versions WHERE plan_id = ? ORDER BY version DESC', [$planId]);
    }

    /** A kept version in the form of GET /plans/{id}, for reading only. */
    public static function read(int $planId, int $version): ?object
    {
        $content = DB::table('ndi.plan_versions')->where(['plan_id' => $planId, 'version' => $version])->value('content');
        if ($content === null) return null;
        $content = json_decode($content);
        foreach (['can_edit', 'can_add_project', 'can_report'] as $no) $content->$no = false;
        foreach (['transitions', 'readiness', 'reports_due', 'feedback'] as $none) $content->$none = [];
        $content->reports = PlanProgress::of($planId);
        $content->versions = self::list($planId);
        $content->earlier = true;
        return $content;
    }

    public static function latest(int $planId): ?object
    {
        return self::read($planId, (int) DB::table('ndi.plan_versions')->where('plan_id', $planId)->max('version'));
    }
}
