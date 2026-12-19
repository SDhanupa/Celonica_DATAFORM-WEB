<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\DrawnAreas;
use App\Services\Ndi\FactorTree;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\PlanBaseline;
use App\Services\Ndi\Settings;
use App\Services\Ndi\Signals;
use App\Services\Ndi\Verification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Geographic Intelligence map layers (UI/UX §7). Boundaries are public geography; values are coloured on
 * the client from the scope-filtered analytics endpoint, and point layers are filtered here.
 */
class NdiMapController extends Controller
{
    private const POINT_LIMIT = 3000;

    /**
     * GN polygons inside an area as GeoJSON. Every feature carries its DS, district and province codes so
     * the client can colour GNs by the child unit being compared without a second geometry tree.
     */
    public function shapes(Request $request): Response
    {
        $data = $request->validate(['level' => 'nullable|in:national,province,district,ds,gn', 'code' => 'nullable|string|max:20']);
        $level = $data['level'] ?? 'national';
        $code = $level === 'national' ? 'LK' : (string) ($data['code'] ?? '');
        $column = $level === 'national' ? null : NdiAccess::GEO_COLUMN[$level];
        if ($level === 'gn') { $column = 'ds_code'; $code = (string) DB::table('ndi.gn_units')->where('gn_code', $data['code'] ?? '')->value('ds_code'); }
        $tier = in_array($level, ['national', 'province'], true) ? 'geom_coarse' : 'geom_detail';
        $version = Cache::remember('ndi:shapes:version', 3600, fn () => (string) (DB::table('ndi.gn_shapes')->max('built_at') ?? 'none'));
        $etag = '"' . md5("$version|$tier|$level|$code") . '"';
        if ($request->header('If-None-Match') === $etag) return response('', 304)->header('ETag', $etag);

        $body = Cache::remember("ndi:shapes:$tier:" . md5("$version|$column|$code"), 86400, function () use ($tier, $column, $code) {
            $rows = DB::table('ndi.gn_shapes as s')->join('ndi.gn_units as u', 'u.gn_code', '=', 's.gn_code')
                ->when($column, fn ($q) => $q->where("u.$column", $code))
                ->select('s.gn_code', "s.$tier as geom", 'u.ds_code', 'u.district_code', 'u.province_code', 'u.name_en', 'u.name_si', 'u.name_ta')->orderBy('s.gn_code')->cursor();
            $parts = [];
            foreach ($rows as $r) {
                // Geometry is stored as JSON; splice it in rather than decode and re-encode megabytes.
                $props = json_encode(['gn' => $r->gn_code, 'ds' => $r->ds_code, 'district' => $r->district_code, 'province' => $r->province_code,
                    'name_en' => $r->name_en, 'name_si' => $r->name_si, 'name_ta' => $r->name_ta], JSON_UNESCAPED_UNICODE);
                $parts[] = '{"type":"Feature","properties":' . $props . ',"geometry":{"type":"MultiPolygon","coordinates":' . $r->geom . '}}';
            }
            return '{"type":"FeatureCollection","features":[' . implode(',', $parts) . ']}';
        });

        return response($body, 200, ['Content-Type' => 'application/json', 'ETag' => $etag, 'Cache-Control' => 'private, max-age=3600']);
    }

