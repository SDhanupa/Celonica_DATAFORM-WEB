<?php

namespace App\Http\Controllers\Ndi;

use App\Http\Controllers\Controller;
use App\Services\Ndi\Audit;
use App\Services\Ndi\ComponentLinks;
use App\Services\Ndi\Measures;
use App\Services\Ndi\NdiAccess;
use App\Services\Ndi\Settings;
use App\Services\Ndi\Reports;
use App\Services\Ndi\VillageReport;
use App\Support\SimpleXlsxWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Reports & Analytics (UI/UX §11) and exports (§16): every export repeats the screen's scope and
 * row-level permissions, needs the 'export' permission and is written to the audit log.
 */
class NdiReportController extends Controller
{
    private const PERIOD = ['nullable', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/'];
    private const LEVEL = 'nullable|in:national,province,district,ds,gn';
    private const CHILD = ['national' => 'province', 'province' => 'district', 'district' => 'ds', 'ds' => 'gn', 'gn' => null];

    /** Village Resource Profile report: summary, answers, register, risks, governance, gaps and a source/verification appendix. */
    public function village(Request $request): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['gn_code' => 'required|string|max:20', 'period' => ['required', 'regex:/^\d{4}(-(0[1-9]|1[0-2]))?$/']]);
        $gn = DB::selectOne('SELECT * FROM ndi.gn_units WHERE gn_code = ?', [$data['gn_code']]);
        if (!$gn) return response()->json(['message' => 'Unknown GN division.'], 404);

