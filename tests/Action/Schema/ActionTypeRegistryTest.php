<?php

namespace Tests\Action\Schema;

use App\Action\CurseSpellAction;
use App\Action\HealAction;
use App\Action\MeleeAction;
use App\Action\StealAction;
use App\Service\Action\ActionTypeRegistry;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('action-schema')]
class ActionTypeRegistryTest extends TestCase
{
    public function testAssignableTypesIncludeConcreteAndAbstractGroupingTypes(): void
    {
        $types = (new ActionTypeRegistry())->assignableTypes();

        $this->assertArrayHasKey('attack', $types);   // abstract grouping parent
        $this->assertArrayHasKey('melee', $types);    // concrete
        $this->assertArrayHasKey('steal', $types);
        $this->assertArrayNotHasKey('', $types);      // the Action root is excluded
    }

    public function testActionInheritsItsConcreteThenAbstractTypeKeys(): void
    {
        // MeleeAction extends AttackAction extends Action.
        $keys = (new ActionTypeRegistry())->typeKeysForAction(new MeleeAction());

        $this->assertSame(['melee', 'attack'], $keys);
    }

    public function testActionWithNoAbstractParentResolvesToItselfOnly(): void
    {
        // StealAction extends Action directly.
        $keys = (new ActionTypeRegistry())->typeKeysForAction(new StealAction());

        $this->assertSame(['steal'], $keys);
    }

    public function testConcreteTypesLeaveOutTheAbstractGroupingTypes(): void
    {
        $types = (new ActionTypeRegistry())->concreteTypes();

        $this->assertArrayHasKey('melee', $types);
        $this->assertArrayNotHasKey('attack', $types);
    }

    public function testAnActionIsOfItsTypeAndOfEveryTypeAboveIt(): void
    {
        $registry = new ActionTypeRegistry();

        $this->assertTrue($registry->isA(new MeleeAction(), 'melee'));
        $this->assertTrue($registry->isA(new MeleeAction(), 'attack'));
        $this->assertTrue($registry->isA(new HealAction(), 'buff'));
        $this->assertFalse($registry->isA(new CurseSpellAction(), 'spell')); // a sibling, not a child
        $this->assertFalse($registry->isA(new MeleeAction(), 'distance'));
    }

    public function testATypeWithItsDescendants(): void
    {
        $registry = new ActionTypeRegistry();

        $this->assertSame(['buff', 'heal'], $registry->withDescendants('buff'));
        $this->assertSame(['dig', 'search'], $registry->withDescendants('search'));
        $this->assertSame(['rest'], $registry->withDescendants('rest'));
    }
}
