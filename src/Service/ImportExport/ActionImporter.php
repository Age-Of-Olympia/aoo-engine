<?php

namespace App\Service\ImportExport;

use App\Action\Condition\ConditionRegistry;
use App\Factory\OutcomeInstructionFactory;
use App\Entity\Action;
use App\Entity\ActionCondition;
use App\Entity\ActionOutcome;
use App\Factory\EntityManagerFactory;
use App\Entity\OutcomeInstruction;
use App\Entity\Race;
use App\Enum\OutcomeTarget;
use App\Enum\OutcomeTrigger;
use App\Service\Action\ActionCatalogService;
use App\Service\Action\ActionParameterValidator;
use App\Service\Action\ActionTypeRegistry;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use ReflectionProperty;

/**
 * Imports action payloads produced by {@see ActionExporter}.
 *
 * preview() is a dry run (no writes). import() re-validates every object and
 * applies them transactionally, all-or-nothing: any rejection rolls the whole
 * batch back. Identity is the action name (create-or-update); an existing
 * action's children are replaced wholesale (owned cascade + orphanRemoval).
 *
 * Parameters are passed through {@see ActionParameterValidator::coerceRaw()},
 * NOT the strict schema coerce(): real stored params legitimately omit "required"
 * fields and carry catalog values the form no longer offers, so strict coercion
 * would reject valid round-tripped data. coerceRaw still enforces the security-
 * critical part — the parameter-key allow-list — since keys can be echoed into
 * outcome HTML.
 */
final class ActionImporter extends AbstractObjectImporter
{
    private ActionCatalogService $catalog;
    private ActionTypeRegistry $typeRegistry;
    private ConditionRegistry $conditionRegistry;
    private ActionParameterValidator $validator;

    public function __construct(
        ?EntityManagerInterface $entityManager = null,
        ?ActionCatalogService $catalog = null,
        ?ActionTypeRegistry $typeRegistry = null,
        ?ConditionRegistry $conditionRegistry = null,
        ?ActionParameterValidator $validator = null,
    ) {
        $this->entityManager = $entityManager ?? EntityManagerFactory::getEntityManager();
        $this->catalog = $catalog ?? new ActionCatalogService($this->entityManager);
        $this->typeRegistry = $typeRegistry ?? new ActionTypeRegistry();
        $this->conditionRegistry = $conditionRegistry ?? new ConditionRegistry();
        $this->validator = $validator ?? new ActionParameterValidator();
    }

    public function objectType(): string
    {
        return 'action';
    }

    /**
     * Classify, dedup and build one object. buildPlan() runs here — its param
     * coercion can throw on an illegal key — so preview and import accept and
     * reject identically (preview just discards the returned plan).
     */
    protected function accept(ImportReport $report, array &$seen, mixed $object, int $index): mixed
    {
        $accepted = $this->classify($report, $object, $index);
        if ($accepted === null || $this->isDuplicate($report, $seen, $accepted['name'])) {
            return null;
        }

        try {
            $plan = $this->buildPlan($accepted);
        } catch (InvalidArgumentException $exception) {
            $report->reject($accepted['name'], $exception->getMessage());
            return null;
        }

        $this->recordClassification($report, $accepted);

        return $plan;
    }

