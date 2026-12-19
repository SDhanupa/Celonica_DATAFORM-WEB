<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\DataSources;
use App\Services\Ndi\Evidence;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\SdgProgress;
use App\Services\Ndi\Verification;
use App\Services\Ndi\WorkTasks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Government Portal (UI/UX §8), data requests and referrals, the coordination layer of the Praja Shakthi
 * circular (Proposal §6.2), SDG outcome monitoring (§6.4, §9), data sources and analytic quality flags.
 */
class NdiGovernanceController extends Controller
{
    /** Sorts SDG codes naturally: 17.2 before 17.10, letter targets (1.a) after numbered ones. */
    private const CODE_ORDER = "regexp_replace(regexp_replace(si.code, '(\\d+)', '00\\1', 'g'), '0*(\\d{3})', '\\1', 'g') COLLATE \"C\"";

    private const LEVELS = 'national,province,district,ds,gn';

    // ── Government portal: the caller's organisations, scope and mandate ────
    public function portal(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->isMember() && !$access->steward) return response()->json(['message' => 'The Government Portal is for members of a registered organisation.'], 403);

        $orgIds = array_values(array_unique(array_map(fn ($g) => (int) $g->organization_id, $access->grants())));
        $scopes = [];
        foreach ($access->grants() as $g) {
            $key = "$g->organization_id|$g->geo_level|$g->geo_code|$g->subject_prefix|$g->indicator_group";
            $scopes[$key] ??= (object) ['organization_id' => $g->organization_id, 'organization' => $g->organization_name, 'org_type' => $g->org_type, 'roles' => [],
                'geo_level' => $g->geo_level, 'geo_code' => $g->geo_code, 'subject_prefix' => $g->subject_prefix, 'indicator_group' => $g->indicator_group, 'indicator_ids' => $access->indicatorsIn($g), 'max_access_level' => $g->max_access_level, 'valid_to' => $g->valid_to ?? null,
                'area' => DB::selectOne('SELECT name_en, name_si, name_ta, gn_count FROM ndi.geo_units WHERE level = ? AND code = ?', [$g->geo_level, $g->geo_code]),
                'subject' => $g->subject_prefix ? DB::selectOne('SELECT ceycode, name_en, name_si, name_ta, section FROM public.administrations WHERE ceycode = ?', [$g->subject_prefix]) : null];
            $scopes[$key]->roles[] = $g->role;
        }
        $scopes = array_values($scopes);
        if ($access->steward && !$scopes) $scopes[] = (object) ['organization_id' => null, 'organization' => 'National data steward', 'org_type' => 'steward', 'roles' => ['steward'],
            'geo_level' => 'national', 'geo_code' => 'LK', 'subject_prefix' => null, 'indicator_group' => null, 'indicator_ids' => null, 'max_access_level' => 'confidential', 'valid_to' => null,
            'area' => DB::selectOne("SELECT name_en, name_si, name_ta, gn_count FROM ndi.geo_units WHERE level = 'national'"), 'subject' => null];

        // Work queues inside the caller's scope.
        $obs = DB::table('ndi.observations as o')->join('ndi.indicators as i', 'i.id', '=', 'o.indicator_id')->where('o.is_current', true);
        $access->constrain($obs, 'verify', 'o.gn_code', 'indicator:i.id', 'o.access_level');
        $awaiting = (clone $obs)->where('o.status', 'unverified')->count();
        $flags = DB::table('ndi.quality_flags as f')->join('ndi.observations as o', 'o.id', '=', 'f.observation_id')->join('ndi.indicators as i', 'i.id', '=', 'o.indicator_id')
            ->where(['f.status' => 'open', 'o.is_current' => true]);
        $access->constrain($flags, 'verify', 'o.gn_code', 'indicator:i.id', 'o.access_level');
        $profiles = DB::table('ndi.village_profiles as p')->whereIn('p.status', ['submitted', 'community_validated']);
        $access->constrain($profiles, 'verify', 'p.gn_code', null, "'public'");
        $feedback = DB::table('ndi.community_feedback as f')->where('f.status', 'open');
        $access->constrain($feedback, 'verify', 'f.gn_code', null, "'public'");

        $requests = DB::table('ndi.data_requests')->where(function ($w) use ($orgIds, $access) {
            $w->whereIn('to_organization_id', $orgIds ?: [0]);
            if ($access->steward) $w->orWhereNull('to_organization_id');
        })->whereIn('status', ['open', 'accepted', 'in_progress'])->count();

        $tasks = WorkTasks::query($access)->whereIn('k.status', WorkTasks::OPEN)->where(fn ($w) => $w->where('k.responsible_sub', $access->sub ?? '')->orWhereIn('k.responsible_organization_id', $orgIds ?: [0]));

