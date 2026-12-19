<?php

namespace App\Services\Ndi;

use Illuminate\Support\Facades\DB;

/**
 * SDG target progress for one monitored indicator in one area (Proposal §6.4, §9).
 *
 * The same formula is not applied blindly: the indicator's direction decides what "better" means, a
 * "maintain" indicator is judged by distance from its target, and progress is compared with the share of
 * the baseline→target period that has elapsed. Project progress is reported elsewhere, never mixed in.
 */
class SdgProgress
{
    public const TOLERANCE = 0.05; // ±5% of the target counts as holding a "maintain" target

    /** @return array{current:?float, current_period:?string, current_source:?string, progress_pct:?float, expected_pct:?float, status:string, note:?string} */
    public function evaluate(object $row): array
    {
        [$current, $period, $source] = $this->current($row);
        $out = ['current' => $current, 'current_period' => $period, 'current_source' => $source, 'progress_pct' => null, 'expected_pct' => null, 'status' => 'no_data', 'note' => null];
        if ($current === null) return $out;

        $base = (float) $row->baseline_value;
        $target = (float) $row->target_value;
        $direction = $row->direction ?? 'higher_better';
        $year = (int) substr((string) $period, 0, 4) ?: (int) date('Y');
        $span = max(1, (int) $row->target_year - (int) $row->baseline_year);
        $elapsed = min(1.0, max(0.0, ($year - (int) $row->baseline_year) / $span));
        $out['expected_pct'] = round($elapsed * 100, 1);

        if ($direction === 'maintain' || abs($target - $base) < 1e-12) {
            $band = abs($target) * self::TOLERANCE;
            $out['status'] = abs($current - $target) <= $band ? 'achieved' : 'off_track';
            $out['note'] = 'Held within ±' . (self::TOLERANCE * 100) . '% of the target.';
            return $out;
        }
        if (($direction === 'higher_better' && $target < $base) || ($direction === 'lower_better' && $target > $base)) {
            $out['status'] = 'invalid_setup';
            $out['note'] = 'The target is on the wrong side of the baseline for this indicator\'s direction.';
            return $out;
        }

        // (current − baseline) / (target − baseline) is direction-correct for both higher- and lower-is-better.
        $progress = ($current - $base) / ($target - $base);
        $out['progress_pct'] = round($progress * 100, 1);
        $out['status'] = self::judge($progress, $elapsed);
        return $out;
    }

    /** Progress (share of the way to the target) against the share of the time that has passed. */
    public static function judge(float $progress, float $elapsed): string
    {
        return match (true) {
            $progress >= 1 => 'achieved',
            $progress < 0 => 'regressing',
            $elapsed <= 0 || $progress >= 0.9 * $elapsed => 'on_track',
            $progress >= 0.5 * $elapsed => 'moderate',
            default => 'off_track',
        };
    }

    /** Current value: the linked NDI indicator's latest calculated result for the area, else the entered value. */
    private function current(object $row): array
    {
        if ($row->indicator_id) {
            $result = DB::selectOne("SELECT period, value_numeric FROM ndi.indicator_results WHERE indicator_id = ? AND basis = 'all' AND geo_level = ? AND geo_code = ? AND value_numeric IS NOT NULL ORDER BY period DESC LIMIT 1",
                [$row->indicator_id, $row->geo_level, $row->geo_code]);
            if ($result) return [(float) $result->value_numeric, $result->period, 'Calculated from CEYSTEM GN observations'];
        }
        if ($row->current_value !== null) return [(float) $row->current_value, $row->current_period, $row->current_source];
        return [null, null, null];
    }
}
