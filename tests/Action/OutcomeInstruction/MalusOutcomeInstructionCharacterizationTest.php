<?php

namespace Tests\Action\OutcomeInstruction;

use App\Action\Condition\ConditionObject;
use App\Action\OutcomeInstruction\MalusOutcomeInstruction;
use App\Action\Schema\ActionSchemaCatalog;
use App\Service\Action\ActionParameterValidator;
use Classes\Player;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Action\Mock\PassiveServiceStub;

#[Group('action-outcome')]
class MalusOutcomeInstructionCharacterizationTest extends TestCase
{
    private function player(string $name, PassiveServiceStub $passives): Player&MockObject
    {
        $player = $this->createMock(Player::class);
        $player->data = (object) ['name' => $name];
        $player->playerPassiveService = $passives;

        return $player;
    }

    public function testMalusAppliesToTargetByDefault(): void
    {
        $instruction = new MalusOutcomeInstruction();
        $instruction->setParameters([]);

        $passives = new PassiveServiceStub();
        $actor = $this->player('Actor', $passives);
        $target = $this->player('Target', $passives);

        $actor->expects($this->never())->method('put_malus');
        $target->expects($this->once())->method('put_malus');

        $result = $instruction->execute($actor, $target, new ConditionObject());

        $this->assertStringContainsString('à Target.', $result->getOutcomeSuccessMessages()[0]);
    }

    public function testMalusFollowsAnOutcomeOnTheActor(): void
    {
        $instruction = new MalusOutcomeInstruction();
        $instruction->setOutcome((new \App\Entity\ActionOutcome())->setApplyTo(\App\Enum\OutcomeTarget::Self));

        $passives = new PassiveServiceStub();
        $actor = $this->player('Actor', $passives);
        $target = $this->player('Target', $passives);

        $actor->expects($this->once())->method('put_malus');
        $target->expects($this->never())->method('put_malus');

        $result = $instruction->execute($actor, $target, new ConditionObject());

        $this->assertStringContainsString('à Actor.', $result->getOutcomeSuccessMessages()[0]);
    }

    public function testParametersSavedWithFormDefaultsDealOnlyTheBaseRoll(): void
    {
        $instruction = new MalusOutcomeInstruction();
        $instruction->setParameters((new ActionParameterValidator())->coerce(
            (new ActionSchemaCatalog())->schemaForOutcomeInstruction('malus'),
            []
        ));

        $passives = new PassiveServiceStub();
        $actor = $this->player('Actor', $passives);
        $target = $this->player('Target', $passives);

        $target->expects($this->once())->method('put_malus')
            ->with($this->logicalAnd($this->greaterThanOrEqual(1), $this->lessThanOrEqual(3)));

        $instruction->execute($actor, $target, (new ConditionObject())->setActorRoll(37)->setTargetRoll(15));
    }

    public function testTheReductionIsThePassiveValue(): void
    {
        $instruction = new MalusOutcomeInstruction();
        $instruction->setParameters([]);

        $targetPassives = new PassiveServiceStub();
        $targetPassives->rulePassives = [PassiveServiceStub::rulePassive(\App\Enum\PassiveRule::MalusTakenReduced, 5)];
        $actor = $this->player('Actor', new PassiveServiceStub());
        $target = $this->player('Target', $targetPassives);

        // 1D3 minus 5
        $target->expects($this->once())->method('put_malus')
            ->with($this->logicalAnd($this->greaterThanOrEqual(-4), $this->lessThanOrEqual(-2)));

        $instruction->execute($actor, $target, new ConditionObject());
    }

    public function testRollDifferenceIsFlooredByDivisor(): void
    {
        $instruction = new MalusOutcomeInstruction();

        $this->assertSame(2, $instruction->computeRollDifference(10, 4, 3));
    }

    public function testRollDifferenceNeverGoesNegative(): void
    {
        $instruction = new MalusOutcomeInstruction();

        $this->assertSame(0, $instruction->computeRollDifference(2, 10, 3));
    }

    public function testMalusTotalSumsBaseAndDifference(): void
    {
        $instruction = new MalusOutcomeInstruction();

        $this->assertSame(4, $instruction->computeMalusTotal(2, 2, 0));
    }

    public function testInepuisablePassiveReducesMalusByOne(): void
    {
        $instruction = new MalusOutcomeInstruction();

        $this->assertSame(1, $instruction->computeMalusTotal(2, 0, 1));
    }
}
