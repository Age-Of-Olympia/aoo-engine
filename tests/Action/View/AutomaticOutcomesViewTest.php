<?php

namespace Tests\Action\View;

use App\Action\OutcomeInstruction\ApplyStatusOutcomeInstruction;
use App\Entity\ActionOutcome;
use App\Enum\OutcomeTarget;
use App\Enum\OutcomeTrigger;
use App\View\Action\AutomaticOutcomesView;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('action-schema')]
class AutomaticOutcomesViewTest extends TestCase
{
    public function testRendersTheOutcomeItsParamsAndAReadOnlyBadge(): void
    {
        $instruction = new ApplyStatusOutcomeInstruction();
        $instruction->setParameters(['adrenaline' => true, 'duration' => 3]);
        $outcome = (new ActionOutcome())
            ->setApplyTo(OutcomeTarget::Self)
            ->setTrigger(OutcomeTrigger::Always)
            ->addInstruction($instruction);

        $html = (new AutomaticOutcomesView())->render([$outcome]);

        foreach (['applystatus', 'adrenaline', 'true', '3', 'hérité du type', 'sur soi', 'toujours'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
    }

    public function testRendersNothingWithoutAnOutcome(): void
    {
        $this->assertSame('', (new AutomaticOutcomesView())->render([]));
    }
}
