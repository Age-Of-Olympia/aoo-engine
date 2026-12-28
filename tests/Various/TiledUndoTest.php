<?php

namespace Tests\Various;

use App\Service\Map\BrushStroke;
use App\Service\Map\EditorBrushService;
use App\Service\Map\TiledUndoService;
use App\Service\Map\TileEraserService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;
use Tests\Support\PlantsResourcesTrait;

/** Undo in the map editor: the rows of the cells come back as they were, and what cannot come back says so. */
#[Group('database')]
class TiledUndoTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;
    use PlantsResourcesTrait;

    private const PLAN = 'test_tiled_undo';

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeFixtures();
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN]);
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
        parent::tearDown();
    }

    private function removeFixtures(): void
    {
        foreach (TiledUndoService::TABLES as $table) {
            $this->link->executeStatement("DELETE t FROM {$table} t JOIN coords c ON c.id = t.coords_id WHERE c.plan = ?", [self::PLAN]);
        }
        $this->link->executeStatement('DELETE FROM board_views WHERE plan = ?', [self::PLAN]);
        $this->purgePlan($this->link, self::PLAN);
    }

    public function testAnUndoPutsTheCellsBackWithTheirIdsAndShade(): void
    {
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);
        $other = $this->coordsIdOn(self::PLAN, 1, 0);
        $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $cell]);
        $grass = (int) $this->link->lastInsertId();
        $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $other]);
        $stack = [];
        $undo = new TiledUndoService($stack, $this->link);

        $undo->record('eraser', [$cell, $other]);
        $this->link->executeStatement('DELETE FROM map_tiles WHERE coords_id IN (?, ?)', [$cell, $other]);
        $this->link->insert('map_elements', ['name' => 'test_boue', 'coords_id' => $cell]);
        $this->link->update('coords', ['shade' => 2], ['id' => $cell]);
        $this->assertSame(['label' => 'gomme, 2 cases vers 1,0 (' . self::PLAN . ', z 0)', 'undoable' => true], $undo->next());

        $this->assertSame([
            'notes' => ['Annulé : gomme, 2 cases vers 1,0 (' . self::PLAN . ', z 0).'],
            'refusals' => [],
            'place' => ['plan' => self::PLAN, 'z' => 0, 'x' => 1, 'y' => 0],
        ], $undo->undo());
        $this->assertSame($grass, (int) $this->link->fetchOne('SELECT id FROM map_tiles WHERE coords_id = ?', [$cell]), 'the same row, id included');
        $this->assertSame(1, (int) $this->link->fetchOne('SELECT COUNT(*) FROM map_tiles WHERE coords_id = ?', [$other]));
        $this->assertSame(0, (int) $this->link->fetchOne('SELECT COUNT(*) FROM map_elements WHERE coords_id = ?', [$cell]), 'what came after goes');
        $this->assertSame(0, (int) $this->link->fetchOne('SELECT shade FROM coords WHERE id = ?', [$cell]));
        $this->assertNull($undo->next());
        $this->assertSame(['Rien à annuler.'], $undo->undo()['notes']);
    }

    public function testAnUndoLeavesWhatOthersDidSince(): void
    {
        [$cell, $other] = [$this->coordsIdOn(self::PLAN, 0, 0), $this->coordsIdOn(self::PLAN, 1, 0)];
        $names = fn (string $table, int $on): array => $this->link->fetchFirstColumn("SELECT name FROM {$table} WHERE coords_id = ? ORDER BY name", [$on]);
        $stack = [];
        $undo = new TiledUndoService($stack, $this->link);
        $brush = new EditorBrushService($this->link);
        $lay = function (array $cells) use ($undo, $brush): void {
            $undo->record('tiles', $cells);
            $brush->apply(new BrushStroke('tiles', 'test_herbe'), $cells, 0);
            $undo->settle();
        };

        // Another layer of the cell, dug and laid by someone else
        $this->link->insert('map_materials', ['name' => 'test_granite', 'coords_id' => $cell]);
        $lay([$cell]);
        $this->link->delete('map_materials', ['coords_id' => $cell]);
        $this->link->insert('map_triggers', ['name' => 'forbidden', 'coords_id' => $cell, 'params' => '']);
        $this->assertSame([], $undo->undo()['refusals']);
        $this->assertSame([[], ['forbidden'], []], [$names('map_tiles', $cell), $names('map_triggers', $cell), $names('map_materials', $cell)]);

        // The same layer, on one cell of two
        $lay([$cell, $other]);
        $this->link->insert('map_tiles', ['name' => 'test_echelle', 'coords_id' => $cell]);
        $this->assertSame(['Une case modifiée depuis reste telle quelle.'], $undo->undo()['refusals']);
        $this->assertSame([['test_echelle', 'test_herbe'], []], [$names('map_tiles', $cell), $names('map_tiles', $other)]);

        // On all of them: nothing is taken back
        $lay([$other]);
        $this->link->delete('map_tiles', ['coords_id' => $other]);
        $this->assertSame([], $undo->undo()['notes']);
        $this->assertSame([], $names('map_tiles', $other));
    }

    public function testAnUndoAskedForAnActionThatIsNoLongerTheLastWaits(): void
    {
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);
        $stack = [];
        $undo = new TiledUndoService($stack, $this->link);
        $undo->record('tiles', [$cell]);
        $seen = $undo->next()['label'];
        $undo->record('marks', [$cell]);

        $this->assertCount(1, $undo->undo($seen)['refusals']);
        $this->assertCount(2, $stack, 'nothing left the list');
        $this->assertCount(1, $undo->undo($undo->next()['label'])['notes']);
    }

    public function testTakingBackABuildingKeepsTheSceneryUnderIt(): void
    {
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);
        $this->link->insert('map_foregrounds', ['name' => 'test_tonneau-01', 'coords_id' => $cell]);
        $stack = [];
        $undo = new TiledUndoService($stack, $this->link);
        $undo->record('buildings', [$cell]);
        (new EditorBrushService($this->link))->apply(new BrushStroke('buildings', 'mur_pierre'), [$cell], 0);
        $undo->settle();

        $this->assertCount(1, $undo->undo()['notes']);
        $this->assertSame(1, (int) $this->link->fetchOne('SELECT COUNT(*) FROM map_foregrounds WHERE coords_id = ?', [$cell]));
    }

    public function testWhatLivesOutsideTheRowsSaysItCannotBeUndoneAndTheListKeepsTheLastOnes(): void
    {
        $stack = [];
        $undo = new TiledUndoService($stack, $this->link);
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);

        foreach (range(1, TiledUndoService::DEPTH + 5) as $i) {
            $undo->record('tiles', [$cell]);
        }
        $undo->record('foregrounds', [$cell]);

        $this->assertCount(TiledUndoService::DEPTH, $stack);
        $this->assertFalse($undo->next()['undoable'] ?? null);
        $where = ', case 0,0 (' . self::PLAN . ', z 0)';
        $this->assertSame([
            'notes' => ['Annuler de nouveau s\'appliquera à : pose d\'un sol' . $where . '.'],
            'refusals' => ['Impossible d\'annuler : pose de décor' . $where . '.'],
            'place' => null,
        ], $undo->undo());
        $this->assertTrue($undo->next()['undoable'], 'the one before is next');
    }

    public function testWhatWasJustPlacedGoesAgainAndWhatItReplacedMakesItLasting(): void
    {
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);
        $stack = [];
        $undo = new TiledUndoService($stack, $this->link);
        $brush = new EditorBrushService($this->link);
        $standing = fn (): int => (int) $this->link->fetchOne('SELECT COUNT(*) FROM entity_cells WHERE coords_id = ?', [$cell]);

        foreach ([['resources', 'arbre1'], ['buildings', 'mur_pierre'], ['buildings', 'coffre_metal']] as [$type, $name]) {
            $undo->record($type, [$cell]);
            $this->assertSame([], $brush->apply(new BrushStroke($type, $name), [$cell], 0)['refusals']);
            $undo->settle();
            $this->assertSame(1, $standing());

            $this->assertTrue($undo->next()['undoable'] ?? null);
            $undo->undo();
            $this->assertSame(0, $standing(), $type);

            // Removed from the panel meanwhile: nothing is left to take back
            $undo->record($type, [$cell]);
            $brush->apply(new BrushStroke($type, $name), [$cell], 0);
            $undo->settle();
            (new TileEraserService($this->link))->eraseAll([$cell]);
            $this->assertSame([], $undo->undo()['notes'], $name);
        }
    }

    public function testTheEraserSaysWhatItsUndoCannotGiveBack(): void
    {
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);
        $this->plantResource($this->link, 'arbre1', $cell, self::PLAN, 0, 0);
        $stack = [];
        $undo = new TiledUndoService($stack, $this->link);
        // A figure two cells wide goes whole, the cell beside included
        foreach (['test_arbre-01' => $cell, 'test_arbre-02' => $this->coordsIdOn(self::PLAN, 1, 0)] as $piece => $on) {
            $this->link->insert('map_foregrounds', ['name' => $piece, 'coords_id' => $on]);
        }
        $question = (string) $undo->eraserQuestion([$cell]);
        $this->assertStringContainsString('1 ressource', $question);
        $this->assertStringContainsString('2 morceaux de décor', $question);
        $undo->record('eraser', [$cell]);

        $this->assertCount(1, $undo->undo()['refusals']);
        $plain = $this->coordsIdOn(self::PLAN, 2, 0);
        $this->assertNull($undo->eraserQuestion([$plain]));
        $this->assertSame('Vider les 51 cases ?', $undo->eraserQuestion(array_fill(0, 51, $plain)));
    }
}
