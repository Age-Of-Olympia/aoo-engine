<?php

namespace Tests\Action\Schema;

use App\Entity\Action;
use App\Factory\EntityManagerFactory;
use App\Service\Action\ActionTypeRegistry;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Doctrine no longer filters actions by class: a row whose type has no
 * action_types row, or is a grouping type, would load with no type config.
 */
#[Group('action-schema')]
class ActionTypeRowsTest extends TestCase
{
    public function testEveryCatalogueActionHasAnInstantiableType(): void
    {
        $actions = EntityManagerFactory::getEntityManager()->getRepository(Action::class)->findAll();
        $types = (new ActionTypeRegistry())->concreteTypes();

        $this->assertNotEmpty($actions);
        foreach ($actions as $action) {
            $this->assertArrayHasKey($action->getType(), $types, $action->getName());
        }
    }
}
