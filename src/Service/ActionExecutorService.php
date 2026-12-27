<?php
namespace App\Service;

use Classes\Player;
use App\Entity\ActionOutcome;
use App\Action\ActionResults;
use App\Action\DeathReport;
use App\Action\Condition\ConditionRegistry;
use App\Action\Condition\ConditionObject;
use App\Action\Condition\ConditionResult;
use App\Entity\Action;
use App\Entity\ActionCondition;
use App\Entity\OutcomeInstruction;
use App\Interface\ConditionInterface;
use App\Interface\NeedsTheBoardInterface;
use App\Service\Action\ActionLogResolver;
use App\Service\Action\ActionXpResolver;
use App\Service\Action\ActionTypeOutcomeResolver;
use App\Service\Action\ActionTypePreconditionResolver;
use App\Service\Action\ConditionPreconditionResolver;
use App\Service\Action\ResolvedPrecondition;
use App\Action\OutcomeInstruction\OutcomeResult;

class ActionExecutorService
{
    private ConditionRegistry $conditionRegistry;
    private bool $globalConditionsResult;
    private array $conditionResultsArray;
    private array $outcomeResultsArray;
    private array $conditionsToPay;
    private Player $actor;
    private Player $target;
    private ?Player $protectedTarget = null;
    private Action $action;
    private ?PlayerService $playerService;
    private ActionTypeOutcomeResolver $typeOutcomeResolver;
    private ActionTypePreconditionResolver $preconditionResolver;
    private ConditionPreconditionResolver $conditionPreconditionResolver;
    private ActionLogResolver $logResolver;
    private ActionXpResolver $xpResolver;
    private bool $simulationMode = false;
    // Same for actor ? Possible to loose pv on action and die ?
    private int $initialTargetPv;
    private int $finalTargetPv;
    private bool $blocked = false;
    private ConditionObject $conditionObject;
    /** @var list<DeathReport> */
    private array $deathReports = [];

    /** @param array<string, mixed> $input what the player picked for this run, handed to the rules */
    public function __construct(Action $action, Player $actor, Player $target, bool $simulationMode = false, ?ActionTypeOutcomeResolver $typeOutcomeResolver = null, ?ActionTypePreconditionResolver $preconditionResolver = null, ?ConditionPreconditionResolver $conditionPreconditionResolver = null, ?ActionLogResolver $logResolver = null, ?ActionXpResolver $xpResolver = null, array $input = [], private ?Player $simulatedProtector = null){
        $this->conditionRegistry = new ConditionRegistry();
        $this->typeOutcomeResolver = $typeOutcomeResolver ?? new ActionTypeOutcomeResolver();
        $this->logResolver = $logResolver ?? new ActionLogResolver();
        $this->xpResolver = $xpResolver ?? new ActionXpResolver();
        $this->preconditionResolver = $preconditionResolver ?? new ActionTypePreconditionResolver();
        $this->conditionPreconditionResolver = $conditionPreconditionResolver ?? new ConditionPreconditionResolver();
        $this->conditionResultsArray = array();
        $this->outcomeResultsArray = array();
        $this->conditionsToPay = array();
        $this->actor = $actor;
        $this->target = $target;
        $this->action = $action;
        $this->simulationMode = $simulationMode;
        // PlayerService only drives the updateLastActionTime persistence side-effect,
        // which is skipped in simulation — so don't construct it (it would hit the DB).
        $this->playerService = $simulationMode ? null : new PlayerService($actor->id);
        $this->initialTargetPv = $target->getRemaining('pv');
        $this->conditionObject = new ConditionObject($input);
        $this->conditionObject->setAction($this->action);
    }

