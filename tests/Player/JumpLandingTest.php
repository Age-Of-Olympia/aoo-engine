<?php

namespace Tests\Player;

use App\Action\ActionResults;
use App\Action\Condition\ComputeCondition;
use App\Action\Condition\ConditionObject;
use App\Action\Condition\ConditionResult;
use App\Action\OutcomeInstruction\LifeLossOutcomeInstruction;
use App\Entity\Action;
use App\Entity\ActionCondition;
use App\Entity\ActionOutcome;
use App\Enum\RollDefense;
use App\Enum\RollReach;
use App\View\ActionResultsView;
use Classes\Player;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Action\Mock\ScriptedDice;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** After a jump attack, a landing roll below its threshold costs the missing points in PV: at most one per cell jumped, plus the malus of the obstacles crossed. */
#[Group('action')]
class JumpLandingTest extends LegacyPlayerFixtureTestCase
{
    /** @return array<string, array{int, int, int, int, 4?: int}> distance, landing roll, crossed character malus, PV lost, obstacle malus */
    public static function landings(): array
    {
        return [
            'on the threshold (6 at two cells)' => [2, 6, 0, 0],
            'two points short' => [2, 4, 0, 2],
            'a crossed character weighs on the landing' => [2, 7, 2, 1],
            'the distance malus does not weigh on it (threshold 10 at three cells)' => [3, 10, 0, 0],
            'one point short at three cells' => [3, 9, 0, 1],
            'far below, one PV per cell jumped at most' => [3, 1, 10, 3],
            'two obstacles raise the maximum by their malus' => [3, 1, 10, 13, 10],
            'an obstacle costs nothing on a good landing' => [2, 11, 0, 0, 5],
            'eight cells over six obstacles' => [8, 23, 0, 38, 30],
        ];
    }

    #[DataProvider('landings')]
    public function testAMissedLandingCostsTheMissingPoints(int $distance, int $landing, int $characterMalus, int $lost, int $obstacleMalus = 0): void
    {
        $jumper = $this->jumper();
        $before = $jumper->getRemaining('pv');

        $result = $this->attack($jumper, $distance, [[200], [1], [$landing]], $characterMalus, obstacleMalus: $obstacleMalus);

        $this->assertTrue($result->isSuccess());
        $this->assertSame($before - $lost, $jumper->getRemaining('pv'));
        $this->assertStringContainsString(
            $lost === 0 ? 'se réceptionne parfaitement' : 'se réceptionne mal et perd ' . $lost . ' PV en tombant',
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
        $this->assertStringContainsString(
            'se réceptionne mal et perd 2 PV en tombant (réception : 4, minimum 6).',
            implode(' ', array_map('strval', $result->getConditionFailureMessages()))
        );
    }

    public function testAMissedAttackWithAGoodLandingHurtsNobody(): void
    {
        $jumper = $this->jumper();
        $before = $jumper->getRemaining('pv');

        $result = $this->attack($jumper, 2, [[1], [50], [6]]);

        $this->assertSame($before, $jumper->getRemaining('pv'));
        $this->assertStringContainsString(
            'se réceptionne parfaitement',
            implode(' ', array_map('strval', $result->getConditionFailureMessages()))
        );
    }

    public function testTheLandingIsReadWithTheActionDetailsHidden(): void
    {
        $result = $this->attack($this->jumper(), 2, [[1], [50], [4]]);

        $html = (new ActionResultsView(new ActionResults(false, false, [$result], [], [], [], [])))->getActionResults();
        [$shown, $details] = explode('<div class="action-details">', $html);

        $this->assertStringContainsString('se réceptionne mal et perd 2 PV', $shown);
        $this->assertStringContainsString('Jet de réception', $details);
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
    private function attack(Player $jumper, int $distance, array $rolls, int $characterMalus = 0, bool $jump = true, int $obstacleMalus = 0): ConditionResult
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
        $rolled->setObstacleMalus($obstacleMalus);

        return (new ComputeCondition(new ScriptedDice($rolls), RollDefense::Melee, RollReach::Melee))
            ->check($jumper, $target, $condition, $rolled);
    }
}
