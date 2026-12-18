<?php

namespace Tests\Player;

use App\Service\MapElementService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** On a plan with free moves, a walker leaves only its last footsteps behind. */
#[Group('database')]
class FootstepsKeptTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_footsteps_kept';

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeFixtures();
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN, 'free_moves' => 1]);
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
        parent::tearDown();
    }

    private function removeFixtures(): void
    {
        $this->link->executeStatement('DELETE m FROM map_marks m JOIN coords c ON c.id = m.coords_id WHERE c.plan = ?', [self::PLAN]);
        $this->purgePlan($this->link, self::PLAN);
    }

    public function testOnlyTheWalkersNewestFootstepsStay(): void
    {
        $marks = new MapElementService();
        $walker = (int) $this->createRealPlayer('GmTrace')->id;
        $other = (int) $this->createRealPlayer('GmAutre')->id;
        foreach (range(0, 11) as $x) {
            $marks->putMark('trace_pas_e', $this->coordsIdOn(self::PLAN, $x, 0, 0), 1, $walker);
        }
        // Back over the first cell: laid again, it is the newest
        $marks->putMark('trace_pas_e', $this->coordsIdOn(self::PLAN, 0, 0, 0), 1, $walker);
        $marks->putMark('trace_pas_e', $this->coordsIdOn(self::PLAN, 0, 1, 0), 1, $other);
        $marks->putMark('drapeau', $this->coordsIdOn(self::PLAN, 1, 1, 0), 1);

        $marks->keepLastFootsteps($walker, self::PLAN, 10);

        $left = $this->link->fetchFirstColumn(
            'SELECT c.x FROM map_marks m JOIN coords c ON c.id = m.coords_id WHERE m.player_id = ? ORDER BY c.x',
            [$walker]
        );
        $this->assertSame([0, 3, 4, 5, 6, 7, 8, 9, 10, 11], array_map('intval', $left));
        $this->assertSame(2, (int) $this->link->fetchOne(
            'SELECT COUNT(*) FROM map_marks m JOIN coords c ON c.id = m.coords_id WHERE c.plan = ? AND (m.player_id = ? OR m.player_id IS NULL)',
            [self::PLAN, $other]
        ), 'another walker\'s footstep and the flag stay');
    }
}
