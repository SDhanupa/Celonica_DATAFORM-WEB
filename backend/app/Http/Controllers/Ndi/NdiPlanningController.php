<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\CdcRules;
use App\Services\Ndi\Evidence;
use App\Services\Ndi\FactorTree;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\PlanProgress;
use App\Services\Ndi\Sorting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Development projects (VDP interventions) and the CDC governance register. */
class NdiPlanningController extends Controller
{
    public const PROJECT_FLOW = [
        'proposed' => ['approved', 'cancelled'],
        'approved' => ['active', 'cancelled'],
        'active' => ['paused', 'completed', 'cancelled'],
        'paused' => ['active', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];
    /** The person's number in the council's own register; a national identity number is refused (A4.5, data minimisation). */
    private const PERSON_REF = ['nullable', 'string', 'max:40', 'not_regex:/^([0-9]{9}[vVxX]|[0-9]{12})$/'];
    private const PERSON_REF_MESSAGE = ['person_ref.not_regex' => 'Do not enter a national identity number. Use the person\'s number in the council\'s own register.'];

    // ── Projects ─────────────────────────────────────────────────────────────
    public function projects(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'nullable|in:proposed,approved,active,paused,completed,cancelled', 'level' => 'nullable|in:province,district,ds,gn', 'code' => 'nullable|string|max:20',
            'q' => 'nullable|string|max:80', 'plan_id' => 'nullable|integer', 'organization_id' => 'nullable|integer', 'ceycode' => 'nullable|string|max:6']);
        $areaFilter = !empty($data['level']) && !empty($data['code']);
        $column = $areaFilter ? NdiAccess::GEO_COLUMN[$data['level']] : null;

