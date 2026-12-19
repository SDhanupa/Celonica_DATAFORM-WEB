<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\AreaFigures;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\Reports;
use App\Services\Ndi\Settings;
use App\Services\Ndi\Signals;
use App\Services\Ndi\Verification;
use App\Services\Ndi\VillageReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The profile of one area at any level, from a GN division to the country (Proposal §12, UI/UX §7), and the public village page. */
class NdiAreaController extends Controller
{
    private const PERIOD = ['nullable', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/'];

    public function show(Request $request, string $level, string $code): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $period = $request->validate(['period' => self::PERIOD])['period'] ?? Settings::defaultPeriod();
        $unit = DB::selectOne('SELECT * FROM ndi.geo_units WHERE level = ? AND code = ?', [$level, $code]);
        if (!$unit) return response()->json(['message' => 'Unknown area.'], 404);
        $column = $level === 'national' ? null : NdiAccess::GEO_COLUMN[$level];
        $in = fn ($q) => $column ? $q->where("u.$column", $code) : $q;
        $seen = fn (string $table) => $in(DB::table("ndi.$table as a")->join('ndi.gn_units as u', 'u.gn_code', '=', 'a.gn_code')->where('a.active', true)->where('a.status', '<>', 'rejected'))
            ->when(!$access->steward, fn ($q) => $q->where(fn ($w) => $w->where('a.access_level', 'public')->orWhere(fn ($x) => $access->constrain($x, 'view', 'a.gn_code', 'a.ceycode', 'a.access_level'))));

        // Indicators that have any result here up to the chosen period, each with the one before it.
        $indicators = DB::table('ndi.indicators as i')->leftJoin('ndi.resource_categories as c', 'c.id', '=', 'i.category_id')->where('i.active', true)
            ->whereExists(fn ($e) => $e->selectRaw('1')->from('ndi.indicator_results as r')->whereColumn('r.indicator_id', 'i.id')->where(['r.basis' => 'all', 'r.geo_level' => $level, 'r.geo_code' => $code])->where('r.period', '<=', (string) $period))
            ->orderBy('i.profile_section')->orderBy('c.sort_order')->orderBy('i.sort_order')->orderBy('i.code')
            ->get(['i.id', 'i.code', 'i.name_en', 'i.name_si', 'i.name_ta', 'i.unit', 'i.value_type', 'i.direction', 'i.profile_section', 'i.capital_id', 'i.options', 'i.access_level', 'i.min_public_sample', 'i.ceycode', 'c.name_en as category_en', 'c.name_si as category_si', 'c.name_ta as category_ta']);
        $figures = AreaFigures::of($access, $indicators, $level, $code, $period);
        $shown = $indicators->filter(fn ($i) => $figures[$i->id]['state'] === 'value')->values();

        $risks = Signals::risks($access, $level, $code, $period);
        $plans = $in(DB::table('ndi.development_plans as d')->join('ndi.gn_units as u', 'u.gn_code', '=', 'd.gn_code'));
        $access->visiblePlans($plans, 'd');
        return response()->json([
            'unit' => $unit, 'period' => $period,
            'figures' => $shown->map(fn ($i) => ['options' => $i->options ? json_decode($i->options) : null] + array_diff_key((array) $i, ['access_level' => 1, 'min_public_sample' => 1, 'ceycode' => 1, 'options' => 1]) + $figures[$i->id]),
            'withheld' => $indicators->count() - $shown->count(),
            'services' => Reports::services($access, $level, $code),
            'risk_period' => $risks['period'], 'risks' => $risks['hazards'],
            'organizations' => $seen('community_organizations')->groupBy('a.org_type')->orderByDesc('total')
                ->selectRaw("a.org_type, count(*) AS total, count(*) FILTER (WHERE a.activity_status = 'active') AS active, sum(a.members_total) AS members, count(DISTINCT a.gn_code) AS divisions")->get(),
            'cdcs' => $in(DB::table('ndi.cdcs as c')->join('ndi.gn_units as u', 'u.gn_code', '=', 'c.gn_code'))->groupBy('c.status')->selectRaw('c.status, count(*) AS n')->pluck('n', 'status'),
            'plans' => $plans->groupBy('d.status')->selectRaw('d.status, count(*) AS n')->pluck('n', 'status'),
            'profiles' => $in(DB::table('ndi.village_profiles as p')->join('ndi.gn_units as u', 'u.gn_code', '=', 'p.gn_code'))->where('p.period', (string) $period)->groupBy('p.status')->selectRaw('p.status, count(*) AS n')->pluck('n', 'status'),
        ]);
    }