    public function executeAction(): ActionResults
    {
        // Passives noted before this action (map rendering…) are not its own.
        $this->takeTriggered($this->actor);
        $this->takeTriggered($this->target);

        // 1) Check conditions
        $this->globalConditionsResult = $this->checkConditions();

        $costsResultsArray = array();
        $xpResultsArray = array();
        $passiveLogs = array();
        if (!$this->blocked) {
            $this->action->initAutomaticOutcomeInstructions();

            /* Effects before costs — rest and status magnitudes read the
             * LIVE pool, so the debit must not precede them. But an
             * outcome that throws midway must not leave its applied
             * effects unpaid: costs and the anti-berserk mark belong to
             * the ATTEMPT; XP and logs to the completion. */
            try {
                // 2) apply each effect
                $this->applyOutcomes();
            } finally {
                $this->finalTargetPv = $this->target->getRemaining('pv');

                // 3) apply costs
                $costsResultsArray = $this->applyCosts();

                // update Last Action Time (used on new turn to set antiberserk time)
                if (!$this->simulationMode && $this->action->activateAntiBerserk()) {
                    $this->playerService->updateLastActionTime();
                }

                /* Acting on a construction IS using it, and using it holds
                 * it together: the horizon moves, nothing is healed. Silent
                 * for anything not enrolled, so acting on a Tiled wall never
                 * enrols it.
                 *
                 * An ATTACK is not use. The executor already knows the
                 * target's life before and after, so the question needs no
                 * new notion of hostility: a blow that took life does not
                 * maintain what it damaged. */
                if (!$this->simulationMode && $this->finalTargetPv >= $this->initialTargetPv) {
                    (new \App\Service\Decay\StructureDecayService())->touch((int) $this->target->id);
                }
            }

            $passiveLogs = $this->passiveLogs();

            // 4) calculate XP — from the action's per-type rule (action_type_xp).
            $xpResultsArray = $this->xpResolver->calculate($this->action, $this->globalConditionsResult, $this->actor, $this->target);
            if(!empty($xpResultsArray["actor"])){            
                $this->actor->put_xp($xpResultsArray["actor"]);
            }
            
            if(!empty($xpResultsArray["target"])){
                $this->target->put_xp($xpResultsArray["target"]);
            }

            // 4b) apply the rule's actor mutations (e.g. training spends one
            // energie per side) — kept out of the pure XP calculation.
            $this->xpResolver->applyMutations($this->action, $this->globalConditionsResult, $this->actor, $this->target);

        }
        
        // 5) LOG — from the action's per-type templates (action_type_logs).
        $logsArray = $this->logResolver->resolve($this->action, $this->actor, $this->protectedTarget ?? $this->target, $this->conditionObject);
        if ($this->conditionObject->grantedInterception) {
            $logsArray['actor'] = $logsArray['target'] = $this->actor->data->name . ' intervient pour protéger ' . $this->target->data->name . '.';
        }
        if ($this->protectedTarget !== null) {
            $notice = $this->target->data->name . ' intervient pour protéger ' . $this->protectedTarget->data->name . '.';
            foreach (['actor', 'target'] as $side) {
                $logsArray[$side] = trim($logsArray[$side] . ' ' . $notice);
            }
        }

        // 6) The arena capture is triggered from action.php, after the Log::put
        //    calls, where the event text is available.

        // 7) Deaths — the engine's business, so every caller gets them.
        $this->resolveDeaths();

        // contains conditionsResults, effectsResults, costsResults, xpResults and logs
        return new ActionResults($this->globalConditionsResult, $this->blocked, $this->conditionResultsArray, $this->outcomeResultsArray, $costsResultsArray, $xpResultsArray, $logsArray, $passiveLogs, $this->protectedTarget !== null ? $this->target : null);
    }

    /**
     * The passives of both parties noted while the action ran, as journal lines.
     *
     * @return list<array{holder: Player, other: Player, text: string}>
     */
    private function passiveLogs(): array
    {
        $lines = [];
        // Self-targeted: the first drain empties the shared service, the second finds nothing.
        foreach ([[$this->actor, $this->target], [$this->target, $this->actor]] as [$holder, $other]) {
            foreach ($this->takeTriggered($holder) as $passive) {
                $text = $this->logResolver->renderPassive($passive->getTriggerTemplate(), $passive, $holder, $other, $this->action);
                if ($text !== '') {
                    $lines[] = ['holder' => $holder, 'other' => $other, 'text' => $text];
                }
            }
        }

        return $lines;
    }

