<?php

namespace Tests\Various;

use App\Service\Map\BrushStroke;
use App\Service\Map\CellContentsService;
use App\Service\Map\EditorBrushService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** The map editor's tools on cells, and what the cell panel then lists. */
#[Group('database')]
class EditorBrushServiceTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_editor_brush';

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgePlan($this->link, self::PLAN);
    }

    protected function tearDown(): void
    {
        // Kept: the parent lets go of its own
        $link = $this->link;
        parent::tearDown();
        $this->purgePlan($link, self::PLAN);
    }

    /** @return list<string> "type name params" of each thing on the cell */
    private function on(int $coordsId): array
    {
        return array_map(
            static fn (array $thing): string => trim($thing['type'] . ' ' . $thing['name'] . ' ' . $thing['params']),
            (new CellContentsService($this->link))->of($coordsId)
        );
    }

    public function testACellThatRefusesDoesNotStopTheZone(): void
    {
        [$dry, $wet, $alsoWet] = array_map(fn (int $x): int => $this->coordsIdOn(self::PLAN, $x, 0, 1), [0, 1, 2]);
        foreach ([$wet, $alsoWet] as $cell) {
            $this->link->insert('map_tiles', ['name' => 'herbe', 'coords_id' => $cell]);
        }
        $brush = new EditorBrushService($this->link);

        $answer = $brush->apply(new BrushStroke('elements', 'eau'), [$dry, $wet, $alsoWet], 0);

        $this->assertSame(2, $answer['changed']);
        $this->assertSame(['Un autre élément occupe la case, ou elle n\'a pas de sol.'], $answer['refusals']);
        $this->assertContains('map_elements eau', $this->on($alsoWet));
        $this->assertSame(['Aucune ressource sur cette case. (2 cases)'], $brush->apply(new BrushStroke('harvest_mode', 'harvest_mode'), [$dry, $wet], 0)['refusals'], 'the same reason once');
    }

    public function testATileKeepsItsAngleAndTheSameTileOrMarkReplacesItself(): void
    {
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);
        $brush = new EditorBrushService($this->link);
        foreach ([new BrushStroke('tiles', 'herbe'), new BrushStroke('tiles', 'herbe', '', 90), new BrushStroke('marks', 'trace_pas_n'), new BrushStroke('marks', 'trace_pas_n')] as $stroke) {
            $this->assertSame([], $brush->apply($stroke, [$cell], 0)['refusals']);
        }
        $brush->apply(new BrushStroke('triggers', 'tp', '1,2,0,gaia'), [$cell], 0);

        $this->assertSame(['map_tiles herbe rotation 90°', 'map_triggers tp 1,2,0,gaia', 'map_marks trace_pas_n'], $this->on($cell));
    }

    public function testTheShadeDarkensTheCellAndAnUnknownToolIsRefused(): void
    {
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);
        $brush = new EditorBrushService($this->link);
        $shade = new BrushStroke('foregrounds', 'ombre');
        $brush->apply($shade, [$cell, $cell], 0);

        $this->assertSame('shade', $shade->undoType());
        $this->assertSame(2, (int) $this->link->fetchOne('SELECT shade FROM coords WHERE id = ?', [$cell]));
        $this->assertSame(0, $brush->apply(new BrushStroke('players', 'x'), [$cell], 0)['changed']);
    }
}
