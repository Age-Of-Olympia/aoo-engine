<?php

namespace Tests\Various;

use App\Service\Map\BrushStroke;
use App\Service\Map\CellContentsService;
use App\Service\Map\EditorBrushService;
use App\Service\Map\TileEraserService;
use PHPUnit\Framework\Attributes\DataProvider;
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
        foreach (['1,2,0,-', '1,2,0,-', '3,2,0,-'] as $params) {
            $brush->apply(new BrushStroke('triggers', 'tp', $params), [$cell], 0);
        }

        $this->assertSame(['map_tiles herbe rotation 90°', 'map_triggers tp 1,2,0,-', 'map_triggers tp 3,2,0,-', 'map_marks trace_pas_n'], $this->on($cell));
    }

    public function testTheShadeDarkensTheCellAndAnUnknownToolIsRefused(): void
    {
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);
        $brush = new EditorBrushService($this->link);
        $shade = new BrushStroke('foregrounds', 'ombre');
        $brush->apply($shade, [$cell], 0);
        $brush->apply($shade, [$cell], 0);

        $this->assertSame('shade', $shade->undoType());
        $this->assertSame(2, (int) $this->link->fetchOne('SELECT shade FROM coords WHERE id = ?', [$cell]));
        $this->assertSame(0, $brush->apply(new BrushStroke('players', 'x'), [$cell], 0)['changed']);
    }

    public function testAPlantOrAResourceDoesNotStackOnItsLike(): void
    {
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);
        $brush = new EditorBrushService($this->link);

        foreach ([['plants', 'adonis'], ['resources', 'arbre1']] as [$type, $name]) {
            $this->assertSame(1, $brush->apply(new BrushStroke($type, $name), [$cell], 0)['changed']);
            $this->assertSame(['Il y en a déjà une sur cette case.'], $brush->apply(new BrushStroke($type, $name), [$cell], 0)['refusals'], $name);
        }
        $this->assertSame(['« nain » n\'est pas une plante.'], $brush->apply(new BrushStroke('plants', 'nain'), [$cell], 0)['refusals']);
    }

    public function testAStrokeThatFailsHalfWayLeavesTheMapAsItWas(): void
    {
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);
        try {
            // No such cell: the second write breaks
            (new EditorBrushService($this->link))->apply(new BrushStroke('materials', 'test_granite'), [$cell, 0], 0);
            $this->fail('The write should have failed');
        } catch (\Doctrine\DBAL\Exception) {
        }
        $this->assertSame(0, (int) $this->link->fetchOne('SELECT COUNT(*) FROM map_materials WHERE coords_id = ?', [$cell]));
    }

    #[DataProvider('triggers')]
    public function testATriggerTheGameCannotReadIsRefused(string $name, string $params, bool $accepted): void
    {
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);

        if (!$accepted) {
            $this->expectException(\InvalidArgumentException::class);
        }
        $this->assertSame(1, (new EditorBrushService($this->link))->apply(new BrushStroke('triggers', $name, $params), [$cell], 0)['changed']);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function triggers(): iterable
    {
        yield 'the example itself' => ['tp', 'x,y,z,plan', false];
        yield 'an unknown plan' => ['tp', '1,2,0,test_no_such_plan', false];
        yield 'the player\'s own plan and level' => ['tp', '1,-2,-,-', true];
        yield 'a condition' => ['tp', '1,2,0,-,item:clef:1,rank:3', true];
        yield 'an unreadable condition' => ['tp', '1,2,0,-,clef', false];
        yield 'need, its example' => ['need', 'item:name:n,spell:spell_name', false];
        yield 'need' => ['need', 'item:clef:1,spell:soin', true];
        yield 'grow, a teleport\'s setting' => ['grow', 'x,y,z,plan', false];
        yield 'grow' => ['grow', 'adonis', true];
        yield 'elevate, nothing' => ['elevate', '', false];
        yield 'elevate, a question too long' => ['elevate', '1,' . str_repeat('a', 254), false];
        yield 'forbidden' => ['forbidden', '', true];
    }

    public function testOneThingIsRemovedFromTheCellAndTheOthersStay(): void
    {
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);
        foreach (['herbe', 'echelle'] as $tile) {
            $this->link->insert('map_tiles', ['name' => $tile, 'coords_id' => $cell]);
        }
        foreach (['test_arbre-01', 'test_tonneau-01'] as $piece) {
            $this->link->insert('map_foregrounds', ['name' => $piece, 'coords_id' => $cell]);
        }
        $things = array_column((new CellContentsService($this->link))->of($cell), null, 'name');
        $eraser = new TileEraserService($this->link);

        $eraser->eraseLayer($cell, 'map_tiles', only: (int) $things['echelle']['id']);
        $eraser->eraseLayer($cell, 'map_foregrounds', only: (int) $things['test_arbre-01']['id']);

        $left = array_filter($this->on($cell), static fn (string $thing): bool => !str_starts_with($thing, 'objet '));
        $this->assertSame(['map_tiles herbe', 'map_foregrounds test_tonneau-01'], array_values($left));
    }
}
