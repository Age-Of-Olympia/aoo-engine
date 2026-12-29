<?php

namespace Tests\Board;

use App\ReadModel\EntityFacts;
use App\Board\CellObserver;
use App\Service\Map\EntityCellService;
use Classes\Player;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** A look at a cell, with the rules of observe.php: sight, order of who is there, invisibility. */
#[Group('database')]
class CellObserverTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_board_observe';

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgePlan($this->link, self::PLAN);
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN]);
    }

    protected function tearDown(): void
    {
        // Kept: the parent lets go of its own
        $link = $this->link;
        $this->link->executeStatement("DELETE FROM players_options WHERE name = 'invisibleMode' AND player_id IN (SELECT p.id FROM players p JOIN coords c ON c.id = p.coords_id WHERE c.plan = ?)", [self::PLAN]);
        // The characters first: purgePlan removes entities, not real players
        parent::tearDown();
        $this->purgePlan($link, self::PLAN);
    }

    private function placed(string $name, int $x, int $y): Player
    {
        $id = (int) $this->createRealPlayer($name)->id;
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, $x, $y), $id]);
        (new EntityCellService($this->link))->syncCells($id);

        return $this->loadedCharacter($id);
    }

    private function look(Player $viewer, int $x, int $y): ?\App\Board\CellObservation
    {
        return (new CellObserver($this->link))->observe($this->loadedCharacter((int) $viewer->id), $x, $y);
    }

    public function testACellOutOfSightTellsNothing(): void
    {
        $viewer = $this->placed('GmLookViewer', 0, 0);

        $this->assertNull($this->look($viewer, 500, 0));
        $this->assertNotNull($this->look($viewer, 1, 0));
    }

    public function testTheCellTellsItsElementsAndWhoIsThereTopmostFirst(): void
    {
        $viewer = $this->placed('GmLookViewer', 0, 0);
        $other = $this->placed('GmLookOther', 1, 0);
        $plant = $this->placed('GmLookPlant', 1, 0);
        $this->link->executeStatement("UPDATE players SET player_type = 'plant' WHERE id = ?", [$plant->id]);
        $this->link->insert('map_elements', ['name' => 'test_eau', 'coords_id' => $this->coordsIdOn(self::PLAN, 1, 0), 'rotation' => 90, 'endTime' => 0]);

        $cell = $this->look($viewer, 1, 0);

        $this->assertSame([(int) $other->id, (int) $plant->id], array_column($cell->entities, 'id'), 'a character over the plant it stands on');
        $this->assertSame(['test_eau'], array_column($cell->elements, 'name'));
        $this->assertSame(90, $cell->elements[0]['rotation']);
        $this->assertFalse($cell->forbidden);
        $this->assertFalse($cell->pickable, 'picked from its own cell only');
        $this->assertTrue($this->look($other, 1, 0)?->pickable);
    }

    public function testTheCardIsTheTopmostEntityOrTheOneAskedFor(): void
    {
        $viewer = $this->placed('GmLookViewer', 0, 0);
        $other = $this->placed('GmLookOther', 1, 0);
        $plant = $this->placed('GmLookPlant', 1, 0);
        $this->link->executeStatement("UPDATE players SET player_type = 'plant' WHERE id = ?", [$plant->id]);

        $card = $this->look($viewer, 1, 0)->card;
        $this->assertSame((int) $other->id, $card['id']);
        $this->assertSame(['x' => 1, 'y' => 0, 'z' => 0], $card['at'], 'the cell an action names');
        $this->assertSame((int) $plant->id, (new CellObserver($this->link))->observe($this->loadedCharacter((int) $viewer->id), 1, 0, (int) $plant->id)->card['id']);
        $this->assertNull($this->look($viewer, -1, 0)->card, 'nobody there');
    }

    public function testTheCardIsDataTheClientDraws(): void
    {
        $viewer = $this->placed('GmLookViewer', 0, 0);
        $other = $this->placed('GmLookOther', 1, 0);
        $this->link->executeStatement("UPDATE players SET text = 'Bonjour <b>toi</b>' WHERE id = ?", [$other->id]);

        $cell = $this->look($viewer, 1, 0);
        $card = $cell->card;
        $profile = \App\ReadModel\EntityProfile::of($this->loadedCharacter((int) $viewer->id), (int) $other->id);

        $this->assertSame(EntityFacts::effectIcons($profile), $card['effects']);
        $this->assertSame(['rich' => ['Bonjour ', ['tag' => 'b', 'children' => ['toi']]]], $card['text'], 'what it says as a tree, no HTML');
        $this->assertNull($card['status'], 'a character has no door nor build state');
        $this->assertSame((new \App\Service\RaceService())->getRaceWoundColor('nain'), $card['woundColor']);
        $this->assertNotNull($card['missive'], 'a letter to another character, before the actions');
        $this->assertNotContains('Missive', array_column($card['links'], 'label'));
        foreach ($card['actions'] as $action) {
            $this->assertArrayHasKey('glyph', $action['icon'], $action['name'] . ': the icon as data');
        }
        $this->assertSame((string) $other->getDisplayId(), $cell->entities[0]['matricule']);
        $this->assertStringNotContainsString('<', (string) json_encode(array_diff_key($card, ['links' => 0, 'missive' => 0])), 'no markup in the card');
    }

    public function testOnOnesOwnCellWhatLiesThereAndThePassageCanBeTaken(): void
    {
        $viewer = $this->placed('GmLookViewer', 0, 0);
        $itemId = (int) $this->link->fetchOne('SELECT id FROM items LIMIT 1');
        foreach ([[0, 0], [1, 0]] as [$x, $y]) {
            $this->link->insert('map_items', ['item_id' => $itemId, 'coords_id' => $this->coordsIdOn(self::PLAN, $x, $y), 'n' => 2, 'name' => 'test']);
        }
        $this->link->insert('map_triggers', ['name' => 'tp', 'params' => 'x,y,1,plan', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, 0)]);

        $own = $this->look($viewer, 0, 0);
        $this->assertTrue($own->loot['onOwnCell']);
        $this->assertSame([['itemId' => $itemId, 'n' => 2]], array_map(static fn (array $s): array => ['itemId' => $s['itemId'], 'n' => $s['n']], $own->loot['stacks']));
        $this->assertSame('Monter', $own->passage, 'the passage leads a level up');

        $next = $this->look($viewer, 1, 0);
        $this->assertFalse($next->loot['onOwnCell'], 'picking up needs being there');
        $this->assertNull($next->passage);
    }

    public function testAnInvisibleCharacterShowsToThemselvesOnly(): void
    {
        $viewer = $this->placed('GmLookViewer', 0, 0);
        $hidden = $this->placed('GmLookHidden', 1, 0);
        $this->link->insert('players_options', ['player_id' => $hidden->id, 'name' => 'invisibleMode']);

        $this->assertSame([], $this->look($viewer, 1, 0)->entities);
        $this->assertSame([(int) $hidden->id], array_column($this->look($hidden, 1, 0)->entities, 'id'));
    }
}
