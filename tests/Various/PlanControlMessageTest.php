<?php

namespace Tests\Various;

use App\Factory\EntityManagerFactory;
use App\Service\AltarControlService;
use App\Service\PlanService;
use Classes\Player;
use Tests\Tutorial\Mock\SuiteDbTransactionTestCase;

/** The line above the minimap and the map: which god controls the plan. */
class PlanControlMessageTest extends SuiteDbTransactionTestCase
{
    private const PLAN = 'plan_test_control';
    private const GOD_ONE = -990901;
    private const GOD_TWO = -990902;

    private int $nextAltar = 990910;

    protected function setUp(): void
    {
        parent::setUp();

        $this->conn->insert('plans', ['slug' => self::PLAN, 'name' => 'Plan de test']);
        PlanService::forget(self::PLAN);
        $cell = $this->cell(0);
        foreach ([self::GOD_ONE => 'Dieu un', self::GOD_TWO => 'Dieu deux'] as $id => $name) {
            $this->conn->insert('players', [
                'id' => $id, 'name' => $name, 'race' => 'dieu', 'player_type' => 'npc',
                'coords_id' => $cell,
            ]);
            $this->conn->insert('cults', ['god_id' => $id]);
        }
    }

    public function testNoConsecratedAltar(): void
    {
        self::assertSame('Aucune divinité ne contrôle ce plan', $this->message());

        $this->altarOf(0);
        self::assertSame('Aucune divinité ne contrôle ce plan', $this->message(), 'a naked altar is neutral');
    }

    public function testOneGodControlsThePlan(): void
    {
        $this->altarOf(self::GOD_ONE);
        $this->altarOf(self::GOD_ONE);
        $this->altarOf(0);

        self::assertSame('Dieu un contrôle ce plan', $this->message());
    }

    public function testTwoGodsContestThePlan(): void
    {
        $this->altarOf(self::GOD_ONE);
        $this->altarOf(self::GOD_TWO);

        self::assertSame('Les divinités sont contestées sur ce plan', $this->message());
    }

    public function testAPlanWhereConsecratingIsForbidden(): void
    {
        $this->forbidConsecrating();

        self::assertSame('Ce plan ne peut pas être contrôlé par une divinité', $this->message());
    }

    /** The ranking counts it for that god, so the map has to say the same. */
    public function testAnAltarCountsEvenWhereConsecratingIsForbidden(): void
    {
        $this->forbidConsecrating();
        $this->altarOf(self::GOD_ONE);

        self::assertSame('Dieu un contrôle ce plan', $this->message());
        self::assertSame(
            [self::GOD_ONE => 1],
            (new AltarControlService())->controlledPlanCountsByGod([self::PLAN])
        );
    }

    private function message(): string
    {
        $actor = $this->createStub(Player::class);
        $actor->coords = (object) ['x' => 0, 'y' => 0, 'z' => 0, 'plan' => self::PLAN];

        return (new AltarControlService())->planControlMessage(self::PLAN, $actor);
    }

    /** Not View::get_coords_id(): it remembers ids that the rollback removes. */
    private function cell(int $x): int
    {
        $this->conn->insert('coords', ['x' => $x, 'y' => 0, 'z' => 0, 'plan' => self::PLAN]);

        return (int) $this->conn->lastInsertId();
    }

    private function altarOf(int $godId): void
    {
        $id = $this->nextAltar++;
        $coordsId = $this->cell($id);
        $this->conn->insert('players', [
            'id' => $id, 'name' => 'Autel', 'race' => 'altar', 'player_type' => 'building',
            'coords_id' => $coordsId, 'godId' => $godId,
        ]);
        $this->conn->insert('entity_cells', [
            'player_id' => $id, 'coords_id' => $coordsId, 'plan' => self::PLAN,
            'x' => $id, 'y' => 0, 'z' => 0, 'piece' => 0, 'role' => 'block',
        ]);
    }

    private function forbidConsecrating(): void
    {
        $this->conn->insert('action_conditions', [
            'action_id' => $this->conn->fetchOne("SELECT id FROM actions WHERE name = 'consacrer'"),
            'conditionType' => 'Plan',
            'parameters' => json_encode(['plan' => self::PLAN]),
            'execution_order' => 99,
            'blocking' => 1,
        ]);
        EntityManagerFactory::getEntityManager()->clear();
    }
}