    /** Point layers: registered resources, risk locations and project sites (at their GN centroid). */
    public function points(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['layer' => 'required|in:assets,risks,projects', 'level' => 'nullable|in:national,province,district,ds,gn', 'code' => 'nullable|string|max:20', 'section' => 'nullable|string|max:24', 'hazard_type' => 'nullable|string|max:32',
            'ceycode' => 'nullable|string|max:6', 'capital_id' => 'nullable|integer', 'pillar_id' => 'nullable|integer', 'goal' => 'nullable|integer|between:1,17', 'project_id' => 'nullable|integer', 'verified' => 'nullable|boolean',
            'period' => ['nullable', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/']]);
        $level = $data['level'] ?? 'national';
        $area = fn ($q, string $gnColumn) => $level === 'national' ? $q : $q->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.gn_units as au')->whereColumn('au.gn_code', $gnColumn)->where('au.' . NdiAccess::GEO_COLUMN[$level], $data['code'] ?? ''));

        if ($data['layer'] === 'projects') {
            $query = DB::table('ndi.projects as p')->join('ndi.project_locations as l', 'l.project_id', '=', 'p.id')->join('ndi.gn_shapes as s', 's.gn_code', '=', 'l.gn_code')
                ->where('p.status', '<>', 'cancelled')
                ->select('p.id', 'p.code', 'p.title as name', 'p.status', 'l.gn_code', 's.centroid_lat as lat', 's.centroid_lng as lng');
            if (!$access->steward) $query->where(fn ($w) => $w->where('p.access_level', 'public')->orWhere(fn ($q) => $access->constrain($q, 'view', 'l.gn_code', 'project:p.id', 'p.access_level')));
            $area($query, 'l.gn_code');
            if (!empty($data['project_id'])) $query->where('p.id', $data['project_id']);
            if (!empty($data['ceycode'])) $query->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.project_factors as f')->whereColumn('f.project_id', 'p.id')->tap(fn ($f) => FactorTree::within($f, 'f.ceycode', $data['ceycode'])));
            foreach (['capital_id', 'pillar_id'] as $key) if (!empty($data[$key])) $query->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.project_links as k')->whereColumn('k.project_id', 'p.id')->where("k.$key", $data[$key]));
            if (!empty($data['goal'])) $query->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.project_links as k')->join('ndi.sdg_targets as t', 't.id', '=', 'k.sdg_target_id')->whereColumn('k.project_id', 'p.id')->where('t.goal_id', $data['goal']));
            return response()->json(['layer' => 'projects', 'points' => $query->limit(self::POINT_LIMIT)->get(), 'precise' => false]);
        }

        $table = $data['layer'] === 'assets' ? 'resource_assets' : 'risk_profiles';
        $query = DB::table("ndi.$table as a")->where('a.active', true)->whereNotNull('a.latitude')->where('a.status', '<>', 'rejected')
            ->select('a.id', 'a.gn_code', 'a.latitude as lat', 'a.longitude as lng', 'a.status', 'a.access_level', 'a.ceycode', 'a.area_ha')
            // Outlines are drawn no finer than the map can show.
            ->selectRaw(DrawnAreas::shape('a.area_geom', ['national' => 0.002, 'province' => 0.001, 'district' => 0.0005, 'ds' => 0.0001, 'gn' => 0.0][$level]));
        $query->addSelect($data['layer'] === 'assets' ? ['a.name', 'a.section', 'a.asset_type', 'a.operating_status'] : ['a.hazard_type as name', 'a.severity', 'a.action_status']);
        if (!$access->steward) $query->where(fn ($w) => $w->where('a.access_level', 'public')->orWhere(fn ($q) => $access->constrain($q, 'view', 'a.gn_code', 'a.ceycode', 'a.access_level')));
        if (!empty($data['section']) && $data['layer'] === 'assets') $query->where('a.section', $data['section']);
        if (!empty($data['hazard_type']) && $data['layer'] === 'risks') $query->where('a.hazard_type', $data['hazard_type']);
        if (!empty($data['ceycode'])) FactorTree::within($query, 'a.ceycode', $data['ceycode']);
        if (!empty($data['verified'])) $query->whereIn('a.status', Verification::VERIFIED);
        if (!empty($data['period']) && $data['layer'] === 'risks') $query->where('a.period', $data['period']);
        // A record belongs to a framework through its factor's approved links; a register section also stands for its Capital.
        $linked = fn (callable $target) => fn ($e) => $target($e->selectRaw('1')->from('ndi.factor_mappings as m')->whereColumn('m.ceycode', 'a.ceycode')->where('m.status', 'approved')->whereRaw('(m.valid_to IS NULL OR m.valid_to >= current_date)'));
        if (!empty($data['capital_id'])) {
            $sections = $data['layer'] === 'assets' ? array_keys(PlanBaseline::SECTION_CAPITAL, DB::table('ndi.capitals')->where('id', $data['capital_id'])->value('code'), true) : [];
            $query->where(fn ($w) => $w->whereExists($linked(fn ($m) => $m->where('m.capital_id', $data['capital_id'])))->when($sections, fn ($q) => $q->orWhereIn('a.section', $sections)));
        }
        if (!empty($data['pillar_id'])) $query->whereExists($linked(fn ($m) => $m->where('m.pillar_id', $data['pillar_id'])));
        if (!empty($data['goal'])) $query->whereExists($linked(fn ($m) => $m->whereIn('m.sdg_target_id', fn ($t) => $t->select('id')->from('ndi.sdg_targets')->where('goal_id', $data['goal']))));
        $area($query, 'a.gn_code');
        $points = $query->limit(self::POINT_LIMIT)->get()->map(function ($p) use ($access) {
            // Exact locations only for people working in that GN; everyone else gets ~100 m precision.
            $exact = $access->can('view', $p->gn_code, $p->ceycode, $p->access_level);
            DrawnAreas::choose($p, $exact);
            if (!$exact) { $p->lat = round((float) $p->lat, 3); $p->lng = round((float) $p->lng, 3); $p->approximate = true; }
            unset($p->ceycode);
            return $p;
        });
        return response()->json(['layer' => $data['layer'], 'points' => $points]);
    }

    /** Hectares of each kind of land and under each hazard inside an area, ground claimed twice counted once (Proposal §11). */
    public function land(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['level' => 'nullable|in:national,province,district,ds,gn', 'code' => 'nullable|string|max:20', 'period' => ['nullable', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/']]);
        $level = $data['level'] ?? 'national';
        $code = $level === 'national' ? 'LK' : (string) ($data['code'] ?? '');
        $period = Signals::risks($access, $level, $code, $data['period'] ?? Settings::defaultPeriod())['period'];
        return response()->json(['land' => DrawnAreas::totals($access, 'resource_assets', $level, $code), 'risk_period' => $period,
            'hazards' => $period ? DrawnAreas::totals($access, 'risk_profiles', $level, $code, $period) : []]);
    }

    /** The GN division at a point (reverse geocoding for data entry and the map). */
    public function locate(Request $request): JsonResponse
    {
        $data = $request->validate(['lat' => 'required|numeric|between:5.8,10', 'lng' => 'required|numeric|between:79.4,82']);
        $gn = \App\Services\Ndi\Spatial::gnAt((float) $data['lat'], (float) $data['lng']);
        return $gn ? response()->json($gn) : response()->json(['message' => 'This point is not inside any GN division.'], 404);
    }

    /**
     * Nearest registered resources or risks to a point, by true distance (PostGIS KNN). Same visibility as the
     * point layer: public records for everyone, others within the caller's grants, exact positions only in scope.
     */
    public function nearest(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['lat' => 'required|numeric|between:5.8,10', 'lng' => 'required|numeric|between:79.4,82', 'layer' => 'required|in:assets,risks',
            'section' => 'nullable|string|max:24', 'asset_type' => 'nullable|string|max:40', 'hazard_type' => 'nullable|string|max:32',
            'within_km' => 'nullable|numeric|min:0.1|max:100', 'limit' => 'nullable|integer|min:1|max:50']);
        $table = $data['layer'] === 'assets' ? 'resource_assets' : 'risk_profiles';
        $point = 'ST_SetSRID(ST_MakePoint(?, ?), 4326)';
        $bind = [(float) $data['lng'], (float) $data['lat']];
        $query = DB::table("ndi.$table as a")->where('a.active', true)->whereNotNull('a.geom')->where('a.status', '<>', 'rejected')
            ->select('a.id', 'a.gn_code', 'a.latitude as lat', 'a.longitude as lng', 'a.status', 'a.access_level', 'a.ceycode')
            ->selectRaw("round(ST_Distance(a.geom::geography, $point::geography)::numeric) AS distance_m", $bind)
            ->addSelect($data['layer'] === 'assets' ? ['a.name', 'a.section', 'a.asset_type', 'a.operating_status'] : ['a.hazard_type as name', 'a.severity', 'a.action_status'])
            ->whereRaw("ST_DWithin(a.geom::geography, $point::geography, ?)", [...$bind, 1000 * (float) ($data['within_km'] ?? 25)])
            ->orderByRaw("a.geom <-> $point", $bind)->limit((int) ($data['limit'] ?? 10));
        if (!$access->steward) $query->where(fn ($w) => $w->where('a.access_level', 'public')->orWhere(fn ($q) => $access->constrain($q, 'view', 'a.gn_code', 'a.ceycode', 'a.access_level')));
        if ($data['layer'] === 'assets') {
            if (!empty($data['section'])) $query->where('a.section', $data['section']);
            if (!empty($data['asset_type'])) $query->where('a.asset_type', $data['asset_type']);
        } elseif (!empty($data['hazard_type'])) $query->where('a.hazard_type', $data['hazard_type']);
        $rows = $query->get()->map(function ($p) use ($access) {
            if (!$access->can('view', $p->gn_code, $p->ceycode, $p->access_level)) { $p->lat = round((float) $p->lat, 3); $p->lng = round((float) $p->lng, 3); $p->approximate = true; }
            unset($p->ceycode);
            return $p;
        });
        return response()->json(['layer' => $data['layer'], 'from' => ['lat' => (float) $data['lat'], 'lng' => (float) $data['lng']], 'results' => $rows]);
    }
}
