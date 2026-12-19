<?php

namespace Tests\Unit;

use App\Services\Ndi\PlanProgress;
use App\Services\Ndi\PlanSteps;
use Tests\TestCase;

class NdiWorkBreakdownTest extends TestCase
{
    public function test_a_step_is_recorded_only_when_all_its_parts_are(): void
    {
        $this->assertSame(['none', 'partly', 'recorded', 'none'], [PlanSteps::state(0, 3), PlanSteps::state(1, 3), PlanSteps::state(3, 3), PlanSteps::state(0, 0)]);
        $this->assertSame('recorded', PlanSteps::combine(['recorded', 'recorded']));
        $this->assertSame('partly', PlanSteps::combine(['recorded', 'none']));
        $this->assertSame('partly', PlanSteps::combine(['partly']));
        $this->assertSame('none', PlanSteps::combine(['none', 'none']));
        $this->assertSame('none', PlanSteps::combine([]));
    }

    public function test_each_finished_year_of_the_plan_since_its_approval_needs_a_review(): void
    {
        $plan = fn (?string $approved) => (object) ['first_approved_at' => $approved, 'period_start' => 2027, 'period_end' => 2031];
        $this->assertSame([], PlanSteps::finishedYears($plan(null), '2029-05-01'));
        $this->assertSame([], PlanSteps::finishedYears($plan('2026-11-02 10:00:00+05:30'), '2027-12-31'));
        $this->assertSame([2027], PlanSteps::finishedYears($plan('2026-11-02 10:00:00+05:30'), '2028-01-01'));
        $this->assertSame([2028], PlanSteps::finishedYears($plan('2028-03-01'), '2029-06-01'));
        $this->assertSame([2027, 2028, 2029, 2030, 2031], PlanSteps::finishedYears($plan('2026-11-02'), '2035-01-01'));
    }

    public function test_a_target_is_judged_only_with_a_value_of_that_year_and_an_agreed_direction(): void
    {
        $o = fn (array $v) => (object) ($v + ['name_en' => 'Poverty', 'year_target' => 10, 'value' => 9, 'period' => '2028', 'direction' => 'lower_better']);
        $this->assertTrue(PlanProgress::met($o([]), '2028'));
        $this->assertFalse(PlanProgress::met($o(['direction' => 'higher_better']), '2028'));
        $this->assertNull(PlanProgress::met($o(['direction' => 'neutral']), '2028'));
        $this->assertNull(PlanProgress::met($o(['period' => '2027']), '2028'));
        $this->assertNull(PlanProgress::met($o(['value' => null]), '2028'));
        $this->assertNull(PlanProgress::met($o(['year_target' => null]), '2028'));
    }

    /** The data file is checked here, because a wrong parent or a missing name would only show on a server. */
    public function test_the_work_breakdown_file_is_complete(): void
    {
        $seen = [];
        $levels = ['programme' => null, 'process' => 'programme', 'activity' => 'process', 'action' => 'activity', 'task' => 'action'];
        foreach (file(dirname(__DIR__, 2) . '/database/data/ndi_work_breakdown.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if ($line[0] === '#') continue;
            $c = explode('|', $line);
            $this->assertCount(10, $c, $line);
            $this->assertSame($levels[$c[1]], $seen[$c[2]] ?? null, $line);
            $this->assertNotContains('', [$c[3], $c[4], $c[5]], $line);
            $seen[$c[0]] = $c[1];
        }
        $this->assertSame(['programme' => 1, 'process' => 5, 'activity' => 18, 'action' => 17, 'task' => 3], array_replace(['programme' => 0, 'process' => 0, 'activity' => 0, 'action' => 0, 'task' => 0], array_count_values($seen)));
    }
}
