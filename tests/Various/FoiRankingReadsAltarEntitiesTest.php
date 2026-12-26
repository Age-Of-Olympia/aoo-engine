<?php

namespace Tests\Various;

use App\Service\BuildingService;
use App\Service\PantheonService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyBootstrapTrait;
use Tests\Support\PlanFixtureTrait;

/**
 * A god ranks because an ALTAR bears their name, not because a trigger does.
 *
 * The ranking read `map_triggers`, so a god whose altar had been taken away
 * still ranked, and a god given one by consecration did not. Reading the
 * entity is what makes consecration mean something.
 *
 * The query is exercised as the page runs it, so the check survives the page
 * being rewritten around it.
 *
 * DB-backed; skips cleanly when the database is unreachable.
 */
class FoiRankingReadsAltarEntitiesTest extends TestCase
{
    use LegacyBootstrapTrait;
    use PlanFixtureTrait;

    private const PLAN = 'plan_test_foi';
    private const GOD_WITH = -990601;
    private const GOD_WITHOUT = -990602;
    private const FAITHFUL = 990603;

    private ?Connection $conn = null;

    protected function setUp(): void
    {
        $this->bootstrapLegacyOrSkip();

        try {
            $this->conn = \App\Factory\EntityManagerFactory::getEntityManager()->getConnection();
            $this->conn->fetchOne('SELECT 1');
        } catch (\Throwable $e) {
            $this->markTestSkipped('Database unreachable: ' . $e->getMessage());
        }

        $this->cleanup();
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
    }

    private function cleanup(): void
    {
        $this->conn?->executeStatement('DELETE FROM cults WHERE god_id IN (?,?)',[self::GOD_WITH,self::GOD_WITHOUT]);
        $this->purgePlan($this->conn, self::PLAN);

        foreach ([self::GOD_WITH, self::GOD_WITHOUT, self::FAITHFUL] as $id) {
            BuildingService::deleteEntityRows($this->conn, $id);
        }
    }

    private function seed(): void
    {
        $home = $this->coordsIdOn(self::PLAN, 9, 9);

        foreach ([self::GOD_WITH, self::GOD_WITHOUT] as $god) {
            $this->conn->executeStatement(
                "INSERT INTO players (id, name, race, coords_id, player_type)
                 VALUES (?, ?, 'dieu', ?, 'npc')",
                [$god, 'GmDieu' . abs($god), $home]
            );
        }

        // Each god has one active follower with positive affinity.
        foreach ([self::GOD_WITH, self::GOD_WITHOUT] as $i => $god) {
            $this->conn->executeStatement(
                "INSERT INTO players (id, name, race, coords_id, player_type, godId, pf)
                 VALUES (?, ?, 'nain', ?, 'real', ?, 100)",
                [self::FAITHFUL + $i, 'GmFidele' . $i, $home, $god]
            );
            $this->conn->insert('cults',['god_id'=>$god]);
            $this->conn->insert('player_gods',['god_id'=>$god,'player_id'=>self::FAITHFUL+$i,'affinity'=>5]);
            $this->conn->insert('accounts', ['player_id' => self::FAITHFUL + $i, 'last_login_time' => time()]);
        }

        $this->addAltar(self::GOD_WITH, 0);
    }

    private function addAltar(int $god, int $x): void
    {
        $id = self::FAITHFUL + 5 + $x;
        $coords = $this->coordsIdOn(self::PLAN, $x, 0);
        $this->conn->insert('players', [
            'id'=>$id, 'name'=>'Autel de GmDieu', 'race'=>'altar', 'coords_id'=>$coords,
            'player_type'=>'building', 'godId'=>$god,
        ]);
        $this->conn->insert('entity_cells', [
            'player_id'=>$id, 'coords_id'=>$coords, 'plan'=>self::PLAN,
            'x'=>$x, 'y'=>0, 'z'=>0, 'piece'=>0, 'role'=>'block',
        ]);
    }

