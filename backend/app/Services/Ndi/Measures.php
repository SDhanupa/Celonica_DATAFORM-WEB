<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * Monitoring and success measures (Proposal §20) for the whole country or for the pilot areas (§21), with their recorded
 * baselines and approved targets. Every figure is a count or ratio of records that exist; a measure with no source is null, never 0.
 */
class Measures
{
    /** The nine Administration components (Proposal §4). */
    public const COMPONENTS = ['Location', 'Person', 'Organization', 'Goods', 'Services', 'Knowledge', 'Process', 'Time', 'Management'];

    /** Measures that can carry a target: code => [group in figures(), key, unit, which way is better]. */
    public const TARGETABLE = [
        'gn_with_data_pct' => ['coverage', 'gn_with_data_pct', '%', 'higher_better'],
        'gn_with_profile_pct' => ['coverage', 'gn_with_profile_pct', '%', 'higher_better'],
        'components_present' => ['coverage', 'components_present', null, 'higher_better'],
        'verified_pct' => ['data_quality', 'verified_pct', '%', 'higher_better'],
        'source_completeness_pct' => ['data_quality', 'source_completeness_pct', '%', 'higher_better'],
        'error_rate_pct' => ['data_quality', 'error_rate_pct', '%', 'lower_better'],
        'plans_with_cdc' => ['integration', 'plans_with_cdc', null, 'higher_better'],
        'projects_with_sdg_pct' => ['integration', 'projects_with_sdg_pct', '%', 'higher_better'],
        'cdcs_active' => ['integration', 'cdcs_active', null, 'higher_better'],
        'projects_in_vdp_pct' => ['planning', 'projects_in_vdp_pct', '%', 'higher_better'],
        'activities_on_time_pct' => ['implementation', 'activities_on_time_pct', '%', 'higher_better'],
        'spent_pct' => ['financial', 'spent_pct', '%', 'higher_better'],
        'funded_pct' => ['financial', 'funded_pct', '%', 'higher_better'],
        'sdg_on_track_pct' => ['sdg_results', 'on_track_pct', '%', 'higher_better'],
        'availability_pct' => ['system', 'availability_pct', '%', 'higher_better'],
        'avg_ms' => ['system', 'avg_ms', 'ms', 'lower_better'],
        'backups_failed' => ['system', 'backups_failed', null, 'lower_better'],
        'support_hours' => ['system', 'support_hours', 'hours', 'lower_better'],
    ];
    /** Measured for the whole system only. */
    private const NATIONAL_ONLY = ['components_present', 'availability_pct', 'avg_ms', 'backups_failed', 'support_hours'];

    public function __construct(private SdgProgress $progress) {}

    public static function applies(string $measure, string $scope): bool
    {
        return isset(self::TARGETABLE[$measure]) && ($scope === 'national' || !in_array($measure, self::NATIONAL_ONLY, true));
    }

    /** Pilot areas open today. */
    public static function pilotAreas(): array
    {
        return DB::select("SELECT p.*, g.name_en, g.name_si, g.name_ta, g.gn_count FROM ndi.pilot_areas p JOIN ndi.geo_units g ON g.level = p.geo_level AND g.code = p.geo_code WHERE p.started_on <= current_date AND (p.ended_on IS NULL OR p.ended_on > current_date) ORDER BY p.started_on, p.id");
    }

    /**
     * The measures, read without the caller's row limits: they are totals of everything, so a member must see the same numbers as
     * the steward who recorded the baseline. Nothing but counts and sums leaves this method.
     */
    public function figures(string $scope = 'national'): array
    {
        $limited = DB::scalar('SELECT current_user') === 'ndi_web';
        if ($limited) DB::statement('RESET ROLE');
        try {
            return $this->read($scope);
        } finally {
            if ($limited) DB::statement('SET ROLE ndi_web');
        }
    }

