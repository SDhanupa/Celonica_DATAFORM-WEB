<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * Analytic consistency checks (Proposal §16 "AI/Analytics"): rules propose flags with a confidence score
 * and the evidence that triggered them; a person confirms or dismisses each one. A flag never changes
 * data or verification status by itself.
 *
 *  - outlier: robust z-score (median / MAD) against the other GNs of the same DS division
 *  - sudden_change: at least 3× up or down against the GN's previous period
 *  - inconsistent: a share's numerator is larger than its denominator (e.g. women > population), or a count of residents
 *    or households is larger than the division's own total
 *  - duplicate_pattern: one identical non-zero value repeated across most GNs of a DS (copy-paste)
 */
class QualityScanner
{
    private const USABLE = "o.is_current AND o.status NOT IN ('rejected','draft') AND o.missing_reason IS NULL AND o.value_numeric IS NOT NULL";
    private const MIN_PEERS = 8;
    private const Z_LIMIT = 3.5;
    /** The questions that give a division's total, by unit. Pupils and teachers may live elsewhere, so their counts are not parts of it. */
    private const TOTALS = ['households' => ['RP_HUM_HOUSEHOLDS'], 'persons' => ['RP_HUM_MALE', 'RP_HUM_FEMALE']];
    private const NOT_RESIDENTS = ['RP_HUM_STUDENTS', 'RP_HUM_TEACHERS', 'RP_FS_SCHOOL_SUPPLIES'];

