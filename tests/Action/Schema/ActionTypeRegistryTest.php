<?php

namespace Tests\Action\Schema;

use App\Entity\Action;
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
        // melee sits under attack.
        $keys = (new ActionTypeRegistry())->typeKeysForAction(new Action('melee'));

        $this->assertSame(['melee', 'attack'], $keys);
    }

    public function testActionWithNoAbstractParentResolvesToItselfOnly(): void
    {
        // steal has no parent.
        $keys = (new ActionTypeRegistry())->typeKeysForAction(new Action('steal'));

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

        $this->assertTrue($registry->isA(new Action('melee'), 'melee'));
        $this->assertTrue($registry->isA(new Action('melee'), 'attack'));
        $this->assertTrue($registry->isA(new Action('heal'), 'buff'));
        $this->assertFalse($registry->isA(new Action('cursespell'), 'spell')); // a sibling, not a child
        $this->assertFalse($registry->isA(new Action('melee'), 'distance'));
    }

    public function testATypeWithItsDescendants(): void
    {
        $registry = new ActionTypeRegistry();

        $this->assertSame(['buff', 'heal'], $registry->withDescendants('buff'));
        $this->assertSame(['dig', 'search'], $registry->withDescendants('search'));
        $this->assertSame(['rest'], $registry->withDescendants('rest'));
    }
}
