<?php

namespace App\Service\Action;

use App\Factory\OutcomeInstructionFactory;
use App\Action\Schema\ActionSchemaCatalog;
use App\Entity\Action;
use App\Entity\ActionOutcome;
use App\Factory\EntityManagerFactory;
use App\Enum\OutcomeTarget;
use App\Service\OutcomeInstructionService;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

final class ActionSaveService
{
    private EntityManagerInterface $entityManager;
    private ActionSchemaCatalog $catalog;
    private ParameterMerger $merger;
    private OutcomeInstructionService $instructionService;

    public function __construct(
        ?EntityManagerInterface $entityManager = null,
        ?ActionSchemaCatalog $catalog = null,
        ?ActionParameterValidator $validator = null,
        ?OutcomeInstructionService $instructionService = null,
    ) {
        $this->entityManager = $entityManager ?? EntityManagerFactory::getEntityManager();
        $this->catalog = $catalog ?? new ActionSchemaCatalog();
        $this->merger = new ParameterMerger($validator ?? new ActionParameterValidator());
        $this->instructionService = $instructionService ?? new OutcomeInstructionService();
    }

    /**
     * Update the parameters of an action's existing conditions and outcome
     * instructions in place (slice 1: parameters only, no add/remove/reorder).
     *
     * @param array<int|string, array<string, mixed>>     $conditionParams   conditionId => posted typed params
     * @param array<int|string, array<string, mixed>>     $instructionParams instructionId => posted typed params
     * @param array<int|string, array<int|string, mixed>> $conditionRaw      conditionId => posted raw rows
     * @param array<int|string, array<int|string, mixed>> $instructionRaw    instructionId => posted raw rows
     */
    public function saveParameters(
        int $actionId,
        array $conditionParams,
        array $instructionParams,
        array $conditionRaw = [],
        array $instructionRaw = [],
        array $conditionContext = [],
        array $conditionBlocking = [],
    ): void {
        $action = EntityFinder::orFail($this->entityManager, Action::class, $actionId, 'Action');

        $this->entityManager->beginTransaction();
        try {
            foreach ($action->getConditions() as $condition) {
                $merged = $this->merger->merge(
                    $this->catalog->schemaForCondition($condition->getConditionType()),
                    $condition->getParameters() ?? [],
                    $conditionParams[$condition->getId()] ?? null,
                    $conditionRaw[$condition->getId()] ?? null
                );
                if ($merged !== null) {
                    $condition->setParameters($merged);
                }
                // Case décochée absente du POST : le formulaire de save
                // porte TOUTES les conditions, l'absence vaut false.
                $condition->setDisplayContext(!empty($conditionContext[$condition->getId()]));
                $condition->setBlocking(!empty($conditionBlocking[$condition->getId()]));
            }

            $this->mergeInstructionParameters($action->getOutcomes(), $instructionParams, $instructionRaw);

            $this->entityManager->flush();
            $this->entityManager->commit();
        } catch (Throwable $exception) {
            $this->entityManager->rollback();
            throw $exception;
        }
    }

    /**
     * Set each outcome's apply_to value (who it applies to: self, target or
     * both — see App\Enum\OutcomeTarget). Drives the action's derived targeting
     * scope (see App\Service\Action\ActionTargeting). Outcomes absent from the
     * payload — and unknown posted values — are left untouched; flushes only
     * when something changed.
     *
     * @param array<int|string, mixed> $outcomeTargets outcomeId => "self"|"target"|"both"
     */
    public function saveOutcomeTargets(int $actionId, array $outcomeTargets): void
    {
        $action = EntityFinder::orFail($this->entityManager, Action::class, $actionId, 'Action');

        if ($this->applyOutcomeTargets($action->getOutcomes(), $outcomeTargets, OutcomeTarget::cases())) {
            $this->entityManager->flush();
        }
    }

