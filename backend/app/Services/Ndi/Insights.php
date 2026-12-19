<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * Trends and risk concentrations (Proposal §16 "trend/risk analysis, with human review"). The scan only proposes: every
 * finding carries the figures behind it and a confidence, and a person confirms or dismisses it. It never changes data.
 *
 *  - trend: Theil–Sen slope and Kendall's tau over at least three periods of one indicator in one area. Only periods whose
 *    coverage is close to the newest one are compared, so a total that grew because more divisions reported is not a trend.
 *  - risk: the same hazard scored high (severity × likelihood) in several GN divisions of one DS division.
 */
class Insights
{
    public const MIN_PERIODS = 3;
    public const COVERAGE_GAP = 10;   // percentage points
    public const MIN_CHANGE = 0.05;   // smaller changes over the whole span are not worth a person's time
    private const MIN_TAU = 0.5;
    private const HIGH_SCORE = 9;      // of 16: high × likely, and above
    private const SCORE = "(CASE r.severity WHEN 'critical' THEN 4 WHEN 'high' THEN 3 WHEN 'medium' THEN 2 ELSE 1 END)
                         * (CASE r.likelihood WHEN 'almost_certain' THEN 4 WHEN 'likely' THEN 3 WHEN 'possible' THEN 2 ELSE 1 END)";

    /** Refreshes the open findings; decided ones are never touched. */
    public function scan(): array
    {
        return DB::transaction(function () {
            $start = DB::scalar('SELECT clock_timestamp()');
            $trends = $this->trends();
            $risks = $this->risks();
            foreach (array_chunk([...$trends, ...$risks], 1000) as $chunk) {
                DB::statement(<<<'SQL'
                    INSERT INTO ndi.insights (kind, indicator_id, hazard_type, geo_level, geo_code, period, assessment, confidence, method, evidence, updated_at)
                    SELECT kind, indicator_id, hazard_type, geo_level, geo_code, period, assessment, confidence, method, evidence, clock_timestamp()
                    FROM jsonb_to_recordset(?::jsonb) AS x(kind text, indicator_id bigint, hazard_type text, geo_level text, geo_code text, period text, assessment text, confidence numeric, method text, evidence jsonb)
                    ON CONFLICT (kind, coalesce(indicator_id, 0), coalesce(hazard_type, ''), geo_level, geo_code, period)
                    DO UPDATE SET assessment = EXCLUDED.assessment, confidence = EXCLUDED.confidence, method = EXCLUDED.method, evidence = EXCLUDED.evidence, updated_at = EXCLUDED.updated_at
                    WHERE insights.status = 'open'
                    SQL, [json_encode($chunk)]);
            }
            // Corrected or newer data no longer supports these.
            $withdrawn = DB::delete("DELETE FROM ndi.insights WHERE status = 'open' AND updated_at < ?", [$start]);
            return ['trends' => count($trends), 'risks' => count($risks), 'withdrawn' => $withdrawn];
        });
    }

    private function trends(): array
    {
        $found = [];
        $series = [];
        $close = function () use (&$series, &$found) {
            if ($series && ($t = self::trend($series, $series[0]->direction))) {
                $last = end($series);
                $found[] = ['kind' => 'trend', 'indicator_id' => (int) $last->indicator_id, 'hazard_type' => null, 'geo_level' => $last->geo_level, 'geo_code' => $last->geo_code,
                    'period' => $last->period, 'assessment' => $t['assessment'], 'confidence' => $t['confidence'], 'method' => 'theil-sen-kendall-v1', 'evidence' => $t['evidence']];
            }
            $series = [];
        };
        foreach (DB::cursor(<<<'SQL'
            SELECT r.indicator_id, r.geo_level, r.geo_code, i.direction, r.period, r.value_numeric AS value, r.coverage_pct AS coverage, r.verified_share, r.sample_size
            FROM ndi.indicator_results r JOIN ndi.indicators i ON i.id = r.indicator_id
            JOIN (SELECT indicator_id, geo_level, geo_code FROM ndi.indicator_results WHERE basis = 'all' AND value_numeric IS NOT NULL GROUP BY 1, 2, 3 HAVING count(*) >= ?) s
              ON s.indicator_id = r.indicator_id AND s.geo_level = r.geo_level AND s.geo_code = r.geo_code
            WHERE r.basis = 'all' AND r.value_numeric IS NOT NULL AND i.active AND i.direction <> 'neutral' AND i.aggregation NOT IN ('distribution','none')
            ORDER BY 1, 2, 3, r.period
            SQL, [self::MIN_PERIODS]) as $row) {
            $first = $series[0] ?? null;
            if ($first && [$first->indicator_id, $first->geo_level, $first->geo_code] !== [$row->indicator_id, $row->geo_level, $row->geo_code]) $close();
            $series[] = $row;
        }
        $close();
        return $found;
    }

