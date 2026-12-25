<?php

namespace Tests\Board;

use App\Board\PlayedStep;
use App\Service\Map\EntityCellService;
use App\Service\Map\Step\StepRequest;
use App\Service\Map\Step\StepStatus;
use App\Service\TurnProcessingService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** A turn that fell due starts with the player's next step, which tells them so. */
#[Group('database')]
class PlayedStepTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_played_step';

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

    public function testATurnDueStartsWithTheStep(): void
    {
        $id = $this->walker(-60);

        $played = PlayedStep::take($this->loadedCharacter($id), new StepRequest(1, 0));

        $this->assertSame(StepStatus::Moved, $played->result->status);
        $this->assertGreaterThan(time(), $this->nextTurn($id), 'the turn started');
        $this->assertSame(date('d/m/Y à H:i', $this->nextTurn($id)), $played->turn['next'] ?? null);
        $this->assertNotEmpty(preg_grep('/^Xp : \+\d+/', $played->turn['lines']));
        $this->assertSame([], preg_grep('/[<>]/', $played->turn['lines']), 'text only');
    }

    public function testATurnToComeOrAStepRefusedStartsNothing(): void
    {
        $id = $this->walker(3600);
        $due = $this->nextTurn($id);
        $this->assertNull(PlayedStep::take($this->loadedCharacter($id), new StepRequest(1, 0))->turn);
        $this->assertSame($due, $this->nextTurn($id));

        $late = $this->walker(-60);
        $played = PlayedStep::take($this->loadedCharacter($late), new StepRequest(9, 9));
        $this->assertNotSame(StepStatus::Moved, $played->result->status);
        $this->assertNull($played->turn);
        $this->assertLessThan(time(), $this->nextTurn($late));
    }

    public function testATurnThatKillsEndsTheStepInDeath(): void
    {
        $deadly = $this->createMock(TurnProcessingService::class);
        $deadly->method('processIfDue')->willReturn((object) ['death' => true]);
        $id = $this->walker(-60);

        $this->assertSame(StepStatus::Died, PlayedStep::take($this->loadedCharacter($id), new StepRequest(1, 0), turns: $deadly)->result->status);
    }
}