        return response()->json(VillageReport::of($access, $gn, $data['period']));
    }

    /** Every report of UI/UX §11 in one shape: JSON for the screen and the printed page, or the same rows as an Excel file. */
    public function build(Request $request, string $kind)
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['id' => 'nullable|string|max:20', 'level' => self::LEVEL, 'code' => 'nullable|string|max:20', 'period' => self::PERIOD, 'lang' => 'nullable|in:en,si,ta', 'format' => 'nullable|in:json,xlsx',
            'section' => 'nullable|string|max:24', 'category_id' => 'nullable|integer', 'status' => 'nullable|in:verified,unverified,community_verified,officially_verified,expert_verified']);
        $id = (string) ($data['id'] ?? '');
        $level = $data['level'] ?? 'national';
        $code = $level === 'national' ? 'LK' : (string) ($data['code'] ?? '');
        if (!DB::table('ndi.geo_units')->where(['level' => $level, 'code' => $code])->exists()) return response()->json(['message' => 'Unknown area.'], 404);
        $period = $data['period'] ?? Settings::defaultPeriod() ?? date('Y');
        $reports = new Reports($access, $data['lang'] ?? 'en');
        $one = fn (string $sql) => DB::selectOne($sql, [ctype_digit($id) ? (int) $id : 0]);

        $report = match ($kind) {
            'village' => ($gn = DB::selectOne('SELECT * FROM ndi.gn_units WHERE gn_code = ?', [$id])) ? $reports->village($gn, $period, $data) : null,
            'factor' => ($factor = DB::selectOne('SELECT * FROM public.administrations WHERE ceycode = ?', [$id])) ? $reports->factor($factor, ComponentLinks::path($id), $level, $code, $period) : null,
            'capital' => ($row = $one('SELECT * FROM ndi.capitals WHERE id = ?')) ? $reports->capital($row, $level, $code, $period) : null,
            'pillar' => ($row = $one('SELECT * FROM ndi.pillars WHERE id = ?')) ? $reports->pillar($row, $level, $code, $period) : null,
            'sdg' => ($row = $one('SELECT * FROM ndi.sdg_goals WHERE id = ?')) ? $reports->sdg($row, $level, $code, $period) : null,
            'organization' => ($row = $one('SELECT * FROM ndi.organizations WHERE id = ?')) && $access->mayIn((int) $row->id, ['view']) ? $reports->organization($row, $this->scopes((int) $row->id), $period) : null,
            'quality' => $reports->quality($this->quality($request)->getData(), $this->coverage($request->merge(['period' => $period]))->getData(), $level, $code, $period),
            'plan' => ($plan = app(NdiVdpController::class)->show($request, (int) $id))->getStatusCode() === 200 ? $reports->plan($plan->getData()) : null,
        };
        if (!$report) return response()->json(['message' => 'Not found.'], 404);
        if (($data['format'] ?? 'json') !== 'xlsx') return response()->json($report);

        $this->mustExport($access);
        $xlsx = new SimpleXlsxWriter($report['title']);
        $xlsx->header(["{$report['title']}: {$report['subject']}"]);
        $xlsx->row([implode(' · ', array_filter([$report['period'], $report['area']['name'] ?? null, now()->format('Y-m-d H:i')]))]);
        $rows = 0;
        foreach ($report['sections'] as $section) {
            $xlsx->row([]);
            $xlsx->heading([$section['title'] . ($section['note'] ? ": {$section['note']}" : '')]);
            $xlsx->heading(array_column($section['columns'], 'label'));
            foreach ($section['rows'] as $row) { $xlsx->row($row); $rows++; }
        }
        Audit::log($access, 'exports', "$kind:$id", 'export', null, ['level' => $level, 'code' => $code, 'period' => $period, 'rows' => $rows]);
        return $this->download($xlsx, "ndi_{$kind}_" . ($id ?: $code) . "_$period");
    }

    private function scopes(int $organizationId): array
    {
        return DB::select('SELECT s.geo_level, s.geo_code, s.subject_prefix, s.indicator_group, s.max_access_level, g.name_en AS area_en, a.name_en AS subject_en FROM ndi.org_scopes s LEFT JOIN ndi.geo_units g ON g.level = s.geo_level AND g.code = s.geo_code
            LEFT JOIN public.administrations a ON a.ceycode = s.subject_prefix WHERE s.organization_id = ? AND s.valid_from <= current_date AND (s.valid_to IS NULL OR s.valid_to >= current_date) ORDER BY s.geo_level, s.geo_code', [$organizationId]);
    }

    /** Data coverage by child area: how many indicators have data, how complete and how verified. */
    public function coverage(Request $request): JsonResponse
    {
        $data = $request->validate(['level' => self::LEVEL, 'code' => 'nullable|string|max:20', 'period' => self::PERIOD, 'section' => 'nullable|string|max:24']);
        $level = $data['level'] ?? 'national';
        $code = $level === 'national' ? 'LK' : (string) ($data['code'] ?? '');
        $child = self::CHILD[$level];
        $period = $data['period'] ?? Settings::defaultPeriod();
        $rows = $child ? DB::select(<<<'SQL'
            SELECT g.code, g.name_en, g.name_si, g.name_ta, g.gn_count,
                   count(r.indicator_id) AS indicators_with_data,
                   round(avg(r.coverage_pct), 1) AS avg_coverage_pct,
                   round(avg(r.verified_share), 1) AS avg_verified_share
            FROM ndi.geo_units g
            LEFT JOIN ndi.indicator_results r ON r.geo_level = g.level AND r.geo_code = g.code AND r.period = ? AND r.basis = 'all'
                 AND (?::text IS NULL OR r.indicator_id IN (SELECT id FROM ndi.indicators WHERE profile_section = ?::text))
            WHERE g.level = ? AND g.parent_code = ?
            GROUP BY g.code, g.name_en, g.name_si, g.name_ta, g.gn_count ORDER BY g.name_en
            SQL, [$period, $data['section'] ?? null, $data['section'] ?? null, $child, $code]) : [];
        $bySection = DB::select(<<<'SQL'
            SELECT coalesce(i.profile_section, 'unassigned') AS section, count(DISTINCT i.id) AS indicators,
                   round(avg(r.coverage_pct), 1) AS avg_coverage_pct, round(avg(r.verified_share), 1) AS avg_verified_share
            FROM ndi.indicators i
            LEFT JOIN ndi.indicator_results r ON r.indicator_id = i.id AND r.period = ? AND r.basis = 'all' AND r.geo_level = ? AND r.geo_code = ?
            WHERE i.active GROUP BY 1 ORDER BY 1
            SQL, [$period, $level, $code]);
        $profiles = DB::selectOne(<<<SQL
            SELECT count(*) FILTER (WHERE p.status = 'draft') AS draft, count(*) FILTER (WHERE p.status = 'submitted') AS submitted,
                   count(*) FILTER (WHERE p.status = 'community_validated') AS community_validated, count(*) FILTER (WHERE p.status = 'verified') AS verified,
                   count(*) FILTER (WHERE p.status = 'needs_correction') AS needs_correction
            FROM ndi.village_profiles p JOIN ndi.gn_units u ON u.gn_code = p.gn_code
            WHERE p.period = ? AND (? = 'national' OR u.{$this->geoColumn($level)} = ?)
            SQL, [$period, $level, $code]);
        return response()->json(['level' => $level, 'code' => $code, 'period' => $period, 'child_level' => $child, 'rows' => $rows, 'sections' => $bySection, 'profiles' => $profiles]);
    }

    /** Data quality: verification status, missingness, staleness, open analytic flags and geography integrity. */
    public function quality(Request $request): JsonResponse
    {
        $data = $request->validate(['level' => self::LEVEL, 'code' => 'nullable|string|max:20']);
        $level = $data['level'] ?? 'national';
        $code = $level === 'national' ? 'LK' : (string) ($data['code'] ?? '');
        $areaSql = $level === 'national' ? 'true' : 'u.' . $this->geoColumn($level) . ' = ?';
        $areaArgs = $level === 'national' ? [] : [$code];

        $status = DB::select("SELECT o.status, count(*) AS n FROM ndi.observations o JOIN ndi.gn_units u ON u.gn_code = o.gn_code WHERE o.is_current AND $areaSql GROUP BY 1 ORDER BY 1", $areaArgs);
        $missing = DB::select("SELECT coalesce(o.missing_reason, 'has_value') AS reason, count(*) AS n FROM ndi.observations o JOIN ndi.gn_units u ON u.gn_code = o.gn_code WHERE o.is_current AND o.status <> 'draft' AND $areaSql GROUP BY 1 ORDER BY 1", $areaArgs);
        // Stale: latest period older than the indicator's frequency allows; the limits are in the system settings.
        $isStale = Settings::staleSql('max(o.period)', 'i.frequency');
        $stale = DB::select(<<<SQL
            SELECT i.id, i.code, i.name_en, i.frequency, max(o.period) AS latest_period, count(DISTINCT o.gn_code) AS gns
            FROM ndi.indicators i JOIN ndi.observations o ON o.indicator_id = i.id AND o.is_current AND o.status NOT IN ('draft','rejected')
            JOIN ndi.gn_units u ON u.gn_code = o.gn_code
            WHERE i.active AND i.frequency <> 'once' AND $areaSql
            GROUP BY i.id, i.code, i.name_en, i.frequency
            HAVING $isStale
            ORDER BY latest_period
            SQL, $areaArgs);
        $flags = DB::select("SELECT f.flag_type, f.status, count(*) AS n, round(avg(f.confidence), 2) AS avg_confidence FROM ndi.quality_flags f JOIN ndi.observations o ON o.id = f.observation_id JOIN ndi.gn_units u ON u.gn_code = o.gn_code WHERE o.is_current AND $areaSql GROUP BY 1, 2 ORDER BY 1, 2", $areaArgs);
        $total = (int) DB::scalar("SELECT count(*) FROM ndi.observations o JOIN ndi.gn_units u ON u.gn_code = o.gn_code WHERE o.is_current AND o.status NOT IN ('draft','rejected') AND $areaSql", $areaArgs);
        $flagged = (int) DB::scalar("SELECT count(DISTINCT f.observation_id) FROM ndi.quality_flags f JOIN ndi.observations o ON o.id = f.observation_id JOIN ndi.gn_units u ON u.gn_code = o.gn_code WHERE o.is_current AND f.status IN ('open','confirmed') AND $areaSql", $areaArgs);
        $sourced = (int) DB::scalar("SELECT count(*) FROM ndi.observations o JOIN ndi.gn_units u ON u.gn_code = o.gn_code WHERE o.is_current AND o.status NOT IN ('draft','rejected') AND o.source_id IS NOT NULL AND $areaSql", $areaArgs);

        // Official boundary/code validation (Proposal §19).
        $geo = DB::selectOne(<<<'SQL'
            SELECT (SELECT count(*) FROM ndi.gn_units) AS gn_units,
                   (SELECT count(*) FROM ndi.gn_shapes) AS gn_with_boundary,
                   (SELECT count(*) FROM ndi.gn_units u WHERE NOT EXISTS (SELECT 1 FROM ndi.gn_shapes s WHERE s.gn_code = u.gn_code)) AS gn_without_boundary,
                   (SELECT count(*) FROM (SELECT ccode FROM ndi.gn_units WHERE ccode IS NOT NULL GROUP BY ccode HAVING count(*) > 1) d) AS shared_ccodes,
                   (SELECT max(built_at) FROM ndi.gn_shapes) AS boundaries_built_at, (SELECT max(checked_at) FROM ndi.boundary_overlaps) AS overlaps_checked_at
            SQL);
        $overlaps = DB::table('ndi.boundary_overlaps as x')->join('ndi.gn_units as u', 'u.gn_code', '=', 'x.gn_a')->join('ndi.gn_units as v', 'v.gn_code', '=', 'x.gn_b')
            ->when($level !== 'national', fn ($q) => $q->where(fn ($w) => $w->where('u.' . $this->geoColumn($level), $code)->orWhere('v.' . $this->geoColumn($level), $code)));
        $geo->overlaps = (clone $overlaps)->count();
        $geo->overlap_list = $overlaps->orderByDesc('x.share')->orderBy('x.gn_a')->limit(100)->get(['x.gn_a', 'u.name_en as name_a', 'u.ds_en as ds_a', 'x.gn_b', 'v.name_en as name_b', 'v.ds_en as ds_b', 'x.share']);
        $geo->decisions = DB::table('ndi.boundary_decisions as d')->join('ndi.gn_units as u', 'u.gn_code', '=', 'd.gn_a')->join('ndi.gn_units as v', 'v.gn_code', '=', 'd.gn_b')
            ->when($level !== 'national', fn ($q) => $q->where(fn ($w) => $w->where('u.' . $this->geoColumn($level), $code)->orWhere('v.' . $this->geoColumn($level), $code)))
            ->orderByDesc('d.decided_at')->get(['d.gn_a', 'u.name_en as name_a', 'd.gn_b', 'v.name_en as name_b', 'd.keeps', 'd.note', 'd.decided_by_name', 'd.decided_at']);
        return response()->json([
            'level' => $level, 'code' => $code,
            'totals' => ['published_observations' => $total, 'with_source_registry' => $sourced, 'source_completeness_pct' => $total ? round(100 * $sourced / $total, 1) : null,
                'flagged_observations' => $flagged, 'flag_rate_pct' => $total ? round(100 * $flagged / $total, 2) : null],
            'status' => $status, 'missing' => $missing, 'stale' => $stale, 'flags' => $flags, 'geography' => $geo,
        ]);
    }

    /** Which of two divisions keeps ground that both boundaries claim. Changes NDI's own map shapes, never the source boundaries. */
    public function decideBoundary(Request $request, \App\Services\Ndi\GnShapeBuilder $builder): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward) return response()->json(['message' => 'Only the national data steward decides on boundaries.'], 403);
        $data = $request->validate(['gn_a' => 'required|string|max:20', 'gn_b' => 'required|string|max:20', 'keeps' => 'required|string|max:20', 'note' => 'required|string|min:10|max:2000']);
        $pair = [$data['gn_a'], $data['gn_b']];
        if (!in_array($data['keeps'], $pair, true) || !DB::table('ndi.boundary_overlaps')->where(['gn_a' => $pair[0], 'gn_b' => $pair[1]])->exists()) return response()->json(['message' => 'These two divisions do not overlap.'], 422);
        $gives = $pair[0] === $data['keeps'] ? $pair[1] : $pair[0];
        if (!$builder->survives($gives, $data['keeps'])) return response()->json(['message' => 'The other division lies inside this ground and would disappear from the map. Let it keep the ground instead.'], 422);
        ini_set('memory_limit', '512M');
        DB::transaction(function () use ($access, $data, $pair, $builder) {
            $row = $data + ['decided_by_sub' => $access->sub, 'decided_by_name' => $access->name];
            DB::table('ndi.boundary_decisions')->insert($row);
            $builder->redo($pair);
            Audit::log($access, 'boundary_decisions', implode(':', $pair), 'create', null, $row, $data['note']);
        });
        return response()->json(['ok' => true], 201);
    }

    public function undoBoundary(Request $request, \App\Services\Ndi\GnShapeBuilder $builder, string $a, string $b): JsonResponse
    {
        $access = NdiAccess::fromRequest($request);
        if (!$access->steward) return response()->json(['message' => 'Only the national data steward decides on boundaries.'], 403);
        $old = DB::table('ndi.boundary_decisions')->where(['gn_a' => $a, 'gn_b' => $b])->first();
        if (!$old) return response()->json(['message' => 'Not found.'], 404);
        ini_set('memory_limit', '512M');
        DB::transaction(function () use ($access, $a, $b, $old, $builder) {
            DB::table('ndi.boundary_decisions')->where(['gn_a' => $a, 'gn_b' => $b])->delete();
            $builder->redo([$a, $b]);
            Audit::log($access, 'boundary_decisions', "$a:$b", 'delete', (array) $old, null);
        });
        return response()->json(['ok' => true]);
    }

    /** Administration Data Dictionary and Classification/Code Integrity Report (Proposal §18). */
    public function integrity(): JsonResponse
    {
        $sections = DB::select(<<<'SQL'
            SELECT section, count(*) AS items, count(DISTINCT cey_level) AS levels, min(cey_level) AS min_level, max(cey_level) AS max_level,
                   count(*) FILTER (WHERE coalesce(name_en, '') = '') AS missing_en, count(*) FILTER (WHERE coalesce(name_si, '') = '') AS missing_si,
                   count(*) FILTER (WHERE coalesce(name_ta, '') = '') AS missing_ta, count(*) FILTER (WHERE ceycode IS NULL) AS missing_ceycode
            FROM public.administrations GROUP BY section ORDER BY section
            SQL);
        $present = array_map(fn ($s) => strtolower((string) $s->section), $sections);
        $components = array_map(fn ($c) => ['component' => $c, 'present' => in_array(strtolower($c), $present, true) || in_array(strtolower($c === 'Organization' ? 'Organisation' : $c), $present, true)], Measures::COMPONENTS);
        return response()->json([
            'total' => DB::table('public.administrations')->count(),
            'components' => $components,
            'sections' => $sections,
            'orphans' => DB::select('SELECT a.ceycode, a.parent_ceycode, a.name_en, a.section FROM public.administrations a WHERE a.parent_ceycode IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.administrations p WHERE p.ceycode = a.parent_ceycode) ORDER BY a.ceycode LIMIT 200'),
            'orphan_count' => DB::scalar('SELECT count(*) FROM public.administrations a WHERE a.parent_ceycode IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.administrations p WHERE p.ceycode = a.parent_ceycode)'),
            'level_breaks' => DB::scalar('SELECT count(*) FROM public.administrations a JOIN public.administrations p ON p.ceycode = a.parent_ceycode WHERE a.cey_level IS NOT NULL AND p.cey_level IS NOT NULL AND a.cey_level <> p.cey_level + 1'),
            'code_status' => DB::select('SELECT coalesce(code_status, \'(none)\') AS code_status, count(*) AS n FROM public.administrations GROUP BY 1 ORDER BY 2 DESC'),
            'verification' => DB::select('SELECT coalesce(verification_status, \'(none)\') AS status, count(*) AS n FROM public.administrations GROUP BY 1 ORDER BY 2 DESC'),
            'with_notes' => DB::scalar("SELECT count(*) FROM public.administrations WHERE coalesce(validation_notes, '') <> ''"),
            'mapped_factors' => DB::scalar("SELECT count(DISTINCT ceycode) FROM ndi.factor_mappings WHERE status = 'approved' AND target_type IN ('capital','pillar','sdg_target') AND (valid_to IS NULL OR valid_to >= current_date)"),
            // Rows above level 1 with no parent link in the master: shown apart in the Explorer, never re-parented here.
            'missing_parent_links' => DB::select('SELECT section, count(*) AS n FROM public.administrations WHERE parent_ceycode IS NULL AND cey_level > 1 GROUP BY 1 ORDER BY 2 DESC'),
            'reconciliation' => array_merge((array) \App\Services\Ndi\AdminRefSync::pending(), [
                'references' => (int) DB::scalar("SELECT count(*) FROM ndi.admin_item_refs WHERE valid_to IS NULL AND change_type <> 'removed'"),
                'versioned_rows' => (int) DB::scalar('SELECT count(DISTINCT admin_id) FROM ndi.admin_item_refs WHERE version > 1'),
                // Links made by a CEYCODE that is no longer current: they still resolve through the history, but need review.
                'links_to_retired_codes' => (int) DB::scalar(<<<'SQL'
                    SELECT count(*) FROM (
                        SELECT ceycode FROM ndi.factor_mappings WHERE valid_to IS NULL OR valid_to >= current_date
                        UNION ALL SELECT target_ceycode FROM ndi.factor_mappings WHERE target_ceycode IS NOT NULL AND (valid_to IS NULL OR valid_to >= current_date)
                        UNION ALL SELECT ceycode FROM ndi.indicators WHERE ceycode IS NOT NULL
                        UNION ALL SELECT ceycode FROM ndi.project_factors
                    ) l WHERE NOT EXISTS (SELECT 1 FROM public.administrations a WHERE a.ceycode = l.ceycode)
                      AND EXISTS (SELECT 1 FROM ndi.admin_item_refs r WHERE r.ceycode = l.ceycode)
                    SQL),
                'recent_syncs' => DB::select('SELECT id, started_at, finished_at, source_version, rows_seen, added, changed, removed, restored, actor_name FROM ndi.admin_ref_syncs ORDER BY id DESC LIMIT 5'),
            ]),
            'dangling_references' => [
                'mappings' => DB::scalar('SELECT count(*) FROM ndi.factor_mappings m WHERE NOT EXISTS (SELECT 1 FROM public.administrations a WHERE a.ceycode = m.ceycode)
                    OR (m.target_ceycode IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.administrations a WHERE a.ceycode = m.target_ceycode))'),
                'indicators' => DB::scalar('SELECT count(*) FROM ndi.indicators i WHERE i.ceycode IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.administrations a WHERE a.ceycode = i.ceycode)'),
                'project_factors' => DB::scalar('SELECT count(*) FROM ndi.project_factors f WHERE NOT EXISTS (SELECT 1 FROM public.administrations a WHERE a.ceycode = f.ceycode)'),
            ],
        ]);
    }

    /** Monitoring and success measures (Proposal §20) for the country or the pilot areas, with baselines and targets. */
    public function kpis(Request $request, Measures $measures): JsonResponse
    {
        $scope = $request->validate(['scope' => 'nullable|in:national,pilot'])['scope'] ?? 'national';
        $figures = $measures->figures($scope);
        return response()->json($figures + ['scope' => $scope, 'pilot_areas' => Measures::pilotAreas(), 'measures' => $measures->withTargets($scope, $figures)]);
    }

    /** Custom report builder: chosen indicators × the child areas of one area, with quality metadata. */
    public function custom(Request $request)
    {
        $access = NdiAccess::fromRequest($request);
        $data = $request->validate(['indicators' => 'required|array|min:1|max:20', 'indicators.*' => 'integer|distinct', 'level' => self::LEVEL, 'code' => 'nullable|string|max:20',
            'period' => self::PERIOD, 'basis' => 'nullable|in:all,verified', 'format' => 'nullable|in:json,xlsx', 'children' => 'nullable|boolean']);
        $level = $data['level'] ?? 'national';
        $code = $level === 'national' ? 'LK' : (string) ($data['code'] ?? '');
        $basis = $data['basis'] ?? 'all';
        $period = $data['period'] ?? Settings::defaultPeriod();
        $indicators = DB::table('ndi.indicators')->whereIn('id', $data['indicators'])->orderBy('code')->get();
        $areaLevel = ($data['children'] ?? true) && self::CHILD[$level] ? self::CHILD[$level] : $level;
        $areas = $areaLevel === $level
            ? DB::select('SELECT level, code, name_en, name_si, name_ta, gn_count FROM ndi.geo_units WHERE level = ? AND code = ?', [$level, $code])
            : DB::select('SELECT level, code, name_en, name_si, name_ta, gn_count FROM ndi.geo_units WHERE level = ? AND parent_code = ? ORDER BY name_en', [$areaLevel, $code]);
        $results = collect(DB::table('ndi.indicator_results')->whereIn('indicator_id', $indicators->pluck('id'))->where(['period' => $period, 'basis' => $basis, 'geo_level' => $areaLevel])
            ->whereIn('geo_code', array_map(fn ($a) => $a->code, $areas))->get())->keyBy(fn ($r) => $r->indicator_id . '|' . $r->geo_code);

        $rows = [];
        foreach ($areas as $area) {
            $cells = [];
            foreach ($indicators as $ind) {
                $r = $results[$ind->id . '|' . $area->code] ?? null;
                $cells[$ind->id] = !$r ? ['state' => 'no_data'] : (!$access->canSeeArea($area->level, $area->code, $ind, (int) $r->sample_size) ? ['state' => 'restricted']
                    : ['state' => 'value', 'value' => $r->value_numeric === null ? null : (float) $r->value_numeric, 'coverage_pct' => (float) $r->coverage_pct,
                        'verified_share' => $r->verified_share === null ? null : (float) $r->verified_share, 'sample_size' => (int) $r->sample_size, 'method' => $r->method, 'rule_version' => (int) $r->rule_version]);
            }
            $rows[] = ['area' => $area, 'cells' => $cells];
        }

        if (($data['format'] ?? 'json') === 'xlsx') {
            $this->mustExport($access);
            $xlsx = new SimpleXlsxWriter('Report');
            $header = ['Area code', 'Area', 'GN divisions'];
            foreach ($indicators as $ind) array_push($header, "$ind->code value" . ($ind->unit ? " ($ind->unit)" : ''), "$ind->code coverage %", "$ind->code verified %", "$ind->code method");
            $xlsx->header($header);
            foreach ($rows as $row) {
                $line = [$row['area']->code, $row['area']->name_en, $row['area']->gn_count];
                foreach ($indicators as $ind) {
                    $c = $row['cells'][$ind->id];
                    array_push($line, $c['state'] === 'value' ? $c['value'] : ($c['state'] === 'restricted' ? 'restricted' : 'no data'), $c['coverage_pct'] ?? null, $c['verified_share'] ?? null, $c['method'] ?? null);
                }
                $xlsx->row($line);
            }
            $xlsx->row([]);
            $xlsx->row(["Period $period · basis $basis · generated " . now()->toDateTimeString() . ' · missing values are shown as "no data", never as 0']);
            Audit::log($access, 'exports', 'custom', 'export', null, ['indicators' => $data['indicators'], 'level' => $level, 'code' => $code, 'period' => $period, 'basis' => $basis, 'rows' => count($rows)]);
            return $this->download($xlsx, "ndi_report_{$level}_{$code}_$period");
        }
        return response()->json(['period' => $period, 'basis' => $basis, 'level' => $level, 'code' => $code, 'area_level' => $areaLevel, 'indicators' => $indicators, 'rows' => $rows]);
    }

    /** Observation export (GN-level source records) within the caller's export scope. */
    public function exportObservations(Request $request)
    {
        $access = NdiAccess::fromRequest($request);
        $this->mustExport($access);
        $data = $request->validate(['indicator_id' => 'nullable|integer', 'period' => self::PERIOD, 'status' => 'nullable|string|max:24', 'level' => 'nullable|in:province,district,ds,gn', 'code' => 'nullable|string|max:20', 'section' => 'nullable|string|max:24']);
        @set_time_limit(300);
        $query = DB::table('ndi.observations as o')->join('ndi.indicators as i', 'i.id', '=', 'o.indicator_id')->join('ndi.gn_units as u', 'u.gn_code', '=', 'o.gn_code')
            ->leftJoin('ndi.data_sources as s', 's.id', '=', 'o.source_id')->leftJoin('ndi.organizations as org', 'org.id', '=', 'o.organization_id')
            ->where('o.is_current', true)->where('o.status', '<>', 'draft')
            ->select('o.id', 'i.code', 'i.name_en as indicator', 'i.ceycode', 'o.gn_code', 'u.ccode', 'u.name_en as gn', 'u.ds_en', 'u.dis_en', 'u.pro_en', 'o.period', 'o.value_numeric', 'o.value_text',
                'o.missing_reason', 'o.unit', 'o.status', 'o.access_level', 'o.source', 's.name as source_registry', 'o.method', 'org.name as organization', 'o.collected_on', 'o.updated_at');
        $access->constrain($query, 'export', 'o.gn_code', 'indicator:i.id', 'o.access_level');
        if (!empty($data['indicator_id'])) $query->where('o.indicator_id', $data['indicator_id']);
        if (!empty($data['period'])) $query->where('o.period', $data['period']);
        if (!empty($data['status'])) $query->where('o.status', $data['status']);
        if (!empty($data['section'])) $query->where('i.profile_section', $data['section']);
        if (!empty($data['level']) && !empty($data['code'])) $query->where('u.' . NdiAccess::GEO_COLUMN[$data['level']], $data['code']);

        $xlsx = new SimpleXlsxWriter('Observations');
        $xlsx->header(['Id', 'Indicator code', 'Indicator', 'CEYCODE', 'GN code', 'CCODE', 'GN', 'DS', 'District', 'Province', 'Period', 'Value', 'Missing reason', 'Unit', 'Status', 'Data class', 'Source', 'Source registry', 'Method', 'Organisation', 'Collected on', 'Last updated']);
        $count = 0;
        foreach ($query->orderBy('o.id')->lazy(2000) as $r) {
            $xlsx->row([$r->id, $r->code, $r->indicator, $r->ceycode, $r->gn_code, $r->ccode, $r->gn, $r->ds_en, $r->dis_en, $r->pro_en, $r->period, $r->value_numeric ?? $r->value_text,
                $r->missing_reason, $r->unit, $r->status, $r->access_level, $r->source, $r->source_registry, $r->method, $r->organization, $r->collected_on, $r->updated_at]);
            $count++;
        }
        // Sensitive exports and bulk downloads are logged (UI/UX §16).
        Audit::log($access, 'exports', 'observations', 'export', null, $data + ['rows' => $count]);
        return $this->download($xlsx, 'ndi_observations_' . now()->format('Y-m-d_Hi'));
    }

    /** Capital / Pillar / SDG report: indicators with national values, approved factors and linked projects. */
    public function exportFramework(Request $request, NdiAnalyticsController $analytics, string $type, int $id)
    {
        $access = NdiAccess::fromRequest($request);
        $this->mustExport($access);
        $report = $analytics->framework($request, $type, $id)->getData();
        $xlsx = new SimpleXlsxWriter(ucfirst($type));
        $xlsx->header(['Section', 'Code', 'Name', 'Value / relation', 'Coverage % / rationale', 'Verified % / status']);
        foreach ($report->indicators as $i) $xlsx->row(['Indicator', $i->code, $i->name_en, !empty($i->restricted) ? 'restricted' : ($i->value_numeric ?? 'no data'), $i->coverage_pct, $i->verified_share]);
        foreach ($report->factors as $f) $xlsx->row(['Administration factor', $f->ceycode, $f->name_en, $f->relation_type . ($f->sdg_target_code ? " · target $f->sdg_target_code" : ''), $f->rationale, 'approved']);
        foreach ($report->projects as $p) $xlsx->row(['Project', $p->code, $p->title, $p->budget, null, $p->status]);
        Audit::log($access, 'exports', "$type:$id", 'export', null, ['period' => $report->period]);
        return $this->download($xlsx, "ndi_{$type}_{$id}_" . ($report->period ?? 'all'));
    }

    private function mustExport(NdiAccess $access): void
    {
        abort_unless($access->hasAction('export'), 403, 'Exports need the export permission of an analyst or organisation administrator.');
    }

    private function download(SimpleXlsxWriter $xlsx, string $name)
    {
        return response()->download($xlsx->finish(), preg_replace('/[^A-Za-z0-9_.-]/', '_', $name) . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'no-store',
        ])->deleteFileAfterSend();
    }

    private function geoColumn(string $level): string
    {
        return NdiAccess::GEO_COLUMN[$level] ?? 'gn_code';
    }
}
