<?php

namespace App\Action\Condition;

use App\Action\Combat\CombatResolver;
use App\Action\OutcomeInstruction\LifeLossOutcomeInstruction;
use App\Action\OutcomeInstruction\MalusOutcomeInstruction;
use App\Entity\ActionCondition;
use App\Interface\ActorInterface;
use Classes\Dice;
use Classes\View;

/**
 * Shared engine for the opposed-roll "compute" conditions. It owns the parts
 * that were duplicated verbatim between ComputeCondition (RollDetailView output)
 * and ComputePureCondition ("Jet pur" output): parameter unpacking, passive
 * modifiers, distance, the opposed-roll resolution and the malus-on-miss.
 *
 * Subclasses provide only the roll math + tooltip via computeActor()/
 * computeTarget(); distance behaviour is overridable for ranged variants.
 */
abstract class AbstractComputeCondition extends BaseCondition
{
    protected int $distance;
    protected string $throwName = "Le tir";
    protected string $actorRollTrait;
    protected string $targetRollTrait;
    protected ?Dice $dice = null;

    public function __construct(?Dice $dice = null)
    {
        $this->dice = $dice;
        // Dodge/NoBerserk preconditions used to be pushed here; they are now
        // data-driven, resolved per condition type by ConditionPreconditionResolver
        // and run by ActionExecutorService.
    }

    public function check(ActorInterface $actor, ?ActorInterface $target, ActionCondition $condition, ConditionObject $conditionObject): ConditionResult
    {
        if (!$target) {
            return new ConditionResult(false, ["Aucune cible spécifiée."], []);
        }

        $params = $condition->getParameters();
        $this->actorRollTrait = $params['actorRollType'] ?? null;
        $this->targetRollTrait = $params['targetRollType'] ?? null;
        $conditionObject->setActorRollBonus($params['actorRollBonus'] ?? 0);
        $conditionObject->setTargetRollBonus($params['targetRollBonus'] ?? 0);
        $conditionObject->setActorRollTrait($params['actorRollType'] ?? 0);
        $conditionObject->setTargetRollTrait($params['targetRollType'] ?? 0);
        $conditionObject->setActorAdvantage($params['actorAdvantage'] ?? false);
        $conditionObject->setTargetAdvantage($params['targetAdvantage'] ?? false);
        $conditionObject->setActorDisadvantage($params['actorDisadvantage'] ?? false);
        $conditionObject->setTargetDisadvantage($params['targetDisadvantage'] ?? false);

        $this->applyActorPassives($actor, $conditionObject);
        $this->applyTargetPassives($target, $conditionObject);

        $this->distance = View::get_distance_to_entity($actor->getCoords(), $target->getId(), $target->getCoords());

        $result = $this->computeAttack($actor, $target, $conditionObject);

        if (!$result->isSuccess()) {
            $condition->getAction()->addAutomaticOutcomeInstruction(new MalusOutcomeInstruction());
        }

        return $result;
    }

    /** Apply the jump landing check from the melee roll, even when that attack misses. */
    protected function appendJumpDistanceResult(
        ConditionResult $result,
        ActorInterface $actor,
        ?ActorInterface $target,
        ActionCondition $condition,
        ConditionObject $conditionObject
    ): ConditionResult {
        if ($target === null || !$this->hasJumpInfluence($condition) || !($actor instanceof \Classes\Player)) {
            return $result;
        }

        $rollTrait = (int) floor(((int) $actor->caracs->cc + (int) $actor->caracs->agi) / 2);
        $roll = (new CombatResolver($this->dice))->roll($rollTrait);
        $total = array_sum($roll);
        $obstacleMalus = $conditionObject->getObstacleMalus();
        $characterMalus = $conditionObject->getCharacterMalus();
        $threshold = self::triangularNumber($this->distance + 1) + $obstacleMalus + $characterMalus;
        $thresholdDetails = [];
        if ($obstacleMalus > 0) {
            $thresholdDetails[] = '+' . $obstacleMalus . ' obstacle' . ($obstacleMalus > 1 ? 's' : '');
        }
        if ($characterMalus > 0) {
            $thresholdDetails[] = '+' . $characterMalus . ' personnages';
        }
        $thresholdDetail = $thresholdDetails !== [] ? ' (' . implode(', ', $thresholdDetails) . ')' : '';
        $message = 'Jet de saut : ' . $total . ' contre un seuil de ' . $threshold . $thresholdDetail . '.';

        if ($total < $threshold) {
            $damage = $threshold - $total;
            $actor->putBonus(['pv' => -$damage]);
            $message .= ' ' . $actor->get_data()->name . ' ne se réceptionne pas correctement et perd ' . $damage . ' PV en tombant.';
        } else {
            $message .= ' ' . $actor->get_data()->name . ' se réceptionne parfaitement !';
        }

        $successMessages = $result->getConditionSuccessMessages() ?? [];
        $failureMessages = $result->getConditionFailureMessages() ?? [];
        if ($result->isSuccess()) {
            $successMessages[] = $message;
        } else {
            $failureMessages[] = $message;
        }

        return new ConditionResult($result->isSuccess(), $successMessages, $failureMessages, $result->isBlocking());
    }