    /**
     * Save the outcomes a type owns: their instructions' parameters and who
     * they reach.
     *
     * @param array<int|string, array<string, mixed>>     $instructionParams instructionId => posted typed params
     * @param array<int|string, array<int|string, mixed>> $instructionRaw    instructionId => posted raw rows
     * @param array<int|string, mixed>                    $outcomeTargets    outcomeId => "self"|"target"
     */
    public function saveTypeOutcomes(string $typeKey, array $instructionParams, array $instructionRaw, array $outcomeTargets): void
    {
        $outcomes = $this->entityManager->getRepository(ActionOutcome::class)->findBy(['typeKey' => $typeKey]);

        // Validation throws before the one flush, so nothing is half-saved.
        $this->mergeInstructionParameters($outcomes, $instructionParams, $instructionRaw);
        $this->applyOutcomeTargets($outcomes, $outcomeTargets, ActionOutcome::TYPE_RECEIVERS);
        $this->entityManager->flush();
    }

    /**
     * @param iterable<ActionOutcome>                     $outcomes
     * @param array<int|string, array<string, mixed>>     $typedById
     * @param array<int|string, array<int|string, mixed>> $rawById
     */
    private function mergeInstructionParameters(iterable $outcomes, array $typedById, array $rawById): void
    {
        foreach ($outcomes as $outcome) {
            foreach ($this->instructionService->getOutcomeInstructionsByOutcome((int) $outcome->getId()) as $instruction) {
                $merged = $this->merger->merge(
                    $this->catalog->schemaForOutcomeInstruction(OutcomeInstructionFactory::typeOf($instruction)),
                    $instruction->getParameters() ?? [],
                    $typedById[$instruction->getId()] ?? null,
                    $rawById[$instruction->getId()] ?? null
                );
                if ($merged !== null) {
                    $instruction->setParameters($merged);
                }
            }
        }
    }