    private function read(string $scope): array
    {
        $pilot = $scope === 'pilot';
        $period = Settings::defaultPeriod();
        $verified = "'" . implode("','", Verification::VERIFIED) . "'";
        $match = implode(' OR ', array_map(fn ($level, $column) => "(a.geo_level = '$level' AND a.geo_code = u.$column)", array_keys(NdiAccess::GEO_COLUMN), NdiAccess::GEO_COLUMN));
        $gns = $pilot ? "SELECT u.gn_code FROM ndi.gn_units u WHERE EXISTS (SELECT 1 FROM ndi.pilot_areas a WHERE a.started_on <= current_date AND (a.ended_on IS NULL OR a.ended_on > current_date) AND ($match))" : 'SELECT gn_code FROM ndi.gn_units';
        // Nationally nothing is filtered, so a project without a place still counts; in the pilot its budget counts by the share spent there.
        $in = $pilot ? 'gn_code IN (SELECT gn_code FROM scope)' : 'true';
        $share = $pilot ? '(SELECT coalesce(sum(l.coverage_share), 0) FROM ndi.project_locations l WHERE l.project_id = p.id AND l.gn_code IN (SELECT gn_code FROM scope))' : '1';
        $k = DB::selectOne(<<<SQL
            WITH scope AS MATERIALIZED ($gns),
                 obs AS MATERIALIZED (SELECT id, gn_code, period, status, (source_id IS NOT NULL OR coalesce(source, '') <> '') AS sourced FROM ndi.observations WHERE is_current AND status NOT IN ('rejected','draft') AND $in),
                 proj AS MATERIALIZED (SELECT p.id, p.status, p.plan_id, p.budget, $share AS share FROM ndi.projects p WHERE p.status <> 'cancelled' AND $share > 0)
            SELECT
              (SELECT count(*) FROM scope) AS gn_total,
              (SELECT count(DISTINCT gn_code) FROM obs WHERE period = ?) AS gn_with_data,
              (SELECT count(DISTINCT gn_code) FROM ndi.village_profiles WHERE status IN ('submitted','community_validated','verified') AND $in) AS gn_with_profile,
              (SELECT count(DISTINCT lower(section)) FROM public.administrations) AS components_present,
              (SELECT count(*) FROM obs) AS observations,
              (SELECT count(*) FROM obs WHERE status IN ($verified)) AS observations_verified,
              (SELECT count(*) FROM obs WHERE sourced) AS observations_with_source,
              (SELECT count(*) FROM ndi.quality_flags WHERE status = 'open' AND observation_id IN (SELECT id FROM ndi.observations WHERE $in)) AS open_flags,
              (SELECT count(*) FROM ndi.quality_flags WHERE status = 'confirmed' AND observation_id IN (SELECT id FROM ndi.observations WHERE $in)) AS confirmed_errors,
              (SELECT count(*) FROM ndi.development_plans WHERE $in) AS plans,
              (SELECT count(*) FROM ndi.development_plans WHERE cdc_id IS NOT NULL AND $in) AS plans_with_cdc,
              (SELECT count(*) FROM proj) AS projects,
              (SELECT count(*) FROM proj WHERE plan_id IS NOT NULL) AS projects_in_vdp,
              (SELECT count(*) FROM proj WHERE EXISTS (SELECT 1 FROM ndi.project_links l WHERE l.project_id = proj.id AND l.target_type = 'sdg_target')) AS projects_with_sdg,
              (SELECT count(*) FROM ndi.cdcs WHERE status = 'active' AND $in) AS cdcs_active,
              (SELECT count(*) FROM ndi.project_activities a JOIN proj ON proj.id = a.project_id WHERE a.status = 'completed') AS activities_completed,
              (SELECT count(*) FROM ndi.project_activities a JOIN proj ON proj.id = a.project_id WHERE a.status = 'completed' AND a.end_date IS NOT NULL AND a.completed_on <= a.end_date) AS activities_on_time,
              (SELECT count(*) FROM ndi.project_activities a JOIN proj ON proj.id = a.project_id WHERE a.status NOT IN ('completed','cancelled') AND a.end_date < current_date) AS activities_overdue,
              (SELECT coalesce(sum(budget * share), 0) FROM proj WHERE status IN ('approved','active','completed')) AS budget_approved,
              (SELECT coalesce(sum(e.amount * proj.share), 0) FROM ndi.project_expenditures e JOIN proj ON proj.id = e.project_id) AS expenditure,
              (SELECT coalesce(sum(f.amount * proj.share), 0) FROM ndi.project_funding f JOIN proj ON proj.id = f.project_id WHERE proj.status IN ('approved','active','completed') AND f.status IN ('committed','received')) AS funding_secured,
              (SELECT max(calculated_at) FROM ndi.indicator_results) AS last_aggregation,
              (SELECT max(finished_at) FROM ndi.admin_ref_syncs) AS last_reference_sync,
              (SELECT round((avg(extract(epoch FROM first_answer_at - created_at)) / 3600)::numeric, 1) FROM ndi.support_requests WHERE first_answer_at IS NOT NULL AND created_at >= now() - interval '90 days') AS support_hours
            SQL, [$period]);

        // SDG results: baseline-to-current change judged by each indicator's own direction (never one formula for all).
        $rows = DB::table('ndi.sdg_monitoring as m')->join('ndi.sdg_indicators as si', 'si.id', '=', 'm.sdg_indicator_id')->select('m.*', 'si.direction');
        if ($pilot) $rows->where(function ($any) {
            $any->whereRaw('false');
            foreach (self::pilotAreas() as $a) $any->orWhere(fn ($q) => NdiAccess::insideArea($q, 'm.geo_level', 'm.geo_code', $a->geo_level, $a->geo_code));
        });
        $sdg = ['monitored' => 0];
        foreach ($rows->get() as $row) { $sdg['monitored']++; $st = $this->progress->evaluate($row)['status']; $sdg[$st] = ($sdg[$st] ?? 0) + 1; }

        $ratio = fn ($a, $b) => (float) $b ? round(100 * $a / $b, 1) : null;
        $sdg['on_track_pct'] = $ratio(($sdg['achieved'] ?? 0) + ($sdg['on_track'] ?? 0), $sdg['monitored'] - ($sdg['no_data'] ?? 0) - ($sdg['invalid_setup'] ?? 0));
        $budget = (float) $k->budget_approved;
        $health = SystemHealth::summary();
        $backup = collect($health['jobs'])->whereIn('job', ['backup', 'restore_test']);
        return [
            'period' => $period,
            'coverage' => ['gn_with_data_pct' => $ratio($k->gn_with_data, $k->gn_total), 'gn_with_data' => (int) $k->gn_with_data, 'gn_total' => (int) $k->gn_total,
                'gn_with_profile' => (int) $k->gn_with_profile, 'gn_with_profile_pct' => $ratio($k->gn_with_profile, $k->gn_total), 'components_present' => (int) $k->components_present, 'components_expected' => count(self::COMPONENTS)],
            'data_quality' => ['verified_pct' => $ratio($k->observations_verified, $k->observations), 'source_completeness_pct' => $ratio($k->observations_with_source, $k->observations),
                'open_flags' => (int) $k->open_flags, 'confirmed_errors' => (int) $k->confirmed_errors, 'error_rate_pct' => $ratio($k->confirmed_errors, $k->observations), 'observations' => (int) $k->observations],
            'integration' => ['plans_with_cdc' => (int) $k->plans_with_cdc, 'plans' => (int) $k->plans, 'projects_with_sdg' => (int) $k->projects_with_sdg, 'projects_with_sdg_pct' => $ratio($k->projects_with_sdg, $k->projects), 'cdcs_active' => (int) $k->cdcs_active],
            'planning' => ['projects_in_vdp' => (int) $k->projects_in_vdp, 'projects_in_vdp_pct' => $ratio($k->projects_in_vdp, $k->projects), 'projects' => (int) $k->projects],
            'implementation' => ['activities_on_time_pct' => $ratio($k->activities_on_time, $k->activities_completed), 'activities_completed' => (int) $k->activities_completed, 'activities_overdue' => (int) $k->activities_overdue],
            'financial' => ['budget_approved' => $budget, 'expenditure' => (float) $k->expenditure, 'funding_secured' => (float) $k->funding_secured,
                'funding_gap' => max(0, $budget - (float) $k->funding_secured), 'spent_pct' => $ratio((float) $k->expenditure, $budget), 'funded_pct' => $ratio((float) $k->funding_secured, $budget)],
            'sdg_results' => $sdg,
            'system' => ['last_aggregation' => $k->last_aggregation, 'last_reference_sync' => $k->last_reference_sync, 'support_hours' => $k->support_hours === null ? null : (float) $k->support_hours,
                'backups_failed' => $backup->sum('ok') + $backup->sum('failed') ? $backup->sum('failed') : null] + $health,
        ];
    }