    /**
     * The trend in one series, or null when there is none worth reporting.
     * Confidence = agreement between the periods (|tau|) × how many there are (full weight from six) × coverage of the newest.
     *
     * @param list<object{period:string,value:numeric,coverage:numeric,verified_share:?numeric,sample_size:int}> $series oldest first
     */
    public static function trend(array $series, string $direction): ?array
    {
        $newest = end($series);
        $points = array_values(array_filter($series, fn ($p) => abs((float) $p->coverage - (float) $newest->coverage) <= self::COVERAGE_GAP));
        $n = count($points);
        if ($n < self::MIN_PERIODS) return null;

        $year = fn ($p) => (int) substr($p->period, 0, 4) + (strlen($p->period) > 4 ? ((int) substr($p->period, 5, 2) - 1) / 12 : 0);
        $slopes = [];
        $agreement = 0;
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $years = $year($points[$j]) - $year($points[$i]);
                if ($years <= 0) continue; // "2026" and "2026-01" start on the same day
                $slopes[] = ((float) $points[$j]->value - (float) $points[$i]->value) / $years;
                $agreement += (float) $points[$j]->value <=> (float) $points[$i]->value;
            }
        }
        if (!$slopes) return null;
        $slope = self::median($slopes);
        $tau = $agreement / count($slopes);
        $typical = self::median(array_map(fn ($p) => abs((float) $p->value), $points));
        $span = $year($points[$n - 1]) - $year($points[0]);
        $change = $typical > 0 ? $slope * $span / $typical : ($slope <=> 0);
        if (abs($change) < self::MIN_CHANGE || abs($tau) < self::MIN_TAU) return null;

        return [
            'assessment' => ($slope > 0) === ($direction === 'higher_better') ? 'improving' : 'worsening',
            'confidence' => round(abs($tau) * min(1, ($n - 1) / 5) * (float) $newest->coverage / 100, 3),
            'evidence' => [
                'series' => array_map(fn ($p) => ['period' => $p->period, 'value' => round((float) $p->value, 4), 'coverage_pct' => (float) $p->coverage], $points),
                'per_year' => round($slope, 4), 'change_pct' => round(100 * $change, 1), 'tau' => round($tau, 2), 'periods' => $n, 'left_out' => count($series) - $n,
                'sample_size' => min(array_map(fn ($p) => (int) $p->sample_size, $points)), 'verified_share' => $newest->verified_share === null ? null : (float) $newest->verified_share,
            ],
        ];
    }

    private function risks(): array
    {
        $score = self::SCORE;
        $rows = DB::select(<<<SQL
            WITH r AS (SELECT r.gn_code, r.period, r.hazard_type, r.households_exposed, r.action_status, r.status, u.ds_code, $score AS score
                       FROM ndi.risk_profiles r JOIN ndi.gn_units u ON u.gn_code = r.gn_code WHERE r.active AND r.status <> 'rejected'),
                 latest AS (SELECT DISTINCT ON (ds_code) ds_code, period, count(DISTINCT gn_code) AS assessed FROM r GROUP BY 1, 2 ORDER BY 1, 2 DESC)
            SELECT r.ds_code, r.period, r.hazard_type, l.assessed, count(DISTINCT r.gn_code) AS divisions, round(avg(r.score), 1) AS score, sum(r.households_exposed) AS households,
                   count(DISTINCT r.gn_code) FILTER (WHERE r.action_status IN ('none','planned')) AS without_action,
                   count(*) FILTER (WHERE r.status <> 'unverified')::numeric / count(*) AS verified, json_agg(DISTINCT r.gn_code) AS gn_codes
            FROM r JOIN latest l ON l.ds_code = r.ds_code AND l.period = r.period
            WHERE r.score >= ? GROUP BY 1, 2, 3, 4 HAVING count(DISTINCT r.gn_code) >= 2
            SQL, [self::HIGH_SCORE]);
        return array_map(fn ($r) => ['kind' => 'risk', 'indicator_id' => null, 'hazard_type' => $r->hazard_type, 'geo_level' => 'ds', 'geo_code' => $r->ds_code, 'period' => $r->period,
            'assessment' => $r->divisions >= 3 ? 'high' : 'elevated',
            // Confidence = share of the assessed divisions that report it, halved while nothing is verified.
            'confidence' => round(min(0.95, $r->divisions / $r->assessed * (0.5 + 0.5 * (float) $r->verified)), 3), 'method' => 'hazard-concentration-v1',
            'evidence' => ['divisions' => (int) $r->divisions, 'assessed' => (int) $r->assessed, 'score' => (float) $r->score, 'households' => $r->households === null ? null : (int) $r->households,
                'without_action' => (int) $r->without_action, 'verified_share' => round(100 * (float) $r->verified, 1), 'gn_codes' => json_decode($r->gn_codes)]], $rows);
    }

    public static function median(array $values): float
    {
        sort($values);
        $mid = intdiv(count($values), 2);
        return count($values) % 2 ? (float) $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }
}
