<?php

namespace Tests\Unit;

use App\Services\Ndi\Signals;
use PHPUnit\Framework\TestCase;

class NdiSignalsTest extends TestCase
{
    public function test_one_far_area_is_found_and_does_not_hide_itself(): void
    {
        $r = Signals::compare([40.0, 13.0, 12.5, 12.0, 11.5, 11.0, 4.0]);
        $this->assertSame([0], $r['above']);
        $this->assertSame([6], $r['below']);
        $this->assertSame(12.0, $r['typical']);
    }

    public function test_areas_that_are_alike_raise_nothing(): void
    {
        $r = Signals::compare([12.4, 12.1, 12.0, 12.0, 12.0, 11.9]);
        $this->assertSame([[], []], [$r['above'], $r['below']]);
    }

    public function test_the_furthest_comes_first_on_both_sides(): void
    {
        $r = Signals::compare([50.0, 30.0, 10.2, 10.1, 10.0, 10.0, 9.9, 9.8, 5.0, 1.0]);
        $this->assertSame([0, 1], $r['above']);
        $this->assertSame([9, 8], $r['below']);
    }

    public function test_too_few_areas_have_no_typical_value(): void
    {
        $this->assertNull(Signals::compare([90.0, 2.0, 1.0, 1.0]));
    }
}
