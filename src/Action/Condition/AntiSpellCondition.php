<?php
namespace App\Action\Condition;

use App\Entity\ActionCondition;
use App\Interface\ActorInterface;
use App\Action\Condition\ConditionObject;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterSchema;
use App\Service\EquipmentSlotService;

class AntiSpellCondition extends BaseCondition implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema();
    }

    public function check(ActorInterface $actor, ?ActorInterface $target, ActionCondition $condition, ConditionObject $conditionObject): ConditionResult
    {
        $refusals = self::refusals($actor);

        // Refusal: its config row is blocking, so nothing is paid.
        return new ConditionResult($refusals === [], [], $refusals);
    }

    /** @return list<string> one per worn item that forbids magic */
    public static function refusals(ActorInterface $actor): array
    {
        $refusals = [];
        foreach (EquipmentSlotService::wornItems($actor->getEmplacements()) as $item) {
            if (!empty($item->data->spellMalus)) {
                $refusals[] = $item->data->name . ' empêche la magie.';
            }
        }

        return $refusals;
    }

}
