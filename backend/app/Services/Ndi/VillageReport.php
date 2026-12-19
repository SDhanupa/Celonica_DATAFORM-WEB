<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/** Everything the caller may see about one GN division in one period: the data behind the village report, its print-out and the public page. */
class VillageReport
{
    public static function of(NdiAccess $access, object $gn, string $period): array
    {
        $answers = DB::select(<<<'SQL'
            SELECT o.id, o.value_numeric, o.value_text, o.missing_reason, o.status, o.access_level, o.source, o.collected_on, o.updated_at, o.lower_bound, o.upper_bound,
                   i.id AS indicator_id, i.code, i.name_en, i.name_si, i.name_ta, i.unit, i.value_type, i.profile_section, i.ceycode, i.options, i.category_id,
                   c.name_en AS category_name, c.name_si AS category_si, c.name_ta AS category_ta, s.name AS source_name,
                   b.period AS previous_period, b.value_numeric AS previous_numeric, b.value_text AS previous_text
            FROM ndi.observations o JOIN ndi.indicators i ON i.id = o.indicator_id LEFT JOIN ndi.resource_categories c ON c.id = i.category_id LEFT JOIN ndi.data_sources s ON s.id = o.source_id
            LEFT JOIN LATERAL (SELECT p.period, p.value_numeric, p.value_text FROM ndi.observations p WHERE p.indicator_id = o.indicator_id AND p.gn_code = o.gn_code AND p.period < o.period
                                 AND p.is_current AND p.status NOT IN ('draft','rejected') AND p.missing_reason IS NULL ORDER BY p.period DESC LIMIT 1) b ON true
            WHERE o.gn_code = ? AND o.period = ? AND o.is_current AND o.status NOT IN ('draft','rejected')
            ORDER BY i.profile_section NULLS LAST, i.sort_order, i.code
            SQL, [$gn->gn_code, $period]);
        $answers = array_values(array_filter($answers, fn ($a) => $a->access_level === 'public' || $access->can('view', $gn->gn_code, (int) $a->indicator_id, $a->access_level)));
        Audit::restricted($access, 'observations', $answers, "village:$gn->gn_code:$period");
        foreach ($answers as $a) $a->options = $a->options ? json_decode($a->options) : null;

        $visible = fn (string $table) => DB::table("ndi.$table")->where(['gn_code' => $gn->gn_code, 'active' => true])->where('status', '<>', 'rejected')
            ->where(fn ($w) => $access->steward ? $w->whereRaw('true') : $w->where('access_level', 'public')->orWhere(fn ($q) => $access->constrain($q, 'view', 'gn_code', 'ceycode', 'access_level')));
        $assets = $visible('resource_assets')->orderBy('section')->orderBy('name')->get(['id', 'section', 'asset_type', 'name', 'quantity', 'unit', 'condition', 'ownership', 'operating_status', 'status', 'latitude', 'longitude', 'location_verified', 'ceycode', 'access_level']);
        foreach ($assets as $a) {
            // Exact coordinates only for people working in this GN, as on the map.
            if ($a->latitude !== null && !$access->can('view', $gn->gn_code, $a->ceycode, $a->access_level)) { $a->latitude = round((float) $a->latitude, 3); $a->longitude = round((float) $a->longitude, 3); $a->approximate = true; }
            unset($a->ceycode);
        }
        $risks = $visible('risk_profiles')->where('period', $period)->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")
            ->get(['id', 'hazard_type', 'hazard_detail', 'micro_location', 'severity', 'likelihood', 'households_exposed', 'mitigation_infrastructure', 'response_capacity', 'action_status', 'status', 'access_level']);
        $organizations = $visible('community_organizations')->orderBy('org_type')->orderBy('name')->get(['id', 'org_type', 'name', 'members_total', 'members_female', 'activity_status', 'services', 'status', 'access_level']);
        Audit::restricted($access, 'resource_assets', $assets, "village:$gn->gn_code");
        Audit::restricted($access, 'risk_profiles', $risks, "village:$gn->gn_code:$period");

        $statusCounts = [];
        foreach ([$answers, $assets->all(), $risks->all(), $organizations->all()] as $set) foreach ($set as $r) $statusCounts[$r->status] = ($statusCounts[$r->status] ?? 0) + 1;
        $sections = DB::select("SELECT profile_section AS section, count(*) AS questions FROM ndi.indicators WHERE active AND aggregation <> 'ratio' AND profile_section IS NOT NULL GROUP BY 1 ORDER BY 1");
        $answered = collect($answers)->groupBy('profile_section')->map->count();
        foreach ($sections as $s) $s->answered = $answered[$s->section] ?? 0;

        return [
            'gn' => $gn,
            'period' => $period,
            'profile' => DB::selectOne('SELECT * FROM ndi.village_profiles WHERE gn_code = ? AND period = ?', [$gn->gn_code, $period]),
            'sections' => $sections, 'answers' => $answers, 'assets' => $assets, 'risks' => $risks, 'organizations' => $organizations,
            'cdcs' => DB::select('SELECT id, name, status, established_on FROM ndi.cdcs WHERE gn_code = ? ORDER BY name', [$gn->gn_code]),
            // Same visibility as the plan and project screens: public plans only once approved; anything else needs a grant for its class.
            'plans' => array_values(array_filter(DB::select('SELECT id, title, status, access_level, period_start, period_end FROM ndi.development_plans WHERE gn_code = ? ORDER BY period_start DESC', [$gn->gn_code]),
                fn ($p) => ($p->access_level === 'public' && in_array($p->status, ['approved', 'active', 'closed'], true)) || $access->can('view', $gn->gn_code, null, $p->access_level))),
            'projects' => array_values(array_filter(DB::select('SELECT p.id, p.code, p.title, p.status, p.access_level, p.budget * l.coverage_share AS budget_share, p.currency FROM ndi.projects p JOIN ndi.project_locations l ON l.project_id = p.id WHERE l.gn_code = ? ORDER BY p.code', [$gn->gn_code]),
                fn ($p) => $p->access_level === 'public' || $access->can('view', $gn->gn_code, null, $p->access_level))),
            'gaps' => app(VillageProfiles::class)->missingRequired($gn->gn_code, $period),
            'appendix' => [
                'status_counts' => $statusCounts,
                // Counted from the answers above, so the table never hints at records the reader may not see.
                'sources' => collect($answers)->groupBy(fn ($a) => $a->source_name ?? $a->source)->map(fn ($set, $source) => (object) ['source' => $source, 'records' => $set->count(),
                    'first_collected' => $set->pluck('collected_on')->filter()->min(), 'last_collected' => $set->pluck('collected_on')->filter()->max()])->sortByDesc('records')->values()->all(),
                'open_flags' => DB::scalar("SELECT count(*) FROM ndi.quality_flags f JOIN ndi.observations o ON o.id = f.observation_id WHERE o.gn_code = ? AND o.period = ? AND o.is_current AND f.status = 'open'", [$gn->gn_code, $period]),
                'open_feedback' => DB::scalar("SELECT count(*) FROM ndi.community_feedback WHERE gn_code = ? AND status = 'open'", [$gn->gn_code]),
            ],
        ];
    }
}
