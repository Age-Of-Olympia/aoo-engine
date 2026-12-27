<?php

namespace Tests\Various;

use App\Action\Condition\ConditionObject;
use App\Action\OutcomeInstruction\EffectDamageOutcomeInstruction;
use App\Service\Action\ActionSimulationService;
use App\Service\Action\SimulationInput;
use App\Service\ActionService;
use App\Simulation\SimulatedPlayer;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyBootstrapTrait;

class DeflagrationTest extends TestCase
{
    use LegacyBootstrapTrait;

    public function testOnlyRemainingBurnAppliesNextTurn(): void
    {
        $this->bootstrapLegacyOrSkip('actions');
        $spell = (new ActionService())->getActionByName('deflagration');
        self::assertNotNull($spell);
        $instruction = $spell->getOnSuccessOutcomes()->first()->getInstructions()->first();
        self::assertInstanceOf(EffectDamageOutcomeInstruction::class, $instruction);
        $coords = (object) ['x'=>0, 'y'=>0, 'z'=>0, 'plan'=>'gaia'];
        $actor = new SimulatedPlayer(1, [], [], $coords, effects: ['brulure'=>90]);
        foreach ([[2, 0, 1, 1], [7, 0, 3, 4], [8, 1, 3, 4], [7, 5, 0, 4]] as [$burn, $shield, $expected, $remaining]) {
            $target = new SimulatedPlayer(2, [], ['pv'=>100], $coords, effects: ['brulure'=>$burn, 'egide'=>$shield]);
            $context = new ConditionObject();
            $result = $instruction->execute($actor, $target, $context);
            self::assertSame($expected, $result->getTotalDamages());
            self::assertSame($expected, $context->getLifeloss());
            self::assertSame($remaining, $target->getEffectValue('brulure'));
            self::assertSame(90, $actor->getEffectValue('brulure'));
            $rows = [];
            $turn = new \App\Service\TurnProcessingService();
            $losses = new \ReflectionMethod($turn, 'applyTurnLosses');
            $losses->invokeArgs($turn, [$target, &$rows]);
            self::assertSame([['pv', 'Brûlure', '-' . $remaining]], $rows);
        }
    }

    public function testInsufficientBurnBlocksBeforeCosts(): void
    {
        $this->bootstrapLegacyOrSkip('actions');
        $spell = (new ActionService())->getActionByName('deflagration');
        self::assertNotNull($spell);
        foreach ([[], ['brulure'=>1], ['brulure'=>2]] as $effects) {
            $result = (new ActionSimulationService())->simulate($spell, new SimulationInput(
                actorCaracs: ['fm'=>100, 'a'=>3, 'pm'=>15],
                actorRemaining: ['a'=>3, 'pm'=>15],
                distance: 2,
                targetCaracs: ['fm'=>1],
                actorEffects: ['brulure'=>20],
                targetEffects: $effects,
            ));
            self::assertSame(($effects['brulure'] ?? 0) < 2, $result->isBlocked());
            if ($result->isBlocked()) {
                self::assertEmpty($result->getCostsResultsArray());
            }
        }
    }
}
