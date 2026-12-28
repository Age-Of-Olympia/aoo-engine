<?php

namespace Tests\Board;

use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\EntityCellService;
use App\Service\Map\Step\StepQuestion;
use App\Service\Map\Step\StepRequest;
use App\Service\Map\Step\StepService;
use App\Service\Map\Step\StepStatus;
use App\Service\Map\TriggerRequirements;
use Classes\Player;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** A step, as go.php took it: refusals, triggers, cost, footprint, and a transaction that undoes a refused step. */
#[Group('database')]
class StepServiceTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_step';
    private const OTHER_PLAN = 'test_step_far';

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::PLAN, self::OTHER_PLAN] as $plan) {
            $this->purgePlan($this->link, $plan);
            // A plan with a row: steps cost a movement there
            $this->link->insert('plans', ['slug' => $plan, 'name' => $plan]);
        }
    }

    protected function tearDown(): void
    {
        // Kept: the parent lets go of its own
        $link = $this->link;
        Modules::reset();
        // The characters first: purgePlan removes entities, not real players
        parent::tearDown();
        foreach ([self::PLAN, self::OTHER_PLAN] as $plan) {
            $this->purgePlan($link, $plan);
        }
    }

    private function walker(int $x = 0, int $y = 0, int $z = 0): Player
    {
        $id = (int) $this->createRealPlayer('GmStepWalker')->id;
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, $x, $y, $z), $id]);
        (new EntityCellService($this->link))->syncCells($id);

        return $this->loadedCharacter($id);
    }

    private function step(Player $walker, int $x, int $y, mixed ...$answers): \App\Service\Map\Step\StepResult
    {
        return (new StepService())->step($this->loadedCharacter((int) $walker->id), new StepRequest($x, $y, ...$answers));
    }

    /** @return array{int, int, int, string} */
    private function whereIs(Player $walker): array
    {
        $cell = $this->link->fetchAssociative('SELECT c.x, c.y, c.z, c.plan FROM players p JOIN coords c ON c.id = p.coords_id WHERE p.id = ?', [$walker->id]);

        return [(int) $cell['x'], (int) $cell['y'], (int) $cell['z'], (string) $cell['plan']];
    }

    private function movesLeft(Player $walker): int
    {
        return $this->loadedCharacter((int) $walker->id)->getRemaining('mvt');
    }

    private function trigger(string $name, string $params, int $x, int $y): void
    {
        $this->link->insert('map_triggers', ['name' => $name, 'params' => $params, 'coords_id' => $this->coordsIdOn(self::PLAN, $x, $y)]);
    }

    public function testAStepMovesThePlayerForOneMovementAndLeavesAFootprintPointingThere(): void
    {
        $walker = $this->walker();
        $moves = $this->movesLeft($walker);

        $result = $this->step($walker, 1, 0);

        $this->assertSame(StepStatus::Moved, $result->status);
        $this->assertSame([1, 0, 0, self::PLAN], $this->whereIs($walker));
        $this->assertSame($moves - 1, $this->movesLeft($walker));
        $this->assertSame('trace_pas_e', $this->link->fetchOne('SELECT name FROM map_marks WHERE coords_id = ? AND player_id = ?', [$this->coordsIdOn(self::PLAN, 0, 0), $walker->id]));
    }

    public function testNoMovementLeftAndAFarCellAreRefused(): void
    {
        $walker = $this->walker();
        $this->assertSame(StepStatus::Invalid, $this->step($walker, 2, 0)->status, 'two cells away');

        $this->link->executeStatement("INSERT INTO players_bonus (player_id, name, n) VALUES (?, 'mvt', -99) ON DUPLICATE KEY UPDATE n = -99", [$walker->id]);
        $result = $this->step($walker, 1, 0);

        $this->assertSame(StepStatus::Refused, $result->status);
        $this->assertSame('Pas assez de Mouvements.', $result->message);
        $this->assertSame([0, 0, 0, self::PLAN], $this->whereIs($walker));
    }

    public function testACellTakenByAnotherCharacterRefusesTheStepAndCostsNothing(): void
    {
        $walker = $this->walker();
        $this->walker(1, 0);
        $moves = $this->movesLeft($walker);

        $result = $this->step($walker, 1, 0);

        $this->assertSame(StepStatus::Refused, $result->status);
        $this->assertNotSame('', $result->message);
        $this->assertSame([0, 0, 0, self::PLAN], $this->whereIs($walker));
        $this->assertSame($moves, $this->movesLeft($walker));
    }

    public function testATeleporterSendsTheStepToItsDestination(): void
    {
        $walker = $this->walker();
        $this->coordsIdOn(self::OTHER_PLAN, 5, 5);
        $this->trigger('tp', '5,5,0,' . self::OTHER_PLAN, 1, 0);

        $this->assertSame(StepStatus::Moved, $this->step($walker, 1, 0)->status);
        $this->assertSame(self::OTHER_PLAN, $this->whereIs($walker)[3]);
    }

    /** What the editor accepts (TriggerParams), the game reads the same way. */
    #[\PHPUnit\Framework\Attributes\TestWith(['5,5,-,-', self::PLAN])]
    #[\PHPUnit\Framework\Attributes\TestWith(['5, 5, 0, ' . self::OTHER_PLAN, self::OTHER_PLAN])]
    public function testATeleporterReadsADashAsHereAndIgnoresSpaces(string $params, string $plan): void
    {
        $walker = $this->walker();
        $this->coordsIdOn($plan, 5, 5);
        $this->trigger('tp', $params, 1, 0);

        $result = $this->step($walker, 1, 0);
        $this->assertSame(StepStatus::Moved, $result->status, $result->message);
        $this->assertSame($plan, $this->whereIs($walker)[3]);
    }

    public function testStillWaterWithARodInHandAsksToFishAndPrintsNothing(): void
    {
        $walker = $this->walker();
        $pond = $this->coordsIdOn(self::PLAN, 1, 0);
        $this->link->insert('map_elements', ['name' => 'eau', 'coords_id' => $pond, 'endTime' => 0]);
        $this->link->insert('players_items', [
            'player_id' => $walker->id,
            'item_id' => (int) $this->link->fetchOne("SELECT id FROM items WHERE name = 'canne_a_peche'"),
            'n' => 1,
            'equiped' => 'main1',
            'slot' => '',
        ]);

        // Printed, it would spoil the JSON of a step already taken
        $this->expectOutputString('');
        $this->assertTrue($this->step($walker, 1, 0)->fishBites);
        $this->assertFalse($this->step($walker, 2, 0)->fishBites, 'dry land');
    }

    public function testATriggerWhoseCodeIsGoneLetsTheStepThrough(): void
    {
        $walker = $this->walker();
        // `altar` was retired when altars became buildings: a placed one must not stop anyone
        $this->trigger('altar', '', 1, 0);
        $log = (string) tempnam(sys_get_temp_dir(), 'step');
        $previousLog = ini_set('error_log', $log);
        try {
            $result = $this->step($walker, 1, 0);
        } finally {
            ini_set('error_log', (string) $previousLog);
        }

        $this->assertSame(StepStatus::Moved, $result->status);
        $this->assertSame([1, 0, 0, self::PLAN], $this->whereIs($walker));
        $this->assertStringContainsString('déclencheur sans consommateur, ignoré : altar', (string) file_get_contents($log), 'left for someone to remove it');
        unlink($log);
    }

    public function testARefusingTriggerUndoesWhatTheTriggersBeforeItDid(): void
    {
        $walker = $this->walker();
        $this->link->executeStatement("INSERT INTO players_bonus (player_id, name, n) VALUES (?, 'pv', -5) ON DUPLICATE KEY UPDATE n = -5", [$walker->id]);
        // Newest first: `restore` heals, then `need` refuses the step
        $this->trigger('need', 'rank:99', 1, 0);
        $this->trigger('restore', '', 1, 0);

        $result = $this->step($walker, 1, 0);

        $this->assertSame(StepStatus::Refused, $result->status);
        $this->assertSame(TriggerRequirements::REFUSAL, $result->message);
        $this->assertSame(-5, (int) $this->link->fetchOne("SELECT n FROM players_bonus WHERE player_id = ? AND name = 'pv'", [$walker->id]), 'the healing is undone');
        $this->assertSame([0, 0, 0, self::PLAN], $this->whereIs($walker));
    }

    /** Floor under the walker at z 1, none on the cell east of it, grass at z 0 below. */
    private function walkerByAHole(): Player
    {
        $this->link->insert('map_tiles', ['name' => 'test_dalle', 'coords_id' => $this->coordsIdOn(self::PLAN, 0, 0, 1)]);
        $this->link->insert('map_tiles', ['name' => 'test_herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, 1, 0, 0)]);
        $walker = $this->walker(0, 0, 1);
        $this->coordsIdOn(self::PLAN, 1, 0, 1);

        return $walker;
    }

    public function testWithoutFallsAHoleAboveTheSurfaceNeedsWings(): void
    {
        Modules::force(Module::LevelFalls, false);
        $walker = $this->walkerByAHole();

        $result = $this->step($walker, 1, 0);

        $this->assertSame(StepStatus::Refused, $result->status);
        $this->assertSame('Il faut pouvoir voler pour accéder à ce lieu.', $result->message);
    }

    public function testAHoleAboveTheSurfaceAsksBeforeTheJump(): void
    {
        Modules::force(Module::LevelFalls, true);
        $walker = $this->walkerByAHole();

        $result = $this->step($walker, 1, 0);

        $this->assertSame(StepStatus::Asks, $result->status);
        $this->assertSame(StepQuestion::JUMP, $result->question?->field);
        $this->assertStringContainsString('tomber de 1 niveau', $result->question->text);
        $this->assertSame([0, 0, 1, self::PLAN], $this->whereIs($walker), 'nothing happens before the answer');
    }
}
