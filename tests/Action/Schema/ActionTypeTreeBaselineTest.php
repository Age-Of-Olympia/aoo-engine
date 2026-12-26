<?php

namespace Tests\Action\Schema;

use App\Entity\Action;
use App\Service\Action\ActionTypeRegistry;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Every action type, its ancestry (closest first) and its flags, as the game
 * has them. Code that checks a type goes through this ancestry, so the tree
 * must stay the same whatever stores it.
 */
#[Group('action-schema')]
class ActionTypeTreeBaselineTest extends TestCase
{
    private const ANCESTRY = [
        'attack' => ['attack'],
        'buff' => ['buff'],
        'build' => ['build'],
        'consume' => ['consume'],
        'craft' => ['craft'],
        'cursespell' => ['cursespell', 'technique', 'attack'],
        'dig' => ['dig', 'search'],
        'distance' => ['distance', 'attack'],
        'distancetechnique' => ['distancetechnique', 'technique', 'attack'],
        'divine_chant' => ['divine_chant'],
        'equip' => ['equip'],
        'gesture' => ['gesture'],
        'give' => ['give'],
        'heal' => ['heal', 'buff'],
        'jettechnique' => ['jettechnique', 'distancetechnique', 'technique', 'attack'],
        'melee' => ['melee', 'attack'],
        'meleetechnique' => ['meleetechnique', 'technique', 'attack'],
        'munitiontechnique' => ['munitiontechnique', 'distancetechnique', 'technique', 'attack'],
        'pray' => ['pray'],
        'repair' => ['repair'],
        'rest' => ['rest'],
        'run' => ['run'],
        'search' => ['search'],
        'spell' => ['spell', 'technique', 'attack'],
        'steal' => ['steal'],
        'technique' => ['technique', 'attack'],
        'train' => ['train'],
        'work' => ['work'],
    ];

    /** Types whose use restarts the anti-berserk clock; steal also hides its success. */
    private const ANTI_BERSERK = [
        'cursespell', 'distance', 'distancetechnique', 'jettechnique', 'melee',
        'meleetechnique', 'munitiontechnique', 'spell', 'steal', 'technique',
    ];

    public function testEveryTypeKeepsItsAncestry(): void
    {
        $registry = new ActionTypeRegistry();
        $ancestry = [];
        foreach (array_keys($registry->assignableTypes()) as $key) {
            $ancestry[$key] = $registry->ancestryForTypeKey($key);
        }

        $this->assertSame(self::ANCESTRY, $ancestry);
    }

    public function testTypesNotAvailableForCreatingActions(): void
    {
        $registry = new ActionTypeRegistry();

        $this->assertSame(['attack', 'divine_chant'], array_values(array_diff(array_keys($registry->assignableTypes()), array_keys($registry->concreteTypes()))));
    }

    public function testFlagsOfEveryConcreteType(): void
    {
        foreach (array_keys((new ActionTypeRegistry())->concreteTypes()) as $key) {
            $action = new Action($key);
            $this->assertSame(in_array($key, self::ANTI_BERSERK, true), $action->activateAntiBerserk(), $key);
            $this->assertSame($key === 'steal', $action->hideOnSuccess(), $key);
            $this->assertFalse($action->refreshScreen(), $key);
        }
    }
}
