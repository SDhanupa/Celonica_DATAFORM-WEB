<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * Where one Village Development Plan stands in the client's work breakdown (ndi.work_items). Nobody types these states:
 * each step that leaves a record is counted from the records ("3 of 8 Capitals assessed"), so a step is never called
 * done because somebody said so. The steps in the workbook of type "task" leave no record of their own; what is
 * known about them are the tasks people were given (ndi.work_tasks).
 */
class PlanSteps
{
    /** @return array<string, array{0:int, 1:int}> work id => [recorded, expected]; 0 expected means there is nothing to count yet */
    public static function counts(object $plan): array
    {
        $since = substr((string) $plan->created_at, 0, 10);
        $c = DB::selectOne(<<<'SQL'
            WITH p AS (SELECT * FROM ndi.projects WHERE plan_id = :plan AND status <> 'cancelled'),
                 o AS (SELECT * FROM ndi.plan_objectives WHERE plan_id = :plan),
                 i AS (SELECT * FROM ndi.plan_issues WHERE plan_id = :plan),
                 m AS (SELECT * FROM ndi.cdc_meetings WHERE cdc_id = :cdc AND status = 'held' AND meeting_date >= :since)
            SELECT (SELECT count(*) FROM p) AS projects, (SELECT count(*) FROM o) AS objectives,
                (SELECT count(*) FROM m WHERE others_present > 0) AS open_meetings, (SELECT count(*) FROM m) AS meetings,
                (SELECT count(*) FROM m WHERE coalesce(btrim(agenda), '') <> '') AS agendas, (SELECT count(*) FROM m WHERE quorate) AS quorate,
                (SELECT count(*) FROM m WHERE coalesce(btrim(decisions), '') <> '' OR EXISTS (SELECT 1 FROM ndi.cdc_decisions d WHERE d.meeting_id = m.id)) AS decided,
                (SELECT count(*) FROM ndi.cdc_members WHERE cdc_id = :cdc AND ended_on IS NULL) AS members,
                (SELECT count(*) FROM ndi.village_profiles WHERE gn_code = :gn AND submitted_at IS NOT NULL) AS profiles,
                (SELECT count(DISTINCT x.profile_section) FROM ndi.observations b JOIN ndi.indicators x ON x.id = b.indicator_id
                    WHERE b.gn_code = :gn AND b.is_current AND b.status NOT IN ('draft','rejected') AND x.profile_section IN ('human','social','financial')) AS people_sections,
                (SELECT count(*) FROM (SELECT 1 FROM ndi.observations b JOIN ndi.indicators x ON x.id = b.indicator_id
                    WHERE b.gn_code = :gn AND b.is_current AND b.status NOT IN ('draft','rejected') AND x.profile_section = 'natural' LIMIT 1) q) AS natural_answers,
                (SELECT count(*) FROM (SELECT 1 FROM ndi.resource_assets a WHERE a.gn_code = :gn AND a.active AND a.status <> 'rejected' AND (a.geom IS NOT NULL OR a.area_geom IS NOT NULL) LIMIT 1) q) AS mapped,
                (SELECT count(*) FROM (SELECT 1 FROM ndi.risk_profiles r WHERE r.gn_code = :gn AND r.active AND r.status <> 'rejected' LIMIT 1) q) AS hazards,
                (SELECT count(*) FROM ndi.plan_capital_assessments a JOIN ndi.capitals k ON k.id = a.capital_id AND k.active WHERE a.plan_id = :plan AND a.score IS NOT NULL
                    AND coalesce(btrim(a.strengths), '') || coalesce(btrim(a.gaps), '') || coalesce(btrim(a.needs), '') <> '') AS capitals,
                (SELECT count(*) FROM ndi.capitals WHERE active) AS capitals_all,
                (SELECT count(DISTINCT kind) FROM i) AS kinds, (SELECT count(*) FROM i WHERE kind = 'problem') AS problems, (SELECT count(*) FROM i WHERE kind = 'risk') AS risks,
                (SELECT count(*) FROM i WHERE kind <> 'opportunity') AS to_explain,
                (SELECT count(*) FROM i WHERE kind <> 'opportunity' AND coalesce(btrim(root_causes), '') <> '' AND coalesce(btrim(affected_groups), '') <> '') AS explained,
                (SELECT count(DISTINCT pillar_id) FROM o) AS pillars, (SELECT count(*) FROM ndi.pillars WHERE active) AS pillars_all,
                (SELECT count(*) FROM o WHERE indicator_id IS NOT NULL AND baseline_value IS NOT NULL) AS measured,
                (SELECT count(*) FROM o WHERE target_value IS NOT NULL AND EXISTS (SELECT 1 FROM ndi.plan_objective_targets t WHERE t.objective_id = o.id)) AS targeted,
                (SELECT count(*) FROM p WHERE EXISTS (SELECT 1 FROM ndi.project_links l WHERE l.project_id = p.id AND l.pillar_id IS NOT NULL) AND EXISTS (SELECT 1 FROM ndi.project_links l WHERE l.project_id = p.id AND l.capital_id IS NOT NULL)) AS linked,
                (SELECT count(*) FROM p WHERE coalesce(btrim(outputs), '') <> '' AND coalesce(btrim(outcomes), '') <> '' AND coalesce(btrim(capital_formation), '') <> '') AS designed,
                (SELECT count(*) FROM p WHERE EXISTS (SELECT 1 FROM ndi.project_activities a WHERE a.project_id = p.id AND a.start_date IS NOT NULL AND a.end_date IS NOT NULL)) AS scheduled,
                (SELECT count(DISTINCT y.year) FROM ndi.project_budget_years y JOIN p ON p.id = y.project_id WHERE y.amount > 0 AND y.year BETWEEN :first AND :last) AS years,
                (SELECT count(*) FROM p WHERE EXISTS (SELECT 1 FROM ndi.project_funding f WHERE f.project_id = p.id)) AS funded,
                (SELECT count(*) FROM p WHERE lead_organization_id IS NOT NULL AND coalesce(btrim(partners), '') <> '' AND reporting_frequency IS NOT NULL) AS assigned,
                (SELECT count(*) FROM p WHERE plan_priority IS NOT NULL) AS ranked,
                (SELECT count(*) FROM ndi.plan_reports WHERE plan_id = :plan AND kind = 'annual') AS reviews,
                (SELECT count(*) FROM ndi.plan_reports WHERE plan_id = :plan AND kind = 'annual' AND coalesce(btrim(missed_targets), '') <> '' AND coalesce(btrim(lessons), '') <> '') AS lessons
            SQL, ['plan' => $plan->id, 'cdc' => $plan->cdc_id, 'since' => $since, 'gn' => $plan->gn_code, 'first' => $plan->period_start, 'last' => $plan->period_end]);
        $c = array_map('intval', (array) $c);
        $any = fn (string $key) => min(1, $c[$key]);
        $text = fn (string $field) => (int) (trim((string) $plan->$field) !== '');
        $of = fn (string $key) => [$c[$key], $c['projects']];
        $reviews = count(self::finishedYears($plan, date('Y-m-d')));
        $seats = $plan->cdc_id ? collect(CdcRules::check(DB::table('ndi.cdcs')->find($plan->cdc_id)))->whereIn('code', ['members', 'executive', 'community']) : collect();
        return [
            'ACN-001' => [$any('open_meetings'), 1],
            'ACT-002' => [$any('problems'), 1], 'ACN-002' => [$any('profiles'), 1],
            'ACT-003' => [$seats->where('state', 'met')->count(), 3], 'ACN-003' => [$any('members'), 1],
            'ACT-004' => [$any('quorate') + $any('decided'), 2], 'ACN-004' => [$c['agendas'], $c['meetings']],
            'ACN-005' => [$text('participation_process'), 1], 'ACN-006' => [$any('mapped'), 1],
            'ACN-007' => [$c['people_sections'], 3], 'ACN-008' => [$any('natural_answers'), 1],
            'ACN-009' => [$c['capitals'], $c['capitals_all']],
            'ACT-008' => [$c['kinds'], 3], 'ACN-010' => [$c['explained'], $c['to_explain']],
            'ACT-009' => [$text('vision') + $any('objectives'), 2],
            'ACT-010' => [$c['pillars'], $c['pillars_all']], 'ACN-011' => $of('linked'), 'ACN-012' => $of('designed'),
            'ACT-012' => $of('scheduled'), 'ACN-013' => [$c['years'], $plan->period_end - $plan->period_start + 1],
            'ACT-013' => [$text('resource_mobilisation'), 1], 'ACN-014' => $of('funded'),
            'ACT-014' => [$text('implementation_arrangements'), 1], 'ACN-015' => $of('assigned'),
            'ACT-015' => [$c['measured'], $c['objectives']], 'ACN-016' => [$c['targeted'], $c['objectives']],
            'ACT-016' => [min($c['reviews'], $reviews), $reviews], 'ACN-017' => [min($c['lessons'], $reviews), $reviews],
            'ACT-017' => [$any('hazards') + $any('risks') + $text('risk_sustainability'), 3], 'ACT-018' => $of('ranked'),
        ];
    }