    /** @return list<int> */
    private function rankedGods(): array
    {
        return array_column(PantheonService::faithRanking([self::PLAN]), 'id');
    }

    public function testAffinitiesCountInFullForEachGodEvenWithNoFaithPoints(): void
    {
        $this->addAltar(self::GOD_WITHOUT, 1);
        $other = self::FAITHFUL + 1;
        $this->conn->update('players', ['pf'=>0], ['id'=>$other]);
        $this->conn->insert('player_gods', ['god_id'=>self::GOD_WITH, 'player_id'=>$other, 'affinity'=>20]);
        $ranking = PantheonService::faithRanking([self::PLAN]);

        self::assertSame([self::GOD_WITH, self::GOD_WITHOUT], array_column($ranking, 'id'));
        self::assertSame([25, 5], array_column($ranking, 'total_affinity'));
        self::assertSame([2, 1], array_column($ranking, 'followers'));
        self::assertSame($other, $ranking[0]['top_id']);

        $this->conn->update('accounts', ['last_login_time'=>0], ['player_id'=>$other]);
        $active = PantheonService::faithRanking([self::PLAN]);
        self::assertSame([5], array_column($active, 'total_affinity'));
        self::assertSame(self::FAITHFUL, $active[0]['top_id']);
    }

    public function testNeitherNegativeNorZeroAffinityCountsAsAFollower(): void
    {
        $this->conn->insert('player_gods', [
            'god_id'=>self::GOD_WITH, 'player_id'=>self::FAITHFUL + 1, 'affinity'=>-80,
        ]);
        $row = PantheonService::faithRanking([self::PLAN])[0];
        self::assertSame(5, $row['total_affinity']);
        self::assertSame(1, $row['followers']);
        $this->conn->update('player_gods', ['affinity'=>0], ['player_id'=>self::FAITHFUL]);
        self::assertSame([], $this->rankedGods());
    }

    public function testTiesUseTheNamesOfFollowersAndGods(): void
    {
        $this->addAltar(self::GOD_WITHOUT, 1);
        $other = self::FAITHFUL + 1;
        $this->conn->update('players', ['name'=>'Zeno', 'pf'=>500], ['id'=>self::FAITHFUL]);
        $this->conn->update('players', ['name'=>'Alba', 'pf'=>0], ['id'=>$other]);
        $this->conn->insert('player_gods', ['god_id'=>self::GOD_WITH, 'player_id'=>$other, 'affinity'=>5]);
        $this->conn->update('player_gods', ['affinity'=>10], ['god_id'=>self::GOD_WITHOUT]);
        $ranking = PantheonService::faithRanking([self::PLAN]);

        self::assertSame([10, 10], array_column($ranking, 'total_affinity'));
        self::assertSame([self::GOD_WITH, self::GOD_WITHOUT], array_column($ranking, 'id'));
        self::assertSame('Alba', $ranking[0]['top_name']);
        self::assertSame($other, $ranking[0]['top_id']);
    }

    public function testAGodWithAnAltarRanksAndOneWithoutDoesNot(): void
    {
        $this->assertSame([self::GOD_WITH], $this->rankedGods());
    }

    /** Consecration is what makes a god rank: give the altar away, it moves. */
    public function testConsecratingAnAltarMovesTheGodIntoTheRanking(): void
    {
        $this->conn->executeStatement(
            "UPDATE players SET godId = ? WHERE race = 'altar' AND godId = ?",
            [self::GOD_WITHOUT, self::GOD_WITH]
        );

        $this->assertSame([self::GOD_WITHOUT], $this->rankedGods());
    }

    /** A naked altar belongs to nobody, so it lifts nobody into the ranking. */
    public function testANakedAltarRanksNoOne(): void
    {
        $this->conn->executeStatement("UPDATE players SET godId = 0 WHERE race = 'altar' AND godId = ?", [self::GOD_WITH]);

        $this->assertSame([], $this->rankedGods());
    }
}