    /**
     * Type-level validation + create/update resolution shared by preview and
     * import. Records rejections (and unknown-race warnings) on the report;
     * returns an accepted descriptor, or null when the object is rejected.
     *
     * @return array{object: array<string, mixed>, name: string, type: string, existing: ?Action}|null
     */
    private function classify(ImportReport $report, mixed $object, int $index): ?array
    {
        if (!is_array($object)) {
            $report->reject('#' . $index, 'Objet invalide (pas un objet JSON).');
            return null;
        }

        $name = is_string($object['name'] ?? null) ? trim($object['name']) : '';
        if ($name === '') {
            $report->reject('#' . $index, 'Nom manquant.');
            return null;
        }

        $type = is_string($object['type'] ?? null) ? $object['type'] : '';
        $class = $this->typeRegistry->classForTypeKey($type);
        if ($class === null) {
            $report->reject($name, "Type d'action inconnu : « {$type} ».");
            return null;
        }
        if (!isset($this->typeRegistry->concreteTypes()[$type])) {
            $report->reject($name, "Type d'action non instanciable : « {$type} ».");
            return null;
        }

        $unknownChild = $this->firstUnknownChildType($object);
        if ($unknownChild !== null) {
            $report->reject($name, $unknownChild);
            return null;
        }

        $existing = $this->catalog->findByName($name);
        if ($existing !== null) {
            $currentType = $this->typeRegistry->typeKeysForAction($existing)[0] ?? null;
            if ($currentType !== null && $currentType !== $type) {
                $report->reject($name, "Changement de type interdit ({$currentType} → {$type}).");
                return null;
            }
        }

        foreach ($this->raceNames($object) as $raceName) {
            if ($this->findRace($raceName) === null) {
                $report->warn($name, "Race inconnue ignorée : « {$raceName} ».");
            }
        }

        return ['object' => $object, 'name' => $name, 'type' => $type, 'existing' => $existing];
    }

    /**
     * @param array{object: array<string, mixed>, name: string, type: string, existing: ?Action} $accepted
     */
    private function recordClassification(ImportReport $report, array $accepted): void
    {
        if ($accepted['existing'] !== null) {
            $report->addUpdated($accepted['name']);
        } else {
            $report->addCreated($accepted['name']);
        }
    }

    /**
     * Coerce every child's params (the throwing step) ahead of any writes, so a
     * bad param key becomes a clean rejection rather than a mid-write failure.
     *
     * @param array{object: array<string, mixed>, name: string, type: string, existing: ?Action} $accepted
     * @return array{name: string, type: string, existing: ?Action, object: array<string, mixed>, conditions: array<int, array<string, mixed>>, outcomes: array<int, array<string, mixed>>}
     */
    private function buildPlan(array $accepted): array
    {
        $object = $accepted['object'];

        $conditions = [];
        foreach ($this->rows($object, 'conditions') as $condition) {
            $conditions[] = [
                'type' => (string) ($condition['type'] ?? ''),
                'executionOrder' => (int) ($condition['executionOrder'] ?? 0),
                'blocking' => (bool) ($condition['blocking'] ?? false),
                'parameters' => $this->coerceParams($this->paramsOf($condition)),
            ];
        }

        $outcomes = [];
        foreach ($this->rows($object, 'outcomes') as $outcome) {
            $instructions = [];
            foreach ($this->rows($outcome, 'instructions') as $instruction) {
                $instructions[] = [
                    'type' => (string) ($instruction['type'] ?? ''),
                    'orderIndex' => (int) ($instruction['orderIndex'] ?? 0),
                    'parameters' => $this->coerceParams($this->paramsOf($instruction)),
                ];
            }
            $outcomes[] = [
                'name' => is_string($outcome['name'] ?? null) ? $outcome['name'] : null,
                'trigger' => $this->triggerOf($outcome),
                'applyTo' => $this->applyToOf($outcome),
                'instructions' => $instructions,
            ];
        }

        return [
            'name' => $accepted['name'],
            'type' => $accepted['type'],
            'existing' => $accepted['existing'],
            'object' => $object,
            'conditions' => $conditions,
            'outcomes' => $outcomes,
        ];
    }

    protected function applyPlan(mixed $plan): void
    {
        /** @var array{name: string, type: string, existing: ?Action, object: array<string, mixed>, conditions: array<int, array<string, mixed>>, outcomes: array<int, array<string, mixed>>} $plan */
        $action = $plan['existing'];
        if ($action === null) {
            /** @var class-string<Action> $class */
            $class = $this->typeRegistry->classForTypeKey($plan['type']);
            $action = new $class();
            $action->setName($plan['name']);
            $this->entityManager->persist($action);
        }

        $this->applyScalars($action, $plan['object']);
        $this->rebuildConditions($action, $plan['conditions']);
        $this->rebuildOutcomes($action, $plan['outcomes']);
        $this->rebuildRaces($action, $plan['object']);
    }

