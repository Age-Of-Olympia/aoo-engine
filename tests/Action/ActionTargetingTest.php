<?php

namespace Tests\Action;

use App\Entity\Action;
use App\Entity\ActionCondition;
use App\Entity\ActionOutcome;
use App\Enum\OutcomeTarget;
use App\Enum\OutcomeTrigger;
use App\Service\Action\ActionTargeting;
use PHPUnit\Framework\TestCase;

final class ActionTargetingTest extends TestCase
{
    private ActionTargeting $targeting;

    protected function setUp(): void
    {
        $this->targeting = new ActionTargeting();
    }

    public function testABuffForTheTargetIsUsableOnSelfAndOnATarget(): void
    {
        // The "coup précis" case: a support buff castable on yourself or an ally.
        $buff = new Action('buff');
        $buff->addOutcome($this->successOutcome(OutcomeTarget::Target));

        $this->assertSame(ActionTargeting::BOTH, $this->targeting->scopeOf($buff));
        $this->assertTrue($this->targeting->canTargetSelf($buff));
        $this->assertTrue($this->targeting->canTargetOther($buff));
    }

    public function testABuffWithASelfOutcomeStaysSelfOnly(): void
    {
        // The stealth-buff case (camouflage, discrétion): apply_to says self.
        $buff = new Action('buff');
        $buff->addOutcome($this->successOutcome(OutcomeTarget::Self));

        $this->assertSame(ActionTargeting::SELF, $this->targeting->scopeOf($buff));
        $this->assertFalse($this->targeting->canTargetOther($buff));
    }

    public function testAMinimumDistanceKeepsAHealOffItsCaster(): void
    {
        // The "brancardier" case: a heal for others only.
        $heal = new Action('heal');
        $heal->addCondition((new ActionCondition())->setConditionType('RequiresDistance')->setParameters(['min' => 1]));
        $heal->addOutcome($this->successOutcome(OutcomeTarget::Target));

        $this->assertSame(ActionTargeting::TARGET, $this->targeting->scopeOf($heal));
        $this->assertFalse($this->targeting->canTargetSelf($heal));
        $this->assertTrue($this->targeting->canTargetOther($heal));
    }

    public function testABuffForStructuresIsNotUsableOnSelf(): void
    {
        // The "consacrer" case: it blesses an altar.
        $buff = new Action('buff');
        $buff->addCondition($this->targetType(['structure']));
        $buff->addOutcome($this->successOutcome(OutcomeTarget::Target));

        $this->assertSame(ActionTargeting::TARGET, $this->targeting->scopeOf($buff));
    }

    public function testHealWithASelfSuccessOutcomeTargetsSelf(): void
    {
        $heal = new Action('heal');
        $heal->addOutcome($this->successOutcome(OutcomeTarget::Self));

        $this->assertSame(ActionTargeting::SELF, $this->targeting->scopeOf($heal));
    }

    public function testAFailureOutcomeOnSelfDoesNotMakeAnAttackSelfTargetable(): void
    {
        // The "attaque sautée" case: target damage on success, self-damage on a
        // missed jump. The failure outcome must not add self-aim.
        $attack = new Action('melee');
        $attack->addOutcome($this->successOutcome(OutcomeTarget::Target));
        $attack->addOutcome((new ActionOutcome())->setApplyTo(OutcomeTarget::Self)->setTrigger(OutcomeTrigger::Failure));

        $this->assertSame(ActionTargeting::TARGET, $this->targeting->scopeOf($attack));
        $this->assertFalse($this->targeting->canTargetSelf($attack));
    }

    public function testOnlySelfSuccessOutcomesIsSelf(): void
    {
        $action = new Action('melee');
        $action->addOutcome($this->successOutcome(OutcomeTarget::Self));

        $this->assertSame(ActionTargeting::SELF, $this->targeting->scopeOf($action));
    }

    public function testAnAttackThatAlsoHelpsItsCasterStillAimsAtOthersOnly(): void
    {
        $action = new Action('melee');
        $action->addOutcome($this->successOutcome(OutcomeTarget::Self));
        $action->addOutcome($this->successOutcome(OutcomeTarget::Target));

        $this->assertSame(ActionTargeting::TARGET, $this->targeting->scopeOf($action));
    }

    public function testNoSuccessOutcomesIsNoneForANonBuff(): void
    {
        // A no-success-outcome, non-buff action (e.g. a technique modifier) must
        // not surface a button anywhere.
        $this->assertSame(ActionTargeting::NONE, $this->targeting->scopeOf(new Action('melee')));
        $this->assertFalse($this->targeting->canTargetSelf(new Action('melee')));
        $this->assertFalse($this->targeting->canTargetOther(new Action('melee')));
    }

    public function testABuffWithNoSuccessOutcomesFallsBackToSelf(): void
    {
        // Missing data, not an override: a buff row with no success outcomes yet
        // still acts on its caster.
        $this->assertSame(ActionTargeting::SELF, $this->targeting->scopeOf(new Action('buff')));
    }

    public function testASelfOnlyTargetTypeIsShownOnTheCastersCard(): void
    {
        // Discrétion, exploration: TargetType self names no entity kind.
        $buff = new Action('buff');
        $buff->addOutcome($this->successOutcome(OutcomeTarget::Self));
        $buff->addCondition($this->targetType(['self']));

        $this->assertTrue($this->targeting->canTargetSelf($buff));
        $this->assertTrue($this->targeting->canTargetEntity($buff, 'real'));
    }

    public function testACharacterTargetTypeStillKeepsStructuresOut(): void
    {
        $buff = new Action('buff');
        $buff->addCondition($this->targetType(['character']));

        $this->assertTrue($this->targeting->canTargetEntity($buff, 'real'));
        $this->assertFalse($this->targeting->canTargetEntity($buff, 'building'));
    }

    /** @param list<string> $allowed */
    private function targetType(array $allowed): ActionCondition
    {
        return (new ActionCondition())->setConditionType('TargetType')->setParameters(['allowed' => $allowed]);
    }

    private function successOutcome(OutcomeTarget $applyTo): ActionOutcome
    {
        return (new ActionOutcome())->setApplyTo($applyTo)->setTrigger(OutcomeTrigger::Success);
    }
}