    private function hasJumpInfluence(ActionCondition $condition): bool
    {
        foreach ($condition->getAction()?->getOutcomes() ?? [] as $outcome) {
            foreach ($outcome->getInstructions() as $instruction) {
                if ($instruction instanceof LifeLossOutcomeInstruction
                    && ($instruction->getParameters()['saut'] ?? false)) {
                    return true;
                }
            }
        }

        return false;
    }

    protected static function triangularNumber(int $value): int
    {
        return intdiv($value * ($value + 1), 2);
    }

    private function applyActorPassives(ActorInterface $actor, ConditionObject $conditionObject): void
    {
        foreach ($actor->playerPassiveService->getPassivesByPlayerId($actor->getId()) as $actorPassive) {
            if (in_array($this->actorRollTrait, $actorPassive->getTraits()) && ($actorPassive->getType() == "att" || $actorPassive->getType() == "mixte")) {
                if ($actor->playerPassiveService->checkPassiveConditionsByPlayerById($actor, $actorPassive, $conditionObject)) {
                    if ($actorPassive->getCarac() == "advantage") {
                        $conditionObject->setActorAdvantage(true);
                        $actor->playerPassiveService->markTriggered($actorPassive);
                    } else {
                        $conditionObject->addActorRollBonus($actor->playerPassiveService->getComputedValueByPlayerIdById($actor->id, $actorPassive->getId()));
                    }
                }
            }
        }
    }

    private function applyTargetPassives(ActorInterface $target, ConditionObject $conditionObject): void
    {
        foreach ($target->playerPassiveService->getPassivesByPlayerId($target->getId()) as $targetPassive) {
            if (in_array($this->targetRollTrait, $targetPassive->getTraits()) && ($targetPassive->getType() == "def" || $targetPassive->getType() == "mixte")) {
                if ($target->playerPassiveService->checkPassiveConditionsByPlayerById($target, $targetPassive, $conditionObject)) {
                    if ($targetPassive->getCarac() == "advantage") {
                        $conditionObject->setTargetAdvantage(true);
                        $target->playerPassiveService->markTriggered($targetPassive);
                    } else {
                        $conditionObject->addTargetRollBonus($target->playerPassiveService->getComputedValueByPlayerIdById($target->id, $targetPassive->getId()));
                    }
                }
            }
        }
    }

    private function computeAttack(ActorInterface $actor, ?ActorInterface $target, ConditionObject $conditionObject): ConditionResult
    {
        $dice = $this->dice ?? new Dice(3);

        list($actorRoll, $actorTotal, $actorTxt) = $this->computeActor($actor, $dice, $conditionObject);
        $conditionDetailsSuccess[0] = $actorTxt;
        list($targetRoll, $targetTotal, $targetTxt) = $this->computeTarget($target, $dice, $conditionObject);
        // Le jet adverse existe mécaniquement même contre une structure,
        // mais un bâtiment « n'esquive » pas aux yeux du joueur : sa
        // ligne « Jet … » n'est pas affichée.
        if (\App\Enum\EntityCategory::fromPlayerType($target->data->player_type ?? 'real') !== \App\Enum\EntityCategory::Structure) {
            $conditionDetailsSuccess[1] = $targetTxt;
        }

        $checkAboveDistance = $this->checkDistanceCondition($actorTotal, $actor);

        $rollResult = (new CombatResolver())->resolve($actorTotal, $targetTotal, $checkAboveDistance);
        $success = !AUTO_FAIL && $rollResult->hit;

        $conditionDetailsFailure = array();
        if (!$success) {
            $conditionDetailsFailure = $conditionDetailsSuccess;
            if (!$checkAboveDistance) {
                $conditionDetailsFailure[] = $this->throwName." n'atteint pas sa cible ! Il fallait un jet supérieur à ". $this->getDistanceTreshold($actor) . ".";
            }
        }

        return new ConditionResult($success, $conditionDetailsSuccess, $conditionDetailsFailure);
    }

    /** @return array [rolls, total, tooltip html] */
    abstract protected function computeActor($actor, $dice, $conditionObject);

    /** @return array [rolls, total, tooltip html] */
    abstract protected function computeTarget($target, $dice, $conditionObject);

    /**
     * A defence passive that swaps the target's roll value: applied, and noted
     * for the journal, only when the target holds it and the swap changes the value.
     */
    protected function passiveDefense(ActorInterface $target, string $passiveName, float|int $current, float|int $withPassive): float|int
    {
        return $withPassive != $current && $target->playerPassiveService->triggerByName($target->getId(), $passiveName) ? $withPassive : $current;
    }

    /** Minimum actor roll to reach a target $this->distance away; 0 = no threshold (melee). */
    protected function getDistanceTreshold(ActorInterface $actor): int
    {
        return 0;
    }

    private function checkDistanceCondition(int $actorTotal, ActorInterface $actor): bool
    {
        return !$this->requiresDistanceThreshold() || $actorTotal >= $this->getDistanceTreshold($actor);
    }

    /** By default, rolls at distance 0 or 1 skip the distance threshold. */
    protected function requiresDistanceThreshold(): bool
    {
        return $this->distance > 1;
    }

    protected function getDistanceMalus(ActorInterface $actor): int
    {
        return 0;
    }
}