    /**
     * @param array<string, mixed> $object
     */
    private function applyScalars(Action $action, array $object): void
    {
        // NOT NULL columns: coerce a missing/legacy-null value to a safe default.
        $action->setIcon((string) ($object['icon'] ?? ''));
        // Nullable + allowlisted: an unknown/absent colour token becomes null (default).
        $colorToken = isset($object['iconColor']) ? (string) $object['iconColor'] : null;
        $action->setIconColor(\App\View\Action\ActionIconPalette::hex($colorToken) !== null ? $colorToken : null);
        $action->setDisplayName((string) ($object['displayName'] ?? $action->getName()));
        $action->setText((string) ($object['text'] ?? ''));
        $action->setLevel((int) ($object['level'] ?? 0));

        // Nullable columns: written via reflection so a null overwrites cleanly
        // (the setters only accept strings, and we must be able to clear a value).
        $this->setNullableScalar($action, 'race', $object['race'] ?? null);
        $this->setNullableScalar($action, 'category', $object['category'] ?? null);
        $this->setNullableScalar($action, 'cost', $object['cost'] ?? null);
        $this->setNullableScalar($action, 'prerequisites', $object['prerequisites'] ?? null);
        // An older bundle says nothing: the flag stays as it is
        if (array_key_exists('innate', $object)) {
            $action->setInnate((bool) $object['innate']);
        }
    }

