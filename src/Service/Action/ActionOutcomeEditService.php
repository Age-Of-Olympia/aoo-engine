<?php

namespace App\Service\Action;

use App\Factory\OutcomeInstructionFactory;
use App\Entity\Action;
use App\Entity\ActionOutcome;
use App\Factory\EntityManagerFactory;
use App\Entity\OutcomeInstruction;
use App\Enum\OutcomeTrigger;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

final class ActionOutcomeEditService
{
    private EntityManagerInterface $entityManager;
    private ActionTypeRegistry $registry;

    public function __construct(?EntityManagerInterface $entityManager = null, ?ActionTypeRegistry $registry = null)
    {
        $this->entityManager = $entityManager ?? EntityManagerFactory::getEntityManager();
        $this->registry = $registry ?? new ActionTypeRegistry();
    }

    /**
     * Instruction types that can be added, sorted; sourced from the STI map.
     *
     * @return array<int, string>
     */
    public function availableInstructionTypes(): array
    {
        $types = array_keys(OutcomeInstructionFactory::typeMap());
        sort($types);

        return $types;
    }

    public function addOutcome(int $actionId, OutcomeTrigger $trigger): ActionOutcome
    {
        $action = EntityFinder::orFail($this->entityManager, Action::class, $actionId, 'Action');

        $outcome = new ActionOutcome();
        $outcome->setTrigger($trigger);
        $outcome->setAction($action);
        $action->addOutcome($outcome);

        $this->entityManager->persist($outcome);
        $this->entityManager->flush();

        return $outcome;
    }

    /** @return array<int, ActionOutcome> in running order */
    public function outcomesForType(string $typeKey): array
    {
        return $this->entityManager->getRepository(ActionOutcome::class)->findBy(['typeKey' => $typeKey], ['id' => 'ASC']);
    }

    /** @return array<string, int> type key => number of outcomes it owns */
    public function countsByType(): array
    {
        return array_map('intval', $this->entityManager->getConnection()->fetchAllKeyValue(
            'SELECT type_key, COUNT(*) FROM action_outcomes WHERE type_key IS NOT NULL GROUP BY type_key'
        ));
    }

    public function addTypeOutcome(string $typeKey, OutcomeTrigger $trigger): ActionOutcome
    {
        if (!isset($this->registry->assignableTypes()[$typeKey])) {
            throw new InvalidArgumentException("Type d'action inconnu : {$typeKey}.");
        }

        $outcome = (new ActionOutcome())->setTypeKey($typeKey)->setTrigger($trigger);
        $this->entityManager->persist($outcome);
        $this->entityManager->flush();

        return $outcome;
    }

    /**
     * @param string|null $typeKey the type being edited, null from the action workbench
     */
    public function removeOutcome(int $outcomeId, ?string $typeKey = null): void
    {
        $outcome = EntityFinder::orFail($this->entityManager, ActionOutcome::class, $outcomeId, 'Outcome');
        $this->assertOwnedBy($typeKey, $outcome);

        // Detach from the owning action so orphanRemoval deletes it and its
        // instructions (cascade remove + orphanRemoval on the instructions).
        $action = $outcome->getAction();
        if ($action !== null) {
            $action->removeOutcome($outcome);
        } else {
            $this->entityManager->remove($outcome);
        }

        $this->entityManager->flush();
    }

    /**
     * @param string|null $typeKey the type being edited, null from the action workbench
     */
    public function addInstruction(int $outcomeId, string $type, ?string $typeKey = null): OutcomeInstruction
    {
        $outcome = EntityFinder::orFail($this->entityManager, ActionOutcome::class, $outcomeId, 'Outcome');
        $this->assertOwnedBy($typeKey, $outcome);

        $map = OutcomeInstructionFactory::typeMap();
        if (!isset($map[$type])) {
            throw new InvalidArgumentException("Type d'instruction inconnu : {$type}.");
        }

        $class = $map[$type];
        /** @var OutcomeInstruction $instruction */
        $instruction = new $class();
        $instruction->setParameters([]);
        $instruction->setOrderIndex($outcome->getInstructions()->count());
        $instruction->setOutcome($outcome);
        $outcome->addInstruction($instruction);

        $this->entityManager->persist($instruction);
        $this->entityManager->flush();

        return $instruction;
    }

    /**
     * @param string|null $typeKey the type being edited, null from the action workbench
     */
    public function removeInstruction(int $instructionId, ?string $typeKey = null): void
    {
        $instruction = EntityFinder::orFail($this->entityManager, OutcomeInstruction::class, $instructionId, 'Instruction');

        $outcome = $instruction->getOutcome();
        if ($outcome !== null) {
            $this->assertOwnedBy($typeKey, $outcome);
            $outcome->removeInstruction($instruction);
        } else {
            $this->entityManager->remove($instruction);
        }

        $this->entityManager->flush();
    }

    /**
     * Actions and types share the tables but not the admin right: one page must
     * not reach the other's outcomes through a posted id.
     */
    private function assertOwnedBy(?string $typeKey, ActionOutcome $outcome): void
    {
        if ($outcome->getTypeKey() !== $typeKey) {
            throw new InvalidArgumentException("Ce résultat n'appartient pas à l'élément modifié.");
        }
    }
}
