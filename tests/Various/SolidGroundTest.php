<?php

namespace Tests\Various;

use App\Module\Module;
use App\Module\Modules;
use App\Service\BuildingService;
use App\Service\Map\GroundLayerService;
use App\Service\Map\SolidGroundService;
use Classes\View;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** Underground, a cell without ground stops shots, pushes and constructions. */
#[Group('database')]
class SolidGroundTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_solid_ground';

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgePlan($this->link, self::PLAN);
        Modules::force(Module::SolidGround, true);
        // A gallery of five cells, with the middle one left full
        foreach ([0, 1, 3, 4] as $x) {
            $this->link->insert('map_tiles', ['name' => 'caverne', 'coords_id' => $this->coordsIdOn(self::PLAN, $x, 0, -1)]);
        }
    }

    protected function tearDown(): void
    {
        Modules::reset();
        $this->purgePlan($this->link, self::PLAN);
        parent::tearDown();
    }

    public function testAFullCellStopsTheShotUntilItIsDug(): void
    {
        $this->assertSame(
            [[2, 0], SolidGroundService::MATERIAL],
            $this->shot(-1),
            'the cell was never created, let alone dug'
        );
        $this->assertSame([null, null], $this->shot(0), 'the surface has no rock');

        Modules::force(Module::SolidGround, false);
        $this->assertSame([null, null], $this->shot(-1), 'as before, the module off');
        Modules::force(Module::SolidGround, true);

        $this->link->insert('map_tiles', ['name' => 'caverne', 'coords_id' => $this->coordsIdOn(self::PLAN, 2, 0, -1)]);
        $this->assertSame([null, null], $this->shot(-1));
    }

    public function testNobodyIsPushedIntoAFullCell(): void
    {
        $this->assertFalse(View::is_free($this->tile(2, 0, self::PLAN, -1)));
        $this->assertTrue(View::is_free($this->tile(1, 0, self::PLAN, -1)));
        $this->assertTrue(View::is_free($this->tile(2, 0, self::PLAN)));
    }

    public function testAPlayerDigsBeforeBuildingAnAnimatorDoesNot(): void
    {
        $full = $this->tile(2, 0, self::PLAN, -1);

        $this->assertStringContainsString('creusez', (string) BuildingService::siteRefusal($this->link, 'mur_pierre', $full));
        $this->assertNull(BuildingService::siteRefusal($this->link, 'mur_pierre', $full, overScenery: true));
        $this->assertNull(BuildingService::siteRefusal($this->link, 'mur_pierre', $this->tile(1, 0, self::PLAN, -1)));

        $road = (new GroundLayerService())->lay('routes', 'route', $full, (int) $this->createRealPlayer('GmPaveur')->id, byPlayer: true);
        $this->assertSame(['ok' => false, 'message' => SolidGroundService::REFUSAL], $road);
    }

    /** @return array{?array{int, int}, ?string} the blocking cell and what fills it, along the gallery */
    private function shot(int $z): array
    {
        $report = (new BuildingService())->lineOfFireReport($this->tile(0, 0, self::PLAN, $z), $this->tile(4, 0, self::PLAN, $z));

        return [$report['blocker'], $report['blockerName']];
    }
}