        $query = DB::table('ndi.projects as p')
            ->leftJoin('ndi.organizations as o', 'o.id', '=', 'p.lead_organization_id')
            ->select('p.*', 'o.name as lead_organization')
            ->selectRaw('(SELECT count(*) FROM ndi.project_locations l WHERE l.project_id = p.id) AS location_count');
        if ($areaFilter) {
            // The budget share that belongs to this area, so area totals never count a project twice.
            $query->selectRaw("(SELECT sum(p.budget * l.coverage_share) FROM ndi.project_locations l JOIN ndi.gn_units u ON u.gn_code = l.gn_code WHERE l.project_id = p.id AND u.$column = ?) AS area_budget", [$data['code']])
                ->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.project_locations as l')->join('ndi.gn_units as u', 'u.gn_code', '=', 'l.gn_code')
                    ->whereColumn('l.project_id', 'p.id')->where("u.$column", $data['code']));
        }
        $access->visibleProjects($query);
        $query->selectRaw('(SELECT coalesce(sum(e.amount), 0) FROM ndi.project_expenditures e WHERE e.project_id = p.id) AS spent')
            ->selectRaw("(SELECT count(*) FROM ndi.project_activities a WHERE a.project_id = p.id AND a.status <> 'cancelled') AS activities")
            ->selectRaw("(SELECT count(*) FROM ndi.project_activities a WHERE a.project_id = p.id AND a.status = 'completed') AS activities_done");
        if (!empty($data['plan_id'])) $query->where('p.plan_id', $data['plan_id']);
        if (!empty($data['organization_id'])) $query->where('p.lead_organization_id', $data['organization_id']);
        if (!empty($data['ceycode'])) $query->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.project_factors as f')->whereColumn('f.project_id', 'p.id')->tap(fn ($f) => FactorTree::within($f, 'f.ceycode', $data['ceycode'])));
        if (!empty($data['status'])) $query->where('p.status', $data['status']);
        if (!empty($data['q'])) $query->where(fn ($w) => $w->where('p.title', 'ilike', '%' . $data['q'] . '%')->orWhere('p.code', 'ilike', $data['q'] . '%'));
        Sorting::by($query, $request, ['title' => 'lower(p.title)', 'status' => 'p.status', 'budget' => 'p.budget', 'start' => 'p.start_date', 'end' => 'p.end_date']);
        return response()->json($query->orderByDesc('p.updated_at')->orderByDesc('p.id')->paginate(25));
    }

    public function project(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $project = DB::selectOne('SELECT p.*, o.name AS lead_organization, d.title AS plan_title, ob.strategic_objective FROM ndi.projects p LEFT JOIN ndi.organizations o ON o.id = p.lead_organization_id LEFT JOIN ndi.development_plans d ON d.id = p.plan_id LEFT JOIN ndi.plan_objectives ob ON ob.id = p.objective_id WHERE p.id = ?', [$id]);
        if (!$project || !$this->canSeeProject($access, $project)) return response()->json(['message' => 'Not found.'], 404);
        $activities = DB::select('SELECT * FROM ndi.project_activities WHERE project_id = ? ORDER BY sort_order, start_date NULLS LAST, id', [$id]);
        $funding = DB::select('SELECT * FROM ndi.project_funding WHERE project_id = ? ORDER BY status DESC, id', [$id]);
        $spent = (float) DB::table('ndi.project_expenditures')->where('project_id', $id)->sum('amount');
        $budget = $project->budget === null ? null : (float) $project->budget;
        $secured = array_sum(array_map(fn ($f) => in_array($f->status, ['committed', 'received'], true) ? (float) $f->amount : 0, $funding));
        $today = date('Y-m-d');
        $live = array_values(array_filter($activities, fn ($a) => $a->status !== 'cancelled'));
        $due = array_filter($live, fn ($a) => $a->end_date && $a->end_date < $today);
        $onTime = array_filter($due, fn ($a) => $a->status === 'completed' && $a->completed_on <= $a->end_date);
        return response()->json([
            // Implementation progress of the project itself; SDG/outcome progress is measured separately (§6.4).
            'progress' => [
                'budget' => $budget, 'spent' => $spent, 'execution_pct' => $budget ? round(100 * $spent / $budget, 1) : null,
                'secured' => $secured, 'funding_gap' => $budget === null ? null : max(0, $budget - $secured),
                'activities' => count($live), 'activities_done' => count(array_filter($live, fn ($a) => $a->status === 'completed')),
                'activities_due' => count($due), 'activities_on_time' => count($onTime),
                'weighted_progress_pct' => $live ? round(array_sum(array_map(fn ($a) => (int) $a->progress_pct, $live)) / count($live), 1) : null,
            ],
            'activities' => $activities,
            'funding' => $funding,
            'expenditures' => DB::select('SELECT e.*, a.title AS activity_title FROM ndi.project_expenditures e LEFT JOIN ndi.project_activities a ON a.id = e.activity_id WHERE e.project_id = ? ORDER BY e.spent_on DESC, e.id DESC', [$id]),
            'budget_years' => DB::select('SELECT year, amount FROM ndi.project_budget_years WHERE project_id = ? ORDER BY year', [$id]),
            'factors' => DB::select('SELECT f.ceycode, a.name_en, a.name_si, a.name_ta, a.section FROM ndi.project_factors f LEFT JOIN public.administrations a ON a.ceycode = f.ceycode WHERE f.project_id = ? ORDER BY f.ceycode', [$id]),
            'audits' => $this->withEvidence($access, 'social_audit', DB::select('SELECT * FROM ndi.social_audits WHERE project_id = ? ORDER BY audit_date DESC', [$id]), NdiAccess::projectSubject($id)),
            'reports' => $this->reports($access, $id),
            'report_due' => $this->reportDue($project),
            'can_review_reports' => $this->canReviewReports($access, $id),
            'evidence' => Evidence::of($access, 'project', [$id], NdiAccess::projectSubject($id)),
            'feedback' => DB::select("SELECT * FROM ndi.community_feedback WHERE target_type = 'project' AND target_id = ? ORDER BY created_at DESC", [$id]),
            'can_edit' => $this->canEditProject($access, $id),
            'project' => $project,
            'locations' => DB::select('SELECT l.*, u.name_en, u.name_si, u.name_ta, u.ds_en, u.dis_en FROM ndi.project_locations l LEFT JOIN ndi.gn_units u ON u.gn_code = l.gn_code WHERE l.project_id = ? ORDER BY u.name_en', [$id]),
            'links' => DB::select('SELECT l.*, coalesce(c.code, p.code) AS code, coalesce(c.name_en, p.name_en) AS name_en, coalesce(c.name_si, p.name_si) AS name_si, coalesce(c.name_ta, p.name_ta) AS name_ta, t.code AS sdg_target_code, t.description_en AS sdg_target_description FROM ndi.project_links l LEFT JOIN ndi.capitals c ON c.id = l.capital_id LEFT JOIN ndi.pillars p ON p.id = l.pillar_id LEFT JOIN ndi.sdg_targets t ON t.id = l.sdg_target_id WHERE l.project_id = ? ORDER BY l.target_type, l.id', [$id]),
            'indicators' => DB::select('SELECT pi.*, i.code, i.name_en, i.name_si, i.name_ta, i.unit, i.value_type, i.direction FROM ndi.project_indicators pi JOIN ndi.indicators i ON i.id = pi.indicator_id WHERE pi.project_id = ? ORDER BY i.code, pi.period', [$id]),
        ]);
    }

    public function saveProject(Request $request, ?int $id = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate([
            'code' => 'required|string|max:40|regex:/^[A-Z0-9_\/-]+$/|unique:pgsql.ndi.projects,code' . ($id ? ",$id" : ''),
            'title' => 'required|string|max:300', 'description' => 'nullable|string|max:5000',
            'status' => 'required|in:proposed,approved,active,paused,completed,cancelled',
            'start_date' => 'nullable|date', 'end_date' => 'nullable|date|after_or_equal:start_date',
            'budget' => 'nullable|numeric|min:0', 'currency' => 'nullable|string|size:3', 'lead_organization_id' => 'nullable|integer|exists:pgsql.ndi.organizations,id',
            'locations' => 'required|array|min:1|max:500', 'locations.*.gn_code' => 'required|string|max:20|distinct', 'locations.*.coverage_share' => 'required|numeric|gt:0|lte:1',
            'links' => 'nullable|array|max:60', 'links.*.target_type' => 'required|in:capital,pillar,sdg_target', 'links.*.target_id' => 'required|integer', 'links.*.relation_type' => 'nullable|in:direct,indirect,enabling',
            'indicators' => 'nullable|array|max:60', 'indicators.*.indicator_id' => 'required|integer|exists:pgsql.ndi.indicators,id',
            'indicators.*.period' => ['required', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/'], 'indicators.*.baseline' => 'nullable|numeric', 'indicators.*.target_value' => 'nullable|numeric', 'indicators.*.achieved_value' => 'nullable|numeric',
            'plan_id' => 'nullable|integer|exists:pgsql.ndi.development_plans,id', 'objective_id' => 'nullable|integer', 'beneficiaries' => 'nullable|integer|min:0',
            'outputs' => 'nullable|string|max:4000', 'outcomes' => 'nullable|string|max:4000', 'capital_formation' => 'nullable|string|max:4000', 'partners' => 'nullable|string|max:2000',
            'reporting_frequency' => 'nullable|in:monthly,quarterly,annual', 'plan_priority' => 'nullable|integer|between:1,99',
            'beneficiary_note' => 'nullable|string|max:1000', 'access_level' => 'nullable|in:public,internal,restricted,confidential',
            'factors' => 'required|array|min:1|max:40', 'factors.*' => 'string|max:6|distinct',
            'budget_years' => 'nullable|array|max:15', 'budget_years.*.year' => 'required|integer|between:2000,2100|distinct', 'budget_years.*.amount' => 'required|numeric|min:0',
        ], ['factors.required' => 'Add at least one Administration factor.', 'locations.required' => 'Add at least one GN division.']);
        if (!empty($data['objective_id']) && !DB::table('ndi.plan_objectives')->where(['id' => $data['objective_id'], 'plan_id' => $data['plan_id'] ?? 0])->exists()) {
            return response()->json(['errors' => ['objective_id' => ['Choose a strategic objective of the linked plan.']]], 422);
        }
        foreach ($data['factors'] as $ceycode) {
            if (!DB::table('public.administrations')->where('ceycode', $ceycode)->exists()) return response()->json(['errors' => ['factors' => ["No Administration factor has the CEYCODE $ceycode."]]], 422);
        }
        if (!empty($data['budget_years']) && isset($data['budget'])) {
            $phased = array_sum(array_column($data['budget_years'], 'amount'));
            if ($phased > (float) $data['budget'] + 0.005) return response()->json(['errors' => ['budget_years' => ['The yearly amounts add up to more than the project budget.']]], 422);
        }
        if (!empty($data['plan_id'])) {
            $planGn = DB::table('ndi.development_plans')->where('id', $data['plan_id'])->value('gn_code');
            if (!in_array($planGn, array_column($data['locations'], 'gn_code'), true)) return response()->json(['errors' => ['plan_id' => ['A plan project must include the plan\'s GN division among its locations.']]], 422);
        }

        $subject = [...$data['factors'], ...array_map('intval', array_column($data['indicators'] ?? [], 'indicator_id'))];
        $share = array_sum(array_column($data['locations'], 'coverage_share'));
        if ($share > 1.00001) return response()->json(['errors' => ['locations' => ['Coverage shares add up to ' . round($share, 4) . '; together they must not exceed 1, or the budget is counted twice.']]], 422);
        foreach ($data['locations'] as $location) {
            if (!$access->gn($location['gn_code'])) return response()->json(['errors' => ['locations' => ["Unknown GN division {$location['gn_code']}."]]], 422);
            if (!$access->can('submit', $location['gn_code'], $subject, 'internal')) return response()->json(['message' => "You cannot plan projects in {$location['gn_code']}."], 403);
        }
        foreach ($data['links'] ?? [] as $link) {
            $table = ['capital' => 'ndi.capitals', 'pillar' => 'ndi.pillars', 'sdg_target' => 'ndi.sdg_targets'][$link['target_type']];
            if (!DB::table($table)->where('id', $link['target_id'])->exists()) return response()->json(['errors' => ['links' => ['Unknown ' . $link['target_type'] . '.']]], 422);
        }

        return DB::transaction(function () use ($access, $data, $id, $subject) {
            $old = $id ? DB::table('ndi.projects')->where('id', $id)->lockForUpdate()->first() : null;
            if ($id && !$old) return response()->json(['message' => 'Not found.'], 404);
            // Editing needs rights over where the project is now, not only over where it is being moved to.
            if ($old && !$this->canEditProject($access, $id)) return response()->json(['message' => 'You cannot update this project.'], 403);
            $from = $old->status ?? null;
            $to = $data['status'];
            if ($old ? ($from !== $to && !in_array($to, self::PROJECT_FLOW[$from], true)) : !in_array($to, ['proposed'], true) && !$access->steward) {
                return response()->json(['errors' => ['status' => [$old ? "A $from project cannot become $to." : 'New projects start as proposed.']]], 422);
            }
            $approvesAll = collect($data['locations'])->every(fn ($l) => $access->can('approve', $l['gn_code'], $subject, 'internal'));
            if ($from !== $to && $to === 'approved' && !$approvesAll) {
                return response()->json(['message' => 'Approving a project needs the approve permission for every GN division it covers.'], 403);
            }

            if (empty($data['plan_id'])) $data['plan_priority'] = null;
            $fields = array_intersect_key($data, array_flip(['code', 'title', 'description', 'outputs', 'outcomes', 'capital_formation', 'partners', 'reporting_frequency', 'plan_priority', 'status', 'start_date', 'end_date', 'budget', 'lead_organization_id', 'plan_id', 'objective_id', 'beneficiaries', 'beneficiary_note']))
                + ['currency' => strtoupper($data['currency'] ?? 'LKR'), 'access_level' => $data['access_level'] ?? 'public', 'plan_id' => $data['plan_id'] ?? null, 'objective_id' => $data['objective_id'] ?? null];
            if ($old) {
                DB::table('ndi.projects')->where('id', $id)->update($fields + ['updated_at' => now()]);
                foreach (['project_locations', 'project_links', 'project_indicators', 'project_factors', 'project_budget_years'] as $child) DB::table("ndi.$child")->where('project_id', $id)->delete();
            } else {
                $id = DB::table('ndi.projects')->insertGetId($fields + ['created_by_sub' => $access->sub ?? 'unknown']);
            }
            foreach ($data['locations'] as $location) DB::table('ndi.project_locations')->insert(['project_id' => $id, 'gn_code' => $location['gn_code'], 'coverage_share' => $location['coverage_share']]);
            foreach ($data['links'] ?? [] as $link) {
                $column = ['capital' => 'capital_id', 'pillar' => 'pillar_id', 'sdg_target' => 'sdg_target_id'][$link['target_type']];
                DB::table('ndi.project_links')->insertOrIgnore(['project_id' => $id, 'target_type' => $link['target_type'], $column => $link['target_id'], 'relation_type' => $link['relation_type'] ?? 'direct']);
            }
            foreach ($data['indicators'] ?? [] as $row) DB::table('ndi.project_indicators')->insertOrIgnore(['project_id' => $id] + array_intersect_key($row, array_flip(['indicator_id', 'period', 'baseline', 'target_value', 'achieved_value'])));
            foreach ($data['factors'] as $ceycode) DB::table('ndi.project_factors')->insert(['project_id' => $id, 'ceycode' => $ceycode]);
            foreach ($data['budget_years'] ?? [] as $row) DB::table('ndi.project_budget_years')->insert(['project_id' => $id, 'year' => $row['year'], 'amount' => $row['amount']]);
            Audit::log($access, 'projects', $id, $old ? 'update' : 'create', $old ? (array) $old : null, $data);
            return response()->json(['id' => $id], $old ? 200 : 201);
        });
    }

    // ── CDC register ─────────────────────────────────────────────────────────
    public function cdcs(Request $request): JsonResponse
    {
        $data = $request->validate(['level' => 'nullable|in:province,district,ds,gn', 'code' => 'nullable|string|max:20']);
        $query = DB::table('ndi.cdcs as c')->leftJoin('ndi.gn_units as u', 'u.gn_code', '=', 'c.gn_code')
            ->select('c.*', 'u.name_en as gn_name_en', 'u.name_si as gn_name_si', 'u.name_ta as gn_name_ta', 'u.ds_en', 'u.dis_en')
            ->selectRaw('(SELECT count(*) FROM ndi.cdc_members m WHERE m.cdc_id = c.id AND m.ended_on IS NULL) AS member_count')
            ->selectRaw("(SELECT max(meeting_date) FROM ndi.cdc_meetings m WHERE m.cdc_id = c.id AND m.status = 'held') AS last_meeting");
        if (!empty($data['level']) && !empty($data['code'])) $query->where('u.' . NdiAccess::GEO_COLUMN[$data['level']], $data['code']);
        $page = $query->orderBy('u.name_en')->paginate(25);
        foreach ($page->items() as $c) $c->rules_not_met = count(array_filter(CdcRules::check($c), fn ($r) => $r['state'] === 'not_met'));
        return response()->json($page);
    }

    public function cdc(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $cdc = DB::selectOne('SELECT c.*, u.name_en AS gn_name_en, u.name_si AS gn_name_si, u.name_ta AS gn_name_ta, u.ds_en, u.dis_en FROM ndi.cdcs c LEFT JOIN ndi.gn_units u ON u.gn_code = c.gn_code WHERE c.id = ?', [$id]);
        if (!$cdc) return response()->json(['message' => 'Not found.'], 404);
        // Member names are personal data: shown only with access to restricted records for this GN.
        $seesMembers = $access->can('view', $cdc->gn_code, null, 'restricted');
        $members = $seesMembers ? DB::select("SELECT m.*, r.code AS role_code, r.name_si AS role_si, r.name_ta AS role_ta, r.responsibility, r.term_months, r.member_group,
                    (m.appointed_on + make_interval(months => r.term_months))::date AS term_ends_on
                FROM ndi.cdc_members m LEFT JOIN ndi.cdc_roles r ON r.id = m.role_id WHERE m.cdc_id = ? ORDER BY m.ended_on NULLS FIRST, m.role", [$id]) : [];
        $absent = $members ? CdcRules::missedInARow($id) : [];
        foreach ($members as $m) { $m->represents = CdcRules::pgArray($m->represents); $m->missed_in_a_row = in_array((int) $m->id, $absent, true); }
        if ($members) Audit::log($access, 'cdc_members', "cdc:$id", 'view', null, ['members' => count($members)]);
        return response()->json([
            'cdc' => $cdc,
            'members_visible' => $seesMembers,
            'members' => $members,
            'rules' => CdcRules::check($cdc),
            'audits_due' => CdcRules::auditsDue($cdc->gn_code)['due'],
            'meetings' => DB::select('SELECT * FROM ndi.cdc_meetings WHERE cdc_id = ? ORDER BY meeting_date DESC, id DESC', [$id]),
            'attendance' => $seesMembers ? DB::select('SELECT a.* FROM ndi.cdc_attendance a JOIN ndi.cdc_meetings m ON m.id = a.meeting_id WHERE m.cdc_id = ?', [$id]) : [],
            'decisions' => DB::select('SELECT d.*, m.meeting_date FROM ndi.cdc_decisions d JOIN ndi.cdc_meetings m ON m.id = d.meeting_id WHERE m.cdc_id = ? ORDER BY m.meeting_date DESC, d.id', [$id]),
            'subcommittees' => DB::select('SELECT s.*, coalesce((SELECT array_agg(sm.member_id) FROM ndi.cdc_subcommittee_members sm WHERE sm.subcommittee_id = s.id), \'{}\') AS member_ids FROM ndi.cdc_subcommittees s WHERE s.cdc_id = ? ORDER BY s.name', [$id]),
            'proposals' => DB::select('SELECT pr.*, p.code AS project_code FROM ndi.cdc_proposals pr LEFT JOIN ndi.projects p ON p.id = pr.project_id WHERE pr.cdc_id = ? ORDER BY pr.submitted_on DESC, pr.id DESC', [$id]),
            'audits' => $this->withEvidence($access, 'social_audit', DB::select("SELECT a.*, p.code AS project_code FROM ndi.social_audits a LEFT JOIN ndi.projects p ON p.id = a.project_id
                WHERE a.cdc_id = ? OR (p.access_level = 'public' AND EXISTS (SELECT 1 FROM ndi.project_locations l WHERE l.project_id = p.id AND l.gn_code = ?)) ORDER BY a.audit_date DESC, a.id DESC LIMIT 200", [$id, $cdc->gn_code])),
            'organizations' => DB::select("SELECT id, name, org_type, activity_status, status FROM ndi.community_organizations WHERE cdc_id = ? AND active AND access_level = 'public' ORDER BY name", [$id]),
            'plans' => DB::select('SELECT id, title, status, period_start, period_end FROM ndi.development_plans WHERE cdc_id = ? ORDER BY period_start DESC', [$id]),
            'can_edit' => $access->can('submit', $cdc->gn_code, null, 'restricted'),
            'can_verify_roles' => $access->can('verify', $cdc->gn_code, null, 'restricted'),
            'can_record' => $access->can('submit', $cdc->gn_code, null, 'internal'),
            'can_decide' => $access->can('approve', $cdc->gn_code, null, 'internal') || $access->can('verify', $cdc->gn_code, null, 'internal'),
            'can_close_audit' => $access->can('verify', $cdc->gn_code, null, 'internal'),
        ] + NdiCouncilController::of($access, $cdc));
    }

    public function storeCdc(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['gn_code' => 'required|string|max:20', 'name' => 'required|string|max:300', 'established_on' => 'nullable|date|before_or_equal:today', 'status' => 'required|in:proposed,active,inactive']);
        if (!$access->gn($data['gn_code'])) return response()->json(['errors' => ['gn_code' => ['Unknown GN division.']]], 422);
        if (!$access->can('submit', $data['gn_code'], null, 'internal')) return response()->json(['message' => 'You cannot register a CDC for this GN division.'], 403);
        if (DB::table('ndi.cdcs')->where(['gn_code' => $data['gn_code'], 'name' => $data['name']])->exists()) return response()->json(['message' => 'This CDC is already registered.'], 409);
        $id = DB::table('ndi.cdcs')->insertGetId($data);
        Audit::log($access, 'cdcs', $id, 'create', null, $data);
        return response()->json(DB::table('ndi.cdcs')->find($id), 201);
    }

    public function storeCdcMember(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $cdc = DB::table('ndi.cdcs')->find($id);
        if (!$cdc) return response()->json(['message' => 'Not found.'], 404);
        if (!$access->can('submit', $cdc->gn_code, null, 'restricted')) return response()->json(['message' => 'You cannot edit this CDC.'], 403);
        $data = $request->validate(['member_name' => 'required|string|max:200', 'role_id' => 'nullable|integer', 'role' => 'nullable|required_without:role_id|string|max:120', 'person_ref' => self::PERSON_REF,
            'appointed_on' => 'nullable|date|before_or_equal:today', 'resident' => 'nullable|boolean', 'letter_on' => 'nullable|date|before_or_equal:today' . ($request->filled('appointed_on') ? '|after_or_equal:appointed_on' : ''), 'letter_ref' => 'nullable|string|max:100'] + NdiCouncilController::personRules(), self::PERSON_REF_MESSAGE + NdiCouncilController::LETTER_MESSAGE);
        $role = null;
        if (!empty($data['role_id'])) {
            $role = DB::table('ndi.cdc_roles')->where(['id' => $data['role_id'], 'active' => true])->first();
            if (!$role) return response()->json(['errors' => ['role_id' => ['Choose a position from the list.']]], 422);
            $data['role'] = $role->name_en;
        }
        if ($error = NdiCouncilController::wrongGroup($role->member_group ?? null, $data['represents'] ?? [])) return $error;
        if ($why = CdcRules::obstacle($id, $role, $data)) return response()->json(['message' => $why], 409);
        $data['represents'] = CdcRules::toPg($data['represents'] ?? []);
        if (!empty($data['person_ref']) && DB::table('ndi.cdc_members')->where(['cdc_id' => $id, 'person_ref' => $data['person_ref'], 'role' => $data['role']])->whereNull('ended_on')->exists()) return response()->json(['message' => 'This person already holds this position.'], 409);
        $memberId = DB::table('ndi.cdc_members')->insertGetId(['cdc_id' => $id, 'role_status' => 'proposed'] + $data);
        Audit::log($access, 'cdc_members', $memberId, 'create', null, ['cdc_id' => $id, 'role' => $data['role']]);
        return response()->json(DB::table('ndi.cdc_members')->find($memberId), 201);
    }

    public function updateCdcMember(Request $request, int $memberId): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $member = DB::selectOne('SELECT m.*, c.gn_code, r.member_group FROM ndi.cdc_members m JOIN ndi.cdcs c ON c.id = m.cdc_id LEFT JOIN ndi.cdc_roles r ON r.id = m.role_id WHERE m.id = ?', [$memberId]);
        if (!$member) return response()->json(['message' => 'Not found.'], 404);
        $data = $request->validate(['role_status' => 'nullable|in:proposed,verified', 'ended_on' => 'nullable|date|before_or_equal:today', 'end_reason' => 'nullable|required_with:ended_on|in:' . implode(',', array_keys(CdcRules::END_REASONS)), 'end_note' => 'nullable|string|max:2000',
            'person_ref' => self::PERSON_REF, 'resident' => 'nullable|boolean', 'letter_on' => 'nullable|date|before_or_equal:today' . ($member->appointed_on ? "|after_or_equal:$member->appointed_on" : ''), 'letter_ref' => 'nullable|string|max:100'] + NdiCouncilController::personRules(), self::PERSON_REF_MESSAGE + NdiCouncilController::LETTER_MESSAGE);
        if (isset($data['role_status']) && $data['role_status'] !== $member->role_status && !$access->can('verify', $member->gn_code, null, 'restricted')) {
            return response()->json(['message' => 'Only a verifier can confirm a CDC position against the official guideline.'], 403);
        }
        $ending = !empty($data['ended_on']);
        $removal = $ending && CdcRules::END_REASONS[$data['end_reason']];
        $details = array_diff_key($data, array_flip(['role_status', 'ended_on', 'end_reason', 'end_note']));
        if (($details || ($ending && !$removal)) && !$access->can('submit', $member->gn_code, null, 'restricted')) return response()->json(['message' => 'You cannot edit this CDC.'], 403);
        if ($ending) {
            if ($member->ended_on) return response()->json(['message' => 'This membership has already ended.'], 409);
            if ($removal && !$access->can('verify', $member->gn_code, null, 'restricted')) return response()->json(['message' => 'Only the Divisional Coordinating Committee can end a membership for this reason (guideline 18.1).'], 403);
            if ($data['end_reason'] === 'moved_away' && $member->member_group !== 'community') return response()->json(['errors' => ['end_reason' => ['Moving away ends only the membership of a community representative (guideline 18.2).']]], 422);
            if ($data['end_reason'] === 'absent' && !in_array($memberId, CdcRules::missedInARow((int) $member->cdc_id), true)) return response()->json(['errors' => ['end_reason' => ['The attendance records do not show three meetings in a row missed without notice (guideline 18.2).']]], 422);
        } else {
            unset($data['ended_on'], $data['end_reason'], $data['end_note']);
        }
        if ($error = NdiCouncilController::wrongGroup($member->member_group, $data['represents'] ?? [])) return $error;
        if (array_key_exists('represents', $data)) $data['represents'] = CdcRules::toPg($data['represents'] ?? []);
        if (($data['resident'] ?? null) === false && $member->member_group === 'community') return response()->json(['errors' => ['resident' => ['A community representative must live in this GN division (guideline 5.3).']]], 422);
        if (!empty($data['ended_on']) && $member->appointed_on && $data['ended_on'] < $member->appointed_on) return response()->json(['errors' => ['ended_on' => ['The end date is before the appointment.']]], 422);
        DB::table('ndi.cdc_members')->where('id', $memberId)->update($data + ['updated_at' => now()]);
        Audit::log($access, 'cdc_members', $memberId, 'update', ['role_status' => $member->role_status, 'ended_on' => $member->ended_on, 'person_ref' => $member->person_ref], $data);
        return response()->json(DB::table('ndi.cdc_members')->find($memberId));
    }

    public function storeCdcMeeting(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $cdc = DB::table('ndi.cdcs')->find($id);
        if (!$cdc) return response()->json(['message' => 'Not found.'], 404);
        if (!$access->can('submit', $cdc->gn_code, null, 'internal')) return response()->json(['message' => 'You cannot edit this CDC.'], 403);
        $saved = $this->saveMeeting($request, $access, $cdc, null);
        return is_int($saved) ? response()->json(DB::table('ndi.cdc_meetings')->find($saved), 201) : $saved;
    }

    /** Records what happened at a planned meeting, or corrects a meeting. */
    public function updateCdcMeeting(Request $request, int $meetingId): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $meeting = DB::table('ndi.cdc_meetings')->find($meetingId);
        if (!$meeting) return response()->json(['message' => 'Not found.'], 404);
        $cdc = DB::table('ndi.cdcs')->find($meeting->cdc_id);
        if (!$access->can('submit', $cdc->gn_code, null, 'internal')) return response()->json(['message' => 'You cannot edit this CDC.'], 403);
        $saved = $this->saveMeeting($request, $access, $cdc, $meeting);
        return is_int($saved) ? response()->json(DB::table('ndi.cdc_meetings')->find($saved)) : $saved;
    }

    /** A meeting is planned (guideline 16.2), then held with its attendance and quorum (17.1), or cancelled. */
    private function saveMeeting(Request $request, NdiAccess $access, object $cdc, ?object $old): JsonResponse|int
    {
        $status = $request->validate(['status' => 'nullable|in:planned,held,cancelled'])['status'] ?? 'held';
        $when = ['planned' => '|after_or_equal:today', 'held' => '|before_or_equal:today', 'cancelled' => ''][$status];
        $data = $request->validate(['meeting_date' => "required|date$when", 'kind' => 'nullable|in:regular,special', 'start_time' => 'nullable|date_format:H:i',
            'venue' => 'nullable|string|max:300', 'venue_type' => 'nullable|in:community_hall,school,society_hall,multipurpose,government,temporary,other', 'others_present' => 'nullable|integer|min:0|max:100000',
            'agenda' => 'nullable|string|max:5000', 'decisions' => 'nullable|string|max:5000', 'responsible' => 'nullable|string|max:300', 'attendance' => 'nullable|array|max:60', 'attendance.*' => 'in:present,excused,absent']);
        $attendance = $data['attendance'] ?? null;
        unset($data['attendance']);
        $data = ['status' => $status, 'kind' => $data['kind'] ?? 'regular'] + $data;
        if ($old && $old->status !== 'planned' && $status !== $old->status) return response()->json(['message' => 'Only a planned meeting can be held or cancelled.'], 409);
        $members = [];
        if ($attendance !== null) {
            if ($status !== 'held') return response()->json(['errors' => ['attendance' => ['Attendance is recorded once the meeting has been held.']]], 422);
            if (!$access->can('submit', $cdc->gn_code, null, 'restricted')) return response()->json(['message' => 'Attendance names the members, which is outside your access.'], 403);
            $members = CdcRules::current((int) $cdc->id, $data['meeting_date']);
            if (array_diff(array_keys($attendance), array_map(fn ($m) => (int) $m->id, $members))) return response()->json(['errors' => ['attendance' => ['Choose people who were members on the day of the meeting.']]], 422);
            $data += CdcRules::quorum($members, $attendance);
            if ($old && !$data['quorate'] && DB::table('ndi.cdc_decisions')->where('meeting_id', $old->id)->exists()) return response()->json(['message' => 'Decisions of this meeting are already being followed up, so it cannot be recorded without a quorum.'], 409);
        }
        return DB::transaction(function () use ($access, $cdc, $old, $data, $attendance, $members) {
            $id = $old ? (int) $old->id : (int) DB::table('ndi.cdc_meetings')->insertGetId(['cdc_id' => $cdc->id] + $data);
            if ($old) DB::table('ndi.cdc_meetings')->where('id', $id)->update($data);
            if ($attendance !== null) {
                DB::table('ndi.cdc_attendance')->where('meeting_id', $id)->delete();
                DB::table('ndi.cdc_attendance')->insert(array_map(fn ($m) => ['meeting_id' => $id, 'member_id' => $m->id, 'attendance' => $attendance[$m->id] ?? 'absent'], $members));
            }
            Audit::log($access, 'cdc_meetings', $id, $old ? 'update' : 'create', $old ? (array) $old : null, $data);
            return $id;
        });
    }

    // ── Project implementation records ──────────────────────────────────────
    public function saveActivity(Request $request, int $projectId, ?int $activityId = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$this->canEditProject($access, $projectId)) return response()->json(['message' => 'You cannot update this project.'], 403);
        $data = $request->validate(['title' => 'required|string|max:300', 'responsible' => 'nullable|string|max:300', 'start_date' => 'nullable|date', 'end_date' => 'nullable|date|after_or_equal:start_date',
            'status' => 'required|in:planned,in_progress,completed,delayed,cancelled', 'progress_pct' => 'required|integer|between:0,100', 'completed_on' => 'nullable|date|before_or_equal:today', 'sort_order' => 'nullable|integer|min:0']);
        if ($data['status'] === 'completed') {
            $data['completed_on'] = $data['completed_on'] ?? date('Y-m-d');
            $data['progress_pct'] = 100;
        } else {
            $data['completed_on'] = null;
        }
        $data['sort_order'] = $data['sort_order'] ?? 0;
        if ($activityId) {
            $old = DB::table('ndi.project_activities')->where(['id' => $activityId, 'project_id' => $projectId])->first();
            if (!$old) return response()->json(['message' => 'Not found.'], 404);
            DB::table('ndi.project_activities')->where('id', $activityId)->update($data);
        } else {
            $old = null;
            $activityId = DB::table('ndi.project_activities')->insertGetId($data + ['project_id' => $projectId]);
        }
        Audit::log($access, 'project_activities', $activityId, $old ? 'update' : 'create', $old ? (array) $old : null, $data);
        return response()->json(DB::table('ndi.project_activities')->find($activityId), $old ? 200 : 201);
    }

    public function saveFunding(Request $request, int $projectId, ?int $fundingId = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$this->canEditProject($access, $projectId)) return response()->json(['message' => 'You cannot update this project.'], 403);
        $data = $request->validate(['source_type' => 'required|in:central_government,provincial_council,local_authority,community,donor,private,ngo,other', 'funder' => 'required|string|max:300',
            'contribution_type' => 'required|in:cash,in_kind,labour', 'amount' => 'required|numeric|min:0', 'status' => 'required|in:pledged,committed,received', 'received_on' => 'nullable|date|before_or_equal:today']);
        $data['received_on'] = $data['status'] === 'received' ? ($data['received_on'] ?? date('Y-m-d')) : null;
        if ($fundingId) {
            $old = DB::table('ndi.project_funding')->where(['id' => $fundingId, 'project_id' => $projectId])->first();
            if (!$old) return response()->json(['message' => 'Not found.'], 404);
            DB::table('ndi.project_funding')->where('id', $fundingId)->update($data);
        } else {
            $old = null;
            $fundingId = DB::table('ndi.project_funding')->insertGetId($data + ['project_id' => $projectId]);
        }
        Audit::log($access, 'project_funding', $fundingId, $old ? 'update' : 'create', $old ? (array) $old : null, $data);
        return response()->json(DB::table('ndi.project_funding')->find($fundingId), $old ? 200 : 201);
    }

    /** Expenditure is append-only: a mistake is corrected with a reversing entry noted in the description. */
    public function storeExpenditure(Request $request, int $projectId): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$this->canEditProject($access, $projectId)) return response()->json(['message' => 'You cannot update this project.'], 403);
        $data = $request->validate(['spent_on' => 'required|date|before_or_equal:today', 'amount' => 'required|numeric|gt:0', 'description' => 'required|string|max:1000',
            'reference' => 'nullable|string|max:80', 'activity_id' => 'nullable|integer']);
        if (!empty($data['activity_id']) && !DB::table('ndi.project_activities')->where(['id' => $data['activity_id'], 'project_id' => $projectId])->exists()) return response()->json(['errors' => ['activity_id' => ['Choose an activity of this project.']]], 422);
        $project = DB::table('ndi.projects')->find($projectId);
        if (in_array($project->status, ['proposed', 'cancelled'], true)) return response()->json(['message' => "Spending cannot be recorded on a $project->status project."], 409);
        $id = DB::table('ndi.project_expenditures')->insertGetId($data + ['project_id' => $projectId, 'recorded_by_sub' => $access->sub ?? 'unknown', 'recorded_by_name' => $access->name]);
        Audit::log($access, 'project_expenditures', $id, 'create', null, $data);
        return response()->json(DB::table('ndi.project_expenditures')->find($id), 201);
    }

    /** The last finished period of the agreed reporting frequency that no report covers, once the project has started (work breakdown ACN-015). */
    private function reportDue(object $project): ?array
    {
        if ($project->status !== 'active' || !$project->reporting_frequency) return null;
        [$current] = PlanProgress::period($project->reporting_frequency, date('Y-m-d'));
        [$from, $to] = PlanProgress::period($project->reporting_frequency, date('Y-m-d', strtotime("$current -1 day")));
        if ($to < ($project->start_date ?? substr((string) $project->created_at, 0, 10))) return null;
        $covered = DB::table('ndi.project_reports')->where('project_id', $project->id)->where('status', '<>', 'returned')->where('period_from', '<=', $to)->where('period_to', '>=', $to)->exists();
        return $covered ? null : ['period_from' => $from, 'period_to' => $to];
    }

    // ── Progress reports (Proposal §6.2): submitted by the implementer, accepted by someone else ──
    public function storeReport(Request $request, int $projectId): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$this->canEditProject($access, $projectId)) return response()->json(['message' => 'You cannot report on this project.'], 403);
        $data = $request->validate(['period_from' => 'required|date', 'period_to' => 'required|date|after_or_equal:period_from|before_or_equal:today', 'physical_progress_pct' => 'required|integer|between:0,100',
            'spent_to_date' => 'nullable|numeric|min:0', 'achievements' => 'required|string|max:5000', 'issues' => 'nullable|string|max:5000', 'next_steps' => 'nullable|string|max:5000']);
        $status = DB::table('ndi.projects')->where('id', $projectId)->value('status');
        if (!in_array($status, ['active', 'paused', 'completed'], true)) return response()->json(['message' => "Progress is reported once a project has started; this one is $status."], 409);
        if (DB::table('ndi.project_reports')->where(['project_id' => $projectId, 'period_from' => $data['period_from'], 'period_to' => $data['period_to']])->where('status', '<>', 'returned')->exists()) return response()->json(['message' => 'There is already a report for this period.'], 409);
        // Unless the reporter states a figure, the spending recorded up to the end of the period is used.
        $data['spent_to_date'] ??= DB::table('ndi.project_expenditures')->where('project_id', $projectId)->where('spent_on', '<=', $data['period_to'])->sum('amount');
        $id = DB::table('ndi.project_reports')->insertGetId($data + ['project_id' => $projectId, 'submitted_by_sub' => $access->sub ?? 'unknown', 'submitted_by_name' => $access->name]);
        Audit::log($access, 'project_reports', $id, 'create', null, $data);
        return response()->json(DB::table('ndi.project_reports')->find($id), 201);
    }

    public function reviewReport(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'required|in:accepted,returned', 'note' => 'nullable|required_if:status,returned|string|max:2000']);
        return DB::transaction(function () use ($access, $id, $data) {
            $report = DB::table('ndi.project_reports')->where('id', $id)->lockForUpdate()->first();
            if (!$report) return response()->json(['message' => 'Not found.'], 404);
            if (!$this->canReviewReports($access, (int) $report->project_id)) return response()->json(['message' => 'You cannot review reports of this project.'], 403);
            if ($report->status !== 'submitted') return response()->json(['message' => "This report is already $report->status."], 409);
            if ($report->submitted_by_sub === $access->sub && !$access->steward) return response()->json(['message' => 'You cannot review a report you submitted.'], 403);
            $change = ['status' => $data['status'], 'review_note' => $data['note'] ?? null, 'reviewed_by_sub' => $access->sub, 'reviewed_by_name' => $access->name, 'reviewed_at' => now(), 'updated_at' => now()];
            DB::table('ndi.project_reports')->where('id', $id)->update($change);
            Audit::log($access, 'project_reports', $id, 'review', ['status' => 'submitted'], $change, $data['note'] ?? null);
            return response()->json(DB::table('ndi.project_reports')->find($id));
        });
    }

    /** Everyone sees accepted reports; the others only people with access in the project's area. */
    private function reports(NdiAccess $access, int $projectId): array
    {
        $reports = DB::select('SELECT * FROM ndi.project_reports WHERE project_id = ? ORDER BY period_to DESC, id DESC', [$projectId]);
        $subject = NdiAccess::projectSubject($projectId);
        $inside = $access->steward || DB::table('ndi.project_locations')->where('project_id', $projectId)->pluck('gn_code')->contains(fn ($gn) => $access->can('view', $gn, $subject, 'internal'));
        if (!$inside) $reports = array_values(array_filter($reports, fn ($r) => $r->status === 'accepted'));
        return $this->withEvidence($access, 'project_report', $reports, $subject);
    }

    private function withEvidence(NdiAccess $access, string $kind, array $rows, ?array $subject = null): array
    {
        $evidence = collect(Evidence::of($access, $kind, array_map(fn ($r) => (int) $r->id, $rows), $subject))->groupBy('owner_id');
        foreach ($rows as $r) $r->evidence = $evidence[$r->id] ?? [];
        return $rows;
    }

    private function canReviewReports(NdiAccess $access, int $projectId): bool
    {
        $gns = DB::table('ndi.project_locations')->where('project_id', $projectId)->pluck('gn_code');
        $subject = NdiAccess::projectSubject($projectId);
        return $access->steward || ($gns->isNotEmpty() && $gns->every(fn ($gn) => $access->can('approve', $gn, $subject, 'internal') || $access->can('verify', $gn, $subject, 'internal')));
    }

    /** The money and progress of every project the caller may see in one area (UI/UX §10). An area carries only its share of a budget. */
    public function portfolio(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['level' => 'nullable|in:national,province,district,ds,gn', 'code' => 'nullable|string|max:20', 'capital_id' => 'nullable|integer', 'pillar_id' => 'nullable|integer', 'goal' => 'nullable|integer|between:1,17', 'ceycode' => 'nullable|string|max:6']);
        $column = ($data['level'] ?? 'national') === 'national' || empty($data['code']) ? null : NdiAccess::GEO_COLUMN[$data['level']];
        $share = $column ? "(SELECT coalesce(sum(l.coverage_share), 0) FROM ndi.project_locations l JOIN ndi.gn_units u ON u.gn_code = l.gn_code WHERE l.project_id = p.id AND u.$column = ?)" : '1.0';
        $bind = $column ? [$data['code']] : [];
        $base = function () use ($access, $data, $share, $bind, $column) {
            $query = DB::table('ndi.projects as p')->select('p.id', 'p.code', 'p.title', 'p.status', 'p.end_date', 'p.lead_organization_id')->where('p.status', '<>', 'cancelled')
                ->selectRaw("coalesce(p.budget, 0) * $share AS budget", $bind)
                ->selectRaw("(SELECT coalesce(sum(e.amount), 0) FROM ndi.project_expenditures e WHERE e.project_id = p.id) * $share AS spent", $bind)
                ->selectRaw("(SELECT coalesce(sum(f.amount), 0) FROM ndi.project_funding f WHERE f.project_id = p.id AND f.status IN ('committed','received')) * $share AS secured", $bind)
                ->selectRaw("(SELECT count(*) FROM ndi.project_activities a WHERE a.project_id = p.id AND a.status NOT IN ('completed','cancelled') AND a.end_date < current_date) AS overdue")
                ->selectRaw("(SELECT max(r.period_to) FROM ndi.project_reports r WHERE r.project_id = p.id AND r.status = 'accepted') AS last_report")
                ->selectRaw("(SELECT r.physical_progress_pct FROM ndi.project_reports r WHERE r.project_id = p.id AND r.status = 'accepted' ORDER BY r.period_to DESC, r.id DESC LIMIT 1) AS reported_pct")
                ->selectRaw('coalesce(p.budget, 0) AS full_budget, (SELECT coalesce(sum(e.amount), 0) FROM ndi.project_expenditures e WHERE e.project_id = p.id) AS full_spent');
            $access->visibleProjects($query);
            if ($column) $query->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.project_locations as fl')->join('ndi.gn_units as fu', 'fu.gn_code', '=', 'fl.gn_code')->whereColumn('fl.project_id', 'p.id')->where("fu.$column", $data['code']));
            foreach (['capital_id', 'pillar_id'] as $key) if (!empty($data[$key])) $query->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.project_links as k')->whereColumn('k.project_id', 'p.id')->where("k.$key", $data[$key]));
            if (!empty($data['goal'])) $query->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.project_links as k')->join('ndi.sdg_targets as t', 't.id', '=', 'k.sdg_target_id')->whereColumn('k.project_id', 'p.id')->where('t.goal_id', $data['goal']));
            if (!empty($data['ceycode'])) $query->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.project_factors as f')->whereColumn('f.project_id', 'p.id')->tap(fn ($f) => FactorTree::within($f, 'f.ceycode', $data['ceycode'])));
            return $query;
        };
        $sum = 'count(*) AS projects, round(sum(x.budget), 2) AS budget, round(sum(x.spent), 2) AS spent, round(sum(x.secured), 2) AS secured';
        $from = fn () => DB::query()->fromSub($base(), 'x');
        $by = fn (string $table, string $key) => $from()->join(DB::raw("(SELECT DISTINCT project_id, $key AS fid FROM ndi.project_links WHERE $key IS NOT NULL) k"), 'k.project_id', '=', 'x.id')->join("ndi.$table as f", 'f.id', '=', 'k.fid')
            ->selectRaw("f.id, f.code, f.name_en, f.name_si, f.name_ta, $sum")->groupBy('f.id', 'f.code', 'f.name_en', 'f.name_si', 'f.name_ta', 'f.sort_order')->orderBy('f.sort_order')->get();
        $late = '(x.end_date IS NOT NULL AND x.end_date < current_date)';
        $over = '(x.full_budget > 0 AND x.full_spent > x.full_budget)';
        $silent = "(x.status = 'active' AND (x.last_report IS NULL OR x.last_report < current_date - 120))";
        return response()->json([
            'level' => $column ? $data['level'] : 'national', 'code' => $column ? $data['code'] : 'LK',
            'total' => $from()->selectRaw("$sum, coalesce(sum(x.overdue), 0) AS overdue_activities")->first(),
            'by_status' => $from()->selectRaw("x.status, $sum")->groupBy('x.status')->get(),
            // A project linked to two pillars appears under both, so these columns must not be added up.
            'by_pillar' => $by('pillars', 'pillar_id'), 'by_capital' => $by('capitals', 'capital_id'),
            'by_goal' => $from()->join(DB::raw('(SELECT DISTINCT k.project_id, t.goal_id FROM ndi.project_links k JOIN ndi.sdg_targets t ON t.id = k.sdg_target_id) g'), 'g.project_id', '=', 'x.id')
                ->join('ndi.sdg_goals as s', 's.id', '=', 'g.goal_id')->selectRaw("s.id, s.title_en AS name_en, s.title_si AS name_si, s.title_ta AS name_ta, $sum")->groupBy('s.id', 's.title_en', 's.title_si', 's.title_ta')->orderBy('s.id')->get(),
            'by_organization' => $from()->leftJoin('ndi.organizations as o', 'o.id', '=', 'x.lead_organization_id')->selectRaw("o.name, $sum")->groupBy('o.name')->orderByDesc('projects')->limit(20)->get(),
            'attention' => $from()->whereIn('x.status', ['approved', 'active', 'paused'])->whereRaw("(x.overdue > 0 OR $late OR $over OR $silent)")
                ->selectRaw("x.id, x.code, x.title, x.status, x.end_date, x.overdue, x.last_report, x.reported_pct, x.full_budget, x.full_spent, $late AS past_end, $over AS overspent, $silent AS no_recent_report")
                ->orderByRaw("$late DESC, x.overdue DESC, x.code")->limit(30)->get(),
        ]);
    }

    public function storeAudit(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['project_id' => 'nullable|integer|required_without:cdc_id', 'cdc_id' => 'nullable|integer', 'audit_date' => 'required|date|before_or_equal:today',
            'participants' => 'nullable|integer|min:0', 'findings' => 'required|string|max:5000', 'recommendations' => 'nullable|string|max:5000',
            'rating' => 'required|in:satisfactory,needs_improvement,unsatisfactory', 'follow_up_status' => 'nullable|in:open,closed', 'evidence_note' => 'nullable|string|max:1000',
            'stage' => 'nullable|in:during,after', 'satisfaction_pct' => 'nullable|integer|between:0,100']);
        if (!empty($data['project_id'])) {
            $project = DB::table('ndi.projects')->find($data['project_id']);
            if (!$project) return response()->json(['message' => 'Not found.'], 404);
            if (($data['stage'] ?? null) === 'after' && $project->status !== 'completed') return response()->json(['errors' => ['stage' => ['The final audit follows once the project is completed (guideline 21.3).']]], 422);
            $gns = DB::table('ndi.project_locations')->where('project_id', $data['project_id'])->pluck('gn_code');
        } else {
            $gns = DB::table('ndi.cdcs')->where('id', $data['cdc_id'])->pluck('gn_code');
            if ($gns->isEmpty()) return response()->json(['message' => 'Not found.'], 404);
        }
        $subject = empty($data['project_id']) ? null : NdiAccess::projectSubject((int) $data['project_id']);
        // A social audit is recorded by the community or a verifier of the area, not by the implementer alone.
        if (!$gns->contains(fn ($gn) => $access->can('submit', $gn, $subject, 'internal') || $access->can('verify', $gn, $subject, 'internal'))) return response()->json(['message' => 'You cannot record audits here.'], 403);
        $id = DB::table('ndi.social_audits')->insertGetId($data + ['follow_up_status' => $data['follow_up_status'] ?? 'open', 'recorded_by_sub' => $access->sub ?? 'unknown', 'recorded_by_name' => $access->name]);
        Audit::log($access, 'social_audits', $id, 'create', null, $data);
        return response()->json(DB::table('ndi.social_audits')->find($id), 201);
    }

    public function closeAudit(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $note = $request->validate(['note' => 'required|string|min:5|max:2000'])['note'];
        $audit = DB::table('ndi.social_audits')->find($id);
        if (!$audit || $audit->follow_up_status === 'closed') return response()->json(['message' => 'Not found or already closed.'], 404);
        $gns = $audit->project_id ? DB::table('ndi.project_locations')->where('project_id', $audit->project_id)->pluck('gn_code') : DB::table('ndi.cdcs')->where('id', $audit->cdc_id)->pluck('gn_code');
        $subject = $audit->project_id ? NdiAccess::projectSubject((int) $audit->project_id) : null;
        if (!$gns->contains(fn ($gn) => $access->can('verify', $gn, $subject, 'internal'))) return response()->json(['message' => 'Only a verifier can close a social audit follow-up.'], 403);
        DB::table('ndi.social_audits')->where('id', $id)->update(['follow_up_status' => 'closed']);
        Audit::log($access, 'social_audits', $id, 'close', ['follow_up_status' => 'open'], ['follow_up_status' => 'closed'], $note);
        return response()->json(['ok' => true]);
    }

    // ── CDC subcommittees, decisions and proposals ───────────────────────────
    public function storeSubcommittee(Request $request, int $cdcId): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $cdc = DB::table('ndi.cdcs')->find($cdcId);
        if (!$cdc) return response()->json(['message' => 'Not found.'], 404);
        if (!$access->can('submit', $cdc->gn_code, null, 'restricted')) return response()->json(['message' => 'You cannot edit this CDC.'], 403);
        $data = $request->validate(['name' => 'required|string|max:200', 'scope' => 'nullable|string|max:2000', 'reporting' => 'nullable|string|max:500',
            'member_ids' => 'nullable|array|max:60', 'member_ids.*' => 'integer|distinct']);
        if (DB::table('ndi.cdc_subcommittees')->where(['cdc_id' => $cdcId, 'name' => $data['name']])->exists()) return response()->json(['message' => 'This subcommittee already exists.'], 409);
        $members = $data['member_ids'] ?? [];
        if ($members && DB::table('ndi.cdc_members')->where('cdc_id', $cdcId)->whereIn('id', $members)->count() !== count($members)) return response()->json(['errors' => ['member_ids' => ['Choose members of this CDC.']]], 422);
        $id = DB::table('ndi.cdc_subcommittees')->insertGetId(['cdc_id' => $cdcId, 'name' => $data['name'], 'scope' => $data['scope'] ?? null, 'reporting' => $data['reporting'] ?? null]);
        foreach ($members as $memberId) DB::table('ndi.cdc_subcommittee_members')->insert(['subcommittee_id' => $id, 'member_id' => $memberId]);
        Audit::log($access, 'cdc_subcommittees', $id, 'create', null, $data);
        return response()->json(DB::table('ndi.cdc_subcommittees')->find($id), 201);
    }

    public function verifySubcommittee(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $row = DB::selectOne('SELECT s.*, c.gn_code FROM ndi.cdc_subcommittees s JOIN ndi.cdcs c ON c.id = s.cdc_id WHERE s.id = ?', [$id]);
        if (!$row) return response()->json(['message' => 'Not found.'], 404);
        if (!$access->can('verify', $row->gn_code, null, 'restricted')) return response()->json(['message' => 'Only a verifier can confirm a subcommittee against the official guideline.'], 403);
        DB::table('ndi.cdc_subcommittees')->where('id', $id)->update(['status' => 'verified']);
        Audit::log($access, 'cdc_subcommittees', $id, 'status', ['status' => $row->status], ['status' => 'verified']);
        return response()->json(['ok' => true]);
    }

    public function storeDecision(Request $request, int $meetingId): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $meeting = DB::selectOne('SELECT m.*, c.gn_code FROM ndi.cdc_meetings m JOIN ndi.cdcs c ON c.id = m.cdc_id WHERE m.id = ?', [$meetingId]);
        if (!$meeting) return response()->json(['message' => 'Not found.'], 404);
        if (!$access->can('submit', $meeting->gn_code, null, 'internal')) return response()->json(['message' => 'You cannot edit this CDC.'], 403);
        if ($meeting->status !== 'held') return response()->json(['message' => 'Record the meeting as held first.'], 409);
        if ($meeting->quorate === false) return response()->json(['message' => 'This meeting had no quorum, so it could not decide (guideline 17.1).'], 409);
        $data = $request->validate(['decision' => 'required|string|max:2000', 'responsible' => 'nullable|string|max:300', 'due_date' => 'nullable|date']);
        $id = DB::table('ndi.cdc_decisions')->insertGetId($data + ['meeting_id' => $meetingId]);
        Audit::log($access, 'cdc_decisions', $id, 'create', null, $data);
        return response()->json(DB::table('ndi.cdc_decisions')->find($id), 201);
    }

    public function updateDecision(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $row = DB::selectOne('SELECT d.*, c.gn_code FROM ndi.cdc_decisions d JOIN ndi.cdc_meetings m ON m.id = d.meeting_id JOIN ndi.cdcs c ON c.id = m.cdc_id WHERE d.id = ?', [$id]);
        if (!$row) return response()->json(['message' => 'Not found.'], 404);
        if (!$access->can('submit', $row->gn_code, null, 'internal')) return response()->json(['message' => 'You cannot edit this CDC.'], 403);
        $data = $request->validate(['status' => 'required|in:open,in_progress,done,dropped']);
        $data['completed_on'] = $data['status'] === 'done' ? date('Y-m-d') : null;
        DB::table('ndi.cdc_decisions')->where('id', $id)->update($data);
        Audit::log($access, 'cdc_decisions', $id, 'status', ['status' => $row->status], $data);
        return response()->json(['ok' => true]);
    }

    public function storeProposal(Request $request, int $cdcId): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $cdc = DB::table('ndi.cdcs')->find($cdcId);
        if (!$cdc) return response()->json(['message' => 'Not found.'], 404);
        if (!$access->can('submit', $cdc->gn_code, null, 'internal')) return response()->json(['message' => 'You cannot edit this CDC.'], 403);
        $data = $request->validate(['title' => 'required|string|max:300', 'description' => 'nullable|string|max:5000', 'submitted_on' => 'nullable|date|before_or_equal:today']);
        $id = DB::table('ndi.cdc_proposals')->insertGetId(['cdc_id' => $cdcId, 'title' => $data['title'], 'description' => $data['description'] ?? null, 'submitted_on' => $data['submitted_on'] ?? date('Y-m-d')]);
        Audit::log($access, 'cdc_proposals', $id, 'create', null, $data);
        return response()->json(DB::table('ndi.cdc_proposals')->find($id), 201);
    }

    /** Approve, reject (with a note) or convert into an existing project. */
    public function decideProposal(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $row = DB::selectOne('SELECT pr.*, c.gn_code FROM ndi.cdc_proposals pr JOIN ndi.cdcs c ON c.id = pr.cdc_id WHERE pr.id = ?', [$id]);
        if (!$row) return response()->json(['message' => 'Not found.'], 404);
        if (!$access->can('approve', $row->gn_code, null, 'internal') && !$access->can('verify', $row->gn_code, null, 'internal')) return response()->json(['message' => 'You cannot decide proposals here.'], 403);
        $data = $request->validate(['status' => 'required|in:approved,rejected,converted', 'decision_note' => 'nullable|required_if:status,rejected|string|max:2000', 'project_id' => 'nullable|required_if:status,converted|integer|exists:pgsql.ndi.projects,id']);
        $allowed = ['submitted' => ['approved', 'rejected'], 'approved' => ['converted', 'rejected']][$row->status] ?? [];
        if (!in_array($data['status'], $allowed, true)) return response()->json(['message' => "A $row->status proposal cannot become {$data['status']}."], 409);
        if ($data['status'] === 'converted' && !DB::table('ndi.project_locations')->where(['project_id' => $data['project_id'], 'gn_code' => $row->gn_code])->exists()) {
            return response()->json(['errors' => ['project_id' => ['Choose a project that covers this CDC\'s GN division.']]], 422);
        }
        DB::table('ndi.cdc_proposals')->where('id', $id)->update(['status' => $data['status'], 'decision_note' => $data['decision_note'] ?? null, 'project_id' => $data['project_id'] ?? $row->project_id]);
        Audit::log($access, 'cdc_proposals', $id, 'status', ['status' => $row->status], $data);
        return response()->json(['ok' => true]);
    }

    // ── project visibility (Architecture §10: "Project access scope") ─────────
    private function canSeeProject(NdiAccess $access, object $project): bool
    {
        if ($access->steward || $project->access_level === 'public') return true;
        $subject = NdiAccess::projectSubject((int) $project->id);
        return DB::table('ndi.project_locations')->where('project_id', $project->id)->pluck('gn_code')->contains(fn ($gn) => $access->can('view', $gn, $subject, $project->access_level));
    }

    /** Implementation records need submit rights on every GN the project covers. */
    private function canEditProject(NdiAccess $access, int $projectId): bool
    {
        if ($access->steward) return DB::table('ndi.projects')->where('id', $projectId)->exists();
        $gns = DB::table('ndi.project_locations')->where('project_id', $projectId)->pluck('gn_code');
        $subject = NdiAccess::projectSubject($projectId);
        return $gns->isNotEmpty() && $gns->every(fn ($gn) => $access->can('submit', $gn, $subject, 'internal'));
    }
}
