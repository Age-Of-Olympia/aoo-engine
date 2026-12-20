<?php

namespace Tests\View\Inventory;

use App\Service\InventoryService;
use App\Service\ItemInstanceService;
use App\View\Inventory\InventoryRows;
use Classes\Item;
use PHPUnit\Framework\TestCase;

/** An inventory line's « use » button and an exemplar's state, as data. */
class InventoryRowsTest extends TestCase
{
    public function testTheUseButtonSaysTheGestureAndItsCost(): void
    {
        $use = static fn (bool $equipped, string $type, string $kind, array $left = [1, 1, 1]): array
            => InventoryRows::useButton($equipped, $type, $kind, $left);

        $this->assertSame(['title' => 'Déséquiper', 'icon' => 'ra-reverse', 'usable' => true], $use(true, 'equipement', InventoryService::USE_EQUIP, [0, 0, 0]), 'unequipping is free');
        $this->assertSame(['title' => 'Équiper (1 Ae)', 'icon' => 'ra-vest', 'usable' => true], $use(false, 'equipement', InventoryService::USE_EQUIP));
        $this->assertSame(['title' => 'Utiliser (1 Ac)', 'icon' => 'ra-potion', 'usable' => true], $use(false, 'consommable', InventoryService::USE_CONSUME));
        $this->assertSame(['title' => 'Construire (1 A)', 'icon' => 'ra-hand', 'usable' => true], $use(false, Item::TYPE_CONSTRUCTIBLE, ''));
        $this->assertSame(['title' => 'Cet objet n\'a pas d\'usage direct', 'icon' => 'ra-hand', 'usable' => false], $use(false, 'matiere', ''));
    }

    public function testWithoutThePointTheButtonIsOffAndSaysWhy(): void
    {
        $this->assertSame(
            ['title' => 'Équiper (1 Ae) — plus d\'Action d\'Équipement ce tour', 'icon' => 'ra-vest', 'usable' => false],
            InventoryRows::useButton(false, 'equipement', InventoryService::USE_EQUIP, [0, 1, 1])
        );
        $this->assertFalse(InventoryRows::useButton(false, 'consommable', InventoryService::USE_CONSUME, [1, 1, 0])['usable']);
        $this->assertFalse(InventoryRows::useButton(false, Item::TYPE_CONSTRUCTIBLE, '', [1, 0, 1])['usable']);
        $this->assertTrue(InventoryRows::useButton(false, 'equipement', InventoryService::USE_EQUIP, [null, null, null])['usable'], 'points not counted: allowed');
    }

    public function testTheStateIsDataAndTheLineIsPrintedFromIt(): void
    {
        $exemplar = static fn (int $d): object => (object) ['durability' => $d, 'durability_max' => 200];

        $this->assertNull(ItemInstanceService::state((object) ['n' => 3]), 'a stack has no wear');
        $this->assertSame('', ItemInstanceService::stateLine((object) ['n' => 3]));
        $this->assertSame(['text' => 'Durabilité 150/200', 'tone' => 'green', 'broken' => false], ItemInstanceService::state($exemplar(150)));
        $this->assertSame('orange', ItemInstanceService::state($exemplar(60))['tone'] ?? null);
        $this->assertSame('red', ItemInstanceService::state($exemplar(30))['tone'] ?? null);
        $this->assertSame('<br /><font color="green">Durabilité 150/200</font>', ItemInstanceService::stateLine($exemplar(150)));
        $this->assertSame('<font color="red"><b>Brisé</b></font>', ItemInstanceService::stateLine($exemplar(0), withBreak: false));
    }
}
