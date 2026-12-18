<?php

namespace Tests\Player;

use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\BoardChanges;
use App\View\LowerLevelView;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** Above the surface, the levels below show through the empty cells, and a change down there reaches the boards above. */
#[Group('database')]
class LowerLevelViewTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_lower_view';

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeFixtures();
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN]);
        Modules::force(Module::LevelLowerView, true);
        // The viewer's floor at z 1 on (0,0); (1,0) is empty, with grass below
        $this->link->insert('map_tiles', ['name' => 'test_dalle', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, 0, 1)]);
        $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, 1, 0, 0)]);
    }

    protected function tearDown(): void
    {
        Modules::reset();
        $this->removeFixtures();
        parent::tearDown();
    }

    private function removeFixtures(): void
    {
        $this->link->executeStatement('DELETE t FROM map_tiles t JOIN coords c ON c.id = t.coords_id WHERE c.plan = ?', [self::PLAN]);
        $this->link->executeStatement('DELETE FROM board_views WHERE plan = ?', [self::PLAN]);
        $this->purgePlan($this->link, self::PLAN);
    }

    public function testTheLevelBelowShowsSmallerAndMistyThroughTheEmptyCellsOnly(): void
    {
        $view = new LowerLevelView($this->link);
        $svg = $view->render($this->at(0, 0, 1), 1, 3, 3, null);

        $this->assertStringContainsString('class="lower-level" pointer-events="none" mask="url(#lower-void)"', $svg, 'cut to the empty cells, no click');
        $this->assertStringContainsString('scale(0.9)', $svg);
        $this->assertStringContainsString('<feFuncR type="linear" slope="0.65"', $svg, 'the mist of one level down');
        $this->assertStringContainsString('tiles/test_herbe', $svg);
        $this->assertStringContainsString('img/ui/view/grid.webp', $svg, 'its own grid');
        $this->assertSame(' mask="url(#lower-floor)"', $view->gridMask(), 'the board grid stays on the floors');

        $this->assertSame('', (new LowerLevelView($this->link))->render($this->at(0, 0, 0), 1, 3, 3, null), 'nothing below the surface');
        Modules::force(Module::LevelLowerView, false);
        $this->assertSame('', (new LowerLevelView($this->link))->render($this->at(0, 0, 1), 1, 3, 3, null), 'module off');
    }

    public function testTheProjectionGetsOnePlanePerLevelBelowCutToTheSight(): void
    {
        $view = new LowerLevelView($this->link);
        $this->assertSame('', $view->planes($this->at(0, 0, 1), 1, 3, 3, null), 'module off');

        Modules::force(Module::LevelProjection, true);
        $planes = $view->planes($this->at(0, 0, 1), 1, 3, 3, null);
        $this->assertStringContainsString('<template id="level-planes" data-level="1" data-width="150" data-height="150">', $planes, 'with the size of the sight');
        $this->assertSame(1, substr_count($planes, 'class="level-plane"'), 'one level below z 1');
        $this->assertStringContainsString('viewBox="0 0 150 150"', $planes, 'the sight, three cells a side, no ring');
        $this->assertStringContainsString('tiles/test_herbe', $planes);
        $this->assertStringContainsString('stroke-dasharray', $planes, 'the dotted frame');
        $this->assertStringContainsString('>z 0</text>', $planes);
        $this->assertStringNotContainsString('scale(', $planes, 'unshrunk: the projection gives the depth');
    }

    public function testAChangeBelowRedrawsTheBoardsAbove(): void
    {
        $watcher = (int) $this->createRealPlayer('GmPerche')->id;
        BoardChanges::drawn($watcher, ['plan' => self::PLAN, 'z' => 1, 'x_min' => -3, 'x_max' => 3, 'y_min' => -3, 'y_max' => 3]);

        BoardChanges::cells(self::PLAN, 0, 1, 1, 0, 0);
        $this->assertTrue(BoardChanges::isStale($watcher));

        Modules::force(Module::LevelLowerView, false);
        BoardChanges::drawn($watcher, ['plan' => self::PLAN, 'z' => 1, 'x_min' => -3, 'x_max' => 3, 'y_min' => -3, 'y_max' => 3]);
        BoardChanges::cells(self::PLAN, 0, 1, 1, 0, 0);
        $this->assertFalse(BoardChanges::isStale($watcher), 'module off: only the boards of that level');
    }

    private function at(int $x, int $y, int $z): object
    {
        return (object) ['x' => $x, 'y' => $y, 'z' => $z, 'plan' => self::PLAN];
    }
}
