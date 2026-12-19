<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * GN → DS → District → Province → National aggregation (Proposal §11, DB spec §8).
 *
 * GN observations are the only source records; every higher value is calculated from them with the
 * indicator's own rule, so percentages are never averaged or summed, and every result carries its
 * sample size, coverage of the area's GN divisions (those where the question applies) and the share of verified inputs. Two bases are
 * kept apart, as the proposal asks: all non-rejected data and verified data only.
 */
class Aggregator
{
    private const EXPRESSION = [
        'sum' => 'SUM(src.v)',
        'mean' => 'AVG(src.v)',
        'median' => 'percentile_cont(0.5) WITHIN GROUP (ORDER BY src.v)',
        'count_true' => 'COUNT(*) FILTER (WHERE src.v <> 0)',
        'weighted_mean' => 'SUM(src.v * src.w) / NULLIF(SUM(src.w), 0)',
        'ratio' => '100.0 * SUM(src.v) / NULLIF(SUM(src.w), 0)',
        'distribution' => 'NULL::numeric',
        'none' => 'MIN(src.v)',
    ];

    private const ALL_LEVELS = 'GROUPING SETS ((u.gn_code), (u.ds_code), (u.district_code), (u.province_code), ())';
    private const LEVEL = "CASE WHEN GROUPING(u.gn_code) = 0 THEN 'gn' WHEN GROUPING(u.ds_code) = 0 THEN 'ds' WHEN GROUPING(u.district_code) = 0 THEN 'district' WHEN GROUPING(u.province_code) = 0 THEN 'province' ELSE 'national' END";
    private const CODE = "CASE WHEN GROUPING(u.gn_code) = 0 THEN u.gn_code WHEN GROUPING(u.ds_code) = 0 THEN u.ds_code WHEN GROUPING(u.district_code) = 0 THEN u.district_code WHEN GROUPING(u.province_code) = 0 THEN u.province_code ELSE 'LK' END";

    /** Recalculate one indicator for one period, then every ratio / weighted indicator built on it. */
    public function run(int $indicatorId, string $period, array $done = []): void
    {
        if (isset($done[$indicatorId])) return; // guards against a cycle in numerator/weight links
        $done[$indicatorId] = true;

        $indicator = DB::selectOne('SELECT * FROM ndi.indicators WHERE id = ?', [$indicatorId]);
        if (!$indicator) return;

        DB::transaction(function () use ($indicator, $period) {
            DB::delete('DELETE FROM ndi.indicator_results WHERE indicator_id = ? AND period = ?', [$indicator->id, $period]);
            foreach (['all', 'verified'] as $basis) $this->calculate($indicator, $period, $basis);
        });

        $dependents = DB::select('SELECT id FROM ndi.indicators WHERE id <> ? AND (numerator_id = ? OR denominator_id = ? OR weight_id = ?)', [$indicatorId, $indicatorId, $indicatorId, $indicatorId]);
        foreach ($dependents as $dependent) $this->run((int) $dependent->id, $period, $done);
    }

    /** Rebuild every result from scratch; returns the number of indicator-periods calculated. */
    public function rebuild(?int $onlyIndicator = null): int
    {
        $pairs = DB::select(<<<'SQL'
            SELECT DISTINCT i.id, o.period
            FROM ndi.indicators i
            JOIN ndi.observations o ON o.is_current
             AND o.indicator_id = CASE WHEN i.aggregation = 'ratio' THEN i.numerator_id ELSE i.id END
            WHERE (?::bigint IS NULL OR i.id = ?::bigint)
            SQL, [$onlyIndicator, $onlyIndicator]);
        foreach ($pairs as $pair) $this->run((int) $pair->id, $pair->period);
        return count($pairs);
    }