    /**
     * Drain what $player's passive service noted. Only the live service notes
     * anything: simulation and test stand-ins are skipped.
     *
     * @return array<int, \App\Entity\ActionPassive>
     */
    private function takeTriggered(Player $player): array
    {
        if ($this->simulationMode || !$player->playerPassiveService instanceof PlayerPassiveService) {
            return [];
        }

        return $player->playerPassiveService->takeTriggered();
    }

    /** The target's life once the outcomes were applied — before any death. */
    public function getFinalTargetPv(): int
    {
        return $this->finalTargetPv ?? $this->initialTargetPv;
    }

    /** The kill report, for a caller that renders a page. */
    /** @return list<DeathReport> */
    public function getDeathReports(): array
    {
        return $this->deathReports;
    }

    /**
     * Who dies of this action: the target of the blow, with the kill going
     * to the actor; the actor of its own effects; a self-targeted action
     * is a self death.
     *
     * Here rather than in action.php so that every caller of the executor
     * inherits the rule — a move that starts an action, an API, a future
     * NPC turn.
     *
     * ponytail: PlayerService still ECHOES the kill report, so capture it
     * and let the caller place it. Drop the buffer when that report
     * becomes a view.
     */
    private function resolveDeaths(): void
    {
        if ($this->simulationMode) {
            return;
        }

        $onSelf = (int) $this->actor->id === (int) $this->target->id;

        if (!$onSelf && $this->actor->getRemaining('pv') < 1) {
            PlayerService::processSelfDeath($this->actor, 'à ses propres effets');
            $this->deathReports[] = new DeathReport(DeathReport::SUCCUMBED);
        }

        $targetPv = $this->target->getRemaining('pv');
        if ($targetPv < 1 && $targetPv !== $this->initialTargetPv) {
            if ($onSelf) {
                PlayerService::processSelfDeath($this->target, 'à ses propres effets');
            } else {
                $this->deathReports[] = PlayerService::ProcessTargetDeath($this->actor, $this->target);
            }
        }
    }

    private function applyCosts(): array
    {
        $result = array();
        foreach ($this->conditionsToPay as $conditionToPay) {
            $condition = $this->conditionRegistry->getCondition($conditionToPay->getConditionType());
            $resultsArray = $condition->applyCosts($this->actor, $this->target, $conditionToPay);
            foreach ($resultsArray as $subResult) {
                array_push($result, $subResult);
            }
        }
        return $result;
    }

    private function applyOutcomes(): void
    {
        if ($this->globalConditionsResult) {
            foreach ($this->action->getOnSuccessOutcomes() as $outcomeEntity) {
                $this->applyActionOutcome($outcomeEntity);
            }
            $this->applyEquippedItemsEffects('hit');
        } else {
            foreach ($this->action->getOnSuccessOutcomes(false) as $outcomeEntity) {
                $this->applyActionOutcome($outcomeEntity);
            }
            $this->applyEquippedItemsEffects('miss');
            $this->wearWeaponOnMiss();
        }

        // Outcomes inherited from the action's type (e.g. an attack's adrenaline).
        foreach ($this->typeOutcomeResolver->resolve($this->action) as $typeOutcome) {
            if (!$typeOutcome->getTrigger()->matches($this->globalConditionsResult)) {
                continue;
            }
            foreach ($typeOutcome->getInstructions() as $outcomeInstruction) {
                $this->applyActionOutcomeInstruction($outcomeInstruction);
            }
        }

        // Instructions added dynamically during this execution — notably the
        // MalusOutcomeInstruction a compute condition adds on a miss. These are
        // distinct from the type-level defaults, so both must run.
        foreach ($this->action->getAutomaticOutcomeInstructions() as $outcomeInstruction) {
            $this->applyActionOutcomeInstruction($outcomeInstruction);
        }
    }

    private function checkConditions(): bool
    {
        // Type-level / global preconditions (e.g. the enfers block) run first,
        // resolved from config through the action's type ancestry — the
        // data-driven replacement for what BaseCondition used to inject in code.
        // They run even when the action has no conditions of its own.
        $preconditions = $this->preconditionResolver->resolve($this->action);
        $globalConditionsResult = $this->runConditions($preconditions);
        if ($this->blocked) {
            return $globalConditionsResult;
        }

        return $this->runConditions($this->action->getConditions()->toArray()) && $globalConditionsResult;
    }

