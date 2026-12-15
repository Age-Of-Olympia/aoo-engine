<?php

namespace Tests\Action;

use App\Action\MeleeAction;
use App\Entity\ActionOutcome;
use App\Enum\OutcomeTrigger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('action-outcome')]
class OutcomeTriggerTest extends TestCase
{
    public function testAnActionRunsTheOutcomesOfItsResultAndTheAlwaysOnes(): void
    {
        $action = new MeleeAction();
        foreach (OutcomeTrigger::cases() as $trigger) {
            $action->addOutcome((new ActionOutcome())->setTrigger($trigger));
        }
        $triggersOn = static fn (bool $success): array => array_values(
            $action->getOnSuccessOutcomes($success)->map(static fn (ActionOutcome $o): OutcomeTrigger => $o->getTrigger())->toArray()
        );

        $this->assertSame([OutcomeTrigger::Success, OutcomeTrigger::Always], $triggersOn(true));
        $this->assertSame([OutcomeTrigger::Failure, OutcomeTrigger::Always], $triggersOn(false));
    }
}
