<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * What a reader should notice about one area, worked out from the stored results each time it is asked:
 *
 *  - standouts: the areas below it whose rate is far from what is typical among them. Needs one period only.
 *  - changes: how its figures moved between the two newest periods. Needs two.
 *  - risks: the hazards recorded in it.
 *
 * Trends (three periods and more) and shared hazards are found by Insights and decided by a person.
 */
class Signals
{
    private const MIN_PEERS = 5;        // fewer areas have no "typical"
    private const MIN_COVERAGE = 50;    // per cent of the divisions
    private const MIN_PEOPLE = 100;     // a share of fewer people jumps about by chance
    private const SPREADS = 2;          // how many usual distances from the typical area count as far
    private const MIN_DISTANCE = 0.10;  // of the typical value, so areas that are all alike raise nothing

    public static function of(NdiAccess $access, object $unit, ?string $period): array
    {
        $years = DB::table('ndi.indicator_results')->where(['basis' => 'all', 'geo_level' => $unit->level, 'geo_code' => $unit->code])->distinct()->orderBy('period')->pluck('period');
        // A GN division has nothing below it: it is compared with the others of its DS division.
        [$within, $code] = $unit->level === 'gn' ? ['ds', $unit->parent_code] : [$unit->level, $unit->code];
        [$level, $peers] = self::peers($within, $code);
        return [
            'area' => $unit, 'period' => $period, 'peer_level' => $level, 'periods' => $years, 'periods_needed' => Insights::MIN_PERIODS,
            'standouts' => self::standouts($access, $unit, $level, $peers, (string) $period),
            'changes' => self::changes($access, $unit, (string) $period),
            'risks' => self::risks($access, $unit->level, $unit->code, $period),
            // The nightly job, or a scan the steward started (requests may not write to the job log, so that one is in the audit log).
            'checked_at' => DB::scalar("SELECT greatest((SELECT max(finished_at) FROM ndi.job_runs WHERE job = 'insights' AND status = 'ok'), (SELECT max(created_at) FROM ndi.audit_log WHERE table_name = 'insights' AND record_id = 'scan' AND action = 'scan'))"),
        ];
    }

    /** The areas inside one area to compare: one level down, or further where that gives too few (a province has 2 to 5 districts). */
    private static function peers(string $within, string $code): array
    {
        for ($level = NdiAccess::CHILD_LEVEL[$within]; ; $level = $next) {
            $peers = DB::table('ndi.gn_units')->when($within !== 'national', fn ($q) => $q->where(NdiAccess::GEO_COLUMN[$within], $code))->distinct()->pluck(NdiAccess::GEO_COLUMN[$level])->filter()->values()->all();
            $next = NdiAccess::CHILD_LEVEL[$level];
            if (count($peers) >= self::MIN_PEERS || $next === null) return [$level, $peers];
        }
    }

    /** Rates only: a total says how big an area is, not how it differs. */
    private static function standouts(NdiAccess $access, object $unit, string $level, array $codes, string $period): array
    {
        $rows = DB::select(<<<'SQL'
            WITH peers AS (SELECT code, name_en, name_si, name_ta FROM ndi.geo_units WHERE level = ? AND code IN (SELECT jsonb_array_elements_text(?::jsonb))),
                 found AS (SELECT r.*, max(r.period) OVER (PARTITION BY r.indicator_id) AS newest FROM ndi.indicator_results r JOIN peers p ON p.code = r.geo_code
                           WHERE r.geo_level = ? AND r.basis = 'all' AND r.period <= ? AND r.value_numeric IS NOT NULL)
            SELECT i.id, i.code AS indicator_code, i.name_en AS i_en, i.name_si AS i_si, i.name_ta AS i_ta, i.unit, i.value_type, i.direction, i.access_level, i.min_public_sample,
                   f.period, f.value_numeric AS value, f.coverage_pct, f.denominator, f.sample_size, p.*
            FROM found f JOIN ndi.indicators i ON i.id = f.indicator_id JOIN peers p ON p.code = f.geo_code
            WHERE f.period = f.newest AND i.active AND (i.value_type = 'percent' OR i.aggregation IN ('ratio','mean','median'))
            ORDER BY i.profile_section, i.sort_order, i.code, f.value_numeric DESC, p.name_en
            SQL, [$level, json_encode($codes), $level, $period]);
        $out = [];
        foreach (collect($rows)->groupBy('id') as $id => $all) {
            $i = $all[0];
            $usable = $all->filter(fn ($r) => (float) $r->coverage_pct >= self::MIN_COVERAGE && ($r->denominator === null || (float) $r->denominator >= self::MIN_PEOPLE)
                && $access->canSeeArea($level, $r->code, $i, (int) $r->sample_size))->values();
            $compared = self::compare($usable->map(fn ($r) => (float) $r->value)->all());
            if (!$compared) continue;
            $area = fn (int $k) => ['code' => $usable[$k]->code, 'name_en' => $usable[$k]->name_en, 'name_si' => $usable[$k]->name_si, 'name_ta' => $usable[$k]->name_ta, 'value' => (float) $usable[$k]->value];
            $here = $unit->level === 'gn' ? $usable->search(fn ($r) => $r->code === $unit->code) : false;
            $out[] = ['indicator' => ['id' => $id, 'code' => $i->indicator_code, 'name_en' => $i->i_en, 'name_si' => $i->i_si, 'name_ta' => $i->i_ta, 'unit' => $i->unit, 'value_type' => $i->value_type],
                'period' => $i->period, 'typical' => $compared['typical'], 'compared' => $usable->count(), 'highest' => $area(0), 'lowest' => $area($usable->count() - 1),
                'above' => array_map($area, array_slice($compared['above'], 0, 5)), 'above_count' => count($compared['above']),
                'below' => array_map($area, array_slice($compared['below'], 0, 5)), 'below_count' => count($compared['below']),
                'here' => $here === false ? null : $area($here) + ['rank' => $here + 1]];
        }
        return $out;
    }

