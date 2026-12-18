<?php

namespace Tests\Various;

use App\Service\Map\TiledUndoService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** Undo in the map editor: the rows of the cells come back as they were, and what cannot come back says so. */
#[Group('database')]
class TiledUndoTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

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
        $this->assertSame('gomme sur 2 cases (sans les bâtiments, ressources, plantes ni décor)', $undo->next());

        $this->assertSame('Annulé : gomme sur 2 cases (sans les bâtiments, ressources, plantes ni décor).', $undo->undo());
        $this->assertSame($grass, (int) $this->link->fetchOne('SELECT id FROM map_tiles WHERE coords_id = ?', [$cell]), 'the same row, id included');
        $this->assertSame(1, (int) $this->link->fetchOne('SELECT COUNT(*) FROM map_tiles WHERE coords_id = ?', [$other]));
        $this->assertSame(0, (int) $this->link->fetchOne('SELECT COUNT(*) FROM map_elements WHERE coords_id = ?', [$cell]), 'what came after goes');
        $this->assertSame(0, (int) $this->link->fetchOne('SELECT shade FROM coords WHERE id = ?', [$cell]));
        $this->assertNull($undo->next());
        $this->assertSame('Rien à annuler.', $undo->undo());
    }

    public function testWhatLivesOutsideTheRowsSaysItCannotBeUndoneAndTheListKeepsTheLastOnes(): void
    {
        $stack = [];
        $undo = new TiledUndoService($stack, $this->link);
        $cell = $this->coordsIdOn(self::PLAN, 0, 0);

        foreach (range(1, TiledUndoService::DEPTH + 5) as $i) {
            $undo->record('tiles', [$cell]);
        }
        $undo->record('resources', [$cell]);

        $this->assertCount(TiledUndoService::DEPTH, $stack);
        $this->assertSame('Impossible d\'annuler « pose d\'une ressource » : utilisez la gomme ou le panneau de la case.', $undo->undo());
        $this->assertSame('pose d\'un sol', $undo->next(), 'the one before is next');
    }
}