    /**
     * @param iterable<\App\Entity\ActionCondition> $conditions
     */
    private function runConditions(iterable $conditions): bool
    {
        $result = true;
        foreach ($conditions as $condEntity) {
            $condition = $this->conditionRegistry->getCondition($condEntity->getConditionType());
            if (!$condition) {
                error_log("Condition not found : ". $condEntity->getConditionType());
                return false;
            }

            $conditionResult = $this->checkWithPreconditions($condition, $condEntity);
            $result = $result && $conditionResult->isSuccess();
            array_push($this->conditionResultsArray, $conditionResult);

            /* Two sources of refusal, never conflated: what the condition IS
             * (its own immutable flag) and what just happened (a blocking
             * precondition refused this particular attempt). */
            if (!$conditionResult->isSuccess() && ($condEntity->isBlocking() || $conditionResult->isBlocking())) {
                $this->blocked = true;
                break;
            }

            // this condition has a cost and must be removed if the action is performed
            if ($condition->toRemove()) {
                array_push($this->conditionsToPay, $condEntity);
            }
        }

        return $result;
    }

    /**
     * Runs the condition-keyed preconditions (Dodge/NoBerserk/Obstacle/AntiSpell)
     * resolved from config for $condEntity's type, then the condition itself —
     * the data-driven replacement for what the *Compute conditions used to
     * array_push into their own preConditions. The blocking ones run first; when
     * one refuses, the others are skipped. Messages aggregate, and a failure
     * short-circuits the condition's check (so a failed Dodge skips the roll and
     * its miss-malus). Conditions with no preconditions configured (everything
     * but the compute family) just run their own check.
     */
    private function checkWithPreconditions(ConditionInterface $condition, ActionCondition $condEntity): ConditionResult
    {
        $this->conditionObject->setObstacleMalus(0);
        $this->conditionObject->setCharacterMalus(0);
        $preconditions = $this->conditionPreconditionResolver->resolve($condEntity->getConditionType());
        if ($preconditions === []) {
            return $this->check($condition, $condEntity);
        }

        // What can refuse the action is checked first: a refused attack must not use up the target's stance.
        $canRefuse = array_filter($preconditions, static fn (ResolvedPrecondition $precondition): bool => $precondition->isBlocking());
        $cannotRefuse = array_filter($preconditions, static fn (ResolvedPrecondition $precondition): bool => !$precondition->isBlocking());

        $success = true;
        $refused = false;
        $successMessages = [];
        $failureMessages = [];
        foreach ([...$canRefuse, ...$cannotRefuse] as $precondition) {
            if ($refused && !$precondition->isBlocking()) {
                break;
            }
            $preResult = $this->check($precondition->handler(), $condEntity);
            if ($preResult->isSuccess()) {
                $successMessages = array_merge($successMessages, $preResult->getConditionSuccessMessages());
            } else {
                $failureMessages = array_merge($failureMessages, $preResult->getConditionFailureMessages());
                // The config row says whether THIS failure refuses the action.
                $refused = $refused || $precondition->isBlocking();
            }
            $success = $success && $preResult->isSuccess();
        }

        if (!$success) {
            return new ConditionResult(false, $successMessages, $failureMessages, $refused);
        }

        return $this->check($condition, $condEntity);
    }

    private function check(ConditionInterface $condition, ActionCondition $condEntity): ConditionResult
    {
        if ($this->simulationMode && $condition instanceof NeedsTheBoardInterface) {
            return new ConditionResult(true, [], []);
        }

        // Ce point n'est atteint qu'après les préconditions, notamment Dodge.
        if ($this->protectedTarget === null && $condition instanceof \App\Action\Condition\ComputeCondition
            && !$condition instanceof \App\Action\Condition\BuffComputeCondition) {
            $protector = InterventionService::intercept($this->action, $this->actor, $this->target, $this->simulationMode, $this->simulatedProtector);
            if ($protector !== null) {
                $this->protectedTarget = $this->target;
                $this->conditionObject->interceptedDistance = \Classes\View::get_distance_to_entity(
                    $this->actor->getCoords(), $this->target->getId(), $this->target->getCoords()
                );
                $this->conditionResultsArray[] = new ConditionResult(true, [
                    new \App\Action\RuleMessage('{protecteur} intervient pour protéger {cible}.', [
                        'protecteur' => $protector->data->name, 'cible' => $this->target->data->name,
                    ]),
                ], []);
                $this->target = $protector;
                $this->initialTargetPv = $protector->getRemaining('pv');
            }
        }
        return $condition->check($this->actor, $this->target, $condEntity, $this->conditionObject);
    }

