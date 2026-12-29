<?php

namespace Tests\Various;

use App\Service\RaceService;
use App\Service\ViewService;
use Classes\Db;
use PHPUnit\Framework\TestCase;

/** A local map taller than the world map stays transparent down to its last row. */
class LocalMapCanvasTest extends TestCase
{
    public function testEveryLayerCoversATallLocalMap(): void
    {
        $map = (new \ReflectionClass(ViewService::class))->newInstanceWithoutConstructor();
        foreach (['db' => new Db(), 'worldPlan' => 'monde_test', 'currentPlan' => 'plan_sans_case', 'playerZ' => 1, 'colors' => ['default' => [0, 0, 0]],
            'raceService' => new RaceService(), 'height' => 466, 'localMapWidth' => 400, 'localMapHeight' => 765,
            'localMinX' => 0, 'localMaxX' => 100, 'localMinY' => 0, 'localMaxY' => 191, 'localScaleX' => 4, 'localScaleY' => 4,
            'localOffsetX' => 0, 'localOffsetY' => 0, 'image' => imagecreatetruecolor(1, 1)] as $property => $value) {
            (new \ReflectionProperty(ViewService::class, $property))->setValue($map, $value);
        }

        foreach (['Tile', 'Element', 'Foregrounds', 'Resource', 'Routes', 'Buildings', 'Coordinates'] as $kind) {
            (new \ReflectionMethod(ViewService::class, "generate{$kind}Layer"))->invoke($map, 'plan_sans_case');
        }

        $layers = (new \ReflectionProperty(ViewService::class, 'layers'))->getValue($map);
        $this->assertCount(7, $layers);
        foreach ($layers as $name => $layer) {
            $this->assertSame([400, 765], [imagesx($layer), imagesy($layer)], $name);
        }
    }
}
