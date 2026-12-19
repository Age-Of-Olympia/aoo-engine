<?php

namespace Tests\Player;

use App\Module\Module;
use App\Module\Modules;
use App\Service\AdminSettingsService;
use App\Service\DeathArrivalService;
use App\Service\ItemKeepingService;
use App\Service\Map\ElevationService;
use App\Service\ItemInstanceService;
use App\Service\UnderworldService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** The new underworld: where the dead land, and what they keep through death. */
#[Group('database')]
class UnderworldTest extends LegacyPlayerFixtureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Modules::force(Module::Biomes, true);
        // The arrival band of the underworld's setup: level 0, 20 to 55 cells around 0,0
        $settings = new AdminSettingsService();
        foreach (self::ARRIVAL as $key => $value) {
            $this->arrivalBefore[$key] = $settings->get($key);
        }
        (new DeathArrivalService())->save(self::ARRIVAL);
    }

    protected function tearDown(): void
    {
        (new DeathArrivalService())->save($this->arrivalBefore);
        Modules::reset();
        parent::tearDown();
    }

    private const ARRIVAL = [
        DeathArrivalService::LEVEL => 0, DeathArrivalService::CENTER_X => 0, DeathArrivalService::CENTER_Y => 0,
        DeathArrivalService::MIN => 20, DeathArrivalService::MAX => 55,
    ];

    /** @var array<string, string> */
    private array $arrivalBefore = [];

    /**
     * The dead land in the arrival band the data sets (level 0, 20 to 55
     * cells of the gate); none set, the death keeps its built-in arrival.
     * What counts then is the climb: every stairs up lands within 20 cells
     * of the Tartarus' gate.
     */
    public function testEveryDeadLandsInTheArrivalBandAndEveryStairsIsNearTheGate(): void
    {
        $arrivals = new DeathArrivalService();
        for ($i = 0; $i < 30; $i++) {
            $arrival = $arrivals->arrival();
            $this->assertNotNull($arrival);
            $this->assertSame(0, $arrival->z);
            $walk = UnderworldService::walk([$arrival->x, $arrival->y], [0, 0]);
            $this->assertGreaterThanOrEqual(20, $walk);
            $this->assertLessThanOrEqual(55, $walk);
        }
        $arrivals->save([DeathArrivalService::MAX => 0]);
        $this->assertNull($arrivals->arrival(), 'no band: the built-in arrival');
        $this->assertCount(5, UnderworldService::STAIRS_UP);
        foreach (UnderworldService::STAIRS_UP as $stairs) {
            $this->assertLessThanOrEqual(20, UnderworldService::walk($stairs, UnderworldService::EXIT));
        }
    }

    /** The compass points to the nearest passage that leads up, never to one that leads down */
    public function testTheCompassShowsTheNearestWayUpAndHidesTheWaysDown(): void
    {
        $plan = 'zz_compass';
        $tp = function (int $x, int $y, int $z, string $params) use ($plan): void {
            $this->link->executeStatement('INSERT IGNORE INTO coords (x, y, z, plan) VALUES (?, ?, ?, ?)', [$x, $y, $z, $plan]);
            $this->link->executeStatement(
                "INSERT INTO map_triggers (name, coords_id, params) SELECT 'tp', id, ? FROM coords WHERE x = ? AND y = ? AND z = ? AND plan = ?",
                [$params, $x, $y, $z, $plan]
            );
        };
        try {
            $tp(1, 1, 0, "1,1,-1,$plan");       // the temple's stairs, nearer, but down
            $tp(-6, 6, 0, "-6,6,1,$plan");      // up, the nearest one
            $tp(20, 0, 0, "20,0,1,$plan");      // up, further
            $tp(3, 3, 0, "3,3,1,elsewhere");    // to another plan: not a way up here
            $compass = new \App\Service\Map\CompassService($this->link);

            $this->assertSame(['distance' => 6, 'direction' => 'au nord-ouest'], $compass->nearestWayUp((object) ['x' => 0, 'y' => 0, 'z' => 0, 'plan' => $plan]));
            $this->assertSame(['distance' => 4, 'direction' => 'à l\'est'], $compass->nearestWayUp((object) ['x' => 16, 'y' => 0, 'z' => 0, 'plan' => $plan]));
            $this->assertSame(0, $compass->nearestWayUp((object) ['x' => -6, 'y' => 6, 'z' => 0, 'plan' => $plan])['distance'] ?? null);
            $this->assertNull($compass->nearestWayUp((object) ['x' => 0, 'y' => 0, 'z' => 1, 'plan' => $plan]), 'no way up from the top');
        } finally {
            $this->link->executeStatement('DELETE t FROM map_triggers t INNER JOIN coords c ON c.id = t.coords_id WHERE c.plan = ?', [$plan]);
        }
    }

    /** No one lands in the lava, nor right against it */
    public function testTheDeadLandClearOfTheLava(): void
    {
        $plan = plans()->deathPlan();
        $lava = [];
        for ($x = -50; $x <= 50; $x += 3) {
            for ($y = -50; $y <= 50; $y += 7) {
                $lava[] = [$x, $y];
            }
        }
        $this->link->executeStatement('INSERT IGNORE INTO coords (x, y, z, plan) VALUES ' . implode(', ', array_fill(0, count($lava), '(?, ?, 0, ?)')),
            array_merge(...array_map(fn (array $c) => [$c[0], $c[1], $plan], $lava)));
        $this->link->executeStatement(
            "INSERT IGNORE INTO map_elements (name, coords_id) SELECT 'lave', id FROM coords WHERE plan = ? AND z = 0 AND MOD(x + 50, 3) = 0 AND MOD(y + 50, 7) = 0 AND x BETWEEN -50 AND 50 AND y BETWEEN -50 AND 50",
            [$plan]
        );
        try {
            $burning = array_flip(array_map(fn (array $c) => $c[0] . ',' . $c[1], $lava));
            for ($i = 0; $i < 30; $i++) {
                $arrival = (new DeathArrivalService())->arrival();
                $this->assertNotNull($arrival);
                for ($dx = -1; $dx <= 1; $dx++) {
                    for ($dy = -1; $dy <= 1; $dy++) {
                        $this->assertArrayNotHasKey(($arrival->x + $dx) . ',' . ($arrival->y + $dy), $burning, 'landed against the lava');
                    }
                }
            }
        } finally {
            $this->link->executeStatement(
                "DELETE e FROM map_elements e INNER JOIN coords c ON c.id = e.coords_id WHERE c.plan = ? AND c.z = 0 AND e.name = 'lave'",
                [$plan]
            );
        }
    }

    /**
     * An `elevate` trigger lifts the player onto a level above, at random
     * among the furthest floor cells their walk reaches from the trigger's
     * cell, and only where floor is.
     */
    public function testElevationLandsOnTheFurthestFloorWithinReach(): void
    {
        $elevation = new ElevationService($this->link);
        $plan = 'zz_elevation';
        $from = (object) ['x' => 0, 'y' => 0, 'plan' => $plan];
        $this->assertNull($elevation->landing($from, 2, 10), 'no floor up there: nowhere to land');

        foreach ([[3, 0], [7, 0], [0, -6], [9, 9]] as [$x, $y]) {
            $this->link->executeStatement('INSERT IGNORE INTO coords (x, y, z, plan) VALUES (?, ?, 2, ?)', [$x, $y, $plan]);
            $this->link->executeStatement(
                "INSERT INTO map_tiles (name, coords_id) SELECT 'praetorium', id FROM coords WHERE x = ? AND y = ? AND z = 2 AND plan = ?",
                [$x, $y, $plan]
            );
        }
        try {
            for ($i = 0; $i < 6; $i++) {
                $up = $elevation->landing($from, 2, 7);
                $this->assertNotNull($up);
                $this->assertSame(2, $up->z);
                $this->assertContains([$up->x, $up->y], [[7, 0], [0, -6]], 'the furthest within 7 cells');
            }
            $far = $elevation->landing($from, 2, 39);
            $this->assertNotNull($far);
            $this->assertSame([9, 9], [$far->x, $far->y], 'a long reach: the furthest floor there is');
        } finally {
            $this->link->executeStatement('DELETE t FROM map_tiles t INNER JOIN coords c ON c.id = t.coords_id WHERE c.plan = ?', [$plan]);
        }
    }

    public function testADeadPlayerOfRankThreeLandsInTheLava(): void
    {
        $player = $this->createRealPlayer('GmElu');
        $this->link->executeStatement('INSERT INTO progression (player_id, xp, `rank`, bonus_points, pi) VALUES (?, 1500, 3, 0, 0) ON DUPLICATE KEY UPDATE `rank` = 3', [(int) $player->id]);
        $player->refresh_data();
        $this->assertSame(3, (int) $player->data->rank);

        $player->death(3);
        $player->getCoords();

        $this->assertSame(plans()->deathPlan(), $player->coords->plan);
        $this->assertSame(0, (int) $player->coords->z, 'in the arrival band, on level 0');
    }

    public function testThePledgedExemplarNeitherFallsNorStaysBehind(): void
    {
        $item = $this->itemOrSkip('gladius');
        $chance = $this->link->fetchOne('SELECT lootChance FROM items WHERE id = ?', [(int) $item->id]);
        $this->link->executeStatement('UPDATE items SET lootChance = 100 WHERE id = ?', [(int) $item->id]);
        try {
            $player = $this->createRealPlayer('GmPrudent');
            $instances = new ItemInstanceService();
            $kept = $instances->create((int) $player->id, (int) $item->id);
            $lost = $instances->create((int) $player->id, (int) $item->id);
            $entity = fn (int $instance): int => (int) $this->link->fetchOne('SELECT entity_id FROM item_instances WHERE id = ?', [$instance]);
            (new ItemKeepingService($this->link))->record((int) $player->id, $entity($kept));

            $player->get_caracs();
            $player->death(1);
            $this->trackEntityId($entity($kept));
            $this->trackEntityId($entity($lost));

            $holder = fn (int $instance): ?int => ($h = $this->link->fetchOne('SELECT holder_id FROM players WHERE id = ?', [$entity($instance)])) === null ? null : (int) $h;
            $this->assertSame((int) $player->id, $holder($kept), 'the pledged one stays carried');
            $this->assertNull($holder($lost), 'the other one fell');
        } finally {
            $this->link->executeStatement('UPDATE items SET lootChance = ? WHERE id = ?', [$chance, (int) $item->id]);
        }
    }

    /** Three objects at most, each dearer than the last; taking one back frees its place */
    public function testAKeepingCounterKeepsItsSlotsEachDearerThanTheLast(): void
    {
        $item = $this->itemOrSkip('gladius');
        $player = $this->createRealPlayer('GmTrois');
        $keeping = new ItemKeepingService($this->link);
        $rules = ['mode' => 'register', 'label' => 'Gardés', 'slots' => 3, 'price_item' => 'mycelium', 'price_step' => 10, 'release_price' => 0, 'equipment_only' => true];
        $instances = new ItemInstanceService();
        $entities = [];
        for ($i = 0; $i < 4; $i++) {
            $entities[] = (int) $this->link->fetchOne('SELECT entity_id FROM item_instances WHERE id = ?', [$instances->create((int) $player->id, (int) $item->id)]);
        }
        $this->assertSame(10, $keeping->nextPrice($rules, 0)['n']);
        $this->assertSame(20, $keeping->nextPrice($rules, 1)['n']);
        $this->assertSame(30, $keeping->nextPrice($rules, 2)['n']);

        foreach (array_slice($entities, 0, 3) as $entity) {
            $keeping->record((int) $player->id, $entity);
        }
        $this->assertSame(array_slice($entities, 0, 3), $keeping->keptExemplars((int) $player->id));
        foreach ($entities as $entity) {
            $this->trackEntityId($entity);
        }
    }

    /** A keeping counter takes what the bank takes, and equipment only when its rules say so */
    public function testAKeepingCounterTakesWhatTheBankTakes(): void
    {
        $item = $this->itemOrSkip('gladius');
        $salt = $this->itemOrSkip('sel');
        $rules = ['mode' => ItemKeepingService::REGISTER, 'equipment_only' => false];
        $equipmentOnly = ['equipment_only' => true] + $rules;
        $bankable = $this->link->fetchOne('SELECT is_bankable FROM items WHERE id = ?', [(int) $item->id]);
        $player = $this->createRealPlayer('GmBanque');
        $instance = (new ItemInstanceService())->create((int) $player->id, (int) $item->id);
        $this->trackEntityId((int) $this->link->fetchOne('SELECT entity_id FROM item_instances WHERE id = ?', [$instance]));
        $saltInstance = (new ItemInstanceService())->create((int) $player->id, (int) $salt->id);
        $this->trackEntityId((int) $this->link->fetchOne('SELECT entity_id FROM item_instances WHERE id = ?', [$saltInstance]));
        $keeping = new ItemKeepingService($this->link);
        $names = fn (array $rows): array => array_column($rows, 'name');
        try {
            $this->link->executeStatement('UPDATE items SET is_bankable = 1 WHERE id IN (?, ?)', [(int) $item->id, (int) $salt->id]);
            $this->assertSame(['gladius', 'sel'], $names($keeping->heldExemplars((int) $player->id, $rules)));
            $this->assertSame(['gladius'], $names($keeping->heldExemplars((int) $player->id, $equipmentOnly)), 'salt is no equipment');
            $this->link->executeStatement('UPDATE items SET is_bankable = 0 WHERE id = ?', [(int) $item->id]);
            $this->assertSame([], $keeping->heldExemplars((int) $player->id, $equipmentOnly));
        } finally {
            $this->link->executeStatement('UPDATE items SET is_bankable = ? WHERE id = ?', [$bankable, (int) $item->id]);
            $this->link->executeStatement('UPDATE items SET is_bankable = 1 WHERE id = ?', [(int) $salt->id]);
        }
    }

    /** The death screen's words are data: none set keeps the built-in text; the last word follows the rank */
    public function testTheDeathScreenWordsFollowTheRank(): void
    {
        $settings = new \App\Service\AdminSettingsService();
        $texts = new \App\Service\DeathScreenTextService($settings);
        $keys = [\App\Service\DeathScreenTextService::LEAD, \App\Service\DeathScreenTextService::GUIDE, \App\Service\DeathScreenTextService::FATE_LOW,
            \App\Service\DeathScreenTextService::FATE_HIGH, \App\Service\DeathScreenTextService::FATE_RANK];
        $before = array_combine($keys, array_map(fn (string $k) => $settings->get($k), $keys));
        try {
            $texts->save([\App\Service\DeathScreenTextService::LEAD => '']);
            $this->assertNull($texts->forRank(5), 'no lead: the built-in text');

            $texts->save(array_combine($keys, ['La scène.', "Un.\r\n\nDeux.", 'Bas.', 'Haut.', '3']));
            $this->assertSame(['lead' => 'La scène.', 'guide' => ['Un.', 'Deux.'], 'fate' => 'Bas.'], $texts->forRank(2));
            $this->assertSame('Haut.', $texts->forRank(3)['fate'] ?? null);
        } finally {
            $texts->save($before);
        }
    }

    /** A building type's keeping rules are data: set with their mode, read back with both prices, removed; an unknown currency is refused */
    public function testKeepingRulesAreSetReadAndRemoved(): void
    {
        $keeping = new ItemKeepingService($this->link);
        $type = 'zz_consigne';
        try {
            $keeping->saveRules($type, ['mode' => 'deposit', 'label' => 'Gardés', 'slots' => 2, 'price_item' => 'gladius', 'price_step' => 4, 'release_price' => 7, 'equipment_only' => true]);
            $rules = $keeping->rulesFor($type);
            $this->assertNotNull($rules);
            $this->assertSame(8, $keeping->nextPrice($rules, 1)['n'], 'the second costs twice the first');
            $this->assertSame(7, $keeping->releasePrice($rules)['n']);
            $this->assertSame(ItemKeepingService::DEPOSIT, $rules['mode']);
            $this->assertTrue($rules['equipment_only']);

            $keeping->saveRules($type, null);
            $this->assertNull($keeping->rulesFor($type), 'no rules: the type keeps nothing');

            $this->expectException(\InvalidArgumentException::class);
            $keeping->saveRules($type, ['mode' => 'register', 'label' => 'Gardés', 'slots' => 1, 'price_item' => 'zz_inconnu', 'price_step' => 1, 'release_price' => 0, 'equipment_only' => false]);
        } finally {
            $this->link->executeStatement('DELETE FROM keeping_rules WHERE building_type = ?', [$type]);
        }
    }

    /** A registered exemplar shows its counter's label to its holder, and to nobody once given away */
    public function testARegisteredExemplarCarriesItsCounterLabel(): void
    {
        $item = $this->itemOrSkip('gladius');
        $player = $this->createRealPlayer('GmMarque');
        $other = $this->createRealPlayer('GmAutre');
        $instance = (new ItemInstanceService())->create((int) $player->id, (int) $item->id);
        $entity = (int) $this->link->fetchOne('SELECT entity_id FROM item_instances WHERE id = ?', [$instance]);
        $this->trackEntityId($entity);
        $keeping = new ItemKeepingService($this->link);
        $type = 'zz_marque';
        try {
            $keeping->saveRules($type, ['mode' => 'register', 'label' => 'Chez le passeur', 'slots' => 1, 'price_item' => 'gladius', 'price_step' => 0, 'release_price' => 0, 'equipment_only' => true]);
            $keeping->record((int) $player->id, $entity);
            $this->assertSame([$instance => 'Enregistré'], $keeping->keptMarks((int) $player->id), 'no counter recorded: the plain word');

            $this->link->executeStatement('UPDATE kept_items SET building_type = ? WHERE exemplar_id = ?', [$type, $entity]);
            $this->assertSame([$instance => 'Chez le passeur'], $keeping->keptMarks((int) $player->id));
            $this->assertSame([], $keeping->keptMarks((int) $other->id), 'another player never sees it');

            $this->link->executeStatement('UPDATE players SET holder_id = ? WHERE id = ?', [(int) $other->id, $entity]);
            $this->assertSame([], $keeping->keptMarks((int) $player->id), 'given away: no longer registered');
            $this->assertSame([], $keeping->keptMarks((int) $other->id), 'nor for its new holder');
        } finally {
            $this->link->executeStatement('DELETE FROM keeping_rules WHERE building_type = ?', [$type]);
        }
    }

    public function testOnlyAHeldExemplarCanBePledged(): void
    {
        $player = $this->createRealPlayer('GmRuse');

        $this->expectException(\InvalidArgumentException::class);
        (new ItemKeepingService($this->link))->record((int) $player->id, (int) $player->id);
    }
}
