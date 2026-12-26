<?php

namespace Tests\Board;

use App\Board\DueTurn;
use App\Service\Map\EntityCellService;
use App\Service\TurnProcessingService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** A turn that fell due starts with the player's next gesture, which tells them so. */
#[Group('database')]
class DueTurnTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_due_turn';

    /** @var array<string, mixed> */
    private array $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = $_SESSION ?? [];
        $this->purgePlan($this->link, self::PLAN);
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN]);
    }

    protected function tearDown(): void
    {
        // Kept: the parent lets go of its own
        $link = $this->link;
        $_SESSION = $this->session;
        parent::tearDown();
        $this->purgePlan($link, self::PLAN);
    }

    /** A character on the plan, its turn due since a minute or in an hour. */
    private function walker(int $turnIn): int
    {
        $id = (int) $this->createRealPlayer('GmDueWalker')->id;
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, 0, 0), $id]);
        $this->link->executeStatement('UPDATE turns SET next_turn_time = ? WHERE player_id = ?', [time() + $turnIn, $id]);
        (new EntityCellService($this->link))->syncCells($id);
        $_SESSION = ['playerId' => $id, 'originalPlayerId' => $id];

        return $id;
    }

    private function nextTurn(int $id): int
    {
        return (int) $this->link->fetchOne('SELECT next_turn_time FROM turns WHERE player_id = ?', [$id]);
    }

    public function testATurnDueStartsAndTellsWhatItGave(): void
    {
        $id = $this->walker(-60);

        $turn = DueTurn::start($id);

        $this->assertGreaterThan(time(), $this->nextTurn($id), 'the turn started');
        $this->assertFalse($turn['died']);
        $this->assertSame(date('d/m/Y à H:i', $this->nextTurn($id)), $turn['next']);
        $this->assertNotEmpty(preg_grep('/^Xp : \+\d+/', $turn['lines']));
        $this->assertSame([], preg_grep('/[<>]/', $turn['lines']), 'text only');
        $this->assertNull(DueTurn::start($id), 'once');
    }

    public function testATurnToComeWaits(): void
    {
        $id = $this->walker(3600);
        $due = $this->nextTurn($id);

        $this->assertNull(DueTurn::start($id));
        $this->assertSame($due, $this->nextTurn($id));
    }

    public function testATurnThatKillsSaysSo(): void
    {
        $deadly = $this->createMock(TurnProcessingService::class);
        $deadly->method('processIfDue')->willReturn((object) ['death' => true]);

        $this->assertTrue(DueTurn::start($this->walker(-60), $deadly)['died']);
    }
}