    private function calculate(object $indicator, string $period, string $basis): void
    {
        [$source, $bindings] = $this->source($indicator, $period, $basis);
        [$notApplicable, $naBindings] = $this->notApplicable($indicator, $period, $basis);
        $numerator = $indicator->aggregation === 'ratio' ? 'SUM(src.v)' : 'NULL::numeric';
        $denominator = in_array($indicator->aggregation, ['ratio', 'weighted_mean'], true) ? 'SUM(src.w)' : 'NULL::numeric';
        $expression = self::EXPRESSION[$indicator->aggregation];
        $levels = $indicator->aggregation === 'none' ? 'GROUPING SETS ((u.gn_code))' : self::ALL_LEVELS;

        DB::insert(<<<SQL
            INSERT INTO ndi.indicator_results
                (indicator_id, period, basis, geo_level, geo_code, value_numeric, numerator, denominator, sample_size, expected_units, na_units, coverage_pct, verified_share, method, rule_version)
            SELECT ?, ?, ?, a.geo_level, a.geo_code, a.value, a.numerator, a.denominator, a.n, g.gn_count - coalesce(x.n, 0), coalesce(x.n, 0),
                   round(100.0 * a.n / (g.gn_count - coalesce(x.n, 0)), 2), round(a.verified_share, 2), ?, ?
            FROM (
                SELECT {$this->level()} AS geo_level, {$this->code()} AS geo_code, $expression AS value, $numerator AS numerator, $denominator AS denominator, COUNT(*) AS n,
                       100.0 * COUNT(*) FILTER (WHERE src.s <> 'unverified') / NULLIF(COUNT(*), 0) AS verified_share
                FROM ($source) src
                JOIN ndi.gn_units u ON u.gn_code = src.gn_code
                GROUP BY $levels
                HAVING COUNT(*) > 0 -- the empty grouping set () yields a row even when there is no data
            ) a
            JOIN ndi.geo_units g ON g.level = a.geo_level AND g.code = a.geo_code
            LEFT JOIN (
                SELECT {$this->level()} AS geo_level, {$this->code()} AS geo_code, COUNT(*) AS n
                FROM ($notApplicable) src JOIN ndi.gn_units u ON u.gn_code = src.gn_code GROUP BY $levels HAVING COUNT(*) > 0
            ) x ON x.geo_level = a.geo_level AND x.geo_code = a.geo_code
            SQL, [$indicator->id, $period, $basis, $indicator->aggregation, (int) $indicator->rule_version, ...$bindings, ...$naBindings]);

        if ($indicator->aggregation === 'distribution') {
            DB::update(<<<SQL
                UPDATE ndi.indicator_results r SET distribution = d.dist
                FROM (
                    SELECT x.geo_level, x.geo_code, jsonb_object_agg(x.t, x.n) AS dist
                    FROM (
                        SELECT {$this->level()} AS geo_level, {$this->code()} AS geo_code, src.t, COUNT(*) AS n
                        FROM ($source) src
                        JOIN ndi.gn_units u ON u.gn_code = src.gn_code
                        GROUP BY GROUPING SETS ((u.gn_code, src.t), (u.ds_code, src.t), (u.district_code, src.t), (u.province_code, src.t), (src.t))
                    ) x
                    GROUP BY x.geo_level, x.geo_code
                ) d
                WHERE r.indicator_id = ? AND r.period = ? AND r.basis = ? AND r.geo_level = d.geo_level AND r.geo_code = d.geo_code
                SQL, [...$bindings, $indicator->id, $period, $basis]);
        }
    }

