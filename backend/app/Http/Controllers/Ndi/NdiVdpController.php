<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\PlanBaseline;
use App\Services\Ndi\PlanProgress;
use App\Services\Ndi\PlanReadiness;
use App\Services\Ndi\PlanSteps;
use App\Services\Ndi\PlanVersions;
use App\Services\Ndi\Sorting;
use App\Services\Ndi\Verification;
use App\Services\Ndi\WorkTasks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Five-Year Village Development Plans 2027–2031 (Proposal §6.1, §8, A4.8).
 *
 * draft → community_validated (by the CDC) → submitted → approved (someone with the approve permission)
 * → active → closed. Content can change only while draft or community-validated; a change after
 * community validation sends the plan back to draft, so what was validated is what gets approved.
 *
 * A plan in force is updated after its annual review (work breakdown ACT-016): whoever approves plans reopens it with a
 * reason, the approved version is kept and stays what the public reads, and the update goes the same way again.
 */
class NdiVdpController extends Controller
{
    public const FLOW = [
        'draft' => ['community_validated'],
        'community_validated' => ['submitted', 'draft'],
        'submitted' => ['approved', 'draft'],
        'approved' => ['active', 'draft'],
        'active' => ['closed', 'draft'],
        'closed' => [],
    ];
    private const EDITABLE = ['draft', 'community_validated'];
    private const PLAN = 'SELECT p.*, u.name_en AS gn_name_en, u.name_si AS gn_name_si, u.name_ta AS gn_name_ta, u.ds_en, u.dis_en, c.name AS cdc_name FROM ndi.development_plans p JOIN ndi.gn_units u ON u.gn_code = p.gn_code LEFT JOIN ndi.cdcs c ON c.id = p.cdc_id WHERE p.id = ?';

    public function index(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['level' => 'nullable|in:province,district,ds,gn', 'code' => 'nullable|string|max:20', 'status' => 'nullable|in:' . implode(',', array_keys(self::FLOW))]);
        $query = DB::table('ndi.development_plans as p')->join('ndi.gn_units as u', 'u.gn_code', '=', 'p.gn_code')
            ->select('p.id', 'p.gn_code', 'p.title', 'p.period_start', 'p.period_end', 'p.status', 'p.access_level', 'p.updated_at', 'u.name_en as gn_name_en', 'u.name_si as gn_name_si', 'u.name_ta as gn_name_ta', 'u.ds_en', 'u.dis_en')
            ->selectRaw('(SELECT count(*) FROM ndi.projects x WHERE x.plan_id = p.id) AS projects')
            ->selectRaw("(SELECT coalesce(sum(x.budget), 0) FROM ndi.projects x WHERE x.plan_id = p.id AND x.status <> 'cancelled') AS budget")
            ->selectRaw('(SELECT count(*) FROM ndi.plan_objectives o WHERE o.plan_id = p.id) AS objectives');
        // While a plan is being updated, the public still finds the version that was approved.
        if (!$access->steward) $query->where(fn ($w) => $w->where(fn ($q) => $access->visiblePlans($q, 'p'))->orWhere(fn ($q) => $q->where('p.access_level', 'public')->where('p.version', '>', 1)));
        if (!empty($data['status'])) $query->where('p.status', $data['status']);
        if (!empty($data['level']) && !empty($data['code'])) $query->where('u.' . NdiAccess::GEO_COLUMN[$data['level']], $data['code']);
        Sorting::by($query, $request, ['title' => 'lower(p.title)', 'gn' => 'u.name_en', 'years' => 'p.period_start', 'status' => Sorting::scale('p.status', 'draft', 'community_validated', 'submitted', 'approved', 'active', 'closed')]);
        $page = $query->orderBy('u.name_en')->orderBy('p.id')->paginate(25);
        $page->getCollection()->transform(function ($p) use ($access) {
            if ($this->canSee($access, $p)) return $p;
            $approved = PlanVersions::latest($p->id);
            return (object) (['title' => $approved->plan->title, 'status' => $approved->plan->status, 'updated_at' => $approved->plan->updated_at, 'objectives' => count($approved->objectives),
                'projects' => count($approved->projects), 'budget' => array_sum(array_map(fn ($x) => (float) $x->budget, $approved->projects))] + (array) $p);
        });
        return response()->json($page);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $plan = DB::selectOne(self::PLAN, [$id]);
        if ($plan && $plan->access_level === 'public' && $plan->version > 1 && !$this->canSee($access, $plan)) return response()->json(PlanVersions::latest($id));
        if (!$plan || !$this->canSee($access, $plan)) return response()->json(['message' => 'Not found.'], 404);

