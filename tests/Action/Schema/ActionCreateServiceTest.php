<?php

namespace Tests\Action\Schema;

use App\Entity\Action;
use App\Service\Action\ActionCreateService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[Group('action-schema')]
class ActionCreateServiceTest extends TestCase
{
    private function entityManager(): EntityManagerInterface&MockObject
    {
        return $this->createMock(EntityManagerInterface::class);
    }

    public function testCreatesAnActionOfTheRequestedType(): void
    {
        $em = $this->entityManager();
        $em->expects($this->once())->method('persist')->with($this->callback(static fn (Action $action): bool => $action->getType() === 'melee'));
        $em->expects($this->once())->method('flush');

        $action = (new ActionCreateService($em))->create('melee', 'attaquer', 'Attaquer', 3, 'melee');

        $this->assertSame('melee', $action->getType());
        $this->assertSame('attaquer', $action->getName());
        $this->assertSame('Attaquer', $action->getDisplayName());
        $this->assertSame(3, $action->getLevel());
        $this->assertSame('melee', $action->getCategory());
    }

    public function testDisplayNameFallsBackToTheName(): void
    {
        $action = (new ActionCreateService($this->entityManager()))->create('heal', 'soin', '   ', 1);

        $this->assertSame('soin', $action->getDisplayName());
    }

    public function testRejectsAnUnknownType(): void
    {
        $em = $this->entityManager();
        $em->expects($this->never())->method('persist');

        $this->expectException(\InvalidArgumentException::class);
        (new ActionCreateService($em))->create('banana', 'x', 'X', 1);
    }

    public function testRejectsAnEmptyName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ActionCreateService($this->entityManager()))->create('melee', '   ', 'X', 1);
    }

    public function testAvailableTypesLeaveOutTheGroupingTypes(): void
    {
        $types = (new ActionCreateService($this->entityManager()))->availableTypes();

        $this->assertSame('Melee', $types['melee']);
        $this->assertArrayNotHasKey('attack', $types);
    }
}