    /**
     * Why areas without a value have none (UI/UX §7, §20), by area code. Areas missing from the answer have no record at all.
     * not_applicable: the question applies in no division of the area · awaiting_verification: there are answers, none verified yet ·
     * incomplete: one half of a ratio is missing · no_data / not_collected: the reason recorded in the field.
     */
    public static function missing(object $indicator, string $period, string $basis, string $level, array $codes): array
    {
        if (!$codes) return [];
        $column = $level === 'national' ? "'LK'" : 'u.' . NdiAccess::GEO_COLUMN[$level];
        $ids = $indicator->aggregation === 'ratio' ? [$indicator->numerator_id, $indicator->denominator_id] : [$indicator->id];
        $marks = fn (array $list) => implode(',', array_fill(0, count($list), '?'));
        $rows = DB::select(<<<SQL
            SELECT $column AS code, count(DISTINCT o.gn_code) FILTER (WHERE o.missing_reason = 'not_applicable') AS not_applicable, max(g.gn_count) AS divisions,
                   count(*) FILTER (WHERE o.missing_reason = 'no_data') AS no_data, count(*) FILTER (WHERE o.missing_reason IS NULL) AS answered
            FROM ndi.observations o JOIN ndi.gn_units u ON u.gn_code = o.gn_code JOIN ndi.geo_units g ON g.level = ? AND g.code = $column
            WHERE o.indicator_id IN ({$marks($ids)}) AND o.period = ? AND o.is_current AND o.status NOT IN ('rejected','draft') AND $column IN ({$marks($codes)})
            GROUP BY 1
            SQL, [$level, ...$ids, $period, ...$codes]);
        $reasons = [];
        foreach ($rows as $r) {
            $reasons[$r->code] = match (true) {
                $r->not_applicable >= $r->divisions => 'not_applicable',
                $r->answered > 0 => $basis === 'verified' ? 'awaiting_verification' : 'incomplete',
                $r->no_data > 0 => 'no_data',
                default => 'not_collected',
            };
        }
        return $reasons;
    }

    /** GN divisions where the question does not apply; they do not count against coverage. */
    private function notApplicable(object $indicator, string $period, string $basis): array
    {
        $ids = $indicator->aggregation === 'ratio' ? [$indicator->numerator_id, $indicator->denominator_id] : [$indicator->id];
        $verified = $basis === 'verified' ? " AND o.status IN ('" . implode("','", Verification::VERIFIED) . "')" : '';
        return ['SELECT DISTINCT o.gn_code FROM ndi.observations o WHERE o.indicator_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ") AND o.period = ? AND o.is_current
                 AND o.missing_reason = 'not_applicable' AND o.status NOT IN ('rejected','draft')$verified", [...$ids, $period]];
    }

    private function level(): string { return self::LEVEL; }
    private function code(): string { return self::CODE; }

    /**
     * One row per contributing GN: v (value), w (weight or denominator), t (category), s (weakest status).
     * Only current, non-rejected rows with a value count; 'verified' keeps verified rows only.
     */
    private function source(object $indicator, string $period, string $basis): array
    {
        $usable = fn (string $alias) => "$alias.is_current AND $alias.status NOT IN ('rejected','draft') AND $alias.missing_reason IS NULL"
            . ($basis === 'verified' ? " AND $alias.status IN ('" . implode("','", Verification::VERIFIED) . "')" : '');
        $weakest = fn (string $a, string $b) => "CASE WHEN $a.status = 'unverified' OR $b.status = 'unverified' THEN 'unverified' ELSE 'verified' END";

        if (in_array($indicator->aggregation, ['ratio', 'weighted_mean'], true)) {
            $main = $indicator->aggregation === 'ratio' ? $indicator->numerator_id : $indicator->id;
            $other = $indicator->aggregation === 'ratio' ? $indicator->denominator_id : $indicator->weight_id;
            return ["SELECT o.gn_code, o.value_numeric AS v, w.value_numeric AS w, NULL::text AS t, {$weakest('o', 'w')} AS s
                     FROM ndi.observations o
                     JOIN ndi.observations w ON w.indicator_id = ? AND w.gn_code = o.gn_code AND w.period = o.period AND {$usable('w')} AND w.value_numeric IS NOT NULL
                     WHERE o.indicator_id = ? AND o.period = ? AND {$usable('o')} AND o.value_numeric IS NOT NULL",
                [$other, $main, $period]];
        }

        $valueFilter = $indicator->aggregation === 'distribution' ? 'o.value_text IS NOT NULL' : 'o.value_numeric IS NOT NULL';
        return ["SELECT o.gn_code, o.value_numeric AS v, NULL::numeric AS w, o.value_text AS t, o.status AS s
                 FROM ndi.observations o
                 WHERE o.indicator_id = ? AND o.period = ? AND {$usable('o')} AND $valueFilter",
            [$indicator->id, $period]];
    }
}
