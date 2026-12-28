<?php

namespace Tests\Player;

use App\Action\Condition\ComputeCondition;
use App\Action\Condition\ConditionObject;
use App\Action\Condition\ConditionResult;
use App\Action\OutcomeInstruction\LifeLossOutcomeInstruction;
use App\Entity\Action;
use App\Entity\ActionCondition;
use App\Entity\ActionOutcome;
use App\Enum\RollDefense;
use App\Enum\RollReach;
use Classes\Player;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Action\Mock\ScriptedDice;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** After a jump attack, a landing roll below its threshold costs the missing points in PV. */
#[Group('action')]
class JumpLandingTest extends LegacyPlayerFixtureTestCase
{
    /** @return array<string, array{int, int, int, int}> distance, landing roll, crossed character malus, PV lost */
    public static function landings(): array
    {
        return [
            'on the threshold (6 at two cells)' => [2, 6, 0, 0],
            'two points short' => [2, 4, 0, 2],
            'a crossed character weighs on the landing' => [2, 7, 2, 1],
            'the distance malus too (6, threshold 10 at three cells)' => [3, 13, 0, 3],
        ];
    }

    #[DataProvider('landings')]
    public function testAMissedLandingCostsTheMissingPoints(int $distance, int $landing, int $characterMalus, int $lost): void
    {
        $jumper = $this->jumper();
        $before = $jumper->getRemaining('pv');

        $result = $this->attack($jumper, $distance, [[50], [1], [$landing]], $characterMalus);

        $this->assertTrue($result->isSuccess());
        $this->assertSame($before - $lost, $jumper->getRemaining('pv'));
        $this->assertStringContainsString(
            $lost === 0 ? 'se réceptionne parfaitement' : 'perd ' . $lost . ' PV en tombant',
            implode(' ', array_map('strval', $result->getConditionSuccessMessages()))
        );
    }

    public function testAMissedAttackStillLands(): void
    {
        $jumper = $this->jumper();
        $before = $jumper->getRemaining('pv');

        $result = $this->attack($jumper, 2, [[1], [50], [4]]);

        $this->assertFalse($result->isSuccess());
        $this->assertSame($before - 2, $jumper->getRemaining('pv'));
    }

    public function testAnOrdinaryBlowRollsNoLanding(): void
    {
        $jumper = $this->jumper();
        $before = $jumper->getRemaining('pv');

        // A third roll would exhaust the dice and throw.
        $this->attack($jumper, 2, [[50], [1]], jump: false);

        $this->assertSame($before, $jumper->getRemaining('pv'));
    }

    private function jumper(): Player
    {
        [$x, $y] = $this->farTile();

        return $this->characterAt('GmSauteur', $x, $y);
    }

    /** @param list<list<int>> $rolls attack, defence, then the landing */
    private function attack(Player $jumper, int $distance, array $rolls, int $characterMalus = 0, bool $jump = true): ConditionResult
    {
        $target = $this->characterAt('GmCibleSaut', (int) $jumper->coords->x + $distance, (int) $jumper->coords->y);

        $blow = new LifeLossOutcomeInstruction();
        $blow->setParameters(['saut' => $jump]);
        $outcome = new ActionOutcome();
        $outcome->addInstruction($blow);
        $action = new Action('melee');
        $action->addOutcome($outcome);
        $condition = new ActionCondition();
        $condition->setConditionType('MeleeCompute');
        $condition->setParameters(['actorRollType' => 'cc', 'targetRollType' => 'cc']);
        $condition->setAction($action);

        $rolled = new ConditionObject();
        $rolled->setCharacterMalus($characterMalus);

        return (new ComputeCondition(new ScriptedDice($rolls), RollDefense::Melee, RollReach::Melee))
            ->check($jumper, $target, $condition, $rolled);
    }
}
