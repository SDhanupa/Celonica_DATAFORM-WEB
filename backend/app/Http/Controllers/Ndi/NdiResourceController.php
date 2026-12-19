<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\CoverageAreas;
use App\Services\Ndi\DataSources;
use App\Services\Ndi\DrawnAreas;
use App\Services\Ndi\Evidence;
use App\Services\Ndi\FactorTree;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\Sorting;
use App\Services\Ndi\Spatial;
use App\Services\Ndi\Verification;
use App\Services\Ndi\VillageProfiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Village Resource Profile workflow (Appendix 4, UI/UX §9): profile submission and review, the resource
 * register, the risk profile and community validation. Every read is scope-filtered by NdiAccess.
 */
class NdiResourceController extends Controller
{
    private const PERIOD = ['required', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/'];
    private const SECTIONS = 'natural,physical,human,financial,social,institutional,cultural,food_security,risk';
    private const ACCESS = 'public,internal,restricted,confidential';
    private const ORG_TYPES = 'funeral_aid,farmer,water_user,women,youth,elders,producer,cooperative,savings_credit,village_development,disaster_response,volunteer,religious,disability,dispute_resolution,other';
    private const FEEDBACK_ON = 'observation,item_fact,asset,risk,organization,profile,plan,project';
    // Register kind => its column in evidence_links, verification_log and coverage_areas.
    private const OWNER = ['asset' => 'asset_id', 'risk' => 'risk_id', 'organization' => 'community_organization_id'];

    public function __construct(private VillageProfiles $profiles) {}

    // ── Village profiles ─────────────────────────────────────────────────────
    public function openProfile(Request $request): JsonResponse
    {
        $data = $request->validate(['gn_code' => 'required|string|max:20', 'period' => self::PERIOD, 'life_code' => 'nullable|string|max:40|regex:/^[A-Za-z0-9\/._-]+$/']);
        return response()->json($this->profiles->open(NdiAccess::fromRequest($request), $data['gn_code'], $data['period'], $data['life_code'] ?? null));
    }

    public function submitProfile(Request $request, int $id): JsonResponse
    {
        return response()->json($this->profiles->submit(NdiAccess::fromRequest($request), $id));
    }

    public function reviewProfile(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => 'required|in:community_validated,verified,needs_correction', 'note' => 'nullable|string|max:2000']);
        return response()->json($this->profiles->review(NdiAccess::fromRequest($request), $id, $data['status'], $data['note'] ?? null));
    }

    /** Verification queue for profiles: everything the caller can review, oldest submission first. */
    public function profiles(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'nullable|in:draft,submitted,community_validated,verified,needs_correction', 'level' => 'nullable|in:province,district,ds,gn', 'code' => 'nullable|string|max:20']);
        $query = DB::table('ndi.village_profiles as p')->join('ndi.gn_units as u', 'u.gn_code', '=', 'p.gn_code')
            ->select('p.*', 'u.name_en as gn_name_en', 'u.name_si as gn_name_si', 'u.name_ta as gn_name_ta', 'u.ds_en', 'u.dis_en')
            ->selectRaw("(SELECT count(*) FROM ndi.observations o WHERE o.gn_code = p.gn_code AND o.period = p.period AND o.is_current AND o.status <> 'draft') AS answers")
            ->selectRaw("(SELECT count(*) FROM ndi.community_feedback f WHERE f.gn_code = p.gn_code AND f.status = 'open') AS open_feedback");
        $access->constrain($query, 'view', 'p.gn_code', null, "'public'");
        if (!empty($data['status'])) $query->where('p.status', $data['status']);
        if (!empty($data['level']) && !empty($data['code'])) $query->where('u.' . NdiAccess::GEO_COLUMN[$data['level']], $data['code']);
        $page = $query->orderByRaw('p.submitted_at NULLS LAST')->orderBy('p.id')->paginate(25);
        $page->getCollection()->transform(function ($p) use ($access) {
            $p->can_review = $access->can('verify', $p->gn_code, null, 'public') && ($p->submitted_by_sub !== $access->sub || $access->steward);
            return $p;
        });
        return response()->json($page);
    }

    // ── Resource register ────────────────────────────────────────────────────
    public function assets(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['gn_code' => 'nullable|string|max:20', 'level' => 'nullable|in:province,district,ds,gn', 'code' => 'nullable|string|max:20',
            'section' => 'nullable|in:' . self::SECTIONS, 'ceycode' => 'nullable|string|max:6', 'q' => 'nullable|string|max:80', 'status' => 'nullable|string|max:24', 'page' => 'nullable|integer|min:1']);
        $query = DB::table('ndi.resource_assets as a')->join('ndi.gn_units as u', 'u.gn_code', '=', 'a.gn_code')->leftJoin('ndi.data_sources as s', 's.id', '=', 'a.source_id')
            ->where('a.active', true)
            ->select('a.*', 'u.name_en as gn_name_en', 'u.name_si as gn_name_si', 'u.name_ta as gn_name_ta', 'u.ds_en', 's.name as source_name')
            ->selectRaw("(SELECT count(*) FROM ndi.community_feedback f WHERE f.target_type = 'asset' AND f.target_id = a.id AND f.status = 'open') AS open_feedback");
        $access->visibleRecords($query, 'a');
        $this->filters($query, $data, 'a');
        if (!empty($data['section'])) $query->where('a.section', $data['section']);
        if (!empty($data['q'])) $query->where(fn ($w) => $w->where('a.name', 'ilike', '%' . $data['q'] . '%')->orWhere('a.asset_type', 'ilike', '%' . $data['q'] . '%'));
        Sorting::by($query, $request, ['name' => 'lower(a.name)', 'quantity' => 'a.quantity', 'area' => 'a.area_ha', 'condition' => Sorting::scale('a.condition', 'good', 'fair', 'poor', 'unusable', 'unknown'), 'operating' => 'a.operating_status', 'status' => 'a.status']);
        $page = $query->orderBy('a.section')->orderBy('a.name')->orderBy('a.id')->paginate(30);
        Audit::restricted($access, 'resource_assets', $page->items(), 'list');
        $page->getCollection()->transform(fn ($a) => $this->decorate($access, $a, 'asset'));
        return response()->json($page);
    }

    /** One asset, risk or community organisation with its areas, evidence, verification history and feedback. */
    public function record(Request $request, string $kind, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $table = $this->table($kind);
        $shape = $kind === 'organization' ? '' : ', ' . DrawnAreas::shape('a.area_geom');
        $row = DB::selectOne("SELECT a.*$shape, u.name_en AS gn_name_en, u.name_si AS gn_name_si, u.name_ta AS gn_name_ta, u.ds_en, s.name AS source_name FROM ndi.$table a JOIN ndi.gn_units u ON u.gn_code = a.gn_code LEFT JOIN ndi.data_sources s ON s.id = a.source_id WHERE a.id = ?", [$id]);
        if (!$row || !$this->canSee($access, $row)) return response()->json(['message' => 'Not found.'], 404);
        if (in_array($row->access_level, ['restricted', 'confidential'], true)) Audit::log($access, $table, $id, 'view', null, null);
        $column = self::OWNER[$kind];
        // Who holds a position is personal data, shown like CDC members: only with restricted access for this GN.
        $seesNames = $kind === 'organization' && $access->can('view', $row->gn_code, null, 'restricted');
        $roles = $seesNames ? DB::select('SELECT id, role, holder_name, started_on, ended_on FROM ndi.community_organization_roles WHERE community_organization_id = ? ORDER BY ended_on NULLS FIRST, id', [$id]) : [];
        if ($roles) Audit::log($access, 'community_organization_roles', "organization:$id", 'view', null, ['roles' => count($roles)]);
        $exact = $access->can('view', $row->gn_code, $row->ceycode, $row->access_level);
        if ($kind !== 'organization') DrawnAreas::choose($row, $exact);
        $history = DB::select("SELECT action, actor_name, reason, created_at, old_values, new_values FROM ndi.audit_log WHERE table_name = ? AND record_id = ? AND action <> 'view' ORDER BY id DESC LIMIT 50", [$table, (string) $id]);
        // The old positions are as exact as the present one, and follow the same rule.
        foreach ($history as $h) foreach (['old_values', 'new_values'] as $side) {
            $values = array_diff_key(json_decode((string) $h->$side, true) ?? [], ['geom' => 1, 'area_geom' => 1] + ($exact ? [] : ['latitude' => 1, 'longitude' => 1, 'area' => 1, 'collected_by_sub' => 1, 'collected_by_name' => 1, 'verified_by_sub' => 1]));
            $h->$side = $values ? json_encode($values, JSON_UNESCAPED_UNICODE) : null;
        }
        return response()->json([
            'record' => $this->decorate($access, $row, $kind),
            'overlaps' => $kind === 'organization' ? [] : DrawnAreas::overlaps($access, $table, $id),
            'attributes' => $kind === 'asset' ? DB::select('SELECT code, value, unit FROM ndi.resource_asset_attributes WHERE asset_id = ? ORDER BY code', [$id]) : [],
            'roles' => $roles,
            'roles_visible' => $seesNames,
            'covers' => $kind === 'risk' ? [] : (CoverageAreas::of($column, [$id])[$id] ?? []),
            'evidence' => Evidence::of($access, $kind, [$id], $row->ceycode),
            'log' => DB::select("SELECT l.from_status, l.to_status, l.comment, l.created_at, l.actor_name, o.name AS organization_name FROM ndi.verification_log l LEFT JOIN ndi.organizations o ON o.id = l.organization_id WHERE l.$column = ? ORDER BY l.created_at DESC, l.id DESC", [$id]),
            'feedback' => DB::select('SELECT * FROM ndi.community_feedback WHERE target_type = ? AND target_id = ? ORDER BY created_at DESC', [$kind, $id]),
            'history' => $history,
        ]);
    }

    public function saveAsset(Request $request, ?int $id = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate([
            'gn_code' => 'required|string|max:20', 'ceycode' => 'nullable|string|max:6', 'section' => 'required|in:' . self::SECTIONS,
            'asset_type' => 'required|string|max:40|regex:/^[a-z0-9_]+$/', 'name' => 'required|string|max:300', 'description' => 'nullable|string|max:4000',
            'quantity' => 'nullable|numeric|min:0', 'unit' => 'nullable|string|max:40',
            'condition' => 'required|in:good,fair,poor,unusable,unknown', 'ownership' => 'required|in:public,community,private,religious,state_enterprise,cooperative,unknown',
            'capacity' => 'nullable|string|max:500', 'operating_status' => 'required|in:operational,partly_operational,not_operational,under_construction,unused,unknown',
            'latitude' => 'nullable|numeric|between:5.8,10|required_with:longitude', 'longitude' => 'nullable|numeric|between:79.4,82|required_with:latitude', 'area' => 'nullable|array',
            'location_name' => 'nullable|string|max:300', 'access_level' => 'required|in:' . self::ACCESS,
            'source_id' => 'nullable|integer', 'source_note' => 'nullable|string|max:1000', 'collected_on' => 'nullable|date|before_or_equal:today',
            'covers' => CoverageAreas::RULE, 'covers.*' => 'string|max:20',
            'attributes' => 'nullable|array|max:40', 'attributes.*.code' => 'required|string|max:40|regex:/^[a-z0-9_]+$/|distinct', 'attributes.*.value' => 'required|string|max:500', 'attributes.*.unit' => 'nullable|string|max:40',
        ]);
        if (!$access->gn($data['gn_code'])) return response()->json(['errors' => ['gn_code' => ['Unknown GN division.']]], 422);
        if (!empty($data['ceycode']) && !DB::table('public.administrations')->where('ceycode', $data['ceycode'])->exists()) return response()->json(['errors' => ['ceycode' => ['No Administration factor has this CEYCODE.']]], 422);
        $grant = $access->grantFor('submit', $data['gn_code'], $data['ceycode'] ?? null, $data['access_level']);
        if (!$grant) return response()->json(['message' => 'You cannot register resources for this GN division, subject or data class.'], 403);

        return DB::transaction(function () use ($access, $data, $id, $grant) {
            $old = $id ? DB::selectOne('SELECT *, ST_AsGeoJSON(area_geom) AS area FROM ndi.resource_assets WHERE id = ? AND active FOR UPDATE', [$id]) : null;
            if ($id && !$old) return response()->json(['message' => 'Not found.'], 404);
            if ($old && !$access->can('submit', $old->gn_code, $old->ceycode, $old->access_level)) return response()->json(['message' => 'You cannot edit this record.'], 403);
            $this->checkSource($data, $old);
            $dupe = DB::table('ndi.resource_assets')->where(['gn_code' => $data['gn_code'], 'asset_type' => $data['asset_type'], 'active' => true])
                ->whereRaw('lower(trim(name)) = lower(trim(?))', [$data['name']])->when($id, fn ($q) => $q->where('id', '<>', $id))->value('id');
            if ($dupe) return response()->json(['message' => "This resource is already registered (#$dupe). Edit that record instead of adding it twice."], 409);

            $fields = array_intersect_key($data, array_flip(['gn_code', 'ceycode', 'section', 'asset_type', 'name', 'description', 'quantity', 'unit', 'condition', 'ownership', 'capacity',
                'operating_status', 'latitude', 'longitude', 'location_name', 'access_level', 'source_id', 'source_note', 'collected_on']));
            $fields = $this->place($data, $old, $data['covers'] ?? ($old ? array_column(CoverageAreas::of('asset_id', [$id])[$id] ?? [], 'gn_code') : [])) + $fields;
            // Any change sends the record back for verification.
            $fields += ['status' => 'unverified', 'location_verified' => false, 'verified_by_sub' => null, 'verified_by_name' => null, 'verified_at' => null, 'updated_at' => now()];
            if ($old) {
                DB::table('ndi.resource_assets')->where('id', $id)->update($fields);
                DB::table('ndi.resource_asset_attributes')->where('asset_id', $id)->delete();
            } else {
                $id = DB::table('ndi.resource_assets')->insertGetId($fields + ['organization_id' => $grant->organization_id, 'collected_by_sub' => $access->sub ?? 'unknown', 'collected_by_name' => $access->name]);
            }
            CoverageAreas::sync($access, 'asset_id', (int) $id, $data['covers'] ?? null, $data['gn_code']);
            $this->logStatus($access, 'asset', (int) $id, $old?->status, 'unverified', $grant, $old ? 'Changed' : 'Recorded');
            foreach ($data['attributes'] ?? [] as $attr) DB::table('ndi.resource_asset_attributes')->insert(['asset_id' => $id, 'code' => $attr['code'], 'value' => $attr['value'], 'unit' => $attr['unit'] ?? null]);
            Audit::log($access, 'resource_assets', $id, $old ? 'update' : 'create', $old ? $this->auditable((array) $old) : null, $this->auditable($fields + ['area' => isset($fields['area_geom']) ? DB::scalar('SELECT ST_AsGeoJSON(area_geom, 6) FROM ndi.resource_assets WHERE id = ?', [$id]) : (array_key_exists('area_geom', $fields) ? null : $old?->area)] + ['attributes' => $data['attributes'] ?? []]));
            return response()->json(['id' => $id, 'overlaps' => DrawnAreas::overlaps($access, 'resource_assets', (int) $id)], $old ? 200 : 201);
        });
    }

    // ── Risk profile ─────────────────────────────────────────────────────────
    public function risks(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['gn_code' => 'nullable|string|max:20', 'level' => 'nullable|in:province,district,ds,gn', 'code' => 'nullable|string|max:20',
            'hazard_type' => 'nullable|string|max:32', 'period' => ['nullable', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/'], 'ceycode' => 'nullable|string|max:6', 'status' => 'nullable|string|max:24', 'page' => 'nullable|integer|min:1']);
        $query = DB::table('ndi.risk_profiles as a')->join('ndi.gn_units as u', 'u.gn_code', '=', 'a.gn_code')->where('a.active', true)
            ->select('a.*', 'u.name_en as gn_name_en', 'u.name_si as gn_name_si', 'u.name_ta as gn_name_ta', 'u.ds_en');
        $access->visibleRecords($query, 'a');
        $this->filters($query, $data, 'a');
        if (!empty($data['hazard_type'])) $query->where('a.hazard_type', $data['hazard_type']);
        if (!empty($data['period'])) $query->where('a.period', $data['period']);
        Sorting::by($query, $request, ['hazard' => 'a.hazard_type', 'severity' => Sorting::scale('a.severity', 'low', 'medium', 'high', 'critical'), 'likelihood' => Sorting::scale('a.likelihood', 'rare', 'possible', 'likely', 'almost_certain'),
            'households' => 'a.households_exposed', 'action' => Sorting::scale('a.action_status', 'none', 'planned', 'in_progress', 'in_place'), 'status' => 'a.status']);
        $page = $query->orderByRaw("CASE a.severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")->orderBy('u.name_en')->paginate(30);
        Audit::restricted($access, 'risk_profiles', $page->items(), 'list');
        $page->getCollection()->transform(fn ($r) => $this->decorate($access, $r, 'risk'));
        return response()->json($page);
    }

    public function saveRisk(Request $request, ?int $id = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate([
            'gn_code' => 'required|string|max:20', 'period' => self::PERIOD,
            'hazard_type' => 'required|in:drought,flood,landslide,cyclone,coastal_erosion,human_elephant_conflict,other_wildlife_conflict,price_fluctuation,input_shortage,disease_outbreak,fire,other',
            'hazard_detail' => 'nullable|string|max:1000', 'micro_location' => 'nullable|string|max:500',
            'latitude' => 'nullable|numeric|between:5.8,10|required_with:longitude', 'longitude' => 'nullable|numeric|between:79.4,82|required_with:latitude', 'area' => 'nullable|array',
            'exposed_sectors' => 'nullable|array|max:20', 'exposed_sectors.*' => 'string|max:60', 'severity' => 'required|in:low,medium,high,critical',
            'likelihood' => 'required|in:rare,possible,likely,almost_certain', 'households_exposed' => 'nullable|integer|min:0',
            'mitigation_infrastructure' => 'nullable|string|max:2000', 'response_capacity' => 'nullable|string|max:2000',
            'action_status' => 'required|in:none,planned,in_progress,in_place', 'ceycode' => 'nullable|string|max:6', 'access_level' => 'required|in:' . self::ACCESS,
            'source_id' => 'nullable|integer',
        ]);
        if ($data['hazard_type'] === 'other' && empty(trim((string) ($data['hazard_detail'] ?? '')))) return response()->json(['errors' => ['hazard_detail' => ['Describe the hazard.']]], 422);
        if (!$access->gn($data['gn_code'])) return response()->json(['errors' => ['gn_code' => ['Unknown GN division.']]], 422);
        $grant = $access->grantFor('submit', $data['gn_code'], $data['ceycode'] ?? null, $data['access_level']);
        if (!$grant) return response()->json(['message' => 'You cannot record risks for this GN division, subject or data class.'], 403);

        return DB::transaction(function () use ($access, $data, $id, $grant) {
            $old = $id ? DB::selectOne('SELECT *, ST_AsGeoJSON(area_geom) AS area FROM ndi.risk_profiles WHERE id = ? AND active FOR UPDATE', [$id]) : null;
            if ($id && !$old) return response()->json(['message' => 'Not found.'], 404);
            if ($old && !$access->can('submit', $old->gn_code, $old->ceycode, $old->access_level)) return response()->json(['message' => 'You cannot edit this record.'], 403);
            $this->checkSource($data, $old);
            $fields = array_intersect_key($data, array_flip(['gn_code', 'period', 'hazard_type', 'hazard_detail', 'micro_location', 'latitude', 'longitude', 'severity', 'likelihood',
                'households_exposed', 'mitigation_infrastructure', 'response_capacity', 'action_status', 'ceycode', 'access_level', 'source_id']));
            $fields = $this->place($data, $old) + $fields;
            $fields['exposed_sectors'] = '{' . implode(',', array_map(fn ($s) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], trim($s)) . '"', array_filter($data['exposed_sectors'] ?? [], 'strlen'))) . '}';
            $fields += ['status' => 'unverified', 'location_verified' => false, 'verified_by_sub' => null, 'verified_by_name' => null, 'verified_at' => null, 'updated_at' => now()];
            if ($old) DB::table('ndi.risk_profiles')->where('id', $id)->update($fields);
            else $id = DB::table('ndi.risk_profiles')->insertGetId($fields + ['organization_id' => $grant->organization_id, 'collected_by_sub' => $access->sub ?? 'unknown', 'collected_by_name' => $access->name]);
            $this->logStatus($access, 'risk', (int) $id, $old?->status, 'unverified', $grant, $old ? 'Changed' : 'Recorded');
            Audit::log($access, 'risk_profiles', $id, $old ? 'update' : 'create', $old ? $this->auditable((array) $old) : null, $this->auditable($fields + ['area' => isset($fields['area_geom']) ? DB::scalar('SELECT ST_AsGeoJSON(area_geom, 6) FROM ndi.risk_profiles WHERE id = ?', [$id]) : (array_key_exists('area_geom', $fields) ? null : $old?->area)]));
            return response()->json(['id' => $id, 'overlaps' => DrawnAreas::overlaps($access, 'risk_profiles', (int) $id)], $old ? 200 : 201);
        });
    }

    // ── Community organisations (A4.6 Community_Organization) ────────────────
    public function communityOrganizations(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['gn_code' => 'nullable|string|max:20', 'level' => 'nullable|in:province,district,ds,gn', 'code' => 'nullable|string|max:20', 'org_type' => 'nullable|in:' . self::ORG_TYPES,
            'activity_status' => 'nullable|in:active,partly_active,inactive,unknown', 'ceycode' => 'nullable|string|max:6', 'status' => 'nullable|string|max:24', 'q' => 'nullable|string|max:80', 'page' => 'nullable|integer|min:1']);
        $query = DB::table('ndi.community_organizations as a')->join('ndi.gn_units as u', 'u.gn_code', '=', 'a.gn_code')->leftJoin('ndi.data_sources as s', 's.id', '=', 'a.source_id')
            ->leftJoin('ndi.cdcs as c', 'c.id', '=', 'a.cdc_id')->where('a.active', true)
            ->select('a.*', 'u.name_en as gn_name_en', 'u.name_si as gn_name_si', 'u.name_ta as gn_name_ta', 'u.ds_en', 's.name as source_name', 'c.name as cdc_name')
            ->selectRaw("(SELECT count(*) FROM ndi.community_feedback f WHERE f.target_type = 'organization' AND f.target_id = a.id AND f.status = 'open') AS open_feedback");
        $access->visibleRecords($query, 'a');
        $this->filters($query, $data, 'a');
        foreach (['org_type', 'activity_status'] as $key) if (!empty($data[$key])) $query->where("a.$key", $data[$key]);
        if (!empty($data['q'])) $query->where('a.name', 'ilike', '%' . $data['q'] . '%');
        Sorting::by($query, $request, ['name' => 'lower(a.name)', 'members' => 'a.members_total', 'women' => 'a.members_female', 'activity' => Sorting::scale('a.activity_status', 'active', 'partly_active', 'inactive', 'unknown'), 'status' => 'a.status']);
        $page = $query->orderBy('a.org_type')->orderBy('a.name')->orderBy('a.id')->paginate(30);
        Audit::restricted($access, 'community_organizations', $page->items(), 'list');
        $page->getCollection()->transform(fn ($o) => $this->decorate($access, $o, 'organization'));
        return response()->json($page);
    }

    public function saveCommunityOrganization(Request $request, ?int $id = null): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate([
            'gn_code' => 'required|string|max:20', 'org_type' => 'required|in:' . self::ORG_TYPES, 'name' => 'required|string|max:300', 'description' => 'nullable|string|max:4000',
            'registration_no' => 'nullable|string|max:60', 'registered_with' => 'nullable|string|max:300', 'established_on' => 'nullable|date|before_or_equal:today',
            'members_total' => 'nullable|integer|min:0', 'members_female' => 'nullable|integer|min:0', 'members_youth' => 'nullable|integer|min:0',
            'activity_status' => 'required|in:active,partly_active,inactive,unknown', 'last_meeting_on' => 'nullable|date|before_or_equal:today', 'services' => 'nullable|string|max:2000',
            'cdc_id' => 'nullable|integer', 'linkage' => 'nullable|string|max:2000', 'ceycode' => 'nullable|string|max:6', 'access_level' => 'required|in:' . self::ACCESS,
            'source_id' => 'nullable|integer', 'source_note' => 'nullable|string|max:1000', 'collected_on' => 'nullable|date|before_or_equal:today',
            'covers' => CoverageAreas::RULE, 'covers.*' => 'string|max:20',
            'roles' => 'nullable|array|max:40', 'roles.*.role' => 'required|string|max:120', 'roles.*.holder_name' => 'required|string|max:200',
            'roles.*.started_on' => 'nullable|date', 'roles.*.ended_on' => 'nullable|date',
        ]);
        $bad = fn (string $field, string $message) => response()->json(['errors' => [$field => [$message]]], 422);
        if (!$access->gn($data['gn_code'])) return $bad('gn_code', 'Unknown GN division.');
        foreach (['members_female', 'members_youth'] as $part) if (isset($data[$part]) && (!isset($data['members_total']) || $data[$part] > $data['members_total'])) return $bad($part, 'This cannot be more than the total number of members.');
        foreach ($data['roles'] ?? [] as $r) if (!empty($r['started_on']) && !empty($r['ended_on']) && $r['ended_on'] < $r['started_on']) return $bad('roles', 'A position ends before it starts.');
        if (!empty($data['cdc_id']) && !DB::table('ndi.cdcs')->where(['id' => $data['cdc_id'], 'gn_code' => $data['gn_code']])->exists()) return $bad('cdc_id', 'Choose the Community Development Council of this GN division.');
        if (!empty($data['ceycode']) && !DB::table('public.administrations')->where('ceycode', $data['ceycode'])->exists()) return $bad('ceycode', 'No Administration factor has this CEYCODE.');
        $grant = $access->grantFor('submit', $data['gn_code'], $data['ceycode'] ?? null, $data['access_level']);
        if (!$grant) return response()->json(['message' => 'You cannot register organisations for this GN division, subject or data class.'], 403);
        $mayName = $access->can('submit', $data['gn_code'], null, 'restricted');
        if (!empty($data['roles']) && !$mayName) return response()->json(['message' => 'Names of office holders need access to restricted records for this GN division.'], 403);

        return DB::transaction(function () use ($access, $data, $id, $grant, $mayName) {
            $old = $id ? DB::selectOne('SELECT * FROM ndi.community_organizations WHERE id = ? AND active FOR UPDATE', [$id]) : null;
            if ($id && !$old) return response()->json(['message' => 'Not found.'], 404);
            if ($old && !$access->can('submit', $old->gn_code, $old->ceycode, $old->access_level)) return response()->json(['message' => 'You cannot edit this record.'], 403);
            $this->checkSource($data, $old);
            $dupe = DB::table('ndi.community_organizations')->where(['gn_code' => $data['gn_code'], 'org_type' => $data['org_type'], 'active' => true])
                ->whereRaw('lower(btrim(name)) = lower(btrim(?))', [$data['name']])->when($id, fn ($q) => $q->where('id', '<>', $id))->value('id');
            if ($dupe) return response()->json(['message' => "This organisation is already registered (#$dupe). Edit that record instead of adding it twice."], 409);

            $fields = array_diff_key($data, ['covers' => 1, 'roles' => 1])
                + ['status' => 'unverified', 'verified_by_sub' => null, 'verified_by_name' => null, 'verified_at' => null, 'updated_at' => now()];
            if ($old) DB::table('ndi.community_organizations')->where('id', $id)->update($fields);
            else $id = DB::table('ndi.community_organizations')->insertGetId($fields + ['organization_id' => $grant->organization_id, 'collected_by_sub' => $access->sub ?? 'unknown', 'collected_by_name' => $access->name]);
            CoverageAreas::sync($access, 'community_organization_id', (int) $id, $data['covers'] ?? null, $data['gn_code']);
            // The list of office holders is replaced only by someone who can see it.
            if ($mayName && array_key_exists('roles', $data)) {
                DB::table('ndi.community_organization_roles')->where('community_organization_id', $id)->delete();
                foreach ($data['roles'] ?? [] as $r) DB::table('ndi.community_organization_roles')->insert(['community_organization_id' => $id, 'role' => trim($r['role']), 'holder_name' => trim($r['holder_name']), 'started_on' => $r['started_on'] ?? null, 'ended_on' => $r['ended_on'] ?? null]);
            }
            $this->logStatus($access, 'organization', (int) $id, $old?->status, 'unverified', $grant, $old ? 'Changed' : 'Recorded');
            Audit::log($access, 'community_organizations', $id, $old ? 'update' : 'create', $old ? (array) $old : null, $fields + ['roles' => count($data['roles'] ?? [])]);
            return response()->json(['id' => $id], $old ? 200 : 201);
        });
    }

    // ── Shared: verification and retirement of register records ──────────────
    private function logStatus(NdiAccess $access, string $kind, int $id, ?string $from, string $to, object $grant, ?string $comment): void
    {
        DB::table('ndi.verification_log')->insert([self::OWNER[$kind] => $id, 'from_status' => $from, 'to_status' => $to, 'actor_sub' => $access->sub ?? 'unknown',
            'actor_name' => $access->name, 'organization_id' => $grant->organization_id, 'comment' => $comment]);
    }

    public function verifyRecord(Request $request, string $kind, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $table = $this->table($kind);
        $data = $request->validate(['status' => 'required|in:' . implode(',', Verification::STATUSES), 'comment' => 'nullable|string|max:2000', 'location_verified' => 'nullable|boolean']);
        return DB::transaction(function () use ($access, $kind, $table, $id, $data) {
            $row = DB::selectOne("SELECT * FROM ndi.$table WHERE id = ? AND active FOR UPDATE", [$id]);
            if (!$row) return response()->json(['message' => 'Not found.'], 404);
            $grant = $access->grantFor('verify', $row->gn_code, $row->ceycode, $row->access_level);
            if (!$grant) return response()->json(['message' => 'You cannot verify records for this GN division or subject.'], 403);
            if (!in_array($data['status'], Verification::settableBy($grant), true)) return response()->json(['message' => "Your organisation cannot set the status '{$data['status']}'."], 403);
            if (!Verification::transitionAllowed($row->status, $data['status'])) return response()->json(['errors' => ['status' => ["A record that is '$row->status' cannot become '{$data['status']}'."]]], 422);
            if ($row->collected_by_sub === $access->sub && !$access->steward) return response()->json(['message' => 'You cannot verify a record you entered.'], 403);
            $comment = trim((string) ($data['comment'] ?? ''));
            if ($data['status'] === 'rejected' && $comment === '') return response()->json(['errors' => ['comment' => ['Give a reason.']]], 422);
            $update = ['status' => $data['status'], 'verified_by_sub' => $access->sub, 'verified_by_name' => $access->name, 'verified_at' => now(), 'updated_at' => now()];
            if (property_exists($row, 'location_verified') && isset($data['location_verified'])) $update['location_verified'] = (bool) $data['location_verified'] && ($row->latitude !== null || trim((string) ($row->micro_location ?? '')) !== ''); // a risk may be placed by description
            DB::table("ndi.$table")->where('id', $id)->update($update);
            $this->logStatus($access, $kind, $id, $row->status, $data['status'], $grant, $comment ?: null);
            Audit::log($access, $table, $id, 'status', ['status' => $row->status], ['status' => $data['status']], $comment ?: null);
            $row = DB::table("ndi.$table")->find($id);
            unset($row->geom, $row->area_geom);
            return response()->json($row);
        });
    }

    public function retireRecord(Request $request, string $kind, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $table = $this->table($kind);
        $reason = trim((string) $request->validate(['reason' => 'required|string|min:5|max:1000'])['reason']);
        $row = DB::table("ndi.$table")->where(['id' => $id, 'active' => true])->first();
        if (!$row) return response()->json(['message' => 'Not found.'], 404);
        if (!$access->can('submit', $row->gn_code, $row->ceycode, $row->access_level)) return response()->json(['message' => 'You cannot retire this record.'], 403);
        // Retired, not deleted: the record and its history stay for audit.
        DB::table("ndi.$table")->where('id', $id)->update(['active' => false, 'updated_at' => now()]);
        Audit::log($access, $table, $id, 'retire', ['active' => true], ['active' => false], $reason);
        return response()->json(['ok' => true]);
    }

    // ── Community validation ─────────────────────────────────────────────────
    public function feedback(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['target_type' => 'nullable|in:' . self::FEEDBACK_ON, 'target_id' => 'nullable|integer', 'gn_code' => 'nullable|string|max:20',
            'status' => 'nullable|in:open,accepted,rejected,resolved', 'level' => 'nullable|in:province,district,ds,gn', 'code' => 'nullable|string|max:20']);
        $query = DB::table('ndi.community_feedback as f')->join('ndi.gn_units as u', 'u.gn_code', '=', 'f.gn_code')
            ->select('f.*', 'u.name_en as gn_name_en', 'u.name_si as gn_name_si', 'u.name_ta as gn_name_ta');
        // Community members see their own feedback; reviewers see feedback within their scope.
        $query->where(function ($w) use ($access) {
            $w->where('f.author_sub', $access->sub ?? '');
            if ($access->steward) $w->orWhereRaw('true');
            elseif ($access->hasAction('verify') || $access->hasAction('view')) $w->orWhere(fn ($q) => $access->constrain($q, 'view', 'f.gn_code', null, "'public'"));
        });
        foreach (['target_type', 'target_id', 'status'] as $key) if (!empty($data[$key])) $query->where("f.$key", $data[$key]);
        if (!empty($data['gn_code'])) $query->where('f.gn_code', $data['gn_code']);
        if (!empty($data['level']) && !empty($data['code'])) $query->where('u.' . NdiAccess::GEO_COLUMN[$data['level']], $data['code']);
        $page = $query->orderByDesc('f.created_at')->paginate(30);
        $page->getCollection()->transform(function ($f) use ($access) {
            $f->can_resolve = $f->status === 'open' && $access->can('verify', $f->gn_code, null, 'public');
            return $f;
        });
        return response()->json($page);
    }

    public function storeFeedback(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->sub) return response()->json(['message' => 'Sign in to give feedback.'], 403);
        $data = $request->validate(['target_type' => 'required|in:' . self::FEEDBACK_ON, 'target_id' => 'required|integer',
            'kind' => 'required|in:comment,confirm,dispute,correction', 'body' => 'required|string|min:3|max:3000', 'proposed_value' => 'nullable|required_if:kind,correction|string|max:500',
            'participant_role' => 'required|in:resident,cdc_member,gn_officer,officer,other']);

        $target = $this->feedbackTarget($data['target_type'], (int) $data['target_id']);
        if (!$target) return response()->json(['message' => 'The record does not exist.'], 404);
        // Feedback is given on records the person can see; residents see public records.
        if (!$access->steward && $target->access_level !== 'public' && !$access->can('view', $target->gn_code, $target->ceycode ?? null, $target->access_level)) {
            return response()->json(['message' => 'The record does not exist.'], 404);
        }
        // A role is a claim about the person: official roles need a matching active grant for this GN.
        $roleOrgTypes = ['cdc_member' => ['cdc'], 'gn_officer' => ['gn_office'], 'officer' => ['divisional_secretariat', 'district_secretariat', 'provincial_council', 'national_agency', 'government_institution']];
        if (isset($roleOrgTypes[$data['participant_role']]) && !$access->steward) {
            $ok = collect($access->grants())->contains(fn ($g) => in_array($g->org_type, $roleOrgTypes[$data['participant_role']], true) && $access->can('view', $target->gn_code, null, 'public'));
            if (!$ok) return response()->json(['errors' => ['participant_role' => ['You do not hold this role for this GN division.']]], 422);
        }
        $id = DB::table('ndi.community_feedback')->insertGetId([
            'target_type' => $data['target_type'], 'target_id' => $data['target_id'], 'gn_code' => $target->gn_code, 'kind' => $data['kind'],
            'body' => trim($data['body']), 'proposed_value' => $data['proposed_value'] ?? null, 'participant_role' => $data['participant_role'],
            'author_sub' => $access->sub, 'author_name' => $access->name,
        ]);
        Audit::log($access, 'community_feedback', $id, 'create', null, $data);
        return response()->json(DB::table('ndi.community_feedback')->find($id), 201);
    }

    public function resolveFeedback(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['status' => 'required|in:accepted,rejected,resolved', 'resolution_note' => 'required|string|min:3|max:2000']);
        $row = DB::table('ndi.community_feedback')->find($id);
        if (!$row) return response()->json(['message' => 'Not found.'], 404);
        if ($row->status !== 'open') return response()->json(['message' => 'This feedback is already closed.'], 409);
        if (!$access->can('verify', $row->gn_code, null, 'public')) return response()->json(['message' => 'Only a verifier for this GN division can close feedback.'], 403);
        DB::table('ndi.community_feedback')->where('id', $id)->update($data + ['resolved_by_sub' => $access->sub, 'resolved_by_name' => $access->name, 'resolved_at' => now()]);
        Audit::log($access, 'community_feedback', $id, 'resolve', ['status' => 'open'], $data);
        return response()->json(DB::table('ndi.community_feedback')->find($id));
    }

    // ── helpers ──────────────────────────────────────────────────────────────
    private function table(string $kind): string
    {
        return ['asset' => 'resource_assets', 'risk' => 'risk_profiles', 'organization' => 'community_organizations'][$kind] ?? abort(404);
    }

    private function canSee(NdiAccess $access, object $row): bool
    {
        return $access->steward || ($row->access_level === 'public' && $row->status !== 'rejected') || $access->can('view', $row->gn_code, $row->ceycode, $row->access_level);
    }

    private function filters($query, array $data, string $alias): void
    {
        if (!empty($data['gn_code'])) $query->where("$alias.gn_code", $data['gn_code']);
        if (!empty($data['level']) && !empty($data['code'])) $query->where('u.' . NdiAccess::GEO_COLUMN[$data['level']], $data['code']);
        if (!empty($data['ceycode'])) FactorTree::within($query, "$alias.ceycode", $data['ceycode']);
        if (!empty($data['status'])) $query->where("$alias.status", $data['status']);
    }

    private function decorate(NdiAccess $access, object $row, string $kind): object
    {
        $verify = $access->grantFor('verify', $row->gn_code, $row->ceycode, $row->access_level);
        $row->can_edit = $access->can('submit', $row->gn_code, $row->ceycode, $row->access_level);
        $row->can_verify = $verify !== null && $row->status !== 'rejected' && ($row->collected_by_sub !== $access->sub || $access->steward);
        $row->settable = $verify ? Verification::settableBy($verify) : [];
        // The stored geometry is the exact position in another notation.
        unset($row->geom, $row->area_geom);
        // Same rule as the map: exact coordinates only for people working in that GN (UI/UX §7).
        if (isset($row->latitude) && !$access->can('view', $row->gn_code, $row->ceycode, $row->access_level)) {
            $row->latitude = round((float) $row->latitude, 3);
            $row->longitude = round((float) $row->longitude, 3);
            $row->approximate = true;
        }
        // Who collected it is personal data: shown only to people with access beyond public.
        if (!$access->steward && !$row->can_edit && !$row->can_verify) unset($row->collected_by_sub, $row->collected_by_name, $row->verified_by_sub);
        else unset($row->collected_by_sub);
        if (isset($row->exposed_sectors) && is_string($row->exposed_sectors)) $row->exposed_sectors = $this->pgArray($row->exposed_sectors);
        return $row;
    }

    /** A new record, or one that changes its source, may only name a source that can be used today. */
    private function checkSource(array $data, ?object $old): void
    {
        if ($old && ($data['source_id'] ?? null) == $old->source_id) return;
        if ($problem = DataSources::problem($data['source_id'] ?? null)) throw ValidationException::withMessages(['source_id' => $problem]);
    }

    /**
     * Where the record lies. A drawn area decides the point; "area" left out keeps the stored outline, checked again because the
     * division may have changed, and null removes it.
     */
    private function place(array $data, ?object $old, ?array $covers = null): array
    {
        $sent = array_key_exists('area', $data);
        $area = $sent ? $data['area'] : json_decode((string) $old?->area, true);
        if ($area) {
            $place = DrawnAreas::read($area, $data['gn_code'], $covers);
            return ($sent ? ['area_geom' => $place['geom']] : []) + ['latitude' => $place['latitude'], 'longitude' => $place['longitude']];
        }
        if (isset($data['latitude'], $data['longitude']) && ($where = Spatial::locationProblem($data['gn_code'], (float) $data['latitude'], (float) $data['longitude']))) {
            throw ValidationException::withMessages(['latitude' => $where]);
        }
        return ($sent ? ['area_geom' => null] : []) + ['latitude' => $data['latitude'] ?? null, 'longitude' => $data['longitude'] ?? null];
    }

    /** Positions are audited once and readably: the outline as GeoJSON, not the database's own notation. */
    private function auditable(array $values): array
    {
        if (is_string($values['area'] ?? null)) $values['area'] = json_decode($values['area']);
        return array_diff_key($values, ['geom' => 1, 'area_geom' => 1]);
    }

    private function pgArray(string $value): array
    {
        $inner = trim($value, '{}');
        if ($inner === '') return [];
        return array_map(fn ($v) => stripcslashes(trim($v, '"')), str_getcsv($inner, ',', '"', '\\'));
    }

    private function feedbackTarget(string $type, int $id): ?object
    {
        return match ($type) {
            'observation' => DB::selectOne("SELECT o.gn_code, o.access_level, i.ceycode FROM ndi.observations o JOIN ndi.indicators i ON i.id = o.indicator_id WHERE o.id = ? AND o.status <> 'draft'", [$id]),
            'asset' => DB::selectOne('SELECT gn_code, access_level, ceycode FROM ndi.resource_assets WHERE id = ? AND active', [$id]),
            'risk' => DB::selectOne('SELECT gn_code, access_level, ceycode FROM ndi.risk_profiles WHERE id = ? AND active', [$id]),
            'organization' => DB::selectOne('SELECT gn_code, access_level, ceycode FROM ndi.community_organizations WHERE id = ? AND active', [$id]),
            'item_fact' => DB::selectOne('SELECT gn_code, access_level, ceycode FROM ndi.item_facts WHERE id = ?', [$id]),
            'profile' => DB::selectOne("SELECT gn_code, 'public' AS access_level FROM ndi.village_profiles WHERE id = ?", [$id]),
            'plan' => DB::selectOne('SELECT gn_code, access_level FROM ndi.development_plans WHERE id = ?', [$id]),
            'project' => DB::selectOne('SELECT l.gn_code, p.access_level FROM ndi.projects p JOIN ndi.project_locations l ON l.project_id = p.id WHERE p.id = ? ORDER BY l.coverage_share DESC LIMIT 1', [$id]),
            default => null,
        };
    }
}
