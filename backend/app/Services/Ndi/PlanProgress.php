<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/** The monthly, quarterly and annual progress reports on a Village Development Plan (guideline 10.8). */
class PlanProgress
{
    public const MONTHS = ['monthly' => 1, 'quarterly' => 3, 'annual' => 12];

    /** The calendar month, quarter or year a day falls in. @return array{0:string, 1:string} */
    public static function period(string $kind, string $day): array
    {
        $months = self::MONTHS[$kind];
        [$year, $month] = array_map('intval', explode('-', $day));
        $first = intdiv($month - 1, $months) * $months + 1;
        $from = sprintf('%04d-%02d-01', $year, $first);
        return [$from, date('Y-m-d', strtotime("$from +$months months -1 day"))];
    }

    /** Once approved, a plan is reported on, also while it is being updated after an annual review. */
    public static function inForce(object $plan): bool
    {
        return $plan->first_approved_at !== null;
    }

    /** The last finished period of each kind that has no report, once the plan is in force. */
    public static function due(object $plan): array
    {
        if ($plan->status !== 'active' && ($plan->version < 2 || $plan->status === 'closed')) return [];
        $started = max(substr((string) $plan->first_approved_at, 0, 10), "$plan->period_start-01-01");
        $due = [];
        foreach (self::MONTHS as $kind => $months) {
            [$current] = self::period($kind, date('Y-m-d'));
            [$from, $to] = self::period($kind, date('Y-m-d', strtotime("$current -1 day")));
            if ($to < $started || DB::table('ndi.plan_reports')->where(['plan_id' => $plan->id, 'kind' => $kind, 'period_from' => $from])->exists()) continue;
            $due[] = ['kind' => $kind, 'period_from' => $from, 'period_to' => $to];
        }
        return $due;
    }

    /** What the records say at the end of the period; kept with the report, so later changes do not rewrite it. */
    public static function figures(object $plan, string $from, string $to): array
    {
        $projects = DB::select("SELECT status, count(*) AS n, coalesce(sum(budget), 0) AS budget FROM ndi.projects WHERE plan_id = ? AND access_level = 'public' GROUP BY status ORDER BY status", [$plan->id]);
        $money = DB::selectOne("SELECT coalesce(sum(e.amount) FILTER (WHERE e.spent_on <= ?), 0) AS total, coalesce(sum(e.amount) FILTER (WHERE e.spent_on BETWEEN ? AND ?), 0) AS period
            FROM ndi.project_expenditures e JOIN ndi.projects x ON x.id = e.project_id WHERE x.plan_id = ? AND x.access_level = 'public'", [$to, $from, $to, $plan->id]);
        $year = substr($to, 0, 4);
        // Only published values of public indicators: a report is read by everybody who may read the plan.
        $objectives = DB::select(<<<'SQL'
            SELECT o.id, o.strategic_objective, i.name_en, i.name_si, i.name_ta, i.unit, i.direction, o.target_value, o.target_year, v.value_numeric AS value, v.period,
                   CASE WHEN o.target_year = ? THEN o.target_value ELSE (SELECT t.target_value FROM ndi.plan_objective_targets t WHERE t.objective_id = o.id AND t.year = ?) END AS year_target
            FROM ndi.plan_objectives o LEFT JOIN ndi.indicators i ON i.id = o.indicator_id AND i.access_level = 'public'
            LEFT JOIN LATERAL (
                SELECT x.value_numeric, x.period FROM ndi.observations x
                WHERE x.indicator_id = i.id AND x.gn_code = ? AND x.is_current AND x.status NOT IN ('draft', 'rejected') AND x.access_level = 'public' AND x.value_numeric IS NOT NULL AND left(x.period, 4) <= ?
                ORDER BY x.period DESC LIMIT 1) v ON true
            WHERE o.plan_id = ? ORDER BY o.id
            SQL, [$year, $year, $plan->gn_code, $year, $plan->id]);
        return [
            'projects' => array_map(fn ($p) => ['status' => $p->status, 'count' => (int) $p->n, 'budget' => (float) $p->budget], $projects),
            'budget' => array_sum(array_map(fn ($p) => $p->status === 'cancelled' ? 0.0 : (float) $p->budget, $projects)),
            'spent_total' => (float) $money->total, 'spent_period' => (float) $money->period,
            'meetings' => $plan->cdc_id ? DB::table('ndi.cdc_meetings')->where(['cdc_id' => $plan->cdc_id, 'status' => 'held'])->whereBetween('meeting_date', [$from, $to])->count() : 0,
            'audits' => DB::table('ndi.social_audits as a')->join('ndi.projects as x', 'x.id', '=', 'a.project_id')->where(['x.plan_id' => $plan->id, 'x.access_level' => 'public'])->whereBetween('a.audit_date', [$from, $to])->count(),
            'objectives' => array_map(fn ($o) => ['objective' => $o->strategic_objective, 'name_en' => $o->name_en, 'name_si' => $o->name_si, 'name_ta' => $o->name_ta, 'unit' => $o->unit,
                'value' => $o->value === null ? null : (float) $o->value, 'period' => $o->period, 'target' => $o->name_en === null || $o->target_value === null ? null : (float) $o->target_value, 'target_year' => $o->target_year,
                'year_target' => $o->name_en === null || $o->year_target === null ? null : (float) $o->year_target, 'met' => self::met($o, $year)], $objectives),
        ];
    }

    /** Whether the year's target was reached; null when the year has no target, no value of its own, or the indicator no agreed direction. */
    public static function met(object $o, string $year): ?bool
    {
        if ($o->name_en === null || $o->year_target === null || $o->value === null || substr((string) $o->period, 0, 4) !== $year) return null;
        return match ($o->direction) {
            'higher_better' => (float) $o->value >= (float) $o->year_target,
            'lower_better' => (float) $o->value <= (float) $o->year_target,
            default => null,
        };
    }

    public static function of(int $planId): array
    {
        $rows = DB::select('SELECT id, kind, period_from, period_to, figures, achievements, missed_targets, lessons, issues, next_steps, submitted_by_name, created_at FROM ndi.plan_reports WHERE plan_id = ? ORDER BY period_to DESC, kind', [$planId]);
        foreach ($rows as $r) $r->figures = json_decode($r->figures);
        return $rows;
    }
}
