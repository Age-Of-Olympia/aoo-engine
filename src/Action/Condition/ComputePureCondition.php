<?php
namespace App\Action\Condition;

use App\Action\Combat\CombatResolver;
use App\Action\Combat\RollDetail;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterSchema;
use Classes\Dice;

class ComputePureCondition extends AbstractComputeCondition implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return ComputeCondition::parameterSchema();
    }

    protected function computeActor($actor, $dice, $conditionObject)
    {
        $actorRoll = (new CombatResolver($dice))->rollDetailed(
            (int) $actor->caracs->{$this->actorRollTrait},
            (bool) $conditionObject->getActorAdvantage(),
            (bool) $conditionObject->getActorDisadvantage()
        );
        $bonus = (int) $conditionObject->getActorRollBonus();
        $distanceMalus = $this->getDistanceMalus();
        $rollSum = array_sum($actorRoll->roll);
        $total = $rollSum + $bonus - $distanceMalus;

        $detail = new RollDetail(
            name: $actor->data->name,
            rollSum: $rollSum,
            bonus: $bonus,
            distanceMalus: $distanceMalus,
            total: $total,
            advantage: $actorRoll,
            isActor: true,
            isPure: true,
        );

        $conditionObject->setActorRoll($total);
        $conditionObject->setIsMagical($actor->hasMagicalItemEquipped());
        $conditionObject->setAttackEffects($actor->getEquipedItemsEffects());

        return array($actorRoll->roll, $total, $detail);
    }

    protected function computeTarget($target, $dice, $conditionObject)
    {
        $traitsArray = explode('/', $this->targetRollTrait);
        if (sizeof($traitsArray) == 1) {
            $targetRollTraitValue = $target->caracs->{$this->targetRollTrait};
        } else if (sizeof($traitsArray) == 2) {
            $option1 = $target->caracs->{$traitsArray[0]};
            $option2 = $target->caracs->{$traitsArray[1]};
            $targetRollTraitValue = max($option1, $option2);
        } else {
            return array(0, 0, "Impossible de calculer, erreur de paramétrage.");
        }

        return $this->rollPureDefense($target->data->name, (int) $targetRollTraitValue, $dice, $conditionObject);
    }

    /** @return array{array<int, int>, int, RollDetail} rolls, total, detail */
    protected function rollPureDefense(string $targetName, int $traitValue, Dice $dice, ConditionObject $conditionObject): array
    {
        $targetRoll = (new CombatResolver($dice))->rollDetailed(
            $traitValue,
            (bool) $conditionObject->getTargetAdvantage(),
            (bool) $conditionObject->getTargetDisadvantage()
        );
        $bonus = (int) $conditionObject->getTargetRollBonus();
        $rollSum = array_sum($targetRoll->roll);
        $total = $rollSum + $bonus;

        $detail = new RollDetail(
            name: $targetName,
            rollSum: $rollSum,
            bonus: $bonus,
            total: $total,
            advantage: $targetRoll,
            isPure: true,
        );

        $conditionObject->setTargetRoll($total);

        return array($targetRoll->roll, $total, $detail);
    }

}