        return response()->json([
            'can_edit' => in_array($plan->status, self::EDITABLE, true) && $access->can('submit', $plan->gn_code, null, $plan->access_level),
            'can_add_project' => $plan->status !== 'closed' && $access->can('submit', $plan->gn_code, null, 'internal'),
            'transitions' => $this->transitionsFor($access, $plan),
            'readiness' => PlanReadiness::check($plan),
            'reports_due' => PlanProgress::due($plan),
            'can_report' => PlanProgress::inForce($plan) && $access->can('submit', $plan->gn_code, null, $plan->access_level),
            'versions' => PlanVersions::list($id),
        ] + $this->content($access, $plan));
    }

    /** One approved version, as it was when the plan was reopened. */
    public function version(Request $request, int $id, int $version): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $plan = DB::selectOne('SELECT * FROM ndi.development_plans WHERE id = ?', [$id]);
        $content = $plan && ($plan->access_level === 'public' || $this->canSee($access, $plan)) ? PlanVersions::read($id, $version) : null;
        return $content ? response()->json($content) : response()->json(['message' => 'Not found.'], 404);
    }

    /** Where the plan stands in the client's work breakdown, with the tasks given for each step to those who may read them. */
    public function steps(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $plan = DB::selectOne('SELECT * FROM ndi.development_plans WHERE id = ?', [$id]);
        if (!$plan || !$this->canSee($access, $plan)) return response()->json(['message' => 'Not found.'], 404);
        $tasks = WorkTasks::query($access)->where(fn ($w) => $w->where('k.plan_id', $id)->orWhere(fn ($q) => $q->whereNull('k.plan_id')->where('k.gn_code', $plan->gn_code)))
            ->orderBy('k.due_date')->orderBy('k.id')->get()->map(fn ($k) => WorkTasks::present($access, $k))->all();
        return response()->json(['processes' => PlanSteps::of($plan, $tasks), 'can_assign' => $plan->status !== 'closed' && $access->can('submit', $plan->gn_code, null, 'internal')]);
    }

    /** Everything the plan says, with the records it draws on. Also what is kept of an approved version. */
    private function content(NdiAccess $access, object $plan): array
    {
        $id = (int) $plan->id;
        $objectives = DB::select(<<<'SQL'
            SELECT o.*, pl.name_en AS pillar_name, i.code AS indicator_code, i.name_en AS indicator_name, i.unit AS indicator_unit, org.name AS responsible_organization,
                   coalesce((SELECT array_agg(oc.capital_id ORDER BY oc.capital_id) FROM ndi.plan_objective_capitals oc WHERE oc.objective_id = o.id), '{}') AS capital_ids,
                   (SELECT count(*) FROM ndi.projects x WHERE x.objective_id = o.id) AS projects
            FROM ndi.plan_objectives o JOIN ndi.pillars pl ON pl.id = o.pillar_id
            LEFT JOIN ndi.indicators i ON i.id = o.indicator_id LEFT JOIN ndi.organizations org ON org.id = o.responsible_organization_id
            WHERE o.plan_id = ? ORDER BY pl.sort_order, o.id
            SQL, [$id]);
        $yearly = collect(DB::select('SELECT t.* FROM ndi.plan_objective_targets t JOIN ndi.plan_objectives o ON o.id = t.objective_id WHERE o.plan_id = ? ORDER BY t.year', [$id]))->groupBy('objective_id');
        foreach ($objectives as $o) {
            $o->capital_ids = array_map('intval', array_filter(explode(',', trim((string) $o->capital_ids, '{}')), 'strlen'));
            $o->yearly_targets = ($yearly[$o->id] ?? collect())->map(fn ($t) => ['year' => $t->year, 'target_value' => $t->target_value])->values()->all();
        }
        $projects = $access->visibleProjects(DB::table('ndi.projects as p'))->where('p.plan_id', $id)->leftJoin('ndi.organizations as org', 'org.id', '=', 'p.lead_organization_id')
            ->orderByRaw('p.plan_priority NULLS LAST')->orderBy('p.code')
            ->get(['p.id', 'p.code', 'p.title', 'p.status', 'p.budget', 'p.currency', 'p.start_date', 'p.end_date', 'p.objective_id', 'p.plan_priority', 'p.outputs', 'p.outcomes', 'p.capital_formation', 'p.partners', 'p.reporting_frequency', 'org.name as lead_organization'])->all();
        $seen = '{' . implode(',', array_column($projects, 'id')) . '}';

        return [
            'plan' => $plan,
            'reports' => PlanProgress::of($id),
            'capitals' => DB::select('SELECT c.id, c.code, c.name_en, c.name_si, c.name_ta, a.score, a.strengths, a.gaps, a.needs, a.evidence, a.assessed_on FROM ndi.capitals c LEFT JOIN ndi.plan_capital_assessments a ON a.capital_id = c.id AND a.plan_id = ? WHERE c.active ORDER BY c.sort_order', [$id]),
            'issues' => DB::select('SELECT i.*, c.name_en AS capital_name FROM ndi.plan_issues i LEFT JOIN ndi.capitals c ON c.id = i.capital_id WHERE i.plan_id = ? ORDER BY i.kind, i.priority, i.id', [$id]),
            'objectives' => $objectives,
            // Section 12 matrix: which Capitals each Pillar's objectives draw on.
            'matrix' => DB::select('SELECT o.pillar_id, oc.capital_id, count(*) AS objectives FROM ndi.plan_objectives o JOIN ndi.plan_objective_capitals oc ON oc.objective_id = o.id WHERE o.plan_id = ? GROUP BY 1, 2', [$id]),
            'projects' => $projects,
            'investment' => DB::select("SELECT y.year, sum(y.amount) AS amount FROM ndi.project_budget_years y JOIN ndi.projects x ON x.id = y.project_id WHERE x.id = ANY (?::bigint[]) AND x.status <> 'cancelled' GROUP BY y.year ORDER BY y.year", [$seen]),
            'funding' => DB::select("SELECT f.source_type, f.status, sum(f.amount) AS amount FROM ndi.project_funding f JOIN ndi.projects x ON x.id = f.project_id WHERE x.id = ANY (?::bigint[]) AND x.status <> 'cancelled' GROUP BY 1, 2 ORDER BY 1, 2", [$seen]),
            'feedback' => DB::select("SELECT * FROM ndi.community_feedback WHERE target_type = 'plan' AND target_id = ? ORDER BY created_at DESC", [$id]),
        ];
    }

    /** Findings of the Village Resource Profile that this plan could address, each tied to the record it comes from (A4.8). */
    public function baseline(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $plan = DB::selectOne('SELECT * FROM ndi.development_plans WHERE id = ?', [$id]);
        if (!$plan || !$this->canSee($access, $plan)) return response()->json(['message' => 'Not found.'], 404);
        return response()->json(PlanBaseline::of($access, $plan) + ['can_edit' => in_array($plan->status, self::EDITABLE, true) && $access->can('submit', $plan->gn_code, null, $plan->access_level)]);
    }

    public function store(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate($this->rules() + ['gn_code' => 'required|string|max:20', 'period_start' => 'nullable|integer|between:2000,2100', 'period_end' => 'nullable|integer|between:2000,2100|gte:period_start']);
        if (!$access->gn($data['gn_code'])) return response()->json(['errors' => ['gn_code' => ['Unknown GN division.']]], 422);
        $grant = $access->grantFor('submit', $data['gn_code'], null, $data['access_level']);
        if (!$grant) return response()->json(['message' => 'You cannot prepare plans for this GN division.'], 403);
        if (!empty($data['cdc_id']) && !DB::table('ndi.cdcs')->where(['id' => $data['cdc_id'], 'gn_code' => $data['gn_code']])->exists()) return response()->json(['errors' => ['cdc_id' => ['This CDC is not registered for the GN division.']]], 422);
        $start = $data['period_start'] ?? 2027;
        if (DB::table('ndi.development_plans')->where(['gn_code' => $data['gn_code'], 'period_start' => $start])->exists()) return response()->json(['message' => 'This GN division already has a plan for this period.'], 409);
        $fields = $this->fields($data) + ['gn_code' => $data['gn_code'], 'period_start' => $start, 'period_end' => $data['period_end'] ?? $start + 4,
            'organization_id' => $grant->organization_id, 'created_by_sub' => $access->sub ?? 'unknown'];
        $id = DB::table('ndi.development_plans')->insertGetId($fields);
        Audit::log($access, 'development_plans', $id, 'create', null, $fields);
        return response()->json(['id' => $id], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate($this->rules());
        return DB::transaction(function () use ($access, $id, $data) {
            $plan = $this->editable($access, $id);
            if ($plan instanceof JsonResponse) return $plan;
            if (!empty($data['cdc_id']) && !DB::table('ndi.cdcs')->where(['id' => $data['cdc_id'], 'gn_code' => $plan->gn_code])->exists()) return response()->json(['errors' => ['cdc_id' => ['This CDC is not registered for the GN division.']]], 422);
            $fields = $this->fields($data) + $this->backToDraft($plan) + ['updated_at' => now()];
            DB::table('ndi.development_plans')->where('id', $id)->update($fields);
            Audit::log($access, 'development_plans', $id, 'update', (array) $plan, $fields);
            return response()->json(['ok' => true]);
        });
    }

    public function transition(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'required|in:' . implode(',', array_keys(self::FLOW)), 'note' => 'nullable|string|max:2000']);
        return DB::transaction(function () use ($access, $id, $data) {
            $plan = DB::selectOne('SELECT * FROM ndi.development_plans WHERE id = ? FOR UPDATE', [$id]);
            if (!$plan) return response()->json(['message' => 'Not found.'], 404);
            if (!in_array($data['status'], $this->transitionsFor($access, $plan), true)) return response()->json(['message' => "You cannot move a $plan->status plan to {$data['status']}."], 403);
            // The community validates a complete plan, because what it validates is what gets approved.
            if (in_array($data['status'], ['community_validated', 'submitted'], true) && $missing = PlanReadiness::missing($plan)) return response()->json(['message' => 'Complete the required sections of the plan first.', 'missing' => $missing], 422);
            $fields = ['status' => $data['status'], 'updated_at' => now()];
            if ($data['status'] === 'approved') $fields += ['approved_by_sub' => $access->sub, 'approved_by_name' => $access->name, 'approved_at' => now(), 'first_approved_at' => $plan->first_approved_at ?? now()];
            if ($data['status'] === 'draft' && in_array($plan->status, ['approved', 'active'], true)) {
                if (mb_strlen(trim((string) ($data['note'] ?? ''))) < 5) return response()->json(['errors' => ['note' => ['Say what the annual review found that the plan has to change.']]], 422);
                // The public goes on reading this version, so it holds only what somebody without an account may see.
                $shown = DB::selectOne(self::PLAN, [$id]);
                PlanVersions::keep($access, $shown, $this->content(new NdiAccess(null, null, false), $shown), trim($data['note']));
                $fields['version'] = $plan->version + 1;
            }
            DB::table('ndi.development_plans')->where('id', $id)->update($fields);
            Audit::log($access, 'development_plans', $id, 'status', ['status' => $plan->status], ['status' => $data['status']], $data['note'] ?? null);
            return response()->json(['ok' => true]);
        });
    }

    public function saveCapital(Request $request, int $id, int $capitalId): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['score' => 'nullable|integer|between:1,5', 'strengths' => 'nullable|string|max:3000', 'gaps' => 'nullable|string|max:3000',
            'needs' => 'nullable|string|max:3000', 'evidence' => 'nullable|string|max:3000', 'assessed_on' => 'nullable|date|before_or_equal:today']);
        if (!DB::table('ndi.capitals')->where(['id' => $capitalId, 'active' => true])->exists()) return response()->json(['message' => 'Unknown capital.'], 404);
        return DB::transaction(function () use ($access, $id, $capitalId, $data) {
            $plan = $this->editable($access, $id);
            if ($plan instanceof JsonResponse) return $plan;
            DB::table('ndi.plan_capital_assessments')->updateOrInsert(['plan_id' => $id, 'capital_id' => $capitalId], $data);
            DB::table('ndi.development_plans')->where('id', $id)->update($this->backToDraft($plan) + ['updated_at' => now()]);
            Audit::log($access, 'plan_capital_assessments', "$id:$capitalId", 'save', null, $data);
            return response()->json(['ok' => true]);
        });
    }

    public function saveIssue(Request $request, int $id, ?int $issueId = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['kind' => 'required|in:problem,opportunity,risk', 'title' => 'required|string|max:300', 'description' => 'nullable|string|max:4000',
            'capital_id' => 'nullable|integer|exists:pgsql.ndi.capitals,id', 'ceycode' => 'nullable|string|max:6', 'priority' => 'required|integer|between:1,99', 'evidence' => 'nullable|string|max:3000',
            'source_kind' => 'nullable|required_with:source_id|in:observation,asset,risk,organization,feedback,capital_gap', 'source_id' => 'nullable|required_with:source_kind|integer',
            'poverty_dimension' => 'nullable|in:living_standard,education,health', 'affected_households' => 'nullable|integer|min:0|max:100000',
            'root_causes' => 'nullable|string|max:4000', 'affected_groups' => 'nullable|string|max:1000']);
        if (!empty($data['ceycode']) && !DB::table('public.administrations')->where('ceycode', $data['ceycode'])->exists()) return response()->json(['errors' => ['ceycode' => ['No Administration factor has this CEYCODE.']]], 422);
        return DB::transaction(function () use ($access, $id, $issueId, $data) {
            $plan = $this->editable($access, $id);
            if ($plan instanceof JsonResponse) return $plan;
            if (!empty($data['source_kind'])) {
                if (!PlanBaseline::ownsSource($plan->gn_code, $data['source_kind'], (int) $data['source_id'])) return response()->json(['errors' => ['source_id' => ['That record does not belong to this GN division.']]], 422);
                if (DB::table('ndi.plan_issues')->where(['plan_id' => $id, 'source_kind' => $data['source_kind'], 'source_id' => $data['source_id']])->when($issueId, fn ($q) => $q->where('id', '<>', $issueId))->exists()) return response()->json(['message' => 'This finding is already in the plan.'], 409);
            }
            if ($issueId) {
                if (!DB::table('ndi.plan_issues')->where(['id' => $issueId, 'plan_id' => $id])->update($data)) return response()->json(['message' => 'Not found.'], 404);
            } else {
                $issueId = DB::table('ndi.plan_issues')->insertGetId($data + ['plan_id' => $id]);
            }
            DB::table('ndi.development_plans')->where('id', $id)->update($this->backToDraft($plan) + ['updated_at' => now()]);
            Audit::log($access, 'plan_issues', $issueId, 'save', null, $data);
            return response()->json(['id' => $issueId]);
        });
    }

    public function saveObjective(Request $request, int $id, ?int $objectiveId = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['pillar_id' => 'required|integer|exists:pgsql.ndi.pillars,id', 'issue_id' => 'nullable|integer', 'baseline' => 'nullable|string|max:3000',
            'strategic_objective' => 'required|string|max:2000', 'expected_outcome' => 'nullable|string|max:2000', 'indicator_id' => 'nullable|integer|exists:pgsql.ndi.indicators,id',
            'target_value' => 'nullable|numeric', 'target_year' => 'nullable|integer|between:2000,2100', 'responsible_organization_id' => 'nullable|integer|exists:pgsql.ndi.organizations,id',
            'baseline_value' => 'nullable|numeric', 'baseline_year' => 'nullable|required_with:baseline_value|integer|between:1990,2100',
            'yearly_targets' => 'nullable|array|max:15', 'yearly_targets.*.year' => 'required|integer|between:2000,2100|distinct', 'yearly_targets.*.target_value' => 'required|numeric',
            'responsible_text' => 'nullable|string|max:300', 'approach' => 'nullable|in:empowerment,protection', 'capital_ids' => 'nullable|array|max:8', 'capital_ids.*' => 'integer|distinct|exists:pgsql.ndi.capitals,id']);
        if (!empty($data['issue_id']) && !DB::table('ndi.plan_issues')->where(['id' => $data['issue_id'], 'plan_id' => $id])->exists()) return response()->json(['errors' => ['issue_id' => ['Choose a problem or opportunity of this plan.']]], 422);
        if ((isset($data['target_value']) || isset($data['baseline_value']) || !empty($data['yearly_targets'])) && empty($data['indicator_id'])) return response()->json(['errors' => ['indicator_id' => ['A target value needs the indicator it is measured by.']]], 422);
        return DB::transaction(function () use ($access, $id, $objectiveId, $data) {
            $plan = $this->editable($access, $id);
            if ($plan instanceof JsonResponse) return $plan;
            $capitals = $data['capital_ids'] ?? [];
            $targets = $data['yearly_targets'] ?? null;
            foreach ($targets ?? [] as $target) {
                if ($target['year'] < $plan->period_start || $target['year'] >= ($data['target_year'] ?? $plan->period_end + 1)) return response()->json(['errors' => ['yearly_targets' => ['Yearly targets lie within the years of the plan, before the target year of the objective.']]], 422);
            }
            unset($data['capital_ids'], $data['yearly_targets']);
            if ($objectiveId) {
                if (!DB::table('ndi.plan_objectives')->where(['id' => $objectiveId, 'plan_id' => $id])->update($data) && !DB::table('ndi.plan_objectives')->where(['id' => $objectiveId, 'plan_id' => $id])->exists()) return response()->json(['message' => 'Not found.'], 404);
                DB::table('ndi.plan_objective_capitals')->where('objective_id', $objectiveId)->delete();
            } else {
                $objectiveId = DB::table('ndi.plan_objectives')->insertGetId($data + ['plan_id' => $id]);
            }
            if ($targets !== null) {
                DB::table('ndi.plan_objective_targets')->where('objective_id', $objectiveId)->delete();
                foreach ($targets as $target) DB::table('ndi.plan_objective_targets')->insert(['objective_id' => $objectiveId, 'year' => $target['year'], 'target_value' => $target['target_value']]);
            }
            foreach ($capitals as $capitalId) DB::table('ndi.plan_objective_capitals')->insert(['objective_id' => $objectiveId, 'capital_id' => $capitalId]);
            DB::table('ndi.development_plans')->where('id', $id)->update($this->backToDraft($plan) + ['updated_at' => now()]);
            Audit::log($access, 'plan_objectives', $objectiveId, 'save', null, $data + ['capital_ids' => $capitals, 'yearly_targets' => $targets]);
            return response()->json(['id' => $objectiveId]);
        });
    }

    /** A progress report on a plan in force. The figures come from the records; people add what they mean (guideline 10.8). */
    public function storeReport(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['kind' => 'required|in:' . implode(',', array_keys(PlanProgress::MONTHS)), 'period_from' => 'required|date_format:Y-m-d|before_or_equal:today',
            'achievements' => 'required|string|max:8000', 'issues' => 'nullable|string|max:8000', 'next_steps' => 'nullable|string|max:8000',
            'missed_targets' => 'nullable|required_if:kind,annual|string|max:8000', 'lessons' => 'nullable|required_if:kind,annual|string|max:8000'],
            ['missed_targets.required_if' => 'Say which targets were missed, or that none were.', 'lessons.required_if' => 'Write down what the year taught.']);
        $plan = DB::table('ndi.development_plans')->find($id);
        if (!$plan || !$this->canSee($access, $plan)) return response()->json(['message' => 'Not found.'], 404);
        if (!$access->can('submit', $plan->gn_code, null, $plan->access_level)) return response()->json(['message' => 'You cannot report on plans for this GN division.'], 403);
        if (!PlanProgress::inForce($plan)) return response()->json(['message' => 'Progress is reported once the plan is approved.'], 409);
        [$from, $to] = PlanProgress::period($data['kind'], $data['period_from']);
        if ($to >= date('Y-m-d')) return response()->json(['errors' => ['period_from' => ['This period has not ended yet.']]], 422);
        if ($to < substr((string) $plan->first_approved_at, 0, 10)) return response()->json(['errors' => ['period_from' => ['The plan was not approved yet in this period.']]], 422);
        $row = ['plan_id' => $id, 'kind' => $data['kind'], 'period_from' => $from, 'period_to' => $to, 'figures' => json_encode(PlanProgress::figures($plan, $from, $to)), 'achievements' => $data['achievements'],
            'issues' => $data['issues'] ?? null, 'next_steps' => $data['next_steps'] ?? null, 'missed_targets' => $data['missed_targets'] ?? null, 'lessons' => $data['lessons'] ?? null, 'submitted_by_sub' => $access->sub, 'submitted_by_name' => $access->name];
        if (!DB::table('ndi.plan_reports')->insertOrIgnore($row)) return response()->json(['message' => 'This period already has a report.'], 409);
        $reportId = DB::table('ndi.plan_reports')->where(['plan_id' => $id, 'kind' => $data['kind'], 'period_from' => $from])->value('id');
        Audit::log($access, 'plan_reports', $reportId, 'create', null, array_diff_key($row, ['figures' => 1]));
        return response()->json(['id' => $reportId], 201);
    }

    public function deleteItem(Request $request, string $kind, int $itemId): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $table = ['issues' => 'plan_issues', 'objectives' => 'plan_objectives'][$kind] ?? abort(404);
        return DB::transaction(function () use ($access, $table, $itemId) {
            $item = DB::table("ndi.$table")->find($itemId);
            if (!$item) return response()->json(['message' => 'Not found.'], 404);
            $plan = $this->editable($access, (int) $item->plan_id);
            if ($plan instanceof JsonResponse) return $plan;
            if ($table === 'plan_objectives' && DB::table('ndi.projects')->where('objective_id', $itemId)->exists()) return response()->json(['message' => 'Projects are linked to this objective; unlink them first.'], 409);
            DB::table("ndi.$table")->where('id', $itemId)->delete();
            DB::table('ndi.development_plans')->where('id', $plan->id)->update($this->backToDraft($plan) + ['updated_at' => now()]);
            Audit::log($access, $table, $itemId, 'delete', (array) $item, null);
            return response()->json(['ok' => true]);
        });
    }

    // ── helpers ──────────────────────────────────────────────────────────────
    private function rules(): array
    {
        return ['title' => 'required|string|max:300', 'cdc_id' => 'nullable|integer', 'vision' => 'nullable|string|max:4000', 'baseline_summary' => 'nullable|string|max:8000',
            'context_history' => 'nullable|string|max:8000', 'participation_process' => 'nullable|string|max:8000', 'resource_mobilisation' => 'nullable|string|max:8000',
            'implementation_arrangements' => 'nullable|string|max:8000', 'mel_framework' => 'nullable|string|max:8000', 'risk_sustainability' => 'nullable|string|max:8000', 'access_level' => 'required|in:public,internal,restricted,confidential'];
    }

    private function fields(array $data): array
    {
        return array_intersect_key($data, array_flip(['title', 'cdc_id', 'vision', 'baseline_summary', 'context_history', 'participation_process', 'resource_mobilisation', 'implementation_arrangements', 'mel_framework', 'risk_sustainability', 'access_level']));
    }

    /** What was validated is what gets approved: content edits after validation reopen the draft. */
    private function backToDraft(object $plan): array
    {
        return $plan->status === 'community_validated' ? ['status' => 'draft'] : [];
    }

    private function editable(NdiAccess $access, int $id): object
    {
        $plan = DB::selectOne('SELECT * FROM ndi.development_plans WHERE id = ? FOR UPDATE', [$id]);
        if (!$plan) return response()->json(['message' => 'Not found.'], 404);
        if (!$access->can('submit', $plan->gn_code, null, $plan->access_level)) return response()->json(['message' => 'You cannot edit plans for this GN division.'], 403);
        if (!in_array($plan->status, self::EDITABLE, true)) return response()->json(['message' => "A $plan->status plan cannot be edited."], 409);
        return $plan;
    }

    private function transitionsFor(NdiAccess $access, object $plan): array
    {
        $allowed = [];
        foreach (self::FLOW[$plan->status] ?? [] as $to) {
            $ok = match ($to) {
                'community_validated' => (function () use ($access, $plan) {
                    $grant = $access->grantFor('verify', $plan->gn_code, null, $plan->access_level);
                    return $grant && ($grant->role === 'steward' || (Verification::TIER_BY_ORG_TYPE[$grant->org_type] ?? null) === 'community_verified');
                })(),
                // An approved plan is reopened by whoever approves plans, and only for what an annual review found.
                'draft' => in_array($plan->status, ['approved', 'active'], true)
                    ? $access->can('approve', $plan->gn_code, null, $plan->access_level) && PlanVersions::reviewed($plan)
                    : $access->can('submit', $plan->gn_code, null, $plan->access_level) || $access->can('approve', $plan->gn_code, null, $plan->access_level),
                'submitted' => $access->can('submit', $plan->gn_code, null, $plan->access_level) || $access->can('approve', $plan->gn_code, null, $plan->access_level),
                default => $access->can('approve', $plan->gn_code, null, $plan->access_level),
            };
            if ($ok) $allowed[] = $to;
        }
        return $allowed;
    }

    private function canSee(NdiAccess $access, object $plan): bool
    {
        return $access->steward || ($plan->access_level === 'public' && in_array($plan->status, ['approved', 'active', 'closed'], true)) || $access->can('view', $plan->gn_code, null, $plan->access_level);
    }
}
