<?php

namespace Tests\Player;

use App\Service\ItemInstanceService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** A thrown weapon is worn as a whole stack, and each throw takes one unit from it. */
#[Group('items-baseline')]
class ThrownStackEquipTest extends LegacyPlayerFixtureTestCase
{
    public function testTheWholeStackIsWornAndEachThrowTakesOne(): void
    {
        $spear = $this->sowCatalogItem('zz_javelot_' . bin2hex(random_bytes(3)), [
            'type' => 'equipement', 'stats_in_db' => 1, 'emplacement' => 'main1', 'subtype' => 'jet', 'durability_max' => 100,
        ]);
        $player = $this->createRealPlayer('GmLanceur');
        $spear->add_item($player, 2);
        $player->get_caracs();
        $player->equip($spear);

        $this->assertSame(['main1' => 2], $this->stack((int) $player->id, (int) $spear->id));
        $this->assertSame(0, (int) $this->link->fetchOne('SELECT COUNT(*) FROM item_instances WHERE item_id = ?', [(int) $spear->id]), 'no exemplar is made');

        $items = new ItemInstanceService();
        $this->assertTrue($items->consumeLegacyEquippedUnit((int) $player->id, (int) $spear->id, 'main1'));
        $this->assertSame(['main1' => 1], $this->stack((int) $player->id, (int) $spear->id));
        $this->assertTrue($items->consumeLegacyEquippedUnit((int) $player->id, (int) $spear->id, 'main1'));
        $this->assertSame([], $this->stack((int) $player->id, (int) $spear->id), 'the last one leaves the hand empty');
        $this->assertFalse($items->consumeLegacyEquippedUnit((int) $player->id, (int) $spear->id, 'main1'));
    }

    /** @return array<string, int> equipment slot => units */
    private function stack(int $playerId, int $itemId): array
    {
        return array_map('intval', $this->link->fetchAllKeyValue(
            'SELECT equiped, n FROM players_items WHERE player_id = ? AND item_id = ?',
            [$playerId, $itemId]
        ));
    }
}
