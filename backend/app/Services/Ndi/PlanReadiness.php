<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * The template of a Village Development Plan as checks: what each section must hold before the community validates the
 * plan and before it is submitted, and what would make it stronger. The sections follow the proposal (§6.1, §8, §12,
 * A4.8), the circular PS/DASA/Circular/7/2025 (§10) and the client's work breakdown (ndi.work_items), which cites the
 * plan form "VDP (suggestions)". The form itself has not been supplied.
 */
class PlanReadiness
{
    /** @return list<array{code:string, section:string, required:bool, met:bool, done:int, of:int}> */
    public static function check(object $plan): array
    {
        $checks = [];
        $add = function (string $code, string $section, bool $required, int $done, int $of) use (&$checks) {
            $checks[] = ['code' => $code, 'section' => $section, 'required' => $required, 'met' => $of > 0 && $done >= $of, 'done' => $done, 'of' => $of];
        };
        $written = fn (?string $text) => (int) (trim((string) $text) !== '');
        $count = fn (string $sql, array $args = []) => (int) DB::scalar($sql, $args ?: [$plan->id]);

        $add('council', 'basics', true, (int) ($plan->cdc_id !== null), 1);
        $add('vision', 'basics', true, $written($plan->vision), 1);
        $add('situation', 'basics', true, $written($plan->baseline_summary), 1);
        $add('participation', 'basics', true, $written($plan->participation_process), 1);
        $add('capitals', 'capitals', true, $count("SELECT count(*) FROM ndi.plan_capital_assessments a JOIN ndi.capitals c ON c.id = a.capital_id AND c.active
            WHERE a.plan_id = ? AND a.score IS NOT NULL AND coalesce(btrim(a.strengths), '') || coalesce(btrim(a.gaps), '') || coalesce(btrim(a.needs), '') <> ''"), DB::table('ndi.capitals')->where('active', true)->count());
        $add('problems', 'issues', true, min(1, $count("SELECT count(*) FROM ndi.plan_issues WHERE plan_id = ? AND kind = 'problem'")), 1);
        $objectives = $count('SELECT count(*) FROM ndi.plan_objectives WHERE plan_id = ?');
        $add('objectives', 'objectives', true, min(1, $objectives), 1);
        if ($objectives) {
            $add('objectives_complete', 'objectives', true, $count("SELECT count(*) FROM ndi.plan_objectives WHERE plan_id = ? AND coalesce(btrim(expected_outcome), '') <> '' AND target_year IS NOT NULL
                AND (responsible_organization_id IS NOT NULL OR coalesce(btrim(responsible_text), '') <> '')"), $objectives);
            $add('objectives_measured', 'objectives', false, $count('SELECT count(*) FROM ndi.plan_objectives WHERE plan_id = ? AND indicator_id IS NOT NULL AND target_value IS NOT NULL'), $objectives);
        }
        // Priority goes to what reduces multidimensional poverty (circular 10.2), by empowerment and by protection (10.3).
        $add('poverty', 'issues', false, min(1, $count('SELECT count(*) FROM ndi.plan_issues WHERE plan_id = ? AND poverty_dimension IS NOT NULL')), 1);
        $add('approaches', 'objectives', false, $count('SELECT count(DISTINCT approach) FROM ndi.plan_objectives WHERE plan_id = ?'), 2);
        $add('projects', 'projects', false, min(1, $count("SELECT count(*) FROM ndi.projects WHERE plan_id = ? AND status <> 'cancelled'")), 1);
        $add('investment', 'projects', false, min(1, $count('SELECT count(*) FROM ndi.project_budget_years y JOIN ndi.projects x ON x.id = y.project_id WHERE x.plan_id = ?')), 1);
        $add('resources', 'basics', false, $written($plan->resource_mobilisation), 1);
        $add('implementation', 'basics', false, $written($plan->implementation_arrangements), 1);
        $add('mel', 'basics', false, $written($plan->mel_framework), 1);
        // What the work breakdown asks for at ACN-010, ACN-016, ACN-012, ACN-015 and ACT-017.
        $steps = PlanSteps::counts($plan);
        foreach (['causes' => ['issues', 'ACN-010'], 'targets' => ['objectives', 'ACN-016'], 'design' => ['projects', 'ACN-012'], 'roles' => ['projects', 'ACN-015'], 'risks' => ['issues', 'ACT-017']] as $code => [$section, $step]) {
            $add($code, $section, false, ...$steps[$step]);
        }
        // Only the members decide (guideline 8.2), and only with a quorum (17.1).
        $add('council_meeting', 'basics', false, $plan->cdc_id ? min(1, $count("SELECT count(*) FROM ndi.cdc_meetings WHERE cdc_id = ? AND status = 'held' AND quorate AND meeting_date >= ?", [$plan->cdc_id, substr((string) $plan->created_at, 0, 10)])) : 0, 1);
        return $checks;
    }

    /** @return list<string> codes of the required checks that are not met */
    public static function missing(object $plan): array
    {
        return array_column(array_filter(self::check($plan), fn ($c) => $c['required'] && !$c['met']), 'code');
    }
}
