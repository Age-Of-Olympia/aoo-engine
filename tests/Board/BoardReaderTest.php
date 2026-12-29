<?php

namespace Tests\Board;

use App\Board\BoardReader;
use App\Board\Entity;
use App\Board\EntityReader;
use App\Board\Layer;
use App\Board\Placed;
use App\Board\Sight;
use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\WeatherService;
use App\Service\MapElementService;
use Classes\View;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** The new board reads what the old one draws, as data in world coordinates. */
#[Group('database')]
class BoardReaderTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_board_data';

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgePlan($this->link, self::PLAN);
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN]);
        Modules::force(Module::Materials, true);
    }

    protected function tearDown(): void
    {
        // Kept: the parent lets go of its own
        $link = $this->link;
        Modules::reset();
        $this->link->executeStatement("DELETE FROM players_options WHERE name = 'invisibleMode' AND player_id IN (SELECT p.id FROM players p JOIN coords c ON c.id = p.coords_id WHERE c.plan = ?)", [self::PLAN]);
        // The characters first: purgePlan removes entities, not real players
        parent::tearDown();
        $this->purgePlan($link, self::PLAN);
        $link->executeStatement("DELETE FROM element_types WHERE name LIKE 'test\\_%'");
        MapElementService::clearCache();
    }

    private function reader(): BoardReader
    {
        return new BoardReader($this->link);
    }

    private function sight(int $p = 2): Sight
    {
        return Sight::around(self::PLAN, 0, 0, 0, $p);
    }

    public function testEachLayerInSightComesInWorldCoordinatesBottomToTop(): void
    {
        $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, 0), 'rotation' => 90]);
        $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, 4, 0)]);
        $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, 0, 1)]);
        $this->link->insert('map_materials', ['name' => 'test_roche', 'coords_id' => $this->coordsIdOn(self::PLAN, 1, 1)]);
        $this->link->insert('map_elements', ['name' => 'test_eau', 'coords_id' => $this->coordsIdOn(self::PLAN, -1, -2), 'rotation' => 0, 'endTime' => 0]);

        $placed = array_map(
            static fn (Placed $p): string => $p->layer->value . ':' . $p->name . '@' . $p->x . ',' . $p->y . '/' . $p->rotation,
            $this->reader()->read($this->sight(), null)->placed
        );

        $this->assertSame(['ground:test_herbe@0,0/90', 'material:test_roche@1,1/0', 'element:test_eau@-1,-2/0'], $placed, 'out of the box (4,0) or on another level: not read');
        $this->assertSame('img/tiles/test_herbe.png', $this->reader()->read($this->sight(), null)->placed[0]->image, 'the image file the client draws');
    }

    public function testAboveTheSurfaceTheLevelsBelowComeWiderAndWithoutTheirPlants(): void
    {
        $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, 3, 0, 0)]);
        $plant = $this->createRealPlayer('GmBoardPlant');
        $this->link->executeStatement("UPDATE players SET coords_id = ?, player_type = 'plant' WHERE id = ?", [$this->coordsIdOn(self::PLAN, 1, 0, 0), $plant->id]);
        $far = $this->createRealPlayer('GmBoardFarBelow');
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, 4, 0, 0), $far->id]);

        $board = $this->reader()->read(Sight::around(self::PLAN, 0, 0, 1, 2), null, levelsBelow: true);

        $this->assertCount(1, $board->below, 'one level under z 1');
        $below = $board->below[0];
        $this->assertSame(0, $below->sight->z);
        // Drawn at 0.9 about the viewer, the sight and the ring around it need one more cell on each side
        $this->assertSame([-4, 4], [$below->sight->minX, $below->sight->maxX]);
        $this->assertSame(['test_herbe'], array_map(static fn (Placed $p): string => $p->name, $below->placed), '(3,0) is out of the sight, in the wider box');
        $this->assertSame([], $below->entities, 'plants stay out of the levels below, and who stands under the ring');
        $this->assertSame([], $this->reader()->read(Sight::around(self::PLAN, 0, 0, 1, 2), null)->below, 'only on request');
    }

    public function testTheBackgroundIsTheOldBoardOne(): void
    {
        $this->assertNull($this->reader()->read($this->sight(), null)->background, 'a plan without ground image');
        $this->assertSame('img/tiles/sky.webp', $this->reader()->read(Sight::around(self::PLAN, 0, 0, 1, 2), null)->background);
        $this->assertSame('img/tiles/underground.webp', $this->reader()->read(Sight::around(self::PLAN, 0, 0, -1, 2), null)->background);
    }

    public function testEntitiesLeaveOutDroppedItemsAndOthersWhoAreInvisible(): void
    {
        $viewer = $this->createRealPlayer('GmBoardViewer');
        $other = $this->createRealPlayer('GmBoardOther');
        $hidden = $this->createRealPlayer('GmBoardHidden');
        $dropped = $this->createRealPlayer('GmBoardDropped');
        $far = $this->createRealPlayer('GmBoardFar');
        foreach ([[$viewer, 0, 0], [$other, 1, 0], [$hidden, 0, 1], [$dropped, -1, -1], [$far, 5, 5]] as [$who, $x, $y]) {
            $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, $x, $y), $who->id]);
        }
        $this->link->executeStatement("UPDATE players SET slot = 'dropped' WHERE id = ?", [$dropped->id]);
        foreach ([$viewer, $hidden] as $invisible) {
            $this->link->insert('players_options', ['player_id' => $invisible->id, 'name' => 'invisibleMode']);
        }

        $seen = array_map(static fn (Entity $e): int => $e->id, $this->reader()->read($this->sight(), $viewer->id)->entities);
        sort($seen);

        $this->assertSame([$viewer->id, $other->id], $seen, 'an invisible viewer still sees themselves');
    }

    /** One sees where another level is, not what is on it nor who stands there: the page must not receive it either. */
    public function testAnotherLevelTellsNeitherWhoNorWhatIsBeyondItsEdge(): void
    {
        $viewer = $this->createRealPlayer('GmBoardBelow');
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, 0, 0, 1), $viewer->id]);
        // Above, a floor of five by five; below, the surface
        for ($x = -2; $x <= 2; $x++) {
            for ($y = -2; $y <= 2; $y++) {
                $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, $x, $y, 2)]);
            }
        }
        foreach ([[0, 0, 2], [2, 2, 2], [1, 0, 0]] as $i => [$x, $y, $z]) {
            $who = $this->createRealPlayer('GmBoardElsewhere' . 'ABC'[$i]);
            $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, $x, $y, $z), $who->id]);
        }

        $board = $this->reader()->read(Sight::around(self::PLAN, 0, 0, 1, 3), (int) $viewer->id, levelsBelow: true, levelsAbove: true);

        $this->assertCount(1, $board->above);
        $this->assertCount(16, $board->above[0]->placed, 'the edge of the floor');
        $this->assertCount(9, $board->above[0]->mist, 'the rest: only where it is');
        $this->assertSame([[2, 2]], array_map(static fn (Entity $e): array => [$e->x, $e->y], $board->above[0]->entities), 'the one on the edge, not the one in the middle');
        foreach ([...$board->above[0]->entities, ...$board->below[0]->entities] as $entity) {
            $this->assertSame([0, '', ''], [$entity->id, $entity->name, $entity->race]);
        }
        $this->assertCount(1, $board->below[0]->entities);
        $this->assertStringNotContainsString('GmBoardElsewhere', (string) json_encode($board));
    }

    public function testACellTheServerWouldRefuseComesBlocked(): void
    {
        $viewer = $this->createRealPlayer('GmBoardStepper');
        $other = $this->createRealPlayer('GmBoardInTheWay');
        foreach ([[$viewer, 0, 0], [$other, 1, 0]] as [$who, $x, $y]) {
            $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, $x, $y), $who->id]);
            (new \App\Service\Map\EntityCellService($this->link))->syncCells((int) $who->id);
        }
        $this->coordsIdOn(self::PLAN, -1, 0);

        $blocked = $this->reader()->read($this->sight(), $viewer->id)->blocked;

        $this->assertContains([1, 0], $blocked, 'another character stands there');
        $this->assertNotContains([-1, 0], $blocked);
    }

    public function testForegroundPiecesAndFollowersComeOverTheEntities(): void
    {
        $this->link->insert('map_foregrounds', ['name' => 'test_piece-00', 'coords_id' => $this->coordsIdOn(self::PLAN, 1, 0)]);
        $owner = $this->createRealPlayer('GmBoardMerchant');
        $this->link->insert('players_followers', ['player_id' => $owner->id, 'name' => 'test_etal', 'params' => '', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, 1)]);

        $front = array_values(array_filter($this->reader()->read($this->sight(), null)->placed, static fn (Placed $p): bool => $p->layer === Layer::Foreground));

        $this->assertSame(['test_piece-00@1,0', 'test_etal@0,1'], array_map(static fn (Placed $p): string => $p->name . '@' . $p->x . ',' . $p->y, $front));
        $this->link->executeStatement('DELETE FROM players_followers WHERE player_id = ?', [$owner->id]);
    }

    public function testOnAPlanThatHidesCharactersOnlyTheViewerShows(): void
    {
        $this->link->update('plans', ['player_visibility' => 0], ['slug' => self::PLAN]);
        \App\Service\PlanService::forget(self::PLAN);
        $viewer = $this->createRealPlayer('GmBoardAlone');
        $other = $this->createRealPlayer('GmBoardUnseen');
        foreach ([[$viewer, 0, 0], [$other, 1, 0]] as [$who, $x, $y]) {
            $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, $x, $y), $who->id]);
        }

        $seen = array_map(static fn (Entity $e): int => $e->id, $this->reader()->read($this->sight(), $viewer->id)->entities);

        $this->assertSame([$viewer->id], $seen);
    }

    public function testWhatLiesThereShowsAsOneBagAndMarksShowExceptTheWeather(): void
    {
        $here = $this->coordsIdOn(self::PLAN, 1, 0);
        foreach ($this->link->fetchFirstColumn('SELECT id FROM items LIMIT 2') as $itemId) {
            $this->link->insert('map_items', ['item_id' => (int) $itemId, 'coords_id' => $here, 'n' => 1, 'name' => 'test']);
        }
        $bag = $this->createRealPlayer('GmBoardBag');
        $this->link->executeStatement("UPDATE players SET coords_id = ?, slot = 'dropped' WHERE id = ?", [$this->coordsIdOn(self::PLAN, -1, 0), $bag->id]);
        $this->link->insert('map_marks', ['name' => 'trace_pas_n', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, 1), 'endTime' => time() + 60]);
        $this->link->insert('map_marks', ['name' => 'meteo_pluie', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, -1), 'endTime' => time() + 60]);

        $lying = array_map(
            static fn (Placed $p): string => $p->layer->value . ':' . ($p->layer === Layer::Item ? $p->image : $p->name) . '@' . $p->x . ',' . $p->y,
            array_values(array_filter($this->reader()->read($this->sight(), null)->placed, static fn (Placed $p): bool => in_array($p->layer, [Layer::Item, Layer::Mark], true)))
        );
        sort($lying);

        $this->assertSame(['item:img/tiles/loot.png@-1,0', 'item:img/tiles/loot.png@1,0', 'mark:trace_pas_n@0,1'], $lying, 'one bag per cell; the weather mark stays out');
    }

    public function testAMaterialHidesWhatLiesUnderItUntilDug(): void
    {
        $here = $this->coordsIdOn(self::PLAN, 1, 0);
        $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $here]);
        $this->link->insert('map_elements', ['name' => 'test_eau', 'coords_id' => $here, 'rotation' => 0, 'endTime' => 0]);
        $this->link->insert('map_materials', ['name' => 'test_roche', 'coords_id' => $here]);

        $layers = array_map(static fn (Placed $p): string => $p->layer->value, $this->reader()->read($this->sight(), null)->placed);

        $this->assertSame(['material'], $layers);
    }

    public function testTheEditorShowsItsTriggersDialogsAndWeatherAndWhatAMaterialHides(): void
    {
        $here = $this->coordsIdOn(self::PLAN, 1, 0);
        $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $here]);
        $this->link->insert('map_elements', ['name' => 'test_eau', 'coords_id' => $here, 'rotation' => 0, 'endTime' => 0]);
        $this->link->insert('map_materials', ['name' => 'test_roche', 'coords_id' => $here]);
        $this->link->insert('map_triggers', ['name' => 'tp', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, 1), 'params' => '']);
        $this->link->insert('map_dialogs', ['name' => 'test_dialogue', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, 1), 'params' => '']);
        $this->link->insert('map_marks', ['name' => 'meteo_pluie', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, -1), 'endTime' => time() + 60]);

        $layers = fn (bool $editor): array => array_map(
            static fn (Placed $p): string => $p->layer->value . ':' . $p->name,
            $this->reader()->read($this->sight(), null, editor: $editor)->placed
        );

        $this->assertSame(['material:test_roche', 'element:test_eau', 'mark:meteo_pluie', 'trigger:tp', 'dialog:test_dialogue'], $layers(true), 'the water stays in view, to clean it up; the triggers and dialogs above everything');
        $this->assertSame(['material:test_roche'], $layers(false), 'in play none of them');
        $this->assertSame('img/triggers/tp.png', $this->reader()->read($this->sight(), null, editor: true)->placed[3]->image);
    }

    public function testTheCellsDarkenedByHandComeWithTheirOpacityTheRingIncluded(): void
    {
        $this->link->executeStatement('UPDATE coords SET shade = 2 WHERE id = ?', [$this->coordsIdOn(self::PLAN, 1, 0)]);
        $this->link->executeStatement('UPDATE coords SET shade = 1 WHERE id = ?', [$this->coordsIdOn(self::PLAN, 3, 0)]);
        $this->link->executeStatement('UPDATE coords SET shade = 1 WHERE id = ?', [$this->coordsIdOn(self::PLAN, 4, 0)]);
        $shades = new \App\Service\CellShadeService();

        $shade = $this->reader()->read($this->sight(), null)->shade;

        $this->assertNotNull($shade);
        $cells = $shade['cells'];
        sort($cells);
        $this->assertSame([[1, 0, $shades->opacityOnPlan(self::PLAN, 2)], [3, 0, $shades->opacityOnPlan(self::PLAN, 1)]], $cells, 'the ring one cell beyond the sight, not farther');
        $this->assertNull($this->reader()->read(Sight::around(self::PLAN, 20, 20, 0, 2), null)->shade, 'none where no cell is darkened');
    }

    public function testAnElementCarriesHowTheOldBoardShadesItAndTwoOnACellKeepTheirOrder(): void
    {
        $here = $this->coordsIdOn(self::PLAN, 1, 0);
        $this->link->insert('map_elements', ['name' => 'lave', 'coords_id' => $here, 'rotation' => 0, 'endTime' => 0]);
        $this->link->insert('map_elements', ['name' => 'feu', 'coords_id' => $here, 'rotation' => 0, 'endTime' => 0]);

        $placed = $this->reader()->read($this->sight(), null)->placed;
        $elements = new MapElementService();

        $this->assertSame(['lave', 'feu'], array_map(static fn (Placed $p): string => $p->name, $placed), 'same depth: the first laid stays under');
        foreach ($placed as $p) {
            $this->assertSame($elements->glows($p->name), $p->glows);
            $this->assertSame($elements->isFluid($p->name), $p->fluid);
            $phase = \App\Board\FluidShape::cellPhase(\App\Board\FluidShape::textureFlowAxis($p->image), 0, 1, 0) * View::TILE_PX;
            $this->assertSame($p->fluid ? [0.0, (float) $phase] : [0.0, 0.0], $p->shift, 'half the cells shifted along the flow, as the old board');
        }
    }

    public function testAnElementSaysHowFarOneSinksIntoItOnlyWhenNotAllTheWay(): void
    {
        $here = $this->coordsIdOn(self::PLAN, 1, 0);
        $elements = new MapElementService();
        foreach (['test_boue' => 40, 'test_sang' => 0, 'test_lac' => 100] as $name => $sinks) {
            $elements->setSinks($name, $sinks);
            $this->link->insert('map_elements', ['name' => $name, 'coords_id' => $here, 'rotation' => 0, 'endTime' => 0]);
        }

        $groups = array_column(Placed::grouped($this->reader()->read($this->sight(), null)->placed), null, 'name');

        $this->assertSame(40, $groups['test_boue']['sinks']);
        $this->assertSame(0, $groups['test_sang']['sinks']);
        $this->assertArrayNotHasKey('sinks', $groups['test_lac'], 'all the way is what the client does untold');
    }

    public function testAFluidBendIsTwoHalvesTheSecondFadedAcrossTheMitre(): void
    {
        // An L of lava: (0,1) above the bend (0,0), (1,0) beside it, nothing in the corner
        foreach ([[0, 1], [0, 0], [1, 0]] as [$x, $y]) {
            $this->link->insert('map_elements', ['name' => 'lave', 'coords_id' => $this->coordsIdOn(self::PLAN, $x, $y), 'rotation' => 0, 'endTime' => 0]);
        }

        $bend = array_values(array_filter($this->reader()->read($this->sight(), null)->placed, static fn (Placed $p): bool => $p->x === 0 && $p->y === 0));

        $this->assertSame(['', 'elem-half-ESW'], array_map(static fn (Placed $p): string => $p->clip, $bend), 'the vertical half whole, the horizontal one over it through its ramp');
        $this->assertSame([0, 90], array_map(static fn (Placed $p): int => $p->rotation, $bend), 'each half turned to the run it joins');
    }

    public function testTheGroundOneCellPastTheSightComesTooButNotWhoOrWhatLiesThere(): void
    {
        $at = fn (int $x): int => $this->coordsIdOn(self::PLAN, $x, 0);
        foreach ([3, 4] as $x) {
            $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $at($x)]);
            $this->link->insert('map_elements', ['name' => 'lave', 'coords_id' => $at($x), 'rotation' => 0, 'endTime' => 0]);
        }
        $this->link->insert('map_foregrounds', ['name' => 'test_piece-00', 'coords_id' => $at(3)]);
        $this->link->insert('map_marks', ['name' => 'trace_pas', 'coords_id' => $at(3), 'endTime' => 0]);
        $ids = [];
        foreach (['building' => 'GmRingHouse', 'npc' => 'GmRingGuard', 'plant' => 'GmRingFlower'] as $type => $name) {
            $ids[$name] = (int) $this->createRealPlayer($name)->id;
            $this->link->update('players', ['player_type' => $type, 'coords_id' => $at(3)], ['id' => $ids[$name]]);
        }
        $this->link->insert('players_followers', ['player_id' => $ids['GmRingGuard'], 'name' => 'test_etal', 'coords_id' => $at(3)]);

        $board = $this->reader()->read($this->sight(), null);

        $this->assertSame(
            ['ground:test_herbe@3', 'element:lave@3', 'foreground:test_piece-00@3'],
            array_map(static fn (Placed $p): string => $p->layer->value . ':' . $p->name . '@' . $p->x, $board->placed),
            'the public layers, one cell past the sight and no further'
        );
        $this->assertSame([$ids['GmRingHouse']], array_map(static fn (Entity $e): int => $e->id, $board->entities), 'no character, nor what can be picked');
        $this->assertNull($board->entities[0]->raceColor, 'its race shows once in sight');
        $this->assertSame([], $board->blocked);
    }

    public function testWhenLevelsBelowShowTheFloorJustOutsideTheViewComesToo(): void
    {
        foreach ([[3, 0], [4, 0], [0, -3]] as [$x, $y]) {
            $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, $x, $y, 1)]);
        }
        $this->link->insert('map_materials', ['name' => 'test_roche', 'coords_id' => $this->coordsIdOn(self::PLAN, -3, 2, 1)]);
        $sight = Sight::around(self::PLAN, 0, 0, 1, 2);

        $around = array_map(static fn (Placed $p): array => [$p->x, $p->y], $this->reader()->read($sight, null, levelsBelow: true)->placed);
        sort($around);

        $this->assertSame([[-3, 2], [0, -3], [3, 0]], $around, 'one ring of cells, tiles and materials; (4,0) is further out');
    }

    public function testTheWeatherMarkUnderTheViewerWinsAndNoneUnderground(): void
    {
        $this->link->executeStatement("INSERT IGNORE INTO weathers (code, label, image, direction, seconds) VALUES ('test_brume', 'Brume', 'img/tiles/test_brume.webp', 'down', 4)");
        WeatherService::clearCache();
        $this->link->insert('map_marks', ['name' => 'meteo_test_brume', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, 0), 'endTime' => time() + 60]);
        $this->link->insert('map_marks', ['name' => 'meteo_test_brume', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, 0, -1), 'endTime' => time() + 60]);

        try {
            $this->assertSame(
                ['label' => 'Brume', 'image' => 'img/tiles/test_brume.webp', 'direction' => 'down', 'seconds' => 4.0],
                $this->reader()->read($this->sight(), null)->weather
            );
            $this->assertNull($this->reader()->read(Sight::around(self::PLAN, 0, 0, -1, 2), null)->weather);
            $this->assertNull($this->reader()->read(Sight::around(self::PLAN, 1, 0, 0, 2), null)->weather, 'a mark beside the viewer counts for nothing');
        } finally {
            $this->link->executeStatement("DELETE FROM weathers WHERE code = 'test_brume'");
            WeatherService::clearCache();
        }
    }

    public function testEntitiesCarryTheirRaceColourExceptPlants(): void
    {
        $character = $this->createRealPlayer('GmBoardRace');
        $plant = $this->createRealPlayer('GmBoardRacePlant');
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, 0, 0), $character->id]);
        $this->link->executeStatement("UPDATE players SET coords_id = ?, player_type = 'plant' WHERE id = ?", [$this->coordsIdOn(self::PLAN, 1, 0), $plant->id]);

        $byId = array_column(array_map(static fn (Entity $e): array => ['id' => $e->id, 'color' => $e->raceColor, 'structure' => $e->structure], $this->reader()->read($this->sight(), null)->entities), null, 'id');

        $this->assertSame(\App\Service\RaceService::getRaceColor('nain'), $byId[(int) $character->id]['color'], 'the race hint of the current board');
        $this->assertFalse($byId[(int) $character->id]['structure']);
        $this->assertNull($byId[(int) $plant->id]['color'], 'no border on a plant');
    }

    public function testTheProjectionGetsTheLevelsAboveButNotUnderground(): void
    {
        foreach ([[2, 0, 1], [3, 0, 1], [3, 0, 2], [0, 0, 3]] as $cell) {
            $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, ...$cell)]);
        }

        $above = $this->reader()->read($this->sight(), null, levelsAbove: true)->above;

        $this->assertSame([1], array_map(static fn ($level): int => $level->sight->z, $above), 'z 1 has ground in sight; z 2 beyond it; z 3 is too high');
        $this->assertSame([[2, 0]], array_map(static fn (Placed $p): array => [$p->x, $p->y], $above[0]->placed), 'nothing past the sight');
        $this->assertSame([], $this->reader()->read(Sight::around(self::PLAN, 0, 0, -1, 2), null, levelsAbove: true)->above, 'what is above stays unknown underground');
        $this->assertSame([], $this->reader()->read($this->sight(), null)->above, 'only on request');
    }

    public function testAPlantKeepsItsLayerPictureEvenMissing(): void
    {
        $this->assertSame('img/plants/test_nowhere.png', EntityReader::entityImage('plant', 'test_nowhere', 'Nulle part', ''), 'as the old board: a broken picture, not a structure frame');
    }

    public function testTheSightBoxIsTheOldBoardBoxFootprintIncluded(): void
    {
        for ($x = -5; $x <= 5; $x++) {
            for ($y = -5; $y <= 5; $y++) {
                $this->coordsIdOn(self::PLAN, $x, $y);
            }
        }
        // A viewer two cells wide and three tall, as Classes\View grows its box
        $old = [];
        $oldIds = [];
        View::get_coords_id_arround($old, $oldIds, $this->tile(0, 0, self::PLAN), 2, 1, 2);
        $oldCells = array_map(static fn (object $c): string => $c->x . ',' . $c->y, array_values($old));
        sort($oldCells);

        $sight = Sight::around(self::PLAN, 0, 0, 0, 2, 2, 3);
        $cells = [];
        for ($x = $sight->minX; $x <= $sight->maxX; $x++) {
            for ($y = $sight->minY; $y <= $sight->maxY; $y++) {
                $cells[] = $x . ',' . $y;
            }
        }
        sort($cells);

        $this->assertSame($oldCells, $cells);
    }

    public function testPlacedThingsTravelGroupedByWhatTheyShow(): void
    {
        $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, 0), 'rotation' => 90]);
        $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, 1, 0)]);
        $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, 2, 0)]);

        $json = $this->reader()->read($this->sight(), null)->jsonSerialize();

        $this->assertCount(1, $json['placed'], 'one group per image');
        $this->assertSame([[0, 0, 90, 0.0, 0.0], [1, 0], [2, 0]], $json['placed'][0]['cells'], 'a turned cell says so, the others are bare coordinates');
    }

    public function testAMovingGroupCarriesItsMotionAndStillOnesNone(): void
    {
        $motion = ['animated' => 'img/elements/feu.gif'];
        $groups = Placed::grouped([
            new Placed(Layer::Element, 0, 0, 'feu', 'img/elements/feu.png', motion: $motion),
            new Placed(Layer::Element, 1, 0, 'feu', 'img/elements/feu.png', motion: $motion),
            new Placed(Layer::Ground, 0, 0, 'herbe', 'img/tiles/herbe.png'),
        ]);

        $this->assertSame($motion, $groups[0]['motion'] ?? null);
        $this->assertSame([[0, 0], [1, 0]], $groups[0]['cells']);
        $this->assertArrayNotHasKey('motion', $groups[1], 'still: nothing to send');
    }
}