    /**
     * Which values lie far from the typical one. The median and the median distance from it are used instead of the mean and
     * standard deviation, so one extreme area cannot hide itself or the others.
     *
     * @param list<float> $values highest first
     * @return ?array{typical: float, above: list<int>, below: list<int>} positions in $values, the furthest first
     */
    public static function compare(array $values): ?array
    {
        if (count($values) < self::MIN_PEERS) return null;
        $typical = Insights::median($values);
        $usual = 1.4826 * Insights::median(array_map(fn ($v) => abs($v - $typical), $values));
        $far = max(self::SPREADS * $usual, self::MIN_DISTANCE * abs($typical));
        $where = fn (callable $test) => array_keys(array_filter($values, $test));
        return ['typical' => round($typical, 4), 'above' => $where(fn ($v) => $v - $typical > $far), 'below' => array_reverse($where(fn ($v) => $typical - $v > $far))];
    }

    /** The two newest periods of every figure here, when about the same share of divisions reported in both. */
    private static function changes(NdiAccess $access, object $unit, string $period): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT i.id, i.code, i.name_en, i.name_si, i.name_ta, i.unit, i.value_type, i.direction, i.access_level, i.min_public_sample,
                   n.period AS to_period, n.value AS to_value, n.coverage_pct AS to_coverage, n.sample_size AS to_sample, n.before_period, n.before_value, n.before_coverage, n.before_sample
            FROM (SELECT r.indicator_id, r.period, r.value_numeric AS value, r.coverage_pct, r.sample_size, row_number() OVER w AS place,
                         lead(r.period) OVER w AS before_period, lead(r.value_numeric) OVER w AS before_value, lead(r.coverage_pct) OVER w AS before_coverage, lead(r.sample_size) OVER w AS before_sample
                  FROM ndi.indicator_results r WHERE r.basis = 'all' AND r.geo_level = ? AND r.geo_code = ? AND r.period <= ? AND r.value_numeric IS NOT NULL
                  WINDOW w AS (PARTITION BY r.indicator_id ORDER BY r.period DESC)) n
            JOIN ndi.indicators i ON i.id = n.indicator_id
            WHERE n.place = 1 AND n.before_period IS NOT NULL AND i.active AND i.aggregation NOT IN ('distribution','none')
            SQL, [$unit->level, $unit->code, $period]);
        $out = [];
        foreach ($rows as $r) {
            if (abs((float) $r->to_coverage - (float) $r->before_coverage) > Insights::COVERAGE_GAP) continue;
            if (!$access->canSeeArea($unit->level, $unit->code, $r, (int) min($r->to_sample, $r->before_sample))) continue;
            [$from, $to] = [(float) $r->before_value, (float) $r->to_value];
            $size = $from != 0.0 ? ($to - $from) / abs($from) : ($to <=> 0.0);
            if (abs($size) < Insights::MIN_CHANGE) continue;
            $out[] = ['indicator' => ['id' => $r->id, 'code' => $r->code, 'name_en' => $r->name_en, 'name_si' => $r->name_si, 'name_ta' => $r->name_ta, 'unit' => $r->unit, 'value_type' => $r->value_type],
                'from' => ['period' => $r->before_period, 'value' => $from], 'to' => ['period' => $r->to_period, 'value' => $to], 'change_pct' => $from != 0.0 ? round(100 * $size, 1) : null,
                'assessment' => $r->direction === 'neutral' ? null : (($size > 0) === ($r->direction === 'higher_better') ? 'improving' : 'worsening')];
        }
        usort($out, fn ($a, $b) => abs($b['change_pct'] ?? 100) <=> abs($a['change_pct'] ?? 100));
        return array_slice($out, 0, 20);
    }

    /** The hazards recorded in an area for its newest period with any, the most widespread first. */
    public static function risks(NdiAccess $access, string $level, string $code, ?string $period): array
    {
        $seen = fn () => DB::table('ndi.risk_profiles as a')->join('ndi.gn_units as u', 'u.gn_code', '=', 'a.gn_code')->where('a.active', true)->where('a.status', '<>', 'rejected')
            ->when($level !== 'national', fn ($q) => $q->where('u.' . NdiAccess::GEO_COLUMN[$level], $code))
            ->when(!$access->steward, fn ($q) => $q->where(fn ($w) => $w->where('a.access_level', 'public')->orWhere(fn ($x) => $access->constrain($x, 'view', 'a.gn_code', 'a.ceycode', 'a.access_level'))));
        $newest = $seen()->where('a.period', '<=', (string) $period)->max('a.period');
        return ['period' => $newest, 'hazards' => $newest ? $seen()->where('a.period', $newest)->groupBy('a.hazard_type')->orderByDesc('severe')->orderByDesc('divisions')
            ->selectRaw("a.hazard_type, count(DISTINCT a.gn_code) AS divisions, count(DISTINCT a.gn_code) FILTER (WHERE a.severity IN ('high','critical')) AS severe, sum(a.households_exposed) AS households, count(*) FILTER (WHERE a.action_status = 'none') AS without_action")->get()->all() : []];
    }
}
