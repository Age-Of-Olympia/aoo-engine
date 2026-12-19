<?php

namespace Tests\Player;

use App\Module\Module;
use App\Module\Modules;
use App\Service\ItemKeepingService;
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
        Modules::force(Module::Underworld, true);
    }

    protected function tearDown(): void
    {
        Modules::reset();
        parent::tearDown();
    }

    /**
     * Everyone lands in the lava, where moves are free: anywhere between 20
     * cells of the gate and the lava's rim. What counts is the climb: every
     * stairs up lands within 20 cells of the Tartarus' gate.
     */
    public function testEveryDeadLandsInTheLavaAndEveryStairsIsNearTheGate(): void
    {
        $underworld = new UnderworldService();
        for ($i = 0; $i < 30; $i++) {
            $arrival = $underworld->arrival();
            $this->assertSame(UnderworldService::BOTTOMS_LEVEL, $arrival->z);
            $walk = UnderworldService::walk([$arrival->x, $arrival->y], UnderworldService::EXIT);
            $this->assertGreaterThanOrEqual(20, $walk);
            $this->assertLessThanOrEqual(UnderworldService::RADIUS[UnderworldService::BOTTOMS_LEVEL] - 4, $walk, 'inside the lava\'s rim');
        }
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
                $arrival = (new UnderworldService())->arrival();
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
     * The Tartarus' gate lifts the high ranks onto the Fields' floor, at
     * random among the furthest cells their two days reach (one short of
     * it: they land next to the cell), and only where floor is.
     */
    public function testTheTartarusGateLeadsTheHighRanksAsFarAsTwoDaysReachOnTheFields(): void
    {
        $underworld = new UnderworldService();
        $plan = plans()->deathPlan();
        $gate = (object) ['x' => 0, 'y' => 0, 'z' => UnderworldService::TARTARUS_LEVEL, 'plan' => $plan];
        $z = UnderworldService::ELYSIUM_LEVEL;
        $this->link->executeStatement('DELETE t FROM map_tiles t INNER JOIN coords c ON c.id = t.coords_id WHERE c.plan = ? AND c.z = ?', [$plan, $z]);
        $this->assertNull($underworld->gateLeadsUp($gate, 6, 10), 'no Fields drawn: the gate leads to the world');

        foreach ([[3, 0], [7, 0], [0, -6], [9, 9]] as [$x, $y]) {
            $this->link->executeStatement('INSERT IGNORE INTO coords (x, y, z, plan) VALUES (?, ?, ?, ?)', [$x, $y, $z, $plan]);
            $this->link->executeStatement(
                "INSERT INTO map_tiles (name, coords_id) SELECT 'praetorium', id FROM coords WHERE x = ? AND y = ? AND z = ? AND plan = ?",
                [$x, $y, $z, $plan]
            );
        }

        $this->assertNull($underworld->gateLeadsUp($gate, 2, 10), 'rank 2 goes back to the world');
        for ($i = 0; $i < 6; $i++) {
            $up = $underworld->gateLeadsUp($gate, 3, 4);
            $this->assertNotNull($up);
            $this->assertSame($z, $up->z);
            $this->assertContains([$up->x, $up->y], [[7, 0], [0, -6]], 'the furthest within two days of 4 moves');
        }
        $far = $underworld->gateLeadsUp($gate, 3, 20);
        $this->assertNotNull($far);
        $this->assertSame([9, 9], [$far->x, $far->y], 'many moves: the furthest floor there is');
        $this->assertNull(
            $underworld->gateLeadsUp((object) ['x' => 0, 'y' => 0, 'z' => $z, 'plan' => $plan], 6, 10),
            "the fields' own gate leads to the world"
        );
        $this->link->executeStatement('DELETE t FROM map_tiles t INNER JOIN coords c ON c.id = t.coords_id WHERE c.plan = ? AND c.z = ?', [$plan, $z]);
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
        $this->assertSame(UnderworldService::BOTTOMS_LEVEL, (int) $player->coords->z);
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
        $rules = ['label' => 'Gardés', 'slots' => 3, 'price_item' => 'mycelium', 'price_step' => 10];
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

    /** A keeping counter takes what the bank takes: an object the bank refuses is not offered there */
    public function testAKeepingCounterTakesWhatTheBankTakes(): void
    {
        $item = $this->itemOrSkip('gladius');
        $bankable = $this->link->fetchOne('SELECT is_bankable FROM items WHERE id = ?', [(int) $item->id]);
        $player = $this->createRealPlayer('GmBanque');
        $instance = (new ItemInstanceService())->create((int) $player->id, (int) $item->id);
        $this->trackEntityId((int) $this->link->fetchOne('SELECT entity_id FROM item_instances WHERE id = ?', [$instance]));
        $keeping = new ItemKeepingService($this->link);
        try {
            $this->link->executeStatement('UPDATE items SET is_bankable = 1 WHERE id = ?', [(int) $item->id]);
            $this->assertCount(1, $keeping->heldExemplars((int) $player->id));
            $this->link->executeStatement('UPDATE items SET is_bankable = 0 WHERE id = ?', [(int) $item->id]);
            $this->assertSame([], $keeping->heldExemplars((int) $player->id));
        } finally {
            $this->link->executeStatement('UPDATE items SET is_bankable = ? WHERE id = ?', [$bankable, (int) $item->id]);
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

    public function testOnlyAHeldExemplarCanBePledged(): void
    {
        $player = $this->createRealPlayer('GmRuse');

        $this->expectException(\InvalidArgumentException::class);
        (new ItemKeepingService($this->link))->record((int) $player->id, (int) $player->id);
    }
}
