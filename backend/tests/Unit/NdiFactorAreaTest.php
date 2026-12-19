<?php

namespace Tests\Unit;

use App\Services\Ndi\FactorArea;
use PHPUnit\Framework\TestCase;

class NdiFactorAreaTest extends TestCase
{
    private function unit(string $name, string $code): object
    {
        return (object) ['name_en' => $name, 'name_si' => null, 'code' => $code];
    }

    public function test_the_name_settles_a_code_that_two_areas_share(): void
    {
        $item = (object) ['name_en' => 'Kelaniya', 'name_si' => null];
        $this->assertSame('B', FactorArea::named($item, [$this->unit('Mirigama', 'A'), $this->unit('KELANIYA ', 'B')])->code);
    }

    public function test_no_area_is_chosen_when_the_name_disagrees_or_fits_two(): void
    {
        $this->assertNull(FactorArea::named((object) ['name_en' => 'Waharaka'], [$this->unit('Werahera', 'A')]));
        $this->assertNull(FactorArea::named((object) ['name_en' => 'Miriswatta'], [$this->unit('Miriswatta', 'A'), $this->unit('Miriswatta', 'B')]));
        $this->assertNull(FactorArea::named((object) ['name_en' => ''], [$this->unit('', 'A')]));
        $this->assertNull(FactorArea::alike((object) ['name_en' => 'Waharaka'], [$this->unit('Werahera', 'A')]));
    }

    public function test_a_small_spelling_difference_is_seen_as_alike(): void
    {
        $this->assertSame('A', FactorArea::alike((object) ['name_en' => 'Wellawatta North'], [$this->unit('Wellawatte-North', 'A')])->code);
    }
}