    /** The line under every page: where the figures of this area and period come from and how far they can be trusted (UI/UX §3). */
    public function status(Request $request): JsonResponse
    {
        $data = $request->validate(['level' => 'nullable|in:national,province,district,ds,gn', 'code' => 'nullable|string|max:20', 'period' => self::PERIOD]);
        $period = $data['period'] ?? Settings::defaultPeriod();
        $level = $data['level'] ?? 'national';
        $records = fn () => DB::table('ndi.observations as o')->join('ndi.gn_units as u', 'u.gn_code', '=', 'o.gn_code')->where('o.is_current', true)->where('o.period', (string) $period)->whereNotIn('o.status', ['draft', 'rejected'])
            ->when($level !== 'national', fn ($q) => $q->where('u.' . NdiAccess::GEO_COLUMN[$level], $data['code'] ?? ''));
        $verified = "'" . implode("','", Verification::VERIFIED) . "'";
        $sum = $records()->selectRaw("count(*) AS records, count(*) FILTER (WHERE o.status IN ($verified)) AS verified, count(DISTINCT o.gn_code) AS divisions, max(o.updated_at) AS updated_at")->first();
        $total = (int) DB::table('ndi.geo_units')->where(['level' => $level, 'code' => $level === 'national' ? 'LK' : ($data['code'] ?? '')])->value('gn_count');
        return response()->json(['period' => $period, 'records' => (int) $sum->records, 'updated_at' => $sum->updated_at, 'verified_pct' => $sum->records ? round(100 * $sum->verified / $sum->records, 1) : null,
            'coverage_pct' => $total ? round(100 * $sum->divisions / $total, 1) : null,
            'sources' => $records()->leftJoin('ndi.data_sources as s', 's.id', '=', 'o.source_id')->selectRaw('coalesce(s.name, o.source) AS source, count(*) AS n')->groupByRaw('1')->orderByDesc('n')->limit(3)->pluck('source')]);
    }

    /**
     * What the main site shows about a village before anyone opens NDI. The main site names a village by its CCODE and NDI by its
     * P-code, so either is accepted and the P-code is returned for the links. Counts cover public records only. The outline is null
     * for the few divisions without one.
     */
    public function villageSummary(string $code): JsonResponse
    {
        $gn = DB::selectOne('SELECT u.gn_code, u.ccode, u.name_en, u.name_si, u.name_ta, u.ds_en, u.ds_si, u.ds_ta, u.dis_en, u.dis_si, u.dis_ta, u.pro_en, u.pro_si, u.pro_ta,
                round((ST_Area(s.geom::geography) / 1000000)::numeric, 2)::float AS area_km2, s.geom_detail AS outline
            FROM ndi.gn_units u LEFT JOIN ndi.gn_shapes s ON s.gn_code = u.gn_code WHERE u.gn_code = ? OR u.ccode = ? LIMIT 1', [$code, $code]);
        if (!$gn) return response()->json(['message' => 'Unknown GN division.'], 404);
        $gn->outline = $gn->outline ? json_decode($gn->outline) : null;
        $open = (bool) Settings::get('public_portal');
        $main = $open ? self::mainPeriod(self::publishedPeriods($gn->gn_code)) : null;
        return response()->json((array) $gn + ['public_page' => $open, 'period' => $main?->period, 'records' => (int) $main?->n, 'verified' => (int) $main?->verified]);
    }

    /** Periods with public records about a GN division, newest first, each with its number of records and of verified ones. */
    private static function publishedPeriods(string $gnCode): Collection
    {
        $verified = "'" . implode("','", Verification::VERIFIED) . "'";
        return DB::table('ndi.observations')->where(['gn_code' => $gnCode, 'is_current' => true, 'access_level' => 'public'])->whereNotIn('status', ['draft', 'rejected'])
            ->groupBy('period')->orderByDesc('period')->selectRaw("period, count(*) AS n, count(*) FILTER (WHERE status IN ($verified)) AS verified")->get();
    }

    /** A visitor wants the village's own survey; one stray newer answer should not hide it. */
    private static function mainPeriod(Collection $periods): ?object
    {
        return $periods->first(fn ($p) => $p->n >= 10) ?? $periods->first();
    }

    /**
     * The public village page (UI/UX §1 "Public Village Portal"): the newest published period of one GN division, without
     * signing in. Nobody gets more here than a visitor would, so what an officer checks on this page is what residents see.
     */
    public function village(string $gnCode): JsonResponse
    {
        if (!Settings::get('public_portal')) return response()->json(['message' => 'The public village pages are switched off.'], 403);
        $gn = DB::selectOne('SELECT * FROM ndi.gn_units WHERE gn_code = ?', [$gnCode]);
        if (!$gn) return response()->json(['message' => 'Unknown GN division.'], 404);
        $visitor = new NdiAccess(null, null, false);
        $periods = self::publishedPeriods($gnCode);
        $period = self::mainPeriod($periods)->period ?? Settings::defaultPeriod() ?? date('Y');
        $report = VillageReport::of($visitor, $gn, $period);
        $shape = DB::selectOne('SELECT centroid_lat AS lat, centroid_lng AS lng FROM ndi.gn_shapes WHERE gn_code = ?', [$gnCode]);
        // Who submitted and reviewed the profile, and what they wrote, is office business.
        $report['profile'] = $report['profile'] ? ['status' => $report['profile']->status] : null;
        return response()->json(array_diff_key($report, ['appendix' => 1, 'gaps' => 1]) + [
            'centroid' => $shape, 'periods' => $periods->pluck('period'), 'verified' => array_sum(array_intersect_key($report['appendix']['status_counts'], array_flip(Verification::VERIFIED))),
            'total' => array_sum($report['appendix']['status_counts']), 'sources' => $report['appendix']['sources'],
        ]);
    }
}