        // Subject indicators within the mandate, with the value for each scope area at the latest period.
        $mandate = array_merge(...array_map(fn ($s) => $s->indicator_ids ?? [], $scopes));
        $allSubjects = collect($scopes)->contains(fn ($s) => $s->indicator_ids === null);
        $indicators = DB::table('ndi.indicators')->where('active', true)
            ->when(!$allSubjects, fn ($q) => $q->whereIn('id', $mandate))
            ->orderByRaw("EXISTS (SELECT 1 FROM ndi.indicator_results r WHERE r.indicator_id = ndi.indicators.id AND r.basis = 'all') DESC")->orderBy('profile_section')->orderBy('code')->limit(12)->get(['id', 'code', 'name_en', 'name_si', 'name_ta', 'unit', 'value_type', 'access_level', 'min_public_sample', 'ceycode']);
        $areaValues = [];
        foreach (array_slice($scopes, 0, 4) as $scope) {
            foreach ($indicators as $ind) {
                $r = DB::selectOne("SELECT period, value_numeric, coverage_pct, verified_share, sample_size FROM ndi.indicator_results WHERE indicator_id = ? AND basis = 'all' AND geo_level = ? AND geo_code = ? ORDER BY period DESC LIMIT 1", [$ind->id, $scope->geo_level, $scope->geo_code]);
                $visible = $r && $access->canSeeArea($scope->geo_level, $scope->geo_code, $ind, (int) $r->sample_size);
                $areaValues[] = ['indicator_id' => $ind->id, 'geo_level' => $scope->geo_level, 'geo_code' => $scope->geo_code,
                    'state' => !$r ? 'no_data' : ($visible ? 'value' : 'restricted'), 'period' => $r->period ?? null,
                    'value' => $visible && $r->value_numeric !== null ? (float) $r->value_numeric : null, 'coverage_pct' => $visible ? (float) $r->coverage_pct : null,
                    'verified_share' => $visible && $r->verified_share !== null ? (float) $r->verified_share : null];
            }
        }

