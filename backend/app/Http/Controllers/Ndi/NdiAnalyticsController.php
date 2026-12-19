<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Aggregator;
use App\Services\Ndi\AreaFigures;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\Settings;
use App\Services\Ndi\Verification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Dashboards read only precomputed results; each value is filtered by NdiAccess::canSeeArea. */
class NdiAnalyticsController extends Controller
{
    /** Positional area binding first, then named ones: PDO cannot mix, so the area code becomes :area. */
    private function named(array $areaBind, array $named): array
    {
        return $areaBind ? ['area' => $areaBind[0]] + $named : $named;
    }

    private function period(Request $request): ?string
    {
        $data = $request->validate(['period' => ['nullable', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/'], 'basis' => 'nullable|in:all,verified']);
        return $data['period'] ?? Settings::defaultPeriod();
    }

    private const CHILD_LEVEL = ['national' => 'province', 'province' => 'district', 'district' => 'ds', 'ds' => 'gn', 'gn' => null];

    /**
     * National dashboard (UI/UX §4), for the whole country or one area: selecting an area on the map or in the
     * comparison table re-scopes every figure. Counts are aggregates only, so no record content leaves the API.
     */
    public function overview(Request $request): JsonResponse
    {
        $period = $this->period($request);
        $area = $request->validate(['level' => 'nullable|in:national,province,district,ds,gn', 'code' => 'nullable|string|max:20|required_unless:level,national,null']);
        $level = $area['level'] ?? 'national';
        $code = $level === 'national' ? 'LK' : $area['code'];
        $unit = DB::selectOne('SELECT level, code, parent_code, name_en, name_si, name_ta, gn_count FROM ndi.geo_units WHERE level = ? AND (? = \'national\' OR code = ?)', [$level, $level, $code]);
        abort_unless($unit, 404, 'Unknown area.');

        // GN divisions inside the area, as a CTE every query starts with (its one binding goes first).
        $areaCte = 'WITH area AS (SELECT gn_code FROM ndi.gn_units WHERE ' . ($level === 'national' ? 'true' : NdiAccess::GEO_COLUMN[$level] . ' = ?') . ') ';
        $areaBind = $level === 'national' ? [] : [$code];
        $in = fn (string $column) => "$column IN (SELECT gn_code FROM area)";
        $verified = "'" . implode("','", Verification::VERIFIED) . "'";
        // A project spanning several areas counts once; its budget is attributed by coverage share (or evenly) so
        // totals across sibling areas never exceed the real budget (UI/UX §10).
        $projectShare = "SELECT p.id, p.budget, CASE WHEN bool_and(l.coverage_share IS NOT NULL) THEN least(1, sum(l.coverage_share) FILTER (WHERE {$in('l.gn_code')}))
                                ELSE count(*) FILTER (WHERE {$in('l.gn_code')})::numeric / count(*) END AS share
                         FROM ndi.projects p JOIN ndi.project_locations l ON l.project_id = p.id
                         WHERE p.status IN ('approved','active') GROUP BY p.id, p.budget HAVING count(*) FILTER (WHERE {$in('l.gn_code')}) > 0";
        $kpi = DB::selectOne(str_replace('= ?', '= :area', $areaCte) . <<<SQL
            SELECT
              (SELECT count(*) FROM ndi.indicators WHERE active) AS indicators,
              {$unit->gn_count}::int AS gn_total,
              (SELECT count(DISTINCT gn_code) FROM ndi.observations WHERE is_current AND period = :p1 AND status NOT IN ('rejected','draft') AND {$in('gn_code')}) AS gn_with_data,
              (SELECT count(*) FROM ndi.observations WHERE is_current AND period = :p2 AND status NOT IN ('rejected','draft') AND {$in('gn_code')}) AS observations,
              (SELECT count(*) FROM ndi.observations WHERE is_current AND period = :p3 AND status IN ($verified) AND {$in('gn_code')}) AS verified_observations,
              (SELECT count(*) FROM ndi.observations WHERE is_current AND status = 'unverified' AND {$in('gn_code')}) AS awaiting_verification,
              (SELECT count(*) FROM ndi.factor_mappings WHERE status = 'approved' AND target_type IN ('capital','pillar','sdg_target') AND (valid_to IS NULL OR valid_to >= current_date)) AS mappings_approved,
              (SELECT count(*) FROM ndi.factor_mappings WHERE status = 'pending') AS mappings_pending,
              (SELECT count(*) FROM ($projectShare) ps) AS projects_active,
              (SELECT coalesce(round(sum(budget * share), 2), 0) FROM ($projectShare) ps) AS projects_budget,
              (SELECT count(*) FROM ndi.development_plans WHERE status IN ('approved','active') AND {$in('gn_code')}) AS plans_active,
              (SELECT count(*) FROM ndi.cdcs WHERE status = 'active' AND {$in('gn_code')}) AS cdcs_active
            SQL, $this->named($areaBind, ['p1' => $period, 'p2' => $period, 'p3' => $period]));

        // Regional comparison: like-for-like period, with the GN base so coverage is never read as performance.
        $child = self::CHILD_LEVEL[$level];
        $regions = [];
        if ($child) {
            $childCol = NdiAccess::GEO_COLUMN[$child];
            $regions = DB::select(<<<SQL
                SELECT gu.code, gu.name_en, gu.name_si, gu.name_ta, gu.gn_count,
                       coalesce(o.gn_with_data, 0) AS gn_with_data, coalesce(o.observations, 0) AS observations, coalesce(o.verified, 0) AS verified,
                       coalesce(f.open_flags, 0) AS open_flags, coalesce(pr.projects, 0) AS projects, coalesce(c.cdcs, 0) AS cdcs
                FROM ndi.geo_units gu
                LEFT JOIN (SELECT u.$childCol AS code, count(DISTINCT ob.gn_code) AS gn_with_data, count(*) AS observations, count(*) FILTER (WHERE ob.status IN ($verified)) AS verified
                           FROM ndi.observations ob JOIN ndi.gn_units u ON u.gn_code = ob.gn_code
                           WHERE ob.is_current AND ob.period = ? AND ob.status NOT IN ('rejected','draft') GROUP BY 1) o ON o.code = gu.code
                LEFT JOIN (SELECT u.$childCol AS code, count(*) AS open_flags FROM ndi.quality_flags q JOIN ndi.observations ob ON ob.id = q.observation_id
                           JOIN ndi.gn_units u ON u.gn_code = ob.gn_code WHERE q.status = 'open' GROUP BY 1) f ON f.code = gu.code
                LEFT JOIN (SELECT u.$childCol AS code, count(DISTINCT l.project_id) AS projects FROM ndi.project_locations l JOIN ndi.projects p ON p.id = l.project_id
                           JOIN ndi.gn_units u ON u.gn_code = l.gn_code WHERE p.status IN ('approved','active') GROUP BY 1) pr ON pr.code = gu.code
                LEFT JOIN (SELECT u.$childCol AS code, count(*) AS cdcs FROM ndi.cdcs cd JOIN ndi.gn_units u ON u.gn_code = cd.gn_code WHERE cd.status = 'active' GROUP BY 1) c ON c.code = gu.code
                WHERE gu.level = ? AND (? = 'national' OR gu.parent_code = ?)
                ORDER BY gu.name_en
                SQL, [$period, $child, $level, $code]);
        }

        // Data-quality alerts, kept apart from performance figures (UI/UX §4).
        $alerts = [
            'open_flags' => DB::select($areaCte . "SELECT q.flag_type, count(*) AS n FROM ndi.quality_flags q JOIN ndi.observations o ON o.id = q.observation_id WHERE q.status = 'open' AND {$in('o.gn_code')} GROUP BY 1 ORDER BY 2 DESC", $areaBind),
            // Stale: the newest data in this area is older than the indicator's own reporting cycle allows.
            'stale_indicators' => (int) DB::scalar($areaCte . "SELECT count(*) FROM (
                    SELECT i.id, i.frequency, max(o.period) AS latest FROM ndi.indicators i JOIN ndi.observations o ON o.indicator_id = i.id
                    WHERE i.active AND o.is_current AND o.status NOT IN ('rejected','draft') AND {$in('o.gn_code')} GROUP BY i.id, i.frequency
                ) x WHERE " . Settings::staleSql('x.latest', 'x.frequency'), $areaBind),
            'awaiting_verification' => (int) $kpi->awaiting_verification,
            'pending_mappings' => (int) $kpi->mappings_pending,
        ];
        $recent = DB::select($areaCte . <<<SQL
            SELECT v.created_at, v.from_status, v.to_status, v.actor_name, i.code AS indicator_code, i.name_en AS indicator_name, u.name_en AS gn_name, o.gn_code
            FROM ndi.verification_log v JOIN ndi.observations o ON o.id = v.observation_id JOIN ndi.indicators i ON i.id = o.indicator_id
            JOIN ndi.gn_units u ON u.gn_code = o.gn_code
            WHERE v.actor_sub <> 'system:import' AND {$in('o.gn_code')}
            ORDER BY v.created_at DESC LIMIT 10
            SQL, $areaBind);

        $summary = fn (string $table, string $key) => DB::select(<<<SQL
            SELECT f.id, f.code, f.name_en, f.name_si, f.name_ta, f.description,
              (SELECT count(*) FROM ndi.indicators i WHERE i.$key = f.id AND i.active) AS indicators,
              (SELECT count(*) FROM ndi.factor_mappings m WHERE m.$key = f.id AND m.status = 'approved' AND (m.valid_to IS NULL OR m.valid_to >= current_date)) AS factors,
              (SELECT count(*) FROM ndi.project_links l JOIN ndi.projects p ON p.id = l.project_id WHERE l.$key = f.id AND p.status NOT IN ('cancelled')) AS projects
            FROM ndi.$table f WHERE f.active ORDER BY f.sort_order, f.id
            SQL);

        $sdg = DB::select(<<<'SQL'
            SELECT g.id, g.title_en, g.title_si, g.title_ta,
              (SELECT count(*) FROM ndi.sdg_targets t WHERE t.goal_id = g.id) AS targets,
              (SELECT count(DISTINCT m.sdg_target_id) FROM ndi.factor_mappings m JOIN ndi.sdg_targets t ON t.id = m.sdg_target_id WHERE t.goal_id = g.id AND m.status = 'approved' AND (m.valid_to IS NULL OR m.valid_to >= current_date)) AS mapped_targets,
              (SELECT count(*) FROM ndi.indicators i JOIN ndi.sdg_indicators si ON si.id = i.sdg_indicator_id JOIN ndi.sdg_targets t ON t.id = si.target_id WHERE t.goal_id = g.id AND i.active) AS indicators,
              (SELECT count(DISTINCT l.project_id) FROM ndi.project_links l JOIN ndi.sdg_targets t ON t.id = l.sdg_target_id WHERE t.goal_id = g.id) AS projects
            FROM ndi.sdg_goals g ORDER BY g.id
            SQL);

        // Coverage gaps: indicators whose national coverage is lowest (missing data shown apart from performance).
        $gaps = DB::select(<<<'SQL'
            SELECT i.id, i.code, i.name_en, i.name_si, i.name_ta, coalesce(r.coverage_pct, 0) AS coverage_pct, r.verified_share
            FROM ndi.indicators i
            LEFT JOIN ndi.indicator_results r ON r.indicator_id = i.id AND r.period = ? AND r.basis = 'all' AND r.geo_level = 'national'
            WHERE i.active
            ORDER BY coalesce(r.coverage_pct, 0), i.code LIMIT 8
            SQL, [$period]);

        return response()->json([
            'area' => $unit, 'child_level' => $child, 'regions' => $regions, 'alerts' => $alerts, 'recent' => $recent,
            'period' => $period,
            'periods' => DB::table('ndi.observations')->where('is_current', true)->distinct()->orderByDesc('period')->pluck('period'),
            'kpi' => $kpi,
            'capitals' => $summary('capitals', 'capital_id'),
            'pillars' => $summary('pillars', 'pillar_id'),
            'sdg' => $sdg,
            'gaps' => $gaps,
        ]);
    }

    public function indicators(Request $request): JsonResponse
    {
        $data = $request->validate(['section' => 'nullable|string|max:24', 'capital_id' => 'nullable|integer', 'pillar_id' => 'nullable|integer']);
        // Only the steward sees the ones switched off, to switch them on again.
        $query = DB::table('ndi.indicators as i')->when(!($request->boolean('all') && NdiAccess::fromRequest($request)->steward), fn ($q) => $q->where('i.active', true))
            ->leftJoin('ndi.capitals as c', 'c.id', '=', 'i.capital_id')
            ->leftJoin('ndi.pillars as p', 'p.id', '=', 'i.pillar_id')
            ->select('i.*', 'c.name_en as capital_name', 'p.name_en as pillar_name')->selectRaw("EXISTS (SELECT 1 FROM ndi.indicator_results r WHERE r.indicator_id = i.id AND r.basis = 'all') AS has_data");
        foreach (['section' => 'i.profile_section', 'capital_id' => 'i.capital_id', 'pillar_id' => 'i.pillar_id'] as $key => $column) {
            if (!empty($data[$key])) $query->where($column, $data[$key]);
        }
        return response()->json($query->orderBy('i.profile_section')->orderBy('i.code')->get());
    }

    /** One indicator for one area: its value, every child area (drill-down) and the area's time series. */
    public function indicator(Request $request, int $id): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['level' => 'nullable|in:national,province,district,ds,gn', 'code' => 'nullable|string|max:20']);
        $period = $this->period($request);
        $basis = $request->input('basis', 'all');
        $level = $data['level'] ?? 'national';
        $code = $level === 'national' ? 'LK' : (string) ($data['code'] ?? '');

        $indicator = DB::selectOne('SELECT * FROM ndi.indicators WHERE id = ?', [$id]);
        if (!$indicator) return response()->json(['message' => 'Indicator not found.'], 404);

        $present = fn (?object $row, string $lvl, string $cd, array $reasons = []) => AreaFigures::present($access, $indicator, $row, $lvl, $cd, $reasons[$cd] ?? null);

        $area = DB::selectOne('SELECT * FROM ndi.indicator_results WHERE indicator_id = ? AND period = ? AND basis = ? AND geo_level = ? AND geo_code = ?', [$id, $period, $basis, $level, $code]);
        $childLevel = ['national' => 'province', 'province' => 'district', 'district' => 'ds', 'ds' => 'gn', 'gn' => null][$level];
        $children = $childLevel ? DB::select(<<<'SQL'
            SELECT g.level, g.code, g.name_en, g.name_si, g.name_ta, g.gn_count, r.value_numeric, r.numerator, r.denominator, r.distribution, r.sample_size, r.expected_units, r.na_units, r.coverage_pct, r.verified_share, r.method, r.calculated_at
            FROM ndi.geo_units g
            LEFT JOIN ndi.indicator_results r ON r.geo_level = g.level AND r.geo_code = g.code AND r.indicator_id = ? AND r.period = ? AND r.basis = ?
            WHERE g.level = ? AND g.parent_code = ?
            ORDER BY g.name_en
            SQL, [$id, $period, $basis, $childLevel, $code]) : [];

        $empty = array_map(fn ($c) => $c->code, array_filter($children, fn ($c) => $c->sample_size === null));
        $reasons = Aggregator::missing($indicator, (string) $period, $basis, (string) $childLevel, $empty);
        $areaReasons = $area ? [] : Aggregator::missing($indicator, (string) $period, $basis, $level, [$code]);

        $series = DB::select('SELECT period, value_numeric, numerator, denominator, sample_size, coverage_pct, verified_share, expected_units, na_units, distribution, method, calculated_at FROM ndi.indicator_results WHERE indicator_id = ? AND basis = ? AND geo_level = ? AND geo_code = ? ORDER BY period', [$id, $basis, $level, $code]);

        return response()->json([
            'indicator' => $indicator,
            'period' => $period,
            'basis' => $basis,
            'rule' => DB::selectOne('SELECT version, approval_status, approved_by_name, approved_at, valid_from FROM ndi.aggregation_rules WHERE indicator_id = ? AND valid_to IS NULL', [$id]),
            'stale' => $area !== null && Settings::isStale($period, $indicator->frequency),
            'area' => ['level' => $level, 'code' => $code] + $present($area, $level, $code, $areaReasons),
            'sources' => $access->canSeeArea($level, $code, $indicator, (int) ($area->sample_size ?? PHP_INT_MAX)) ? $this->sources($indicator, (string) $period, $level, $code) : [],
            'child_level' => $childLevel,
            'children' => array_map(fn ($c) => ['level' => $c->level, 'code' => $c->code, 'name_en' => $c->name_en, 'name_si' => $c->name_si, 'name_ta' => $c->name_ta, 'gn_count' => (int) $c->gn_count]
                + $present($c, $c->level, $c->code, $reasons), $children),
            'series' => array_map(fn ($s) => ['period' => $s->period] + $present($s, $level, $code), $series),
        ]);
    }

    /** Where the records behind one figure come from (Architecture §8, traceability): counts and dates only, never the records. */
    private function sources(object $indicator, string $period, string $level, string $code): array
    {
        $ids = $indicator->aggregation === 'ratio' ? [$indicator->numerator_id, $indicator->denominator_id] : [$indicator->id];
        $verified = "'" . implode("','", Verification::VERIFIED) . "'";
        $area = $level === 'national' ? 'true' : 'u.' . NdiAccess::GEO_COLUMN[$level] . ' = ?';
        return DB::select("SELECT coalesce(s.name, o.source) AS source, o.method, count(*) AS records, count(*) FILTER (WHERE o.status IN ($verified)) AS verified, min(o.collected_on) AS first_collected, max(o.collected_on) AS last_collected, max(o.updated_at) AS last_updated
            FROM ndi.observations o JOIN ndi.gn_units u ON u.gn_code = o.gn_code LEFT JOIN ndi.data_sources s ON s.id = o.source_id
            WHERE o.indicator_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND o.period = ? AND o.is_current AND o.status NOT IN ('rejected','draft') AND o.missing_reason IS NULL AND $area
            GROUP BY 1, 2 ORDER BY 3 DESC LIMIT 12", [...$ids, $period, ...($level === 'national' ? [] : [$code])]);
    }

    /** A Capital, Pillar or SDG goal with its indicators (national values), approved factors and projects. */
    public function framework(Request $request, string $type, int $id): JsonResponse
    {
        abort_unless(in_array($type, ['capital', 'pillar', 'sdg'], true), 404);
        $access = NdiAccess::fromRequest($request);
        $period = $this->period($request);

        if ($type === 'sdg') {
            $item = DB::selectOne('SELECT id, title_en AS name_en, title_si AS name_si, title_ta AS name_ta FROM ndi.sdg_goals WHERE id = ?', [$id]);
            $indicatorWhere = 'i.sdg_indicator_id IN (SELECT si.id FROM ndi.sdg_indicators si JOIN ndi.sdg_targets t ON t.id = si.target_id WHERE t.goal_id = ?)';
            $mappingWhere = 'm.sdg_target_id IN (SELECT id FROM ndi.sdg_targets WHERE goal_id = ?)';
            $linkWhere = 'l.sdg_target_id IN (SELECT id FROM ndi.sdg_targets WHERE goal_id = ?)';
        } else {
            $table = $type === 'capital' ? 'capitals' : 'pillars';
            $key = $type . '_id';
            $item = DB::selectOne("SELECT * FROM ndi.$table WHERE id = ?", [$id]);
            $indicatorWhere = "i.$key = ?";
            $mappingWhere = "m.$key = ?";
            $linkWhere = "l.$key = ?";
        }
        if (!$item) return response()->json(['message' => 'Not found.'], 404);

        $indicators = DB::select(<<<SQL
            SELECT i.*, r.value_numeric, r.sample_size, r.coverage_pct, r.verified_share, r.expected_units, r.method
            FROM ndi.indicators i
            LEFT JOIN ndi.indicator_results r ON r.indicator_id = i.id AND r.period = ? AND r.basis = 'all' AND r.geo_level = 'national'
            WHERE i.active AND $indicatorWhere ORDER BY i.code
            SQL, [$period, $id]);
        foreach ($indicators as $row) {
            if ($row->sample_size !== null && !$access->canSeeArea('national', 'LK', $row, (int) $row->sample_size)) {
                $row->value_numeric = null;
                $row->restricted = true;
            }
        }

        return response()->json([
            'type' => $type,
            'item' => $item,
            'period' => $period,
            'indicators' => $indicators,
            'factors' => DB::select(<<<SQL
                SELECT m.id, m.ceycode, m.relation_type, m.relevance, m.rationale, a.name_en, a.name_si, a.name_ta, a.section,
                       t.code AS sdg_target_code
                FROM ndi.factor_mappings m
                LEFT JOIN public.administrations a ON a.ceycode = m.ceycode
                LEFT JOIN ndi.sdg_targets t ON t.id = m.sdg_target_id
                WHERE m.status = 'approved' AND (m.valid_to IS NULL OR m.valid_to >= current_date) AND $mappingWhere
                ORDER BY m.relation_type, m.ceycode LIMIT 300
                SQL, [$id]),
            // Only projects the caller may see: public ones, or ones in a GN their grant covers for the project's class.
            'projects' => array_values(array_filter(DB::select(<<<SQL
                SELECT DISTINCT p.id, p.code, p.title, p.status, p.budget, p.currency, p.start_date, p.end_date, p.access_level
                FROM ndi.project_links l JOIN ndi.projects p ON p.id = l.project_id
                WHERE $linkWhere ORDER BY p.code
                SQL, [$id]), fn ($p) => $access->steward || $p->access_level === 'public'
                    || DB::table('ndi.project_locations')->where('project_id', $p->id)->pluck('gn_code')->contains(fn ($gn) => $access->can('view', $gn, null, $p->access_level)))),
        ]);
    }
}
