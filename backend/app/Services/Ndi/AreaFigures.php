<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * Calculated results in the one shape every screen and report uses: a value with the figures needed to judge it, or the
 * reason there is none. Each is checked against what the caller may see, so callers never handle a withheld value.
 */
class AreaFigures
{
    /** @param ?object $row an ndi.indicator_results row (or a join that carries its columns); $reason says why it is missing */
    public static function present(NdiAccess $access, object $indicator, ?object $row, string $level, string $code, ?string $reason = null): array
    {
        if (!$row || $row->sample_size === null) {
            // An empty area says why it is empty, but only to people who may see the indicator there at all.
            if (!$access->canSeeArea($level, $code, $indicator, PHP_INT_MAX)) return ['state' => 'restricted'];
            return ['state' => $reason === 'not_applicable' ? 'not_applicable' : 'no_data', 'reason' => $reason ?? 'not_collected'];
        }
        if (!$access->canSeeArea($level, $code, $indicator, (int) $row->sample_size)) return ['state' => 'restricted'];
        $number = fn ($v) => $v === null ? null : (float) $v;
        return ['state' => 'value', 'value' => $number($row->value_numeric), 'distribution' => $row->distribution ? json_decode($row->distribution, true) : null,
            'numerator' => $number($row->numerator), 'denominator' => $number($row->denominator),
            'sample_size' => (int) $row->sample_size, 'expected_units' => (int) $row->expected_units, 'na_units' => (int) $row->na_units,
            'coverage_pct' => (float) $row->coverage_pct, 'verified_share' => $number($row->verified_share), 'method' => $row->method, 'calculated_at' => $row->calculated_at];
    }

    /**
     * The newest result up to $period for each indicator in one area, with the result before it for comparison.
     *
     * @param iterable<object> $indicators ndi.indicators rows
     * @return array<int, array> by indicator id; each has 'period', and 'previous' => ['period', 'value'] when there is one
     */
    public static function of(NdiAccess $access, iterable $indicators, string $level, string $code, ?string $period, string $basis = 'all'): array
    {
        $byId = [];
        foreach ($indicators as $i) $byId[$i->id] = $i;
        $rows = $byId && $period ? DB::table('ndi.indicator_results')->whereIn('indicator_id', array_keys($byId))->where(['basis' => $basis, 'geo_level' => $level, 'geo_code' => $code])
            ->where('period', '<=', $period)->orderByDesc('period')->get()->groupBy('indicator_id') : collect();
        $figures = [];
        foreach ($byId as $id => $indicator) {
            [$current, $before] = [$rows[$id][0] ?? null, $rows[$id][1] ?? null];
            $figure = self::present($access, $indicator, $current, $level, $code);
            if ($figure['state'] === 'value') {
                $figure['period'] = $current->period;
                $previous = $before ? self::present($access, $indicator, $before, $level, $code) : null;
                $figure['previous'] = ($previous['state'] ?? '') === 'value' && $previous['value'] !== null ? ['period' => $before->period, 'value' => $previous['value']] : null;
            }
            $figures[$id] = $figure;
        }
        return $figures;
    }
}
