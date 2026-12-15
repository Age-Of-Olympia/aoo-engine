<?php

namespace Tests\Action\Schema;

use App\Action\OutcomeInstruction\LifeLossOutcomeInstruction;
use App\Entity\Action;
use App\Entity\ActionOutcome;
use App\Entity\OutcomeInstruction;
use App\Enum\OutcomeTrigger;
use App\Service\Action\ActionOutcomeEditService;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[Group('action-schema')]
class ActionOutcomeEditServiceTest extends TestCase
{
    private function entityManager(): EntityManagerInterface&MockObject
    {
        return $this->createMock(EntityManagerInterface::class);
    }

    public function testAddOutcomeLinksAndPersistsAnOutcome(): void
    {
        $action = $this->createMock(Action::class);
        $action->expects($this->once())->method('addOutcome')->with($this->isInstanceOf(ActionOutcome::class));

        $em = $this->entityManager();
        $em->method('find')->willReturn($action);
        $em->expects($this->once())->method('persist')->with($this->isInstanceOf(ActionOutcome::class));
        $em->expects($this->once())->method('flush');

        $outcome = (new ActionOutcomeEditService($em))->addOutcome(2, OutcomeTrigger::Failure);

        $this->assertSame(OutcomeTrigger::Failure, $outcome->getTrigger());
    }

    public function testAddInstructionInstantiatesTheStiSubclassForTheType(): void
    {
        $outcome = $this->createMock(ActionOutcome::class);
        $outcome->method('getInstructions')->willReturn(new ArrayCollection());
        $outcome->expects($this->once())->method('addInstruction')->with($this->isInstanceOf(OutcomeInstruction::class));

        $em = $this->entityManager();
        $em->method('find')->willReturn($outcome);
        $em->expects($this->once())->method('persist')->with($this->isInstanceOf(LifeLossOutcomeInstruction::class));
        $em->expects($this->once())->method('flush');

        $instruction = (new ActionOutcomeEditService($em))->addInstruction(3, 'lifeloss');

        $this->assertInstanceOf(LifeLossOutcomeInstruction::class, $instruction);
        $this->assertSame([], $instruction->getParameters());
    }

    public function testAddInstructionRejectsAnUnknownType(): void
    {
        $em = $this->entityManager();
        $em->method('find')->willReturn($this->createMock(ActionOutcome::class));
        $em->expects($this->never())->method('persist');

        $this->expectException(\InvalidArgumentException::class);
        (new ActionOutcomeEditService($em))->addInstruction(3, 'notarealtype');
    }

    public function testRemoveOutcomeDetachesFromItsActionForOrphanRemoval(): void
    {
        $action = $this->createMock(Action::class);
        $outcome = $this->createMock(ActionOutcome::class);
        $outcome->method('getAction')->willReturn($action);
        $action->expects($this->once())->method('removeOutcome')->with($outcome);

        $em = $this->entityManager();
        $em->method('find')->willReturn($outcome);
        $em->expects($this->never())->method('remove');
        $em->expects($this->once())->method('flush');

        (new ActionOutcomeEditService($em))->removeOutcome(5);
    }

    public function testRemoveInstructionDetachesFromItsOutcomeForOrphanRemoval(): void
    {
        $outcome = $this->createMock(ActionOutcome::class);
        $instruction = $this->createMock(OutcomeInstruction::class);
        $instruction->method('getOutcome')->willReturn($outcome);
        $outcome->expects($this->once())->method('removeInstruction')->with($instruction);

        $em = $this->entityManager();
        $em->method('find')->willReturn($instruction);
        $em->expects($this->once())->method('flush');

        (new ActionOutcomeEditService($em))->removeInstruction(9);
    }

    public function testRejectsAddingToAMissingOutcome(): void
    {
        $em = $this->entityManager();
        $em->method('find')->willReturn(null);
        $em->expects($this->never())->method('persist');

        $this->expectException(\InvalidArgumentException::class);
        (new ActionOutcomeEditService($em))->addInstruction(404, 'lifeloss');
    }

    public function testAddTypeOutcomeBelongsToTheTypeAlone(): void
    {
        $em = $this->entityManager();
        $em->expects($this->once())->method('persist');

        $outcome = (new ActionOutcomeEditService($em))->addTypeOutcome('attack', OutcomeTrigger::Always);

        $this->assertSame('attack', $outcome->getTypeKey());
        $this->assertNull($outcome->getAction());
        $this->assertSame(OutcomeTrigger::Always, $outcome->getTrigger());
    }

    public function testAddTypeOutcomeRejectsAnUnknownType(): void
    {
        $em = $this->entityManager();
        $em->expects($this->never())->method('persist');

        $this->expectException(\InvalidArgumentException::class);
        (new ActionOutcomeEditService($em))->addTypeOutcome('definitelynotatype', OutcomeTrigger::Always);
    }

    /**
     * @return array<string, array{string|null, string|null}> [owner type of the outcome, type being edited]
     */
    public static function foreignOwners(): array
    {
        return [
            'the workbench on a type outcome' => ['attack', null],
            'a type page on an action outcome' => [null, 'attack'],
            'a type page on another type' => ['melee', 'attack'],
        ];
    }

    #[DataProvider('foreignOwners')]
    public function testAPageCannotTouchAnOutcomeItDoesNotEdit(?string $owner, ?string $editedType): void
    {
        $outcome = (new ActionOutcome())->setTypeKey($owner);
        $instruction = new LifeLossOutcomeInstruction();
        $outcome->addInstruction($instruction);

        $em = $this->entityManager();
        $em->method('find')->willReturnCallback(
            static fn (string $class): object => $class === ActionOutcome::class ? $outcome : $instruction
        );
        $em->expects($this->never())->method('flush');
        $service = new ActionOutcomeEditService($em);

        $refused = 0;
        foreach ([
            static fn () => $service->removeOutcome(1, $editedType),
            static fn () => $service->addInstruction(1, 'lifeloss', $editedType),
            static fn () => $service->removeInstruction(1, $editedType),
        ] as $edit) {
            try {
                $edit();
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }

        $this->assertSame(3, $refused);
        $this->assertCount(1, $outcome->getInstructions());
    }
}
