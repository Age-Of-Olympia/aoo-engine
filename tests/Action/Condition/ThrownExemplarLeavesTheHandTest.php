<?php

namespace Tests\Action\Condition;

use App\Action\Condition\RequiresAmmoCondition;
use App\Entity\Action;
use App\Entity\ActionCondition;
use App\Service\ItemInstanceService;
use Classes\Item;
use Classes\Player;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/**
 * A weapon held as an exemplar and thrown far lands by the target: the very
 * one that left the hand, never a copy of it.
 */
#[Group('action-condition')]
class ThrownExemplarLeavesTheHandTest extends LegacyPlayerFixtureTestCase
{
    private const FAR = 5;

    private Item $spear;

    protected function tearDown(): void
    {
        if (isset($this->spear)) {
            $this->link?->executeStatement('DELETE FROM map_items WHERE item_id = ?', [(int) $this->spear->id]);
        }
        parent::tearDown();
    }

    public function testAWornSpearFallsItselfAndIsNotCopied(): void
    {
        [$thrower, $instanceId] = $this->throwerHolding(1);
        $this->setRemainingLife($instanceId, 90);

        $this->throwFar($thrower);

        $this->assertSame(1, $this->unitsInTheWorld(), 'one spear before, one spear after');
        $this->assertSame(0, $this->holderOfInstance($instanceId), 'it left the hand');
        $this->assertSame('dropped', $this->slotOfInstance($instanceId));
        $this->assertSame(90, $this->remainingLifeOf($instanceId), 'it keeps its wear');
    }

    public function testAnIntactSpearFallsAsAPlainUnit(): void
    {
        [$thrower] = $this->throwerHolding(1);

        $this->throwFar($thrower);

        $this->assertSame(1, $this->unitsInTheWorld());
        $this->assertSame(1, $this->unitsOnTheGround());
    }

    /** The bag is not what was thrown. */
    public function testTheSpearsLeftInTheBagStayThere(): void
    {
        [$thrower, $instanceId] = $this->throwerHolding(3);
        $this->setRemainingLife($instanceId, 90);

        $this->throwFar($thrower);

        $this->assertSame(2, $this->spear->get_n($thrower), 'two in the bag, none in the hand');
        $this->assertSame(3, $this->unitsInTheWorld());
    }

    public function testASpearFromAStackHeldInHandFallsAlone(): void
    {
        [$thrower, $instanceId] = $this->throwerHolding(3);
        $items = new ItemInstanceService();
        $items->unequipInstance($instanceId);
        $items->equipStack((int) $thrower->id, (int) $this->spear->id, 'main1');

        $this->throwFar($thrower);

        $this->assertSame(2, $this->spear->get_n($thrower, equiped: true), 'the rest of the stack stays in hand');
        $this->assertSame(1, $this->unitsOnTheGround());
    }

    /** @return array{0: Player, 1: int} the thrower, and the exemplar in their hand */
    private function throwerHolding(int $owned): array
    {
        $this->spear = $this->sowCatalogItem('zz_lance_' . bin2hex(random_bytes(3)), [
            'type' => 'equipement', 'stats_in_db' => 1, 'emplacement' => 'main1', 'subtype' => 'jet', 'durability_max' => 100,
        ]);

        $thrower = $this->characterAt('GmLanceur', 0, 0);
        $this->spear->add_item($thrower, $owned);
        $instanceId = (new ItemInstanceService())->equipCatalogItem((int) $thrower->id, (int) $this->spear->id, 'main1');
        $this->trackEntityId((int) $this->link->fetchOne('SELECT entity_id FROM item_instances WHERE id = ?', [$instanceId]));

        return [$thrower, $instanceId];
    }

    private function throwFar(Player $thrower): void
    {
        $target = $this->characterAt('GmCible', self::FAR, 0);

        $cost = (new ActionCondition())->setConditionType('RequiresAmmo')->setParameters([]);
        $cost->setAction(new class ('melee') extends Action {
        });

        (new RequiresAmmoCondition())->applyCosts($this->loadedCharacter((int) $thrower->id), $target, $cost);
    }

    private function unitsOnTheGround(): int
    {
        return (int) $this->link->fetchOne('SELECT COALESCE(SUM(n), 0) FROM map_items WHERE item_id = ?', [(int) $this->spear->id]);
    }

    private function unitsInTheWorld(): int
    {
        $id = (int) $this->spear->id;

        return $this->unitsOnTheGround()
            + (int) $this->link->fetchOne('SELECT COALESCE(SUM(n), 0) FROM players_items WHERE item_id = ?', [$id])
            + (int) $this->link->fetchOne('SELECT COUNT(*) FROM item_instances WHERE item_id = ? AND destroyed = 0', [$id]);
    }
}