    /** The calendar years of the plan that have ended since it was first approved: each needs its annual review. @return list<int> */
    public static function finishedYears(object $plan, string $today): array
    {
        if ($plan->first_approved_at === null) return [];
        $first = max((int) $plan->period_start, (int) substr((string) $plan->first_approved_at, 0, 4));
        $last = min((int) $plan->period_end, (int) substr($today, 0, 4) - 1);
        return $last >= $first ? range($first, $last) : [];
    }

    public static function state(int $done, int $of): string
    {
        return $of > 0 && $done >= $of ? 'recorded' : ($done > 0 ? 'partly' : 'none');
    }

    /** A step with parts is recorded when all its parts are, and begun as soon as one of them is. */
    public static function combine(array $states): string
    {
        $seen = array_values(array_unique($states));
        return $seen === ['recorded'] ? 'recorded' : ($seen === ['none'] || !$seen ? 'none' : 'partly');
    }

    /** The processes with their activities and actions, each with its state and the tasks given for it. */
    public static function of(object $plan, array $tasks): array
    {
        $counts = self::counts($plan);
        $tasksOf = collect($tasks)->groupBy('work_id');
        $children = collect(DB::select('SELECT * FROM ndi.work_items ORDER BY sort_order'))->groupBy(fn ($i) => $i->parent_id ?? '');
        $build = function (object $item) use (&$build, $children, $counts, $tasksOf): object {
            $item->children = ($children[$item->work_id] ?? collect())->map($build)->values()->all();
            $item->tasks = ($tasksOf[$item->work_id] ?? collect())->values()->all();
            [$item->done, $item->of] = $counts[$item->work_id] ?? [null, null];
            $states = array_column(array_filter($item->children, fn ($c) => $c->state !== null), 'state');
            if ($item->done !== null) $states[] = self::state($item->done, $item->of);
            $item->state = $states ? self::combine($states) : null;
            return $item;
        };
        return ($children[($children[''] ?? collect())->first()?->work_id] ?? collect())->map($build)->values()->all();
    }
}