    /** Scan one indicator-period; returns the number of new open flags. */
    public function scan(int $indicatorId, string $period): int
    {
        $indicator = DB::selectOne('SELECT * FROM ndi.indicators WHERE id = ?', [$indicatorId]);
        if (!$indicator || !in_array($indicator->value_type, ['number', 'percent'], true)) return 0;

        $usable = self::USABLE;
        $new = 0;
        if (in_array($indicator->aggregation, ['sum', 'mean', 'median', 'weighted_mean'], true)) {
            $new += DB::affectingStatement(<<<SQL
                INSERT INTO ndi.quality_flags (observation_id, flag_type, confidence, detail)
                SELECT d.id, 'outlier', least(0.99, 0.5 + (abs(d.z) - ?) / 10.0),
                       jsonb_build_object('value', d.x, 'ds_median', round(d.med::numeric, 4), 'mad', round(d.mad::numeric, 4), 'robust_z', round(d.z::numeric, 2), 'peers', d.n, 'ds_code', d.ds_code)
                FROM (
                    SELECT v.id, v.x, v.ds_code, m.med, m.n, s.mad, 0.6745 * (v.x - m.med) / s.mad AS z
                    FROM (SELECT o.id, o.value_numeric AS x, u.ds_code FROM ndi.observations o JOIN ndi.gn_units u ON u.gn_code = o.gn_code
                          WHERE o.indicator_id = ? AND o.period = ? AND $usable) v
                    JOIN (SELECT u.ds_code, percentile_cont(0.5) WITHIN GROUP (ORDER BY o.value_numeric) AS med, count(*) AS n
                          FROM ndi.observations o JOIN ndi.gn_units u ON u.gn_code = o.gn_code
                          WHERE o.indicator_id = ? AND o.period = ? AND $usable GROUP BY u.ds_code) m ON m.ds_code = v.ds_code
                    JOIN (SELECT x.ds_code, percentile_cont(0.5) WITHIN GROUP (ORDER BY x.dev) AS mad
                          FROM (SELECT u.ds_code, abs(o.value_numeric - mm.med) AS dev
                                FROM ndi.observations o JOIN ndi.gn_units u ON u.gn_code = o.gn_code
                                JOIN (SELECT u2.ds_code, percentile_cont(0.5) WITHIN GROUP (ORDER BY o2.value_numeric) AS med
                                      FROM ndi.observations o2 JOIN ndi.gn_units u2 ON u2.gn_code = o2.gn_code
                                      WHERE o2.indicator_id = ? AND o2.period = ? AND o2.is_current AND o2.status NOT IN ('rejected','draft') AND o2.missing_reason IS NULL AND o2.value_numeric IS NOT NULL
                                      GROUP BY u2.ds_code) mm ON mm.ds_code = u.ds_code
                                WHERE o.indicator_id = ? AND o.period = ? AND $usable) x
                          GROUP BY x.ds_code) s ON s.ds_code = v.ds_code
                    WHERE m.n >= ? AND s.mad > 0
                ) d
                WHERE abs(d.z) > ?
                ON CONFLICT (observation_id, flag_type) WHERE status = 'open' DO NOTHING
                SQL, [self::Z_LIMIT, $indicatorId, $period, $indicatorId, $period, $indicatorId, $period, $indicatorId, $period, self::MIN_PEERS, self::Z_LIMIT]);
        }

        $new += DB::affectingStatement(<<<SQL
            INSERT INTO ndi.quality_flags (observation_id, flag_type, confidence, detail)
            SELECT o.id, 'sudden_change', least(0.95, 0.4 + 0.15 * abs(log(2, (o.value_numeric / p.value_numeric)::numeric))),
                   jsonb_build_object('value', o.value_numeric, 'previous_value', p.value_numeric, 'previous_period', p.period, 'factor', round((o.value_numeric / p.value_numeric)::numeric, 2))
            FROM ndi.observations o
            JOIN LATERAL (SELECT q.value_numeric, q.period FROM ndi.observations q
                          WHERE q.indicator_id = o.indicator_id AND q.gn_code = o.gn_code AND q.period < o.period
                            AND q.is_current AND q.status NOT IN ('rejected','draft') AND q.value_numeric IS NOT NULL
                          ORDER BY q.period DESC LIMIT 1) p ON true
            WHERE o.indicator_id = ? AND o.period = ? AND $usable AND o.value_numeric > 0 AND p.value_numeric > 0
              AND (o.value_numeric / p.value_numeric >= 3 OR o.value_numeric / p.value_numeric <= 1.0 / 3)
            ON CONFLICT (observation_id, flag_type) WHERE status = 'open' DO NOTHING
            SQL, [$indicatorId, $period]);

        // A share whose part is larger than its whole: flag the numerator's observation.
        $new += DB::affectingStatement(<<<SQL
            INSERT INTO ndi.quality_flags (observation_id, flag_type, confidence, detail)
            SELECT n.id, 'inconsistent', 0.95,
                   jsonb_build_object('rule', r.code, 'numerator', n.value_numeric, 'denominator', d.value_numeric, 'denominator_indicator', di.code)
            FROM ndi.indicators r
            JOIN ndi.indicators di ON di.id = r.denominator_id
            JOIN ndi.observations n ON n.indicator_id = r.numerator_id AND n.period = ? AND n.is_current AND n.status NOT IN ('rejected','draft') AND n.value_numeric IS NOT NULL
            JOIN ndi.observations d ON d.indicator_id = r.denominator_id AND d.gn_code = n.gn_code AND d.period = n.period AND d.is_current AND d.status NOT IN ('rejected','draft') AND d.value_numeric IS NOT NULL
            WHERE r.aggregation = 'ratio' AND r.active AND lower(coalesce(r.unit, '')) IN ('%', 'percent')
              AND (r.numerator_id = ? OR r.denominator_id = ?) AND n.value_numeric > d.value_numeric
            ON CONFLICT (observation_id, flag_type) WHERE status = 'open' DO NOTHING
            SQL, [$period, $indicatorId, $indicatorId]);

        $totals = self::TOTALS[$indicator->unit] ?? [];
        if ($totals && $indicator->profile_section !== null && !in_array($indicator->code, self::NOT_RESIDENTS, true)) {
            $marks = fn (array $list) => implode(',', array_fill(0, count($list), '?'));
            // A changed total can contradict any of its parts, so then every part is checked again.
            $only = in_array($indicator->code, $totals, true) ? null : $indicatorId;
            $new += DB::affectingStatement(<<<SQL
                INSERT INTO ndi.quality_flags (observation_id, flag_type, confidence, detail)
                SELECT o.id, 'inconsistent', 0.9, jsonb_build_object('rule', 'part_of_total', 'numerator', o.value_numeric, 'denominator', t.total, 'denominator_indicator', ?::text)
                FROM ndi.observations o JOIN ndi.indicators i ON i.id = o.indicator_id
                JOIN (SELECT o.gn_code, sum(o.value_numeric) AS total FROM ndi.observations o JOIN ndi.indicators w ON w.id = o.indicator_id
                      WHERE w.code IN ({$marks($totals)}) AND o.period = ? AND $usable GROUP BY o.gn_code HAVING count(*) = ?) t ON t.gn_code = o.gn_code
                WHERE i.unit = ? AND i.aggregation = 'sum' AND i.profile_section IS NOT NULL AND i.code NOT IN ({$marks([...$totals, ...self::NOT_RESIDENTS])})
                  AND o.period = ? AND $usable AND o.value_numeric > t.total AND (?::bigint IS NULL OR o.indicator_id = ?::bigint)
                ON CONFLICT (observation_id, flag_type) WHERE status = 'open' DO NOTHING
                SQL, [implode(' + ', $totals), ...$totals, $period, count($totals), $indicator->unit, ...$totals, ...self::NOT_RESIDENTS, $period, $only, $only]);
        }

        if ($indicator->aggregation === 'sum') {
            $new += DB::affectingStatement(<<<SQL
                INSERT INTO ndi.quality_flags (observation_id, flag_type, confidence, detail)
                SELECT o.id, 'duplicate_pattern', 0.6, jsonb_build_object('value', o.value_numeric, 'ds_code', g.ds_code, 'repeated_in', g.n, 'of', g.total)
                FROM ndi.observations o JOIN ndi.gn_units u ON u.gn_code = o.gn_code
                JOIN (SELECT u.ds_code, o.value_numeric AS x, count(*) AS n, sum(count(*)) OVER (PARTITION BY u.ds_code) AS total
                      FROM ndi.observations o JOIN ndi.gn_units u ON u.gn_code = o.gn_code
                      WHERE o.indicator_id = ? AND o.period = ? AND $usable GROUP BY u.ds_code, o.value_numeric) g
                  ON g.ds_code = u.ds_code AND g.x = o.value_numeric
                WHERE o.indicator_id = ? AND o.period = ? AND $usable AND o.value_numeric > 0 AND g.n >= 5 AND g.n >= 0.8 * g.total
                ON CONFLICT (observation_id, flag_type) WHERE status = 'open' DO NOTHING
                SQL, [$indicatorId, $period, $indicatorId, $period]);
        }
        return $new;
    }

    /** Re-scan every indicator a GN reported for a period (after a profile submission). */
    public function scanGn(string $gnCode, string $period): int
    {
        $ids = DB::table('ndi.observations')->where(['gn_code' => $gnCode, 'period' => $period, 'is_current' => true])->distinct()->pluck('indicator_id');
        return $ids->sum(fn ($id) => $this->scan((int) $id, $period));
    }

    public function scanAll(): int
    {
        $pairs = DB::select("SELECT DISTINCT indicator_id, period FROM ndi.observations WHERE is_current AND status NOT IN ('rejected','draft')");
        return array_sum(array_map(fn ($p) => $this->scan((int) $p->indicator_id, $p->period), $pairs));
    }
}