    /**
     * @param iterable<ActionOutcome>   $outcomes
     * @param array<int|string, mixed>  $targetsById posted value per outcome id
     * @param array<int, OutcomeTarget> $allowed
     * @return bool whether an outcome changed
     */
    private function applyOutcomeTargets(iterable $outcomes, array $targetsById, array $allowed): bool
    {
        $changed = false;
        foreach ($outcomes as $outcome) {
            $applyTo = OutcomeTarget::tryFrom((string) ($targetsById[(int) $outcome->getId()] ?? ''));
            if (in_array($applyTo, $allowed, true) && $applyTo !== $outcome->getApplyTo()) {
                $outcome->setApplyTo($applyTo);
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Set an action's editable scalar details — its description (`text`, shown to
     * players) and `level` (a future purchase prerequisite). Flushes only when
     * something changed. Legacy rows can hold NULL in these NOT NULL columns,
     * leaving the typed property uninitialized; reads are guarded so the getter
     * never throws before init (same hazard the exporter guards against).
     */
    public function saveDetails(int $actionId, string $text, int $level): void
    {
        $action = EntityFinder::orFail($this->entityManager, Action::class, $actionId, 'Action');

        $changed = false;

        $text = trim($text);
        if ($text !== $this->current($action, 'text')) {
            $action->setText($text);
            $changed = true;
        }

        if ($level !== $this->current($action, 'level')) {
            $action->setLevel($level);
            $changed = true;
        }

        if ($changed) {
            $this->entityManager->flush();
        }
    }

    /**
     * Restrict an action to a single race, or clear the restriction. The scalar
     * `race` is the field the runtime honours (the WarSchool views gate on
     * `empty($action->getRace()) || $player->race === $action->getRace()`); an
     * empty string means "all races". A no-op when unchanged. Null (legacy /
     * never-set) is normalised to "" for the comparison.
     */
    public function saveRace(int $actionId, string $race): void
    {
        $action = EntityFinder::orFail($this->entityManager, Action::class, $actionId, 'Action');

        $race = trim($race);
        if ($race === (string) $action->getRace()) {
            return;
        }

        $action->setRace($race);
        $this->entityManager->flush();
    }

    /**
     * Rebascule une action vers un autre type STI — le discriminateur
     * `type` décide de la classe PHP (ciblage, instructions héritées via
     * ActionTypeRegistry). Doctrine ne réécrit jamais un discriminateur :
     * UPDATE SQL direct, puis clear() pour que l'EntityManager recharge
     * l'action sous sa nouvelle classe. Conditions et outcomes sont
     * conservés tels quels : à revoir après bascule (les défauts du
     * nouveau type ne sont PAS réappliqués). No-op si inchangé.
     */
    public function saveType(int $actionId, string $type): void
    {
        $action = EntityFinder::orFail($this->entityManager, Action::class, $actionId, 'Action');

        $type = trim($type);
        $metadata = $this->entityManager->getClassMetadata(Action::class);
        if (!isset(ActionTypeRegistry::concreteOnly($metadata->discriminatorMap)[$type])) {
            throw new \InvalidArgumentException("Type d'action inconnu : {$type}.");
        }
        if ($type === (string) $this->entityManager->getClassMetadata(get_class($action))->discriminatorValue) {
            return;
        }

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE ' . $metadata->getTableName() . ' SET type = ? WHERE id = ?',
            [$type, $actionId]
        );
        $this->entityManager->clear();
    }

    /**
     * Reclasse une action dans une autre catégorie (le regroupement des
     * listes du jeu et du roster des compétences). Chaîne vide = sans
     * catégorie. No-op si inchangée — même contrat que saveRace.
     */
    public function saveCategory(int $actionId, string $category): void
    {
        $action = EntityFinder::orFail($this->entityManager, Action::class, $actionId, 'Action');

        $category = trim($category);
        if ($category === (string) $action->getCategory()) {
            return;
        }

        $action->setCategory($category);
        $this->entityManager->flush();
    }

    /** Known by every character without being learned — « acquis d'office ». */
    public function saveInnate(int $actionId, bool $innate): void
    {
        $action = EntityFinder::orFail($this->entityManager, Action::class, $actionId, 'Action');
        if ($action->isInnate() === $innate) {
            return;
        }

        $action->setInnate($innate);
        $this->entityManager->flush();
        \App\Service\ActionService::clearInnateCache();
    }

    /**
     * Read a typed property, or null when a legacy NULL left it uninitialized.
     */
    private function current(Action $action, string $property): mixed
    {
        $reflection = new \ReflectionProperty(Action::class, $property);

        return $reflection->isInitialized($action) ? $reflection->getValue($action) : null;
    }

    /**
     * Set an action's display icon: empty, or an RPG-Awesome glyph class
     * (ra-crossed-swords) the shipped font draws. A no-op when unchanged, so
     * a stale stored value never blocks saving the rest of the form.
     */
    public function saveIcon(int $actionId, string $icon): void
    {
        $action = EntityFinder::orFail($this->entityManager, Action::class, $actionId, 'Action');

        $icon = trim($icon);
        if ($icon === $action->getIcon()) {
            return;
        }
        (new RpgAwesomeIcons())->assertKnown($icon);

        $action->setIcon($icon);
        $this->entityManager->flush();
    }

    /**
     * Save the icon colour token (see ActionIconPalette). Anything not in the
     * palette resolves to "default" (null) rather than being stored, so the
     * admin-set value stays an allowlist before it reaches player-facing HTML.
     */
    public function saveIconColor(int $actionId, ?string $colorToken): void
    {
        $action = EntityFinder::orFail($this->entityManager, Action::class, $actionId, 'Action');

        $token = \App\View\Action\ActionIconPalette::hex($colorToken) !== null ? $colorToken : null;
        if ($token === $action->getIconColor()) {
            return;
        }

        $action->setIconColor($token);
        $this->entityManager->flush();
    }
}
