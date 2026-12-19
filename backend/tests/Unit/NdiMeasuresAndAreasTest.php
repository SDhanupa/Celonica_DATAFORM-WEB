<?php

namespace Tests\Unit;

use App\Services\Ndi\DrawnAreas;
use App\Services\Ndi\Measures;
use App\Services\Ndi\Sorting;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class NdiMeasuresAndAreasTest extends TestCase
{
    private function progress(?float $now, float $base, float $target, string $direction, string $today): ?string
    {
        return Measures::progress($now, (object) ['baseline_value' => $base, 'baseline_on' => '2026-01-01', 'target_value' => $target, 'target_on' => '2028-01-01'], $direction, $today)['status'];
    }

    public function test_progress_is_judged_against_the_time_that_has_passed(): void
    {
        $this->assertSame('on_track', $this->progress(30, 10, 50, 'higher_better', '2027-01-01'));
        $this->assertSame('moderate', $this->progress(22, 10, 50, 'higher_better', '2027-01-01'));
        $this->assertSame('off_track', $this->progress(12, 10, 50, 'higher_better', '2027-01-01'));
        $this->assertSame('regressing', $this->progress(8, 10, 50, 'higher_better', '2027-01-01'));
        $this->assertSame('achieved', $this->progress(51, 10, 50, 'higher_better', '2026-06-01'));
        $this->assertSame('no_data', $this->progress(null, 10, 50, 'higher_better', '2027-01-01'));
    }

    public function test_lower_is_better_and_a_target_equal_to_the_baseline(): void
    {
        $this->assertSame('achieved', $this->progress(4, 10, 5, 'lower_better', '2026-06-01'));
        $this->assertSame('regressing', $this->progress(12, 10, 5, 'lower_better', '2026-06-01'));
        $this->assertSame('achieved', $this->progress(0, 0, 0, 'lower_better', '2026-06-01'));
        $this->assertSame('regressing', $this->progress(1, 0, 0, 'lower_better', '2026-06-01'));
    }

    public function test_outlines_are_closed_and_repeated_points_removed(): void
    {
        $this->assertSame([[[[80.0, 7.0], [80.1, 7.0], [80.1, 7.1], [80.0, 7.0]]]], DrawnAreas::outlines([[[[80, 7], [80, 7], ['80.1', 7], [80.1, 7.1]]]]));
    }

    public function test_bad_outlines_are_refused(): void
    {
        foreach ([[[]], [[[[80, 7], [80.1, 7]]]], [[[[7, 80], [7, 80.1], [7.1, 80]]]], [['x']], [[[[80, 7], [80.1], [80, 7.1]]]], [[array_fill(0, DrawnAreas::MAX_POINTS + 1, [80, 7])]]] as $bad) {
            try {
                DrawnAreas::outlines($bad);
                $this->fail('Accepted: ' . substr(json_encode($bad), 0, 80));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_scale_sorts_in_its_own_order(): void
    {
        $this->assertSame("array_position(ARRAY['low','high']::text[], a.severity::text)", Sorting::scale('a.severity', 'low', 'high'));
    }
}