    private function applyActionOutcome(ActionOutcome $outcomeEntity): void
    {
        $outcomeInstructionService = new OutcomeInstructionService();
        $instructions = $outcomeInstructionService->getOutcomeInstructionsByOutcome($outcomeEntity->getId());

        // Execute instructions in order
        foreach ($instructions as $instruction) {
            $this->applyActionOutcomeInstruction($instruction);
        }
    }

    private function applyActionOutcomeInstruction(OutcomeInstruction $outcomeInstruction): void
    {
        $result = $outcomeInstruction->execute($this->actor, $this->target, $this->conditionObject);
        array_push($this->outcomeResultsArray, $result);
    }

    /**
     * A missed blow wears the weapon as a landed one does: a hit wears it in
     * LifeLossOutcomeInstruction, so the miss of an action that deals that
     * damage wears it here. Protections only wear when the blow lands.
     */
    private function wearWeaponOnMiss(): void
    {
        if ($this->simulationMode || $this->actor->isSimulated() || !$this->hitDealsDamage()) {
            return;
        }

        $recap = (new WearService())->wearWeaponOnAttack((int) $this->actor->id);
        if ($recap !== []) {
            $this->outcomeResultsArray[] = new OutcomeResult(true, outcomeSuccessMessages: $recap, outcomeFailureMessages: []);
        }
    }

    private function hitDealsDamage(): bool
    {
        foreach ($this->action->getOnSuccessOutcomes() as $outcomeEntity) {
            // An "always" outcome also runs on a miss: its damage wears the weapon itself.
            if ($outcomeEntity->getTrigger()->matches(false)) {
                continue;
            }
            foreach ($outcomeEntity->getInstructions() as $instruction) {
                if ($instruction instanceof \App\Action\OutcomeInstruction\LifeLossOutcomeInstruction) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The bearer's weapon effects for this outcome ('hit' or 'miss'), each
     * landed on its receiver: the bearer or the target.
     */
    private function applyEquippedItemsEffects(string $outcome): void
    {
        $types = new \App\Service\Action\ActionTypeRegistry();
        if ($types->isA($this->action, 'melee') || $types->isA($this->action, 'distance')) {

            $effectList = $this->conditionObject->getAttackEffects() ?? [];
            $effectService = new EffectService();
            $outcomeSuccessMessages = [];

            foreach ($effectList as $effect) {

                if (($effect->outcome ?? 'hit') !== $outcome) {
                    continue;
                }

                $duration = (int) ($effect->duration ?? 1);
                $value = (int) $effect->value;

                foreach ($this->strikeReceivers((string) ($effect->target ?? 'target')) as $receiver) {
                    // add_effect, not the raw insert: the cancellation cycle and pv_on_apply come with it.
                    $receiver->add_effect((string) $effect->name, $duration, $value, false, (bool) ($effect->degressive ?? false), $this->actor->getId());
                    $outcomeSuccessMessages[] = $effectService->landingMessage((string) $effect->name, $receiver->data->name, $this->actor->data->name, $duration, $value);
                }
            }

            if (!empty($outcomeSuccessMessages)) {
                $this->outcomeResultsArray[] = new OutcomeResult(true, outcomeSuccessMessages: $outcomeSuccessMessages, outcomeFailureMessages: []);
            }
        }
    }


    /**
     * Who a weapon effect lands on: the bearer or the target.
     *
     * @return list<Player>
     */
    private function strikeReceivers(string $target): array
    {
        return [$target === 'self' ? $this->actor : $this->target];
    }
}