        $projects = DB::table('ndi.projects as p');
        if (!$access->steward) $projects->whereExists(fn ($e) => $access->constrain($e->selectRaw('1')->from('ndi.project_locations as l')->whereColumn('l.project_id', 'p.id'), 'view', 'l.gn_code', 'project:p.id', 'p.access_level'));
        return response()->json([
            'scopes' => $scopes,
            'queues' => ['observations_awaiting' => $awaiting, 'quality_flags' => $flags->count(), 'profiles_to_review' => $profiles->count(), 'open_feedback' => $feedback->count(), 'requests_incoming' => $requests, 'tasks' => (clone $tasks)->count(), 'tasks_overdue' => WorkTasks::late($tasks)->count()],
            'indicators' => $indicators,
            'values' => $areaValues,
            'projects' => $projects->select('p.status', DB::raw('count(*) AS count'), DB::raw('coalesce(sum(p.budget), 0) AS budget'))->groupBy('p.status')->get(),
            'can_export' => $access->hasAction('export'),
        ]);
    }

    /** Directory of active organisations for addressing requests; members of any organisation only. */
    public function organizations(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->isMember() && !$access->steward) return response()->json(['message' => 'For members of a registered organisation.'], 403);
        return response()->json([
            'organizations' => DB::table('ndi.organizations')->where('active', true)->orderBy('name')->get(['id', 'name', 'org_type']),
            'mine' => $this->orgIds($access),
        ]);
    }

    // ── Data requests, referrals and correction requests ────────────────────
    public function requests(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['box' => 'nullable|in:incoming,outgoing', 'status' => 'nullable|in:open,accepted,in_progress,fulfilled,declined,withdrawn']);
        $orgIds = $this->orgIds($access);
        $query = DB::table('ndi.data_requests as r')
            ->join('ndi.organizations as f', 'f.id', '=', 'r.from_organization_id')->leftJoin('ndi.organizations as t', 't.id', '=', 'r.to_organization_id')
            ->leftJoin('ndi.geo_units as g', fn ($j) => $j->on('g.level', '=', 'r.geo_level')->on('g.code', '=', 'r.geo_code'))
            ->leftJoin('ndi.indicators as i', 'i.id', '=', 'r.indicator_id')
            ->select('r.*', 'f.name as from_organization', 't.name as to_organization', 'g.name_en as area_name', 'g.name_si as area_name_si', 'g.name_ta as area_name_ta', 'i.code as indicator_code', 'i.name_en as indicator_name', 'i.name_si as indicator_name_si', 'i.name_ta as indicator_name_ta');
        if (($data['box'] ?? 'incoming') === 'incoming') {
            $query->where(function ($w) use ($orgIds, $access) {
                $w->whereIn('r.to_organization_id', $orgIds ?: [0]);
                if ($access->steward) $w->orWhereNull('r.to_organization_id');
            });
        } else {
            // The steward without an organisation oversees all outgoing traffic.
            if (!($access->steward && !$orgIds)) $query->whereIn('r.from_organization_id', $orgIds ?: [0]);
        }
        if (!empty($data['status'])) $query->where('r.status', $data['status']);
        $page = $query->orderByRaw("CASE r.status WHEN 'open' THEN 0 WHEN 'accepted' THEN 1 WHEN 'in_progress' THEN 2 ELSE 3 END")->orderBy('r.due_date')->orderByDesc('r.id')->paginate(25);
        $page->getCollection()->transform(function ($r) use ($access, $orgIds) {
            $r->can_respond = in_array($r->status, ['open', 'accepted', 'in_progress'], true) && ($r->to_organization_id ? in_array((int) $r->to_organization_id, $orgIds, true) && $this->respondsFor($access, (int) $r->to_organization_id) : $access->steward);
            $r->can_withdraw = in_array($r->status, ['open', 'accepted'], true) && $r->requested_by_sub === $access->sub;
            return $r;
        });
        return response()->json($page);
    }

    public function storeRequest(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['kind' => 'required|in:data,referral,correction', 'from_organization_id' => 'required|integer', 'to_organization_id' => 'nullable|integer|exists:pgsql.ndi.organizations,id',
            'geo_level' => 'required|in:' . self::LEVELS, 'geo_code' => 'required|string|max:20', 'subject_ceycode' => 'nullable|string|max:6', 'indicator_id' => 'nullable|integer|exists:pgsql.ndi.indicators,id',
            'title' => 'required|string|min:5|max:300', 'description' => 'required|string|min:10|max:5000', 'due_date' => 'nullable|date|after_or_equal:today']);
        if (!in_array((int) $data['from_organization_id'], $this->orgIds($access), true)) return response()->json(['message' => 'Send requests on behalf of an organisation you belong to.'], 403);
        if (($data['to_organization_id'] ?? null) == $data['from_organization_id']) return response()->json(['errors' => ['to_organization_id' => ['Choose another organisation.']]], 422);
        if ($data['geo_level'] === 'national') $data['geo_code'] = 'LK';
        if (!DB::table('ndi.geo_units')->where(['level' => $data['geo_level'], 'code' => $data['geo_code']])->exists()) return response()->json(['errors' => ['geo_code' => ['Unknown area.']]], 422);
        if (!$access->canAtArea('view', $data['geo_level'], $data['geo_code'])) return response()->json(['message' => 'The area is outside your organisation\'s scope.'], 403);
        $id = DB::table('ndi.data_requests')->insertGetId($data + ['requested_by_sub' => $access->sub ?? 'unknown', 'requested_by_name' => $access->name]);
        Audit::log($access, 'data_requests', $id, 'create', null, $data);
        return response()->json(DB::table('ndi.data_requests')->find($id), 201);
    }

    public function respondRequest(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'required|in:accepted,in_progress,fulfilled,declined,withdrawn', 'response' => 'nullable|string|max:5000']);
        return DB::transaction(function () use ($access, $id, $data) {
            $row = DB::selectOne('SELECT * FROM ndi.data_requests WHERE id = ? FOR UPDATE', [$id]);
            if (!$row) return response()->json(['message' => 'Not found.'], 404);
            $flow = ['open' => ['accepted', 'declined', 'withdrawn', 'fulfilled'], 'accepted' => ['in_progress', 'fulfilled', 'declined', 'withdrawn'], 'in_progress' => ['fulfilled', 'declined']];
            if (!in_array($data['status'], $flow[$row->status] ?? [], true)) return response()->json(['message' => "A request that is $row->status cannot become {$data['status']}."], 409);
            if ($data['status'] === 'withdrawn') {
                if ($row->requested_by_sub !== $access->sub) return response()->json(['message' => 'Only the requester can withdraw a request.'], 403);
            } else {
                $mayRespond = $row->to_organization_id ? in_array((int) $row->to_organization_id, $this->orgIds($access), true) && $this->respondsFor($access, (int) $row->to_organization_id) : $access->steward;
                if (!$mayRespond) return response()->json(['message' => 'Only the receiving organisation can respond.'], 403);
            }
            if (in_array($data['status'], ['fulfilled', 'declined'], true) && trim((string) ($data['response'] ?? '')) === '') return response()->json(['errors' => ['response' => ['Explain the outcome.']]], 422);
            $fields = ['status' => $data['status'], 'response' => $data['response'] ?? $row->response, 'responded_by_sub' => $access->sub, 'responded_by_name' => $access->name, 'responded_at' => now(), 'updated_at' => now()];
            DB::table('ndi.data_requests')->where('id', $id)->update($fields);
            Audit::log($access, 'data_requests', $id, 'status', ['status' => $row->status], $fields);
            return response()->json(['ok' => true]);
        });
    }

    // ── Coordination bodies (governance master) ─────────────────────────────
    public function bodies(Request $request): JsonResponse
    {
        $data = $request->validate(['level' => 'nullable|in:' . self::LEVELS, 'code' => 'nullable|string|max:20']);
        $query = DB::table('ndi.coordination_bodies as b')->leftJoin('ndi.organizations as o', 'o.id', '=', 'b.organization_id')
            ->leftJoin('ndi.coordination_bodies as p', 'p.id', '=', 'b.reports_to_id')
            ->leftJoin('ndi.geo_units as g', fn ($j) => $j->on('g.level', '=', 'b.geo_level')->on('g.code', '=', 'b.geo_code'))
            ->select('b.*', 'o.name as organization', 'p.name as reports_to', 'g.name_en as area_name', 'g.name_si as area_name_si', 'g.name_ta as area_name_ta');
        if (!empty($data['level'])) $query->where('b.geo_level', $data['level']);
        if (!empty($data['code'])) $query->where('b.geo_code', $data['code']);
        return response()->json($query->orderByRaw("CASE b.geo_level WHEN 'national' THEN 0 WHEN 'province' THEN 1 WHEN 'district' THEN 2 WHEN 'ds' THEN 3 ELSE 4 END")->orderBy('b.name')->get());
    }

    public function saveBody(Request $request, ?int $id = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['name' => 'required|string|max:300', 'body_type' => 'required|in:committee,coordination_unit,task_force,council,secretariat,other',
            'geo_level' => 'required|in:' . self::LEVELS, 'geo_code' => 'nullable|string|max:20', 'organization_id' => 'nullable|integer|exists:pgsql.ndi.organizations,id',
            'mandate' => 'nullable|string|max:4000', 'reports_to_id' => 'nullable|integer|exists:pgsql.ndi.coordination_bodies,id', 'source_reference' => 'nullable|string|max:500',
            'status' => 'nullable|in:proposed,verified,inactive']);
        $data['geo_code'] = $data['geo_level'] === 'national' ? 'LK' : ($data['geo_code'] ?? '');
        if (!DB::table('ndi.geo_units')->where(['level' => $data['geo_level'], 'code' => $data['geo_code']])->exists()) return response()->json(['errors' => ['geo_code' => ['Unknown area.']]], 422);
        if (!$access->canAtArea('manage', $data['geo_level'], $data['geo_code'])) return response()->json(['message' => 'You cannot maintain coordination bodies for this area.'], 403);
        // Only the steward confirms a body against the official circular.
        if (($data['status'] ?? 'proposed') === 'verified' && !$access->steward) return response()->json(['message' => 'Only the national data steward marks a body as verified against the circular.'], 403);
        if ($id && ($data['reports_to_id'] ?? null) == $id) return response()->json(['errors' => ['reports_to_id' => ['A body cannot report to itself.']]], 422);
        if ($id && !empty($data['reports_to_id']) && $this->reportsToCycle($id, (int) $data['reports_to_id'])) return response()->json(['errors' => ['reports_to_id' => ['This would create a reporting loop.']]], 422);
        $data['status'] = $data['status'] ?? 'proposed';
        if ($id) {
            $old = DB::table('ndi.coordination_bodies')->find($id);
            if (!$old) return response()->json(['message' => 'Not found.'], 404);
            if (!$access->canAtArea('manage', $old->geo_level, $old->geo_code)) return response()->json(['message' => 'You cannot maintain coordination bodies for this area.'], 403);
            DB::table('ndi.coordination_bodies')->where('id', $id)->update($data + ['updated_at' => now()]);
        } else {
            $old = null;
            $id = DB::table('ndi.coordination_bodies')->insertGetId($data);
        }
        Audit::log($access, 'coordination_bodies', $id, $old ? 'update' : 'create', $old ? (array) $old : null, $data);
        return response()->json(['id' => $id], $old ? 200 : 201);
    }

    // ── Governance master: circulars, guidelines and their provisions (Proposal §6.2) ──
    public function documents(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $docs = DB::select('SELECT d.*, a.code AS amends_code FROM ndi.governance_documents d LEFT JOIN ndi.governance_documents a ON a.id = d.amends_id ORDER BY d.issued_on DESC NULLS LAST, d.code');
        $provisions = collect(DB::select('SELECT p.*, b.provision_no AS amended_by_no, bd.code AS amended_by_document FROM ndi.governance_provisions p LEFT JOIN ndi.governance_provisions b ON b.id = p.amended_by_id LEFT JOIN ndi.governance_documents bd ON bd.id = b.document_id ORDER BY p.provision_no'))
            ->sortBy('provision_no', SORT_NATURAL)->groupBy('document_id');
        $files = collect(Evidence::of($access, 'governance_document', array_map(fn ($d) => (int) $d->id, $docs)))->groupBy('owner_id');
        foreach ($docs as $d) { $d->provisions = ($provisions[$d->id] ?? collect())->values(); $d->files = $files[$d->id] ?? []; }
        return response()->json(['documents' => $docs, 'can_edit' => $access->steward]);
    }

    public function saveDocument(Request $request, ?int $id = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        abort_unless($access->steward, 403, 'Only the national data steward maintains official documents.');
        $data = $request->validate(['code' => ['required', 'string', 'max:60', Rule::unique('pgsql.ndi.governance_documents', 'code')->ignore($id)], 'title' => 'required|string|max:500',
            'doc_type' => 'required|in:circular,guideline,act,gazette,policy,agreement,other', 'issued_by' => 'nullable|string|max:300', 'issued_on' => 'nullable|date', 'effective_from' => 'nullable|date',
            'effective_to' => 'nullable|date|after_or_equal:effective_from', 'amends_id' => 'nullable|integer', 'summary' => 'nullable|string|max:8000', 'uri' => 'nullable|url:http,https|max:500', 'status' => 'nullable|in:proposed,verified,superseded']);
        $old = $id ? DB::table('ndi.governance_documents')->find($id) : null;
        if ($id && !$old) return response()->json(['message' => 'Not found.'], 404);
        if (!empty($data['amends_id']) && ((int) $data['amends_id'] === $id || !DB::table('ndi.governance_documents')->where('id', $data['amends_id'])->exists())) return response()->json(['errors' => ['amends_id' => ['Choose another registered document.']]], 422);
        $status = $data['status'] ?? $old->status ?? 'proposed';
        if ($status === 'verified') {
            $copy = !empty($data['uri']) || ($id && DB::table('ndi.evidence_links')->where('governance_document_id', $id)->exists());
            if (!$copy || empty($data['issued_on'])) return response()->json(['errors' => ['status' => ['A document counts as verified only with its issue date and its official copy: attach the file or give its web address.']]], 422);
        }
        $data = ['status' => $status, 'verified_by_sub' => $status === 'verified' ? $access->sub : ($status === 'superseded' ? $old?->verified_by_sub : null),
            'verified_by_name' => $status === 'verified' ? $access->name : ($status === 'superseded' ? $old?->verified_by_name : null),
            'verified_at' => $status === 'verified' ? now() : ($status === 'superseded' ? $old?->verified_at : null)] + $data;
        if ($id) DB::table('ndi.governance_documents')->where('id', $id)->update($data + ['updated_at' => now()]);
        else $id = DB::table('ndi.governance_documents')->insertGetId($data + ['created_by_sub' => $access->sub, 'created_by_name' => $access->name]);
        Audit::log($access, 'governance_documents', $id, $old ? 'update' : 'create', $old ? (array) $old : null, $data);
        return response()->json(['id' => $id], $old ? 200 : 201);
    }

    public function saveProvision(Request $request, int $documentId, ?int $id = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        abort_unless($access->steward, 403, 'Only the national data steward maintains official documents.');
        $document = DB::table('ndi.governance_documents')->find($documentId);
        $old = $id ? DB::table('ndi.governance_provisions')->where(['id' => $id, 'document_id' => $documentId])->first() : null;
        if (!$document || ($id && !$old)) return response()->json(['message' => 'Not found.'], 404);
        $data = $request->validate(['provision_no' => ['required', 'string', 'max:40', Rule::unique('pgsql.ndi.governance_provisions', 'provision_no')->where('document_id', $documentId)->ignore($id)], 'body' => 'required|string|max:8000',
            'geo_level' => 'nullable|in:' . self::LEVELS, 'responsible' => 'nullable|string|max:500', 'amended_by_id' => 'nullable|integer|exists:pgsql.ndi.governance_provisions,id', 'status' => 'nullable|in:proposed,verified']);
        if ($id && ($data['amended_by_id'] ?? null) === $id) return response()->json(['errors' => ['amended_by_id' => ['A provision cannot amend itself.']]], 422);
        $status = $data['status'] ?? 'proposed';
        if ($status === 'verified' && $document->status === 'proposed') return response()->json(['errors' => ['status' => ['Verify the document first; its provisions are checked against that copy.']]], 422);
        $data = ['status' => $status, 'verified_by_sub' => $status === 'verified' ? $access->sub : null, 'verified_by_name' => $status === 'verified' ? $access->name : null, 'verified_at' => $status === 'verified' ? now() : null] + $data;
        if ($id) DB::table('ndi.governance_provisions')->where('id', $id)->update($data + ['updated_at' => now()]);
        else $id = DB::table('ndi.governance_provisions')->insertGetId($data + ['document_id' => $documentId, 'created_by_sub' => $access->sub ?? 'unknown']);
        Audit::log($access, 'governance_provisions', $id, $old ? 'update' : 'create', $old ? (array) $old : null, $data);
        return response()->json(['id' => $id], $old ? 200 : 201);
    }

    // ── Positions in a Community Development Council (Proposal §6.3) ─────────
    public function cdcRoles(): JsonResponse
    {
        return response()->json(DB::select('SELECT r.*, d.code AS source_code, d.status AS source_status, (SELECT count(*) FROM ndi.cdc_members m WHERE m.role_id = r.id AND m.ended_on IS NULL) AS holders
            FROM ndi.cdc_roles r LEFT JOIN ndi.governance_documents d ON d.id = r.source_document_id ORDER BY r.active DESC, r.code'));
    }

    public function saveCdcRole(Request $request, ?int $id = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        abort_unless($access->steward, 403, 'Only the national data steward maintains the council positions.');
        $data = $request->validate(['code' => ['required', 'string', 'max:24', 'regex:/^[A-Z0-9_]+$/', Rule::unique('pgsql.ndi.cdc_roles', 'code')->ignore($id)], 'name_en' => 'required|string|max:120', 'name_si' => 'nullable|string|max:120', 'name_ta' => 'nullable|string|max:120',
            'responsibility' => 'required|string|max:4000', 'member_group' => 'nullable|in:executive,community,strategic', 'term_months' => 'nullable|integer|between:1,120', 'max_holders' => 'nullable|integer|between:1,1000',
            'source_document_id' => 'nullable|integer|exists:pgsql.ndi.governance_documents,id', 'source_provision' => 'nullable|string|max:200', 'status' => 'nullable|in:proposed,verified', 'active' => 'nullable|boolean']);
        $data['status'] = $data['status'] ?? 'proposed';
        $data['active'] = $data['active'] ?? true;
        if ($data['status'] === 'verified' && DB::table('ndi.governance_documents')->where('id', $data['source_document_id'] ?? 0)->value('status') !== 'verified') return response()->json(['errors' => ['status' => ['A position is verified against a verified official document. Choose it as the source first.']]], 422);
        $old = $id ? DB::table('ndi.cdc_roles')->find($id) : null;
        if ($id && !$old) return response()->json(['message' => 'Not found.'], 404);
        if ($id) DB::table('ndi.cdc_roles')->where('id', $id)->update($data + ['updated_at' => now()]);
        else $id = DB::table('ndi.cdc_roles')->insertGetId($data);
        Audit::log($access, 'cdc_roles', $id, $old ? 'update' : 'create', $old ? (array) $old : null, $data);
        return response()->json(['id' => $id], $old ? 200 : 201);
    }

    // ── SDG outcome monitoring ──────────────────────────────────────────────
    public function sdgMonitoring(Request $request, SdgProgress $progress): JsonResponse
    {
        $data = $request->validate(['goal' => 'nullable|integer|between:1,17', 'level' => 'nullable|in:' . self::LEVELS, 'code' => 'nullable|string|max:20']);
        $rows = DB::table('ndi.sdg_monitoring as m')->join('ndi.sdg_indicators as si', 'si.id', '=', 'm.sdg_indicator_id')->join('ndi.sdg_targets as t', 't.id', '=', 'si.target_id')
            ->leftJoin('ndi.organizations as o', 'o.id', '=', 'm.responsible_organization_id')->leftJoin('ndi.indicators as i', 'i.id', '=', 'm.indicator_id')
            ->leftJoin('ndi.geo_units as g', fn ($j) => $j->on('g.level', '=', 'm.geo_level')->on('g.code', '=', 'm.geo_code'))
            ->select('m.*', DB::raw("(SELECT json_agg(json_build_object('period', s.period, 'value', s.value, 'source', s.source) ORDER BY s.period) FROM ndi.sdg_observations s WHERE s.monitoring_id = m.id) AS observations"), 'si.code as sdg_indicator_code', 'si.description_en as sdg_indicator_description', 'si.unit', 'si.direction', 'si.calculation_method', 't.code as target_code', 't.goal_id',
                'o.name as responsible_organization', 'i.code as linked_indicator_code', 'g.name_en as area_name', 'g.name_si as area_name_si', 'g.name_ta as area_name_ta')
            ->when(!empty($data['goal']), fn ($q) => $q->where('t.goal_id', $data['goal']))
            ->when(!empty($data['level']), fn ($q) => $q->where('m.geo_level', $data['level']))
            ->when(!empty($data['code']), fn ($q) => $q->where('m.geo_code', $data['code']))
            ->orderBy('t.goal_id')->orderByRaw(self::CODE_ORDER)->get();
        $access = NdiAccess::fromRequest($request);
        return response()->json($rows->map(fn ($r) => ['observations' => json_decode($r->observations ?? '[]'), 'can_edit' => $access->canAtArea('manage', $r->geo_level, $r->geo_code, $r->indicator_id)] + (array) $r + $progress->evaluate($r))->values());
    }

    /** One value for one period (Proposal §10 sdg_observations). The newest period becomes the current value. */
    public function storeSdgObservation(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['period' => ['required', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/'], 'value' => 'required|numeric', 'source' => 'required|string|max:500']);
        return DB::transaction(function () use ($access, $id, $data) {
            $row = DB::table('ndi.sdg_monitoring')->where('id', $id)->lockForUpdate()->first();
            if (!$row) return response()->json(['message' => 'Not found.'], 404);
            if (!$access->canAtArea('manage', $row->geo_level, $row->geo_code, $row->indicator_id)) return response()->json(['message' => 'You cannot record SDG values for this area.'], 403);
            if ((int) substr($data['period'], 0, 4) < $row->baseline_year) return response()->json(['errors' => ['period' => ["The baseline year is $row->baseline_year; record later periods."]]], 422);
            $this->recordSdgValue($access, $id, $data['period'], $data['value'], $data['source']);
            return response()->json(['ok' => true], 201);
        });
    }

    private function recordSdgValue(NdiAccess $access, int $id, string $period, mixed $value, string $source): void
    {
        $old = DB::table('ndi.sdg_observations')->where(['monitoring_id' => $id, 'period' => $period])->first(['value', 'source']);
        DB::table('ndi.sdg_observations')->updateOrInsert(['monitoring_id' => $id, 'period' => $period], ['value' => $value, 'source' => $source, 'recorded_by_sub' => $access->sub ?? 'unknown', 'recorded_by_name' => $access->name, 'updated_at' => now()]);
        Audit::log($access, 'sdg_observations', "$id:$period", $old ? 'update' : 'create', $old ? (array) $old : null, ['value' => $value, 'source' => $source]);
        $latest = DB::table('ndi.sdg_observations')->where('monitoring_id', $id)->orderByDesc('period')->first();
        DB::table('ndi.sdg_monitoring')->where('id', $id)->update(['current_value' => $latest->value, 'current_period' => $latest->period, 'current_source' => $latest->source, 'updated_at' => now()]);
    }

    public function saveSdgMonitoring(Request $request, ?int $id = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['sdg_indicator_id' => 'required|integer|exists:pgsql.ndi.sdg_indicators,id', 'geo_level' => 'required|in:' . self::LEVELS, 'geo_code' => 'nullable|string|max:20',
            'indicator_id' => 'nullable|integer|exists:pgsql.ndi.indicators,id', 'baseline_value' => 'required|numeric', 'baseline_year' => 'required|integer|between:1990,2100',
            'baseline_source' => 'required|string|max:500', 'target_value' => 'required|numeric', 'target_year' => 'required|integer|between:1990,2100|gte:baseline_year',
            'current_value' => 'nullable|numeric', 'current_period' => ['nullable', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/', 'required_with:current_value'], 'current_source' => 'nullable|required_with:current_value|string|max:500',
            'responsible_organization_id' => 'nullable|integer|exists:pgsql.ndi.organizations,id', 'responsible_agency' => 'nullable|string|max:300', 'limitations' => 'nullable|string|max:2000']);
        $data['geo_code'] = $data['geo_level'] === 'national' ? 'LK' : ($data['geo_code'] ?? '');
        if (!DB::table('ndi.geo_units')->where(['level' => $data['geo_level'], 'code' => $data['geo_code']])->exists()) return response()->json(['errors' => ['geo_code' => ['Unknown area.']]], 422);
        if (!$access->canAtArea('manage', $data['geo_level'], $data['geo_code'], isset($data['indicator_id']) ? (int) $data['indicator_id'] : null)) return response()->json(['message' => 'You cannot set SDG targets for this area.'], 403);
        $direction = DB::table('ndi.sdg_indicators')->where('id', $data['sdg_indicator_id'])->value('direction');
        if (($direction === 'higher_better' && $data['target_value'] <= $data['baseline_value']) || ($direction === 'lower_better' && $data['target_value'] >= $data['baseline_value'])) {
            return response()->json(['errors' => ['target_value' => ["For an indicator where " . ($direction === 'higher_better' ? 'higher' : 'lower') . " is better, the target must be " . ($direction === 'higher_better' ? 'above' : 'below') . " the baseline."]]], 422);
        }
        if ($id) {
            $old = DB::table('ndi.sdg_monitoring')->find($id);
            if (!$old) return response()->json(['message' => 'Not found.'], 404);
            if (!$access->canAtArea('manage', $old->geo_level, $old->geo_code, $old->indicator_id)) return response()->json(['message' => 'You cannot set SDG targets for this area.'], 403);
            DB::table('ndi.sdg_monitoring')->where('id', $id)->update($data + ['updated_at' => now()]);
        } else {
            $old = null;
            if (DB::table('ndi.sdg_monitoring')->where(['sdg_indicator_id' => $data['sdg_indicator_id'], 'geo_level' => $data['geo_level'], 'geo_code' => $data['geo_code']])->exists()) return response()->json(['message' => 'This indicator is already monitored for this area; edit it instead.'], 409);
            $id = DB::table('ndi.sdg_monitoring')->insertGetId($data + ['created_by_sub' => $access->sub ?? 'unknown']);
        }
        Audit::log($access, 'sdg_monitoring', $id, $old ? 'update' : 'create', $old ? (array) $old : null, $data);
        if (isset($data['current_value'])) $this->recordSdgValue($access, (int) $id, $data['current_period'], $data['current_value'], $data['current_source']);
        return response()->json(['id' => $id], $old ? 200 : 201);
    }

    /** Official SDG metadata is maintained by the steward (targets come from ndi:import-sdg or here). */
    public function saveSdgIndicator(Request $request, ?int $id = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        abort_unless($access->steward, 403, 'Only the national data steward maintains SDG indicator metadata.');
        $data = $request->validate(['target_id' => 'required|integer|exists:pgsql.ndi.sdg_targets,id', 'code' => 'required|string|max:16|regex:/^[0-9]{1,2}\.[0-9a-z]{1,2}\.[0-9]{1,2}$/|unique:pgsql.ndi.sdg_indicators,code' . ($id ? ",$id" : ''),
            'description_en' => 'required|string|max:2000', 'unit' => 'nullable|string|max:60', 'custodian' => 'nullable|string|max:300', 'direction' => 'required|in:higher_better,lower_better,maintain',
            'calculation_method' => 'nullable|string|max:2000', 'disaggregation' => 'nullable|string|max:500', 'tier' => 'nullable|in:I,II,III']);
        $targetCode = DB::table('ndi.sdg_targets')->where('id', $data['target_id'])->value('code');
        if (!str_starts_with($data['code'], $targetCode . '.')) return response()->json(['errors' => ['code' => ["An indicator of target $targetCode is numbered $targetCode.n."]]], 422);
        if ($id) DB::table('ndi.sdg_indicators')->where('id', $id)->update($data);
        else $id = DB::table('ndi.sdg_indicators')->insertGetId($data);
        Audit::log($access, 'sdg_indicators', $id, 'save', null, $data);
        return response()->json(['id' => $id]);
    }

    public function sdgIndicators(Request $request): JsonResponse
    {
        $goal = $request->validate(['goal' => 'nullable|integer|between:1,17'])['goal'] ?? null;
        return response()->json(DB::table('ndi.sdg_indicators as si')->join('ndi.sdg_targets as t', 't.id', '=', 'si.target_id')
            ->when($goal, fn ($q) => $q->where('t.goal_id', $goal))->select('si.*', 't.code as target_code', 't.goal_id')->orderBy('t.goal_id')->orderByRaw(self::CODE_ORDER)->get());
    }

    // ── Data sources ────────────────────────────────────────────────────────
    public function sources(): JsonResponse
    {
        return response()->json(DB::select('SELECT s.*, (SELECT count(*) FROM ndi.observations o WHERE o.source_id = s.id AND o.is_current) AS observations, EXISTS (SELECT 1 FROM ndi.data_agreements g WHERE g.source_id = s.id AND ' . DataSources::IN_FORCE . ') AS agreed FROM ndi.data_sources s ORDER BY s.active DESC, s.name'));
    }

    public function saveSource(Request $request, ?int $id = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        abort_unless($access->steward, 403, 'Only the national data steward maintains the source registry.');
        $data = $request->validate(['code' => 'required|string|max:40|regex:/^[A-Z0-9_.-]+$/|unique:pgsql.ndi.data_sources,code' . ($id ? ",$id" : ''), 'name' => 'required|string|max:300',
            'source_type' => 'required|in:census,survey,administrative,document,partner_system,community,field_collection,other', 'owner' => 'nullable|string|max:300',
            'uri' => 'nullable|url|max:500', 'licence' => 'nullable|string|max:200', 'source_version' => 'nullable|string|max:40', 'active' => 'nullable|boolean', 'needs_agreement' => 'sometimes|boolean']);
        $data['active'] = $data['active'] ?? true;
        if ($id) DB::table('ndi.data_sources')->where('id', $id)->update($data + ['updated_at' => now()]);
        else $id = DB::table('ndi.data_sources')->insertGetId($data);
        Audit::log($access, 'data_sources', $id, 'save', null, $data);
        return response()->json(['id' => $id]);
    }

    // ── Quality flags: proposed by rules, decided by people ─────────────────
    public function flags(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'nullable|in:open,confirmed,dismissed', 'flag_type' => 'nullable|string|max:20', 'level' => 'nullable|in:province,district,ds,gn', 'code' => 'nullable|string|max:20', 'indicator_id' => 'nullable|integer']);
        $query = DB::table('ndi.quality_flags as f')->join('ndi.observations as o', 'o.id', '=', 'f.observation_id')->join('ndi.indicators as i', 'i.id', '=', 'o.indicator_id')
            ->join('ndi.gn_units as u', 'u.gn_code', '=', 'o.gn_code')->where('o.is_current', true)
            ->select('f.*', 'o.gn_code', 'o.indicator_id', 'o.access_level', 'o.period', 'o.value_numeric', 'o.status as observation_status', 'i.code as indicator_code', 'i.name_en as indicator_name_en', 'i.name_si as indicator_name_si', 'i.name_ta as indicator_name_ta', 'i.unit',
                'u.name_en as gn_name_en', 'u.name_si as gn_name_si', 'u.name_ta as gn_name_ta', 'u.ds_en');
        $access->constrain($query, 'view', 'o.gn_code', 'indicator:i.id', 'o.access_level');
        $query->where('f.status', $data['status'] ?? 'open');
        if (!empty($data['flag_type'])) $query->where('f.flag_type', $data['flag_type']);
        if (!empty($data['indicator_id'])) $query->where('o.indicator_id', $data['indicator_id']);
        if (!empty($data['level']) && !empty($data['code'])) $query->where('u.' . NdiAccess::GEO_COLUMN[$data['level']], $data['code']);
        $page = $query->orderByDesc('f.confidence')->orderByDesc('f.id')->paginate(30);
        $page->getCollection()->transform(function ($f) use ($access) {
            $f->detail = json_decode($f->detail, true);
            $f->can_review = $f->status === 'open' && $access->can('verify', $f->gn_code, (int) $f->indicator_id, $f->access_level);
            return $f;
        });
        return response()->json($page);
    }

    public function reviewFlag(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'required|in:confirmed,dismissed', 'note' => 'required|string|min:3|max:2000']);
        $flag = DB::selectOne('SELECT f.*, o.gn_code, o.access_level, o.indicator_id FROM ndi.quality_flags f JOIN ndi.observations o ON o.id = f.observation_id JOIN ndi.indicators i ON i.id = o.indicator_id WHERE f.id = ?', [$id]);
        if (!$flag) return response()->json(['message' => 'Not found.'], 404);
        if ($flag->status !== 'open') return response()->json(['message' => 'This flag is already decided.'], 409);
        if (!$access->can('verify', $flag->gn_code, (int) $flag->indicator_id, $flag->access_level)) return response()->json(['message' => 'Only a verifier for this GN division can decide flags.'], 403);
        DB::table('ndi.quality_flags')->where('id', $id)->update(['status' => $data['status'], 'review_note' => $data['note'], 'reviewed_by_sub' => $access->sub, 'reviewed_by_name' => $access->name, 'reviewed_at' => now()]);
        Audit::log($access, 'quality_flags', $id, 'review', ['status' => 'open'], $data);
        return response()->json(['ok' => true, 'hint' => $data['status'] === 'confirmed' ? 'Reject the observation or submit a corrected value; confirming a flag does not change the data.' : null]);
    }

    // ── helpers ──────────────────────────────────────────────────────────────
    private function orgIds(NdiAccess $access): array
    {
        if (!$access->sub) return [];
        return DB::table('ndi.org_members')->where('keycloak_sub', $access->sub)->where('valid_from', '<=', now()->toDateString())
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', now()->toDateString()))->distinct()->pluck('organization_id')->map(fn ($v) => (int) $v)->all();
    }

    /** Responding commits the organisation: only roles that do more than read and enter data may. */
    private function respondsFor(NdiAccess $access, int $orgId): bool
    {
        return $access->mayIn($orgId, ['verify', 'approve', 'export', 'propose', 'manage']);
    }

    private function reportsToCycle(int $id, int $parent): bool
    {
        for ($i = 0, $cursor = $parent; $cursor && $i < 50; $i++) {
            if ($cursor === $id) return true;
            $cursor = (int) DB::table('ndi.coordination_bodies')->where('id', $cursor)->value('reports_to_id');
        }
        return false;
    }
}