    private function setNullableScalar(Action $action, string $property, mixed $value): void
    {
        $reflection = new ReflectionProperty(Action::class, $property);
        $reflection->setValue($action, $value === null ? null : (string) $value);
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     */
    private function rebuildConditions(Action $action, array $conditions): void
    {
        foreach ($action->getConditions()->toArray() as $existing) {
            $action->removeCondition($existing); // orphanRemoval deletes on flush
        }

        foreach ($conditions as $row) {
            $condition = new ActionCondition();
            $condition->setConditionType($row['type']);
            $condition->setExecutionOrder($row['executionOrder']);
            $condition->setBlocking($row['blocking']);
            $condition->setParameters($row['parameters']);
            $condition->setAction($action);
            $action->addCondition($condition);
            $this->entityManager->persist($condition);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $outcomes
     */
    private function rebuildOutcomes(Action $action, array $outcomes): void
    {
        foreach ($action->getOutcomes()->toArray() as $existing) {
            $action->removeOutcome($existing);
        }

        $instructionClasses = OutcomeInstructionFactory::typeMap();

        foreach ($outcomes as $row) {
            $outcome = new ActionOutcome();
            $outcome->setName($row['name']);
            $outcome->setTrigger($row['trigger']);
            $outcome->setApplyTo($row['applyTo']);
            $outcome->setAction($action);
            $action->addOutcome($outcome);
            $this->entityManager->persist($outcome);

            foreach ($row['instructions'] as $instructionRow) {
                /** @var class-string<OutcomeInstruction> $class */
                $class = $instructionClasses[$instructionRow['type']];
                $instruction = new $class();
                $instruction->setParameters($instructionRow['parameters']);
                $instruction->setOrderIndex($instructionRow['orderIndex']);
                $instruction->setOutcome($outcome);
                $outcome->addInstruction($instruction);
                $this->entityManager->persist($instruction);
            }
        }
    }

    /**
     * @param array<string, mixed> $object
     */
    private function rebuildRaces(Action $action, array $object): void
    {
        foreach ($action->getRaces()->toArray() as $existing) {
            $action->removeRace($existing);
        }

        foreach ($this->raceNames($object) as $raceName) {
            $race = $this->findRace($raceName);
            if ($race !== null) { // unknown races were already warned in classify()
                $action->addRace($race);
            }
        }
    }

    /**
     * Lenient param normalisation: every key/value through coerceRaw, which
     * json-decodes values (preserving types) and enforces the key allow-list.
     *
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    private function coerceParams(array $stored): array
    {
        $rows = [];
        foreach ($stored as $key => $value) {
            $rows[] = ['k' => (string) $key, 'v' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        }

        return $this->validator->coerceRaw($rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function paramsOf(array $row): array
    {
        return is_array($row['parameters'] ?? null) ? $row['parameters'] : [];
    }

    /**
     * An outcome's applyTo value. Accepts the current "applyTo" string and, for
     * bundles exported before the tri-state, the legacy "applyToSelf" boolean.
     * "both", from older bundles, meant whoever was aimed at: the target.
     * A present-but-unknown applyTo rejects the action (buildPlan catches).
     *
     * @param array<string, mixed> $outcome
     */
    private function applyToOf(array $outcome): OutcomeTarget
    {
        if (($outcome['applyTo'] ?? null) === 'both') {
            return OutcomeTarget::Target;
        }

        if (array_key_exists('applyTo', $outcome)) {
            $applyTo = is_string($outcome['applyTo']) ? OutcomeTarget::tryFrom($outcome['applyTo']) : null;
            if ($applyTo === null) {
                throw new InvalidArgumentException(
                    'Valeur applyTo inconnue : « ' . (is_scalar($outcome['applyTo']) ? (string) $outcome['applyTo'] : gettype($outcome['applyTo'])) . ' ».'
                );
            }

            return $applyTo;
        }

        return ((bool) ($outcome['applyToSelf'] ?? false)) ? OutcomeTarget::Self : OutcomeTarget::Target;
    }

    /**
     * When an outcome runs: the "runsOn" string or, for an older bundle, the
     * "onSuccess" boolean. An unknown runsOn rejects the action (buildPlan catches).
     *
     * @param array<string, mixed> $outcome
     */
    private function triggerOf(array $outcome): OutcomeTrigger
    {
        if (!array_key_exists('runsOn', $outcome)) {
            return ($outcome['onSuccess'] ?? false) ? OutcomeTrigger::Success : OutcomeTrigger::Failure;
        }

        $trigger = is_string($outcome['runsOn']) ? OutcomeTrigger::tryFrom($outcome['runsOn']) : null;

        return $trigger ?? throw new InvalidArgumentException(
            'Valeur runsOn inconnue : ' . json_encode($outcome['runsOn'], JSON_UNESCAPED_UNICODE) . '.'
        );
    }

    /**
     * The first unknown condition/instruction type message, or null if all the
     * object's children reference known types.
     *
     * @param array<string, mixed> $object
     */
    private function firstUnknownChildType(array $object): ?string
    {
        foreach ($this->rows($object, 'conditions') as $condition) {
            $conditionType = is_string($condition['type'] ?? null) ? $condition['type'] : '';
            if ($this->conditionRegistry->getCondition($conditionType) === null) {
                return "Condition inconnue : « {$conditionType} ».";
            }
        }

        $instructionTypes = OutcomeInstructionFactory::typeMap();
        foreach ($this->rows($object, 'outcomes') as $outcome) {
            foreach ($this->rows($outcome, 'instructions') as $instruction) {
                $instructionType = is_string($instruction['type'] ?? null) ? $instruction['type'] : '';
                if (!isset($instructionTypes[$instructionType])) {
                    return "Instruction inconnue : « {$instructionType} ».";
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $source
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $source, string $key): array
    {
        $value = $source[$key] ?? null;
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_array'));
    }

    /**
     * @param array<string, mixed> $object
     * @return array<int, string>
     */
    private function raceNames(array $object): array
    {
        $races = $object['races'] ?? null;
        if (!is_array($races)) {
            return [];
        }

        return array_values(array_filter($races, 'is_string'));
    }

    private function findRace(string $name): ?Race
    {
        return $this->entityManager->getRepository(Race::class)->findOneBy(['name' => $name]);
    }
}
