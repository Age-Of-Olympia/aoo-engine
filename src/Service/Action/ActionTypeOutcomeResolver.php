<?php

namespace App\Service\Action;

use App\Entity\Action;
use App\Entity\ActionOutcome;
use App\Factory\EntityManagerFactory;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Resolves the outcomes an action inherits from its type: those owned by each
 * type key in the action's class ancestry (a MeleeAction inherits "melee" and
 * "attack").
 *
 * Order: broadest ancestor first (e.g. "attack" before "melee"), then by id
 * within a type — so parent-type defaults run before more specific ones.
 */
final class ActionTypeOutcomeResolver
{
    private EntityManagerInterface $entityManager;
    private ActionTypeRegistry $registry;

    public function __construct(?EntityManagerInterface $entityManager = null, ?ActionTypeRegistry $registry = null)
    {
        $this->entityManager = $entityManager ?? EntityManagerFactory::getEntityManager();
        $this->registry = $registry ?? new ActionTypeRegistry();
    }

    /**
     * @return array<int, ActionOutcome> detached copies, bound to the action
     */
    public function resolve(Action $action): array
    {
        $keys = $this->registry->typeKeysForAction($action);
        if ($keys === []) {
            return [];
        }

        // typeKeysForAction is closest-first; broadest must run first, so rank
        // the keys by their position in the reversed (broadest-first) list.
        $priority = array_flip(array_reverse($keys));

        /** @var array<int, ActionOutcome> $outcomes */
        $outcomes = $this->entityManager->getRepository(ActionOutcome::class)
            ->findBy(['typeKey' => $keys], ['id' => 'ASC']);

        usort($outcomes, static fn (ActionOutcome $a, ActionOutcome $b): int
            => $priority[$a->getTypeKey()] <=> $priority[$b->getTypeKey()]);

        return array_map(static fn (ActionOutcome $outcome): ActionOutcome => self::boundTo($action, $outcome), $outcomes);
    }

    /**
     * Instructions reach their action through their outcome (refresh the screen,
     * hide the result). Every action of the type shares the stored outcome, so
     * the running action gets a copy: the managed rows are never written to.
     */
    private static function boundTo(Action $action, ActionOutcome $stored): ActionOutcome
    {
        $copy = (new ActionOutcome())
            ->setAction($action)
            ->setApplyTo($stored->getApplyTo())
            ->setTrigger($stored->getTrigger());
        foreach ($stored->getInstructions() as $instruction) {
            $copy->addInstruction(clone $instruction);
        }

        return $copy;
    }
}