    /** Each measure that can carry a target: its value now, its baseline, its target and how far it has come. */
    public function withTargets(string $scope, array $figures): array
    {
        $saved = DB::table('ndi.measure_targets')->where('scope', $scope)->get()->keyBy('measure');
        $rows = [];
        foreach (self::TARGETABLE as $code => [$group, $key, $unit, $direction]) {
            if (!self::applies($code, $scope)) continue;
            $t = $saved[$code] ?? null;
            $value = $figures[$group][$key] ?? null;
            $rows[] = ['measure' => $code, 'group' => $group, 'unit' => $unit, 'direction' => $direction, 'value' => $value === null ? null : (float) $value,
                'baseline_value' => $t ? (float) $t->baseline_value : null, 'baseline_on' => $t?->baseline_on, 'target_value' => isset($t->target_value) ? (float) $t->target_value : null,
                'target_on' => $t?->target_on, 'decision' => $t?->decision, 'updated_by_name' => $t?->updated_by_name, 'updated_at' => $t?->updated_at]
                + (isset($t->target_value) ? self::progress($value === null ? null : (float) $value, $t, $direction, date('Y-m-d')) : ['progress_pct' => null, 'expected_pct' => null, 'status' => null]);
        }
        return $rows;
    }

    /** The share of the way from baseline to target, judged against the share of the time that has passed. */
    public static function progress(?float $value, object $t, string $direction, string $today): array
    {
        if ($value === null) return ['progress_pct' => null, 'expected_pct' => null, 'status' => 'no_data'];
        [$base, $target] = [(float) $t->baseline_value, (float) $t->target_value];
        $days = fn (string $a, string $b) => (strtotime($b) - strtotime($a)) / 86400;
        $elapsed = min(1.0, max(0.0, $days($t->baseline_on, $today) / max(1, $days($t->baseline_on, $t->target_on))));
        $met = $direction === 'lower_better' ? $value <= $target : $value >= $target;
        $share = abs($target - $base) < 1e-9 ? ($met ? 1.0 : -1.0) : ($value - $base) / ($target - $base);
        return ['progress_pct' => round(100 * max(-1, min(1, $share)), 1), 'expected_pct' => round(100 * $elapsed, 1), 'status' => SdgProgress::judge($met ? 1.0 : min($share, 0.999), $elapsed)];
    }
}
