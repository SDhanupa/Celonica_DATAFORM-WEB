<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\CoverageAreas;
use App\Services\Ndi\Evidence;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\Observations;
use App\Services\Ndi\Sorting;
use App\Services\Ndi\Verification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NdiObservationController extends Controller
{
    private const PERIOD = ['required', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/'];

    private const RESPONDENTS = 'household,resident,farmer,community_leader,cdc_member,gn_officer,field_officer,institution,other';

    public function __construct(private Observations $observations) {}

    /** Scope-filtered list; also the verification queue (status=unverified). */
    public function index(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate([
            'indicator_id' => 'nullable|integer', 'period' => ['nullable', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/'],
            'status' => 'nullable|in:' . implode(',', Verification::STATUSES), 'level' => 'nullable|in:province,district,ds,gn',
            'code' => 'nullable|string|max:20', 'mine' => 'nullable|boolean', 'section' => 'nullable|string|max:24',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:5|max:100',
        ]);

        $query = DB::table('ndi.observations as o')
            ->join('ndi.indicators as i', 'i.id', '=', 'o.indicator_id')
            ->leftJoin('ndi.gn_units as u', 'u.gn_code', '=', 'o.gn_code')
            ->leftJoin('ndi.organizations as org', 'org.id', '=', 'o.organization_id')
            ->where('o.is_current', true)
            ->select('o.*', 'i.ceycode', 'i.code as indicator_code', 'i.name_en as indicator_name_en', 'i.name_si as indicator_name_si', 'i.name_ta as indicator_name_ta',
                'i.value_type', 'i.profile_section', 'u.name_en as gn_name_en', 'u.name_si as gn_name_si', 'u.name_ta as gn_name_ta', 'u.ds_en', 'u.dis_en', 'org.name as organization_name')
            ->selectRaw('(SELECT count(*) FROM ndi.evidence_links l WHERE l.observation_id = o.id) AS evidence_count');
        $access->constrain($query, 'view', 'o.gn_code', 'indicator:i.id', 'o.access_level');
        // Drafts are unpublished work: only their author sees them in lists.
        $query->where(fn ($w) => $w->where('o.status', '<>', 'draft')->orWhere('o.collected_by_sub', $access->sub ?? ''));

        if (!empty($data['indicator_id'])) $query->where('o.indicator_id', $data['indicator_id']);
        if (!empty($data['period'])) $query->where('o.period', $data['period']);
        if (!empty($data['status'])) $query->where('o.status', $data['status']);
        if (!empty($data['section'])) $query->where('i.profile_section', $data['section']);
        if (!empty($data['mine'])) $query->where('o.collected_by_sub', $access->sub ?? '');
        if (!empty($data['level']) && !empty($data['code'])) $query->where('u.' . NdiAccess::GEO_COLUMN[$data['level']], $data['code']);

        Sorting::by($query, $request, ['indicator' => 'i.name_en', 'gn' => 'u.name_en', 'period' => 'o.period', 'value' => 'o.value_numeric', 'status' => 'o.status', 'by' => 'o.collected_by_name']);
        $page = $query->orderByDesc('o.created_at')->orderByDesc('o.id')->paginate($data['per_page'] ?? 25);
        Audit::restricted($access, 'observations', $page->items(), 'list');
        $page->getCollection()->transform(fn ($row) => $this->withRights($access, $row));
        return response()->json($page);
    }

    private function withRights(NdiAccess $access, object $row): object
    {
        $grant = $access->grantFor('verify', $row->gn_code, (int) $row->indicator_id, $row->access_level);
        $row->can_verify = $grant !== null && $row->is_current && !in_array($row->status, ['rejected', 'draft'], true) && ($row->collected_by_sub !== $access->sub || $access->steward);
        $row->settable = $grant ? Verification::settableBy($grant) : [];
        $row->can_attach = $row->can_verify || $access->can('submit', $row->gn_code, (int) $row->indicator_id, $row->access_level);
        return $row;
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'indicator_id' => 'required|integer', 'gn_code' => 'required|string|max:20', 'period' => self::PERIOD,
            'value' => 'nullable', 'missing_reason' => 'nullable|in:not_applicable,no_data,not_collected',
            'source' => 'required|string|max:500', 'method' => 'nullable|in:survey,field_visit,administrative_record,census,community_meeting',
            'collected_on' => 'nullable|date|before_or_equal:today', 'notes' => 'nullable|string|max:2000',
            'source_id' => 'nullable|integer', 'draft' => 'nullable|boolean', 'respondent_role' => 'nullable|in:' . self::RESPONDENTS,
            'lower_bound' => 'nullable|numeric', 'upper_bound' => 'nullable|numeric', 'covers' => CoverageAreas::RULE, 'covers.*' => 'string|max:20',
        ]);
        return response()->json($this->observations->submit(NdiAccess::fromRequest($request), $data), 201);
    }

    /** Several answers of one questionnaire section at once; each is validated and saved on its own. */
    public function storeBatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'gn_code' => 'required|string|max:20', 'period' => self::PERIOD, 'source' => 'required|string|max:500', 'source_id' => 'nullable|integer', 'draft' => 'nullable|boolean',
            'method' => 'nullable|in:survey,field_visit,administrative_record,census,community_meeting', 'collected_on' => 'nullable|date|before_or_equal:today',
            'respondent_role' => 'nullable|in:' . self::RESPONDENTS,
            'answers' => 'required|array|min:1|max:400', 'answers.*.lower_bound' => 'nullable|numeric', 'answers.*.upper_bound' => 'nullable|numeric', 'answers.*.indicator_id' => 'required|integer',
            'answers.*.value' => 'nullable', 'answers.*.missing_reason' => 'nullable|in:not_applicable,no_data,not_collected', 'answers.*.notes' => 'nullable|string|max:2000',
        ]);
        $access = NdiAccess::fromRequest($request);
        $saved = [];
        $errors = [];
        $published = [];
        foreach ($data['answers'] as $answer) {
            try {
                $row = $this->observations->submit($access, $answer + array_intersect_key($data, array_flip(['gn_code', 'period', 'source', 'source_id', 'method', 'collected_on', 'draft', 'respondent_role'])), false);
                $saved[] = $row->id;
                if ($row->status !== 'draft') $published[$row->indicator_id] = true;
            } catch (\Illuminate\Validation\ValidationException $e) {
                $errors[$answer['indicator_id']] = collect($e->errors())->flatten()->first();
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $errors[$answer['indicator_id']] = $e->getMessage();
            }
        }
        // One recalculation per indicator for the whole batch instead of one per answer.
        foreach (array_keys($published) as $indicatorId) app(\App\Services\Ndi\Aggregator::class)->run((int) $indicatorId, $data['period']);
        return response()->json(['saved' => $saved, 'errors' => (object) $errors], $saved ? 201 : 422);
    }

    public function verify(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => 'required|in:' . implode(',', Verification::STATUSES), 'comment' => 'nullable|string|max:2000']);
        return response()->json($this->observations->verify(NdiAccess::fromRequest($request), $id, $data['status'], $data['comment'] ?? null));
    }

    /** All versions of the same indicator + GN + period, each with its verification log and evidence. */
    public function show(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $obs = DB::selectOne('SELECT o.*, i.ceycode, i.code AS indicator_code, i.name_en AS indicator_name_en, i.name_si AS indicator_name_si, i.name_ta AS indicator_name_ta, i.value_type, i.options, i.evidence_required FROM ndi.observations o JOIN ndi.indicators i ON i.id = o.indicator_id WHERE o.id = ?', [$id]);
        if (!$obs || !$access->can('view', $obs->gn_code, (int) $obs->indicator_id, $obs->access_level)) return response()->json(['message' => 'Not found.'], 404);
        if ($obs->status === 'draft' && $obs->collected_by_sub !== $access->sub && !$access->steward) return response()->json(['message' => 'Not found.'], 404);
        // Access to restricted records is logged (Architecture §11).
        if (in_array($obs->access_level, ['restricted', 'confidential'], true)) Audit::log($access, 'observations', $id, 'view', null, null);

        $versions = DB::select('SELECT * FROM ndi.observations WHERE indicator_id = ? AND gn_code = ? AND period = ? ORDER BY created_at DESC', [$obs->indicator_id, $obs->gn_code, $obs->period]);
        $ids = array_map(fn ($v) => $v->id, $versions);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        return response()->json([
            'observation' => $this->withRights($access, $obs),
            // What was reported before, so a reviewer sees a jump at once (UI/UX §9).
            'earlier' => DB::select("SELECT id, period, value_numeric, value_text, missing_reason, status FROM ndi.observations WHERE indicator_id = ? AND gn_code = ? AND period < ? AND is_current AND status NOT IN ('draft','rejected') ORDER BY period DESC LIMIT 5", [$obs->indicator_id, $obs->gn_code, $obs->period]),
            'gn' => DB::selectOne('SELECT * FROM ndi.gn_units WHERE gn_code = ?', [$obs->gn_code]),
            'versions' => $versions,
            'log' => DB::select("SELECT l.*, org.name AS organization_name FROM ndi.verification_log l LEFT JOIN ndi.organizations org ON org.id = l.organization_id WHERE l.observation_id IN ($marks) ORDER BY l.created_at DESC, l.id DESC", $ids),
            'evidence' => Evidence::of($access, 'observation', $ids, (int) $obs->indicator_id),
            'covers' => CoverageAreas::of('observation_id', [$id])[$id] ?? [],
            'source' => $obs->source_id ? DB::table('ndi.data_sources')->find($obs->source_id) : null,
            'flags' => DB::select("SELECT * FROM ndi.quality_flags WHERE observation_id IN ($marks) ORDER BY created_at DESC", $ids),
            'feedback' => DB::select("SELECT * FROM ndi.community_feedback WHERE target_type = 'observation' AND target_id IN ($marks) ORDER BY created_at DESC", $ids),
        ]);
    }

    /** Village Resource Profile: one GN, one period, every active indicator of a section with its current answer. */
    public function profile(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['gn_code' => 'required|string|max:20', 'period' => self::PERIOD, 'section' => 'nullable|string|max:24']);
        $gn = DB::selectOne('SELECT * FROM ndi.gn_units WHERE gn_code = ?', [$data['gn_code']]);
        if (!$gn) return response()->json(['message' => 'Unknown GN division.'], 404);

        $indicators = DB::table('ndi.indicators')->where('active', true)->where('aggregation', '<>', 'ratio')
            ->when(!empty($data['section']), fn ($q) => $q->where('profile_section', $data['section']))
            ->orderBy('profile_section')->orderBy('sort_order')->orderBy('code')->get();

        // One query for all answers of this GN and period, and one for the latest earlier answer of each question.
        $fields = 'o.id, o.indicator_id, o.value_numeric, o.value_text, o.missing_reason, o.status, o.source, o.source_id, o.method, o.respondent_role, o.lower_bound, o.upper_bound, o.notes, o.collected_on, o.collected_by_sub, o.collected_by_name, o.created_at, o.updated_at';
        $answers = collect(DB::select("SELECT $fields, (SELECT count(*) FROM ndi.evidence_links l WHERE l.observation_id = o.id) AS evidence_count
            FROM ndi.observations o WHERE o.gn_code = ? AND o.period = ? AND o.is_current", [$gn->gn_code, $data['period']]))->keyBy('indicator_id');
        $earlier = collect(DB::select("SELECT DISTINCT ON (indicator_id) indicator_id, period, value_numeric, value_text, missing_reason, status FROM ndi.observations
            WHERE gn_code = ? AND period < ? AND is_current AND status NOT IN ('draft','rejected') ORDER BY indicator_id, period DESC", [$gn->gn_code, $data['period']]))->keyBy('indicator_id');

        $rows = [];
        foreach ($indicators as $indicator) {
            $canView = $access->can('view', $gn->gn_code, (int) $indicator->id, $indicator->access_level);
            $current = $canView ? $answers->get($indicator->id) : null;
            // Someone else's draft is not shown as an answer.
            if ($current && $current->status === 'draft' && $current->collected_by_sub !== $access->sub && !$access->steward) $current = null;
            $indicator->options = $indicator->options ? json_decode($indicator->options) : null;
            $indicator->show_if = $indicator->show_if ? json_decode($indicator->show_if) : null;
            $rows[] = ['indicator' => $indicator, 'current' => $current, 'previous' => $canView ? $earlier->get($indicator->id) : null, 'can_view' => $canView,
                'can_submit' => $access->can('submit', $gn->gn_code, (int) $indicator->id, $indicator->access_level)];
        }
        Audit::restricted($access, 'observations', array_map(fn ($r) => (object) ['id' => $r['current']->id, 'access_level' => $r['indicator']->access_level], array_filter($rows, fn ($r) => $r['current'])), "profile:{$gn->gn_code}:{$data['period']}");
        $sections = DB::select("SELECT profile_section, count(*) AS count FROM ndi.indicators WHERE active AND aggregation <> 'ratio' AND profile_section IS NOT NULL GROUP BY 1 ORDER BY 1");
        return response()->json([
            'gn' => $gn, 'period' => $data['period'], 'sections' => $sections, 'rows' => $rows,
            'categories' => DB::select('SELECT id, code, section, name_en, name_si, name_ta, status, sort_order FROM ndi.resource_categories ORDER BY sort_order, id'),
            'profile' => DB::selectOne('SELECT * FROM ndi.village_profiles WHERE gn_code = ? AND period = ?', [$gn->gn_code, $data['period']]),
            'sources' => DB::select('SELECT id, code, name, source_type FROM ndi.data_sources WHERE active ORDER BY name'),
            'can_submit_profile' => $access->can('submit', $gn->gn_code, null, 'public'),
            'can_review_profile' => $access->can('verify', $gn->gn_code, null, 'public'),
        ]);
    }
}
