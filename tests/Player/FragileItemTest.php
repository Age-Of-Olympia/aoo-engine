<?php

namespace Tests\Player;

use App\Factory\PlayerFactory;
use App\Service\ActionExecutorService;
use App\Service\ItemInstanceService;
use App\Service\RepairService;
use App\Service\WearService;
use App\View\ActionResultsView;
use Classes\Item;
use Classes\Player;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** A fragile item is lost for good: when thrown, and when its wear reaches zero. It is never repaired. */
#[Group('items-baseline')]
class FragileItemTest extends LegacyPlayerFixtureTestCase
{
    /** @var list<int> */
    private array $itemIds = [];

    /** The parent only removes held exemplars: destroyed or dropped ones go first. */
    protected function tearDown(): void
    {
        foreach ($this->itemIds as $itemId) {
            $this->link->executeStatement('DELETE FROM map_items WHERE item_id = ?', [$itemId]);
            $entities = $this->link->fetchFirstColumn('SELECT entity_id FROM item_instances WHERE item_id = ?', [$itemId]);
            $this->link->executeStatement('DELETE FROM item_instances WHERE item_id = ?', [$itemId]);
            foreach ($entities as $entity) {
                $this->trackEntityId((int) $entity);
            }
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $fields */
    private function weapon(array $fields): Item
    {
        $item = $this->sowCatalogItem('zz_fragile_' . bin2hex(random_bytes(3)), $fields + [
            'type' => 'equipement', 'stats_in_db' => 1, 'emplacement' => 'main1', 'durability_max' => 100,
        ]);
        $item->get_data();
        $this->itemIds[] = (int) $item->id;

        return $item;
    }

    /** @return array{0: Player, 1: Player, 2: Item} */
    private function thrower(int $fragile, int $distance, bool $asExemplar): array
    {
        $actor = $this->createRealPlayer('GmLanceur');
        $target = $this->createRealPlayer('GmCible');
        [$x, $y] = $this->farTile();
        $this->movePlayerTo($actor->id, $x, $y);
        $this->movePlayerTo($target->id, $x + $distance, $y);

        $spear = $this->weapon(['subtype' => 'jet', 'fragile' => $fragile]);
        $spear->add_item($actor, $asExemplar ? 1 : 2);
        $actor->get_caracs();
        if ($asExemplar) {
            $id = (new ItemInstanceService())->promote((int) $actor->id, (int) $spear->id);
            $actor->equip($spear, true, $id);
        } else {
            $actor->equip($spear);
        }

        return [$this->fresh($actor), $this->fresh($target), $spear];
    }

    private function fresh(Player $player): Player
    {
        $loaded = PlayerFactory::legacy($player->id);
        $loaded->getCoords();
        $loaded->get_caracs();

        return $loaded;
    }

    private function throwAt(Player $actor, Player $target): string
    {
        $results = (new ActionExecutorService($this->actionOrSkip('distance'), $actor, $target))->executeAction();
        $this->assertFalse($results->isBlocked(), (new ActionResultsView($results))->getActionResults());

        return html_entity_decode(strip_tags((new ActionResultsView($results))->getActionResults()), ENT_QUOTES);
    }

    private function held(int $playerId, int $itemId): int
    {
        return (new ItemInstanceService())->countOwned($playerId, $itemId);
    }

    private function onGround(int $itemId): int
    {
        $exemplars = (int) $this->link->fetchOne(
            'SELECT COUNT(*) FROM item_instances i JOIN players e ON e.id = i.entity_id
              WHERE i.item_id = ? AND i.destroyed = 0 AND e.holder_id IS NULL AND e.coords_id IS NOT NULL',
            [$itemId]
        );

        return $exemplars + (int) $this->link->fetchOne('SELECT COALESCE(SUM(n), 0) FROM map_items WHERE item_id = ?', [$itemId]);
    }

    /** @return array<string, array{int, int, bool, int, int}> fragile, distance, exemplar, held after, on the ground after */
    public static function throws(): array
    {
        return [
            'fragile stack, far' => [1, 3, false, 1, 0],
            'fragile stack, two cells' => [1, 2, false, 1, 0],
            'fragile exemplar, far' => [1, 3, true, 0, 0],
            'fragile exemplar, two cells' => [1, 2, true, 0, 0],
            'ordinary stack, far' => [0, 3, false, 1, 1],
            'ordinary stack, two cells' => [0, 2, false, 2, 0],
            'ordinary exemplar, far' => [0, 3, true, 0, 1],
        ];
    }

    #[DataProvider('throws')]
    public function testThrow(int $fragile, int $distance, bool $asExemplar, int $heldAfter, int $groundAfter): void
    {
        [$actor, $target, $spear] = $this->thrower($fragile, $distance, $asExemplar);

        $this->throwAt($actor, $target);
        $held = $this->held((int) $actor->id, (int) $spear->id);
        $ground = $this->onGround((int) $spear->id);

        $this->assertSame([$heldAfter, $groundAfter], [$held, $ground], 'held, on the ground');
    }

    /** @return array<string, array{bool}> */
    public static function outcomes(): array
    {
        return ['hit' => [true], 'miss' => [false]];
    }

    #[DataProvider('outcomes')]
    public function testAFragileWeaponIsLostOnAHitAndOnAMiss(bool $hits): void
    {
        [$actor, $target, $spear] = $this->thrower(1, 3, false);
        [$favouredId, $traits] = $hits ? [$actor->id, ['ct']] : [$target->id, ['cc', 'agi']];
        foreach ($traits as $trait) {
            for ($rank = 0; $rank < 40; $rank++) {
                $this->link->executeStatement('INSERT INTO players_upgrades (player_id, name, cost) VALUES (?, ?, 0)', [$favouredId, $trait]);
            }
        }

        $text = $this->throwAt($this->fresh($actor), $this->fresh($target));

        $this->assertStringContainsString($hits ? 'Réussite !' : 'Echec !', $text);
        $this->assertSame([1, 0], [$this->held((int) $actor->id, (int) $spear->id), $this->onGround((int) $spear->id)], 'held, on the ground');
    }

    public function testAFragileWeaponOnItsLastPointIsReportedLost(): void
    {
        [$actor, $target, $spear] = $this->thrower(1, 3, true);
        $this->setRemainingLife($this->instanceHeldBy((int) $actor->id, (int) $spear->id, true), 1);

        $text = $this->throwAt($this->fresh($actor), $target);

        $this->assertSame(0, $this->held((int) $actor->id, (int) $spear->id));
        $this->assertStringNotContainsString('reste équipé', $text);
    }

    public function testWearDestroysAFragileItemAndRepairRefusesIt(): void
    {
        $player = $this->createRealPlayer('GmFragile');
        $sword = $this->weapon(['fragile' => 1]);
        $sword->add_item($player, 1);
        $player->get_caracs();
        $player->equip($sword);
        $id = $this->instanceHeldBy((int) $player->id, (int) $sword->id, true);

        $this->setRemainingLife($id, 2);
        (new WearService())->wearWeaponOnAttack((int) $player->id);
        $this->assertSame(1, $this->held((int) $player->id, (int) $sword->id), 'worn, still held');

        (new ItemInstanceService())->unequipInstance($id);
        $this->assertSame([], (new RepairService())->listRepairable((int) $player->id), 'never offered for repair');

        $this->link->executeStatement("UPDATE players e JOIN item_instances i ON i.entity_id = e.id SET e.slot = 'main1' WHERE i.id = ?", [$id]);
        $recap = (new WearService())->wearWeaponOnAttack((int) $player->id);
        $this->assertStringContainsString('détruit', print_r($recap, true));
        $this->assertSame(0, $this->held((int) $player->id, (int) $sword->id), 'gone at zero');
    }
}
