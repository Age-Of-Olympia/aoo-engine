<?php

namespace Tests\Player;

use App\Exception\RefusalException;
use App\Service\InventoryService;
use App\Service\ItemInstanceService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

#[Group('items')]
class DropItemTest extends LegacyPlayerFixtureTestCase
{
    /** What was dropped stays on the shared test board otherwise. */
    protected function tearDown(): void
    {
        if ($this->link !== null) {
            $wood = (int) $this->link->fetchOne("SELECT id FROM items WHERE name = 'bois'");
            $this->link->executeStatement('DELETE FROM map_items WHERE item_id = ?', [$wood]);
        }
        parent::tearDown();
    }

    public function testAnotherPlayersExemplarStaysInTheirBag(): void
    {
        $thief = $this->createRealPlayer('GmVoleur');
        $thief->get_data();
        $owner = $this->createRealPlayer('GmProprio');
        $wood = $this->itemOrSkip('bois');
        $wood->get_data();
        $wood->add_item($owner, 1);
        $instanceId = (new ItemInstanceService())->promote((int) $owner->id, (int) $wood->id);
        $this->trackEntityId((int) $this->link->fetchOne('SELECT entity_id FROM item_instances WHERE id = ?', [$instanceId]));

        try {
            InventoryService::dropItem($thief, $wood, 1, $instanceId);
            $this->fail('someone else\'s exemplar must not be dropped');
        } catch (RefusalException) {
            $this->assertSame((int) $owner->id, $this->holderOfInstance($instanceId));
        }

        $owner->get_data();
        InventoryService::dropItem($owner, $wood, 1, $instanceId);
        $this->assertNotSame((int) $owner->id, $this->holderOfInstance($instanceId), 'the owner can');
    }

    public function testAStackGivesWhatItHoldsAndNoMore(): void
    {
        $player = $this->createRealPlayer('GmJeteur');
        $player->get_data();
        $wood = $this->itemOrSkip('bois');
        $wood->get_data();
        $wood->add_item($player, 5 - $wood->get_n($player));

        InventoryService::dropItem($player, $wood, 2);
        $this->assertSame(3, $wood->get_n($player));

        foreach ([0, -1, 4] as $n) {
            try {
                InventoryService::dropItem($player, $wood, $n);
                $this->fail("$n must be refused");
            } catch (RefusalException) {
                $this->assertSame(3, $wood->get_n($player));
            }
        }
    }
}
