<?php

namespace Tests\Unit;

use App\Services\Ndi\Census;
use PHPUnit\Framework\TestCase;

class NdiCensusTest extends TestCase
{
    /** The sums of the figures held in public.p_gns, once loaded by mistake as 2012. */
    private const HELD = ['POP_TOTAL' => 20872575, 'POP_AGE_0_14' => 4233408, 'POP_AGE_15_59' => 12606150, 'POP_AGE_60_64' => 1122972, 'POP_AGE_65_PLUS' => 2608230];

    public function test_the_held_figures_fit_2024_and_no_other_year(): void
    {
        $this->assertNull(Census::mismatch('2024', self::HELD));
        $this->assertStringContainsString('more than the 20,359,439', Census::mismatch('2012', self::HELD));
        $this->assertStringContainsString('no published results', Census::mismatch('2011', self::HELD));
    }

    public function test_partial_figures_are_recognised_by_their_age_groups(): void
    {
        $half = array_map(fn ($n) => $n / 2, self::HELD);
        $this->assertNull(Census::mismatch('2024', $half));
        $this->assertStringContainsString('under 15', Census::mismatch('2012', $half));
    }

    public function test_figures_that_cannot_be_checked_are_refused(): void
    {
        $this->assertNotNull(Census::mismatch('2024', []));
        $this->assertNotNull(Census::mismatch('2024', ['POP_TOTAL' => 1000]));
    }
}
