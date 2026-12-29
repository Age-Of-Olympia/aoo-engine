<?php

namespace Tests\Action;

use App\Factory\PlayerFactory;
use App\Service\ActionExecutorService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/**
 * L'action GÉNÉRIQUE 'equiper' de bout en bout (volet 2) : bascule
 * équiper/déséquiper via ItemPick — équiper coûte 1 Ae, déséquiper est
 * gratuit, et le type 'equip' (sans ligne action_type_xp) ne rapporte
 * AUCUNE XP : pas de fermier de garde-robe.
 */
#[Group('items-baseline')]
class EquiperBaselineTest extends LegacyPlayerFixtureTestCase
{

    public function testEquipCostsOneAeUnequipIsFreeAndNoXpEitherWay(): void
    {
        $bearer = $this->createRealPlayer('GmBearer');
        $bearer->getCoords();
        $bearer->get_caracs();
        $maxAe = (int) $bearer->caracs->ae;
        $xpBefore = (int) $this->link->fetchOne('SELECT COALESCE((SELECT xp FROM progression WHERE player_id = ?), 0)', [$bearer->id]);

        $gladius = $this->itemOrSkip('gladius');
        $gladius->add_item($bearer, 1);

        // Équiper : 1 Ae
        $results = (new ActionExecutorService($this->actionOrSkip('equiper'), $bearer, $bearer, input: ['itemId' => (string) $gladius->id]))->executeAction();
        $this->assertTrue($results->isSuccess(), 'owning the gladius, equipping must succeed');

        $fresh = PlayerFactory::legacy($bearer->id);
        // Un gladius à durabilité s'équipe comme INSTANCE (promotion
        // paresseuse) : l'état porté vit alors sur l'entité de l'exemplaire.
        $worn = fn (): bool => (bool) ($this->link->fetchOne(
            "SELECT 1 FROM players_items WHERE player_id = ? AND item_id = ? AND equiped != ''",
            [$bearer->id, $gladius->id]
        ) !== false || $this->link->fetchOne(
            "SELECT 1 FROM players e JOIN item_instances i ON i.entity_id = e.id
             WHERE e.holder_id = ? AND i.item_id = ? AND e.slot != ''",
            [$bearer->id, $gladius->id]
        ) !== false);
        $this->assertTrue($worn(), 'the gladius must be worn');
        $this->assertSame($maxAe - 1, $fresh->getRemaining('ae'), 'equipping costs exactly 1 Ae');

        // Déséquiper : gratuit
        $bearer2 = PlayerFactory::legacy($bearer->id);
        $bearer2->get_data();
        $bearer2->getCoords();
        $bearer2->get_caracs();
        $results = (new ActionExecutorService($this->actionOrSkip('equiper'), $bearer2, $bearer2, input: ['itemId' => (string) $gladius->id]))->executeAction();
        $this->assertTrue($results->isSuccess(), 'unequipping must succeed');

        $fresh = PlayerFactory::legacy($bearer->id);
        $this->assertFalse($worn(), 'the gladius must be back in the bag');
        $this->assertSame($maxAe - 1, $fresh->getRemaining('ae'), 'unequipping is free');

        $this->assertSame(
            $xpBefore,
            (int) $this->link->fetchOne('SELECT COALESCE((SELECT xp FROM progression WHERE player_id = ?), 0)', [$bearer->id]),
            "type 'equip' has no XP rule: the wardrobe grants no XP"
        );
    }

    public function testWithoutAnActionLeftTheWornItemStays(): void
    {
        $bearer = $this->createRealPlayer('GmSpent');
        [$sword, $bow] = [$this->itemOrSkip('gladius'), $this->itemOrSkip('arc')];
        foreach ([$sword, $bow] as $item) {
            $item->add_item($bearer, 1);
        }
        foreach ([$sword, $bow] as $item) {
            $player = PlayerFactory::legacy($bearer->id);
            $player->get_data();
            $player->getCoords();
            $player->get_caracs();
            if ($item === $bow) {
                $player->putBonus(['ae' => -$player->getRemaining('ae')]);
            }
            (new ActionExecutorService($this->actionOrSkip('equiper'), $player, $player, input: ['itemId' => (string) $item->id]))->executeAction();
        }

        $this->assertSame([(int) $sword->id], array_map('intval', $this->link->fetchFirstColumn(
            "SELECT i.item_id FROM players e JOIN item_instances i ON i.entity_id = e.id WHERE e.holder_id = ? AND e.slot = 'main1'",
            [$bearer->id]
        )), 'the bow is refused, and the sword still in hand');
    }

    public function testWithoutTheItemTheActionBlocks(): void
    {
        $bearer = $this->createRealPlayer('GmNaked');
        $bearer->getCoords();
        $bearer->get_caracs();

        $gladius = $this->itemOrSkip('gladius');

        $results = (new ActionExecutorService($this->actionOrSkip('equiper'), $bearer, $bearer, input: ['itemId' => (string) $gladius->id]))->executeAction();

        $this->assertTrue($results->isBlocked(), 'no gladius owned: ItemPick must block');
    }
}
