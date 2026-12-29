<?php

namespace Tests\Various;

use App\Service\Decay\DecayDefaultsService;
use App\Service\Decay\StructureDecayService;
use App\Service\TurnScheduleService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/**
 * Decay of player-built constructions.
 *
 * The rule's criterion is MEMBERSHIP of `entity_decay`: what Tiled or the
 * admin placed has no row and must be untouchable. Most of what follows
 * guards that, and the arithmetic of the catch-up.
 */
#[Group('items-baseline')]
class StructureDecayTest extends LegacyPlayerFixtureTestCase
{
    private const TYPE = 'zz_mur_decrepit';

    /** Turns that outlast the whole curve, whatever the settings (4 phases of 400 at most). */
    private const PAST_THE_END = 1601;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->link->executeQuery('SELECT decay_from FROM entity_decay LIMIT 1');
        } catch (\Throwable $e) {
            $this->markTestSkipped('decay schema unavailable (run migrations): ' . $e->getMessage());
        }

        $this->sowStructureType(self::TYPE, ['pv' => 100, 'spd' => 16]);
    }

    /** Turn length of the sown type: spd 16, so 18 h. */
    private function turn(): int
    {
        return TurnScheduleService::turnDurationSeconds(16);
    }

    /** The perfect period of a type at 100 % lifespan, in seconds. */
    private function perfect(): int
    {
        return (new DecayDefaultsService())->curve()->perfect * $this->turn();
    }

    /** Turns for the 100 PV wall to lose its first $points PV, all in the slow phase. */
    private function slowTurns(int $points): int
    {
        return (int) ceil((new DecayDefaultsService())->curve()->slow * $points / 50);
    }

    private function lifeOf(int $id): int
    {
        $deficit = (int) $this->link->fetchOne(
            "SELECT COALESCE(n, 0) FROM players_bonus WHERE player_id = ? AND name = 'pv'",
            [$id]
        );

        return 100 + $deficit;
    }

    private function aWall(): int
    {
        [$x, $y] = $this->farTile();

        return $this->placeStructure(self::TYPE, $x, $y);
    }

    public function testAnUnenrolledStructureNeverDecays(): void
    {
        $id = $this->aWall();
        $service = new StructureDecayService();

        $service->run(time() + self::PAST_THE_END * $this->turn());

        $this->assertSame(100, $this->lifeOf($id), 'what Tiled placed has no row and is never touched');
    }

    public function testEnrolledItDecaysOnceItsGraceHasLapsed(): void
    {
        $id = $this->aWall();
        $service = new StructureDecayService();
        $now = time();

        $service->enrol($id, $now);

        $grace = $this->perfect();

        $service->run($now + $grace);
        $this->assertSame(100, $this->lifeOf($id), 'the grace itself costs nothing');

        $service->run($now + $grace + $this->slowTurns(1) * $this->turn());
        $this->assertSame(99, $this->lifeOf($id), 'the slow phase then does');
    }

    /** Catch-up: a pass forty points late applies them all. */
    public function testTheCatchUpAppliesEveryTurnOwed(): void
    {
        $id = $this->aWall();
        $service = new StructureDecayService();
        $now = time();
        $service->enrol($id, $now);

        $grace = $this->perfect();
        $service->run($now + $grace + $this->slowTurns(40) * $this->turn());

        $this->assertSame(60, $this->lifeOf($id));
    }

    /** Idempotent: a second run in the same turn changes nothing. */
    public function testRunningTwiceInATurnDecaysOnce(): void
    {
        $id = $this->aWall();
        $service = new StructureDecayService();
        $now = time();
        $service->enrol($id, $now);

        $at = $now + $this->perfect() + $this->slowTurns(1) * $this->turn();
        $service->run($at);
        $service->run($at);

        $this->assertSame(99, $this->lifeOf($id));
    }

    /** Use pushes the horizon; it heals nothing. */
    public function testTouchPostponesButDoesNotHeal(): void
    {
        $id = $this->aWall();
        $service = new StructureDecayService();
        $now = time();
        $service->enrol($id, $now);

        $grace = $this->perfect();
        $at = $now + $grace + $this->slowTurns(5) * $this->turn();
        $service->run($at);
        $this->assertSame(95, $this->lifeOf($id));

        $service->touch($id, $at);
        $this->assertSame(95, $this->lifeOf($id), 'using it does not mend it');

        $service->run($at + (new DecayDefaultsService())->graceTurns() * $this->turn());
        $this->assertSame(95, $this->lifeOf($id), 'and it holds through the new grace');
    }

    /** A road is walked back into shape: horizon AND wear. */
    public function testTouchAndHealMendsTheWear(): void
    {
        $id = $this->aWall();
        $service = new StructureDecayService();
        $now = time();
        $service->enrol($id, $now);

        $grace = $this->perfect();
        $service->run($now + $grace + $this->slowTurns(5) * $this->turn());
        $this->assertSame(95, $this->lifeOf($id));

        $service->touchAndHeal($id, $now + $grace + $this->slowTurns(5) * $this->turn());
        $this->assertSame(100, $this->lifeOf($id), 'a step mends a road in full');
    }

    /** A construction site is not a construction yet. */
    public function testASiteDoesNotDecay(): void
    {
        [$x, $y] = $this->farTile();
        $this->link->executeStatement(
            'UPDATE races SET build_work = 10 WHERE name = ?',
            [self::TYPE]
        );
        $id = $this->placeStructure(self::TYPE, $x, $y, asConstructionSite: true);

        $service = new StructureDecayService();
        $now = time();
        $service->enrol($id, $now);

        /* A site is born at 1 PV and climbs with the work done
           (ConstructionSiteService::raisePvToFloor) — what matters is that
           the pass leaves whatever it finds untouched. */
        $before = $this->lifeOf($id);
        $service->run($now + self::PAST_THE_END * $this->turn());

        $this->assertSame($before, $this->lifeOf($id), 'bare posts do not rot');
    }

    /** At zero it is destroyed, exactly as being torn down destroys it. */
    public function testItCollapsesAtZero(): void
    {
        $id = $this->aWall();
        $service = new StructureDecayService();
        $now = time();
        $service->enrol($id, $now);

        $grace = $this->perfect();
        $result = $service->run($now + $grace + self::PAST_THE_END * $this->turn());

        $this->assertContains($id, $result['collapsed']);
        $this->assertSame(
            0,
            (int) $this->link->fetchOne('SELECT COUNT(*) FROM players WHERE id = ?', [$id]),
            'the entity is gone'
        );
        $this->assertSame(
            0,
            (int) $this->link->fetchOne('SELECT COUNT(*) FROM entity_decay WHERE player_id = ?', [$id]),
            'and its decay row went with it'
        );
    }

    /**
     * A construction ruined by war is left standing: the game calls that
     * « en ruine », and decay has no business finishing it off.
     */
    public function testAWarRuinIsNotCollapsedByTheDecayPass(): void
    {
        $id = $this->aWall();
        $service = new StructureDecayService();
        $now = time();
        $service->enrol($id, $now);

        $this->link->executeStatement(
            "INSERT INTO players_bonus (player_id, name, n) VALUES (?, 'pv', -100)
             ON DUPLICATE KEY UPDATE n = VALUES(n)",
            [$id]
        );

        $result = $service->run($now + self::PAST_THE_END * $this->turn());

        $this->assertNotContains($id, $result['collapsed']);
        $this->assertSame(
            1,
            (int) $this->link->fetchOne('SELECT COUNT(*) FROM players WHERE id = ?', [$id]),
            'the ruin still stands'
        );
    }

    /**
     * Enrolment follows the PLAYER's gesture, not ownership.
     *
     * `asConstructionSite` is that gesture: only the build action passes it,
     * while the admin page and `buildingcmd` raise finished buildings
     * without it. This is the whole criterion, so it is pinned where it is
     * decided rather than where it is read.
     */
    public function testOnlyThePlayerGestureEnrols(): void
    {
        [$x, $y] = $this->farTile();

        $admin = $this->placeStructure(self::TYPE, $x, $y);
        $this->assertSame(
            0,
            (int) $this->link->fetchOne('SELECT COUNT(*) FROM entity_decay WHERE player_id = ?', [$admin]),
            'an admin placement enrols nothing'
        );

        $built = $this->placeStructure(self::TYPE, $x + 1, $y, asConstructionSite: true);
        $this->assertSame(
            1,
            (int) $this->link->fetchOne('SELECT COUNT(*) FROM entity_decay WHERE player_id = ?', [$built]),
            'the construire gesture enrols'
        );
    }

    /** Its horizon starts one perfect period away, not at zero. */
    public function testEnrolmentSetsTheHorizonOnePerfectPeriodAway(): void
    {
        [$x, $y] = $this->farTile();
        $before = time();
        $id = $this->placeStructure(self::TYPE, $x, $y, asConstructionSite: true);

        $from = (int) $this->link->fetchOne('SELECT decay_from FROM entity_decay WHERE player_id = ?', [$id]);
        $grace = $this->perfect();

        $this->assertGreaterThanOrEqual($before + $grace, $from);
        $this->assertLessThanOrEqual(time() + $grace, $from);
    }

    /**
     * A road at zero vanishes too.
     *
     * The removal primitive accepted buildings alone, so decay could bring a
     * road to zero and then leave it standing at zero life for ever — the one
     * family whose whole rule is that it disappears.
     */
    public function testARoadAtZeroVanishes(): void
    {
        /* Its own cell: a road left standing on the shared one would make
           every later placement refuse it. */
        [$x, $y] = $this->farTile();
        $coords = $this->tile($x + 7, $y + 7);

        $player = $this->createRealPlayer('GmRouteMorte');
        $laid = (new \App\Service\Map\GroundLayerService())
            ->lay('routes', 'route', $coords, (int) $player->id, byPlayer: true);

        if (!$laid['ok']) {
            $this->markTestSkipped('road type not seeded: ' . $laid['message']);
        }

        $coordsId = (int) \Classes\View::get_coords_id($coords);
        $road = (int) $this->link->fetchOne(
            "SELECT p.id FROM players p JOIN entity_cells ec ON ec.player_id = p.id
              WHERE p.player_type = 'route' AND ec.coords_id = ?",
            [$coordsId]
        );
        $this->assertGreaterThan(0, $road);
        $this->trackEntityId($road);

        $service = new StructureDecayService();
        /* A road has 60 PV and loses one a turn: a hundred turns buries it
           with room to spare. Winding the clock much further would push
           `decay_from` past what an INT holds — the pass never can, since it
           only ever advances the clock up to now. */
        $result = $service->run(time() + 100 * $this->turn());

        $this->assertContains($road, $result['collapsed']);
        $this->assertSame(
            0,
            (int) $this->link->fetchOne('SELECT COUNT(*) FROM players WHERE id = ?', [$road]),
            'the road is gone from the map'
        );
    }

    /**
     * A pass that kills many kills them ALL.
     *
     * The collapse list used to carry a ceiling. What fell past it still
     * decayed to zero and was never removed — and no later run could see it
     * again, since the projection only looks at what is still standing. The
     * ceiling stranded exactly what it was meant to protect.
     *
     * This does NOT reproduce that: the ceiling stood at 200, and sowing two
     * hundred constructions to prove it would cost more CI time than the
     * proof is worth. It guards the property — everything that falls in a
     * pass is removed in that pass — at a size worth paying for.
     */
    public function testEveryConstructionThatFallsInOnePassIsRemoved(): void
    {
        $player = $this->createRealPlayer('GmHecatombe');
        [$x, $y] = $this->farTile();
        $service = new StructureDecayService();
        $now = time();

        $ids = [];
        for ($i = 0; $i < 12; $i++) {
            $id = $this->placeStructure(self::TYPE, $x + 10 + $i, $y + 10);
            $service->enrol($id, $now);
            $ids[] = $id;
        }

        $grace = $this->perfect();
        $result = $service->run($now + $grace + self::PAST_THE_END * $this->turn());

        foreach ($ids as $id) {
            $this->assertContains($id, $result['collapsed'], "la construction #{$id} devait tomber");
        }

        $this->assertSame(
            0,
            (int) $this->link->fetchOne(
                'SELECT COUNT(*) FROM players WHERE id IN (?)',
                [$ids],
                [\Doctrine\DBAL\ArrayParameterType::INTEGER]
            ),
            'aucune ne reste debout à zéro'
        );
    }

    /** A type at 200 % holds twice as long, one at 0 % for ever. */
    public function testATypeCarriesItsOwnLifespan(): void
    {
        $id = $this->aWall();
        $service = new StructureDecayService();
        $now = time();

        $this->setLifespan(200);
        $service->enrol($id, $now);
        $service->run($now + 2 * $this->perfect());
        $this->assertSame(100, $this->lifeOf($id), 'its perfect period is doubled');
        $service->run($now + 2 * $this->perfect() + 2 * $this->slowTurns(5) * $this->turn());
        $this->assertSame(95, $this->lifeOf($id), 'and so is its slow phase');

        $this->setLifespan(0);
        $late = $now + self::PAST_THE_END * $this->turn();
        $service->run($late);
        $this->assertSame(95, $this->lifeOf($id), 'zero never decays');

        $this->setLifespan(100);
        $service->run($late);
        $this->assertSame(95, $this->lifeOf($id), 'nor does lifting the exemption bill the past');
    }

    /** Few PV must not mean a short life: small steps add up from pass to pass. */
    public function testTenPvDailyPassesFollowTheSameCurve(): void
    {
        $this->link->executeStatement('UPDATE races SET pv = 10 WHERE name = ?', [self::TYPE]);
        $id = $this->aWall();
        $service = new StructureDecayService();
        $now = time();
        $service->enrol($id, $now);

        $halfLife = $now + $this->perfect() + $this->slowTurns(50) * $this->turn();
        for ($at = $now; $at < $halfLife; $at += 86400) {
            $service->run($at);
        }
        $service->run($halfLife);

        $deficit = (int) $this->link->fetchOne(
            "SELECT n FROM players_bonus WHERE player_id = ? AND name = 'pv'",
            [$id]
        );
        $this->assertSame(-5, $deficit, 'half its life when the slow phase ends, like any wall');
    }

    /** Production files its roads under 'edifice': the family alone says road. */
    public function testARoadKeepsItsFlatRateWhateverItsNature(): void
    {
        // Placed as a wall first: the building service refuses to lay a road.
        $id = $this->aWall();
        $this->link->executeStatement(
            "UPDATE races SET type_kind = 'route', structure_nature = 'edifice' WHERE name = ?",
            [self::TYPE]
        );
        $service = new StructureDecayService();
        $defaults = new DecayDefaultsService();
        $now = time();
        $service->enrol($id, $now);

        $service->run($now + ($defaults->graceTurns() + 7) * $this->turn());

        $this->assertSame(100 - 7 * $defaults->rate(), $this->lifeOf($id));
    }

    /** Using a brand new wall must not cut its perfect period short. */
    public function testAUseNeverBringsTheHorizonCloser(): void
    {
        $id = $this->aWall();
        $service = new StructureDecayService();
        $now = time();
        $service->enrol($id, $now);
        $this->link->executeStatement(
            "INSERT INTO players_bonus (player_id, name, n) VALUES (?, 'pv', -5)",
            [$id]
        );

        $service->touch($id, $now);

        $this->assertSame(
            $now + $this->perfect(),
            (int) $this->link->fetchOne('SELECT decay_from FROM entity_decay WHERE player_id = ?', [$id])
        );
    }

    /** Worn below half by time alone, a wall shows the same damaged image as after a fight. */
    public function testAWallWornBelowHalfShowsItsDamagedImage(): void
    {
        [$x, $y] = $this->farTile();
        $id = $this->placeStructure('mur_bois', $x, $y);
        $avatar = fn (): string => (string) $this->link->fetchOne('SELECT avatar FROM players WHERE id = ?', [$id]);
        $intact = $avatar();

        $service = new StructureDecayService();
        $now = time();
        $service->enrol($id, $now);
        $service->run($now + $this->perfect() + $this->slowTurns(50) * $this->turn());

        if (!file_exists(str_replace('.', '_broken.', $intact))) {
            $this->markTestSkipped("no damaged image next to {$intact}");
        }
        $this->assertStringContainsString('_broken', $avatar());
    }

    private function setLifespan(int $percent): void
    {
        $this->link->executeStatement('UPDATE races SET decay_lifespan = ? WHERE name = ?', [$percent, self::TYPE]);
    }
}
