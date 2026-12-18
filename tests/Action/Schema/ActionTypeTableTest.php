<?php

namespace Tests\Action\Schema;

use App\Entity\Action;
use App\Service\Action\ActionTypeDiscovery;
use App\Service\Action\ActionTypeNode;
use App\Service\Action\ActionTypeRegistry;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * While the action classes still exist, the action_types table must say what
 * they say: same keys, same parents, same grouping type, same flags.
 */
#[Group('action-schema')]
class ActionTypeTableTest extends TestCase
{
    public function testTheTableHasOneRowPerClass(): void
    {
        $this->assertSame(
            array_keys(ActionTypeDiscovery::typeMap(Action::class)),
            array_keys((new ActionTypeRegistry())->assignableTypes())
        );
    }

    public function testEachRowHasTheParentOfItsClass(): void
    {
        $registry = new ActionTypeRegistry();
        foreach (ActionTypeDiscovery::typeMap(Action::class) as $key => $class) {
            $parent = get_parent_class($class);
            $expected = [$key];
            if ($parent !== Action::class) {
                $expected = array_merge($expected, $registry->ancestryForTypeKey(ActionTypeDiscovery::keyFor($parent, 'Action')));
            }
            $this->assertSame($expected, $registry->ancestryForTypeKey($key), $key);
        }
    }

    public function testOnlyAbstractClassesAreGroupingRows(): void
    {
        $abstract = [];
        $walk = function (array $nodes) use (&$walk, &$abstract): void {
            foreach ($nodes as $node) {
                \assert($node instanceof ActionTypeNode);
                $abstract[$node->key] = $node->abstract;
                $walk($node->children);
            }
        };
        $walk((new ActionTypeRegistry())->tree());
        ksort($abstract);

        $expected = array_map(
            static fn (string $class): bool => (new ReflectionClass($class))->isAbstract(),
            ActionTypeDiscovery::typeMap(Action::class)
        );
        $this->assertSame($expected, $abstract);
    }

    public function testEachRowHasTheFlagsOfItsClass(): void
    {
        $registry = new ActionTypeRegistry();
        foreach ($registry->concreteTypes() as $key => $class) {
            $action = new $class();
            $this->assertSame($action->activateAntiBerserk(), $registry->hasFlag($key, 'anti_berserk'), $key);
            $this->assertSame($action->hideOnSuccess(), $registry->hasFlag($key, 'hide_on_success'), $key);
        }
    }
}
