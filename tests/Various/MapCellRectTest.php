<?php

namespace Tests\Various;

use App\Service\ViewService;
use PHPUnit\Framework\TestCase;

/** On a generated map, neighbouring cells share their edge: no empty pixel line, no overlap. */
class MapCellRectTest extends TestCase
{
    public function testCellsTileTheMapWithoutGapsAtAFractionalScale(): void
    {
        // 121 cells on 400 pixels: 3.33 px a cell, the scale that left one row in three apart
        $map = (new \ReflectionClass(ViewService::class))->newInstanceWithoutConstructor();
        $set = static function (string $property, int|float $value) use ($map): void {
            (new \ReflectionProperty(ViewService::class, $property))->setValue($map, $value);
        };
        foreach (['localScaleX' => 400 / 120, 'localOffsetX' => 0, 'localOffsetY' => 0, 'localMinX' => -60, 'localMinY' => -60, 'localMapHeight' => 400,
            'scaleX' => 400 / 120, 'margin' => 0, 'minX' => -60, 'minY' => -60, 'height' => 400] as $property => $value) {
            $set($property, $value);
        }
        $cellRect = new \ReflectionMethod(ViewService::class, 'cellRect');

        foreach (['local', 'global'] as $type) {
            $previous = null;
            for ($y = 60; $y >= -60; $y--) {
                [, $top, , $bottom] = $cellRect->invoke($map, 0, $y, $type);
                if ($previous !== null) {
                    $this->assertSame($previous + 1, $top, "$type: row $y starts right under the row above");
                }
                $previous = $bottom;
            }
            $previous = null;
            for ($x = -60; $x <= 60; $x++) {
                [$left, , $right] = $cellRect->invoke($map, $x, 0, $type);
                if ($previous !== null) {
                    $this->assertSame($previous + 1, $left, "$type: column $x starts right after the one before");
                }
                $previous = $right;
            }
        }
    }
}
