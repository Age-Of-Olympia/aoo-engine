<?php

namespace App\Action\Condition;

use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use App\Entity\ActionCondition;
use App\Enum\FieldType;
use App\Interface\ActorInterface;
use App\Interface\HasParameterSchemaInterface;
use App\Service\EffectService;

class RequiresTargetEffectCondition extends BaseCondition implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('effect', FieldType::EFFECT, 'Effet requis sur la cible', required: true),
            new ParameterField('minimum', FieldType::INT, 'Intensité minimale', default: 1),
        );
    }

    public function check(ActorInterface $actor, ?ActorInterface $target, ActionCondition $condition, ConditionObject $conditionObject): ConditionResult
    {
        $params = $condition->getParameters();
        $name = (string) ($params['effect'] ?? '');
        $minimum = max(1, (int) ($params['minimum'] ?? 1));
        if ($target && (int) EffectService::findCarriedEffect($target->getEffects(), $name)?->getValue() >= $minimum) {
            return new ConditionResult(true, [], []);
        }
        $label = (new EffectService())->getLabel($name);
        return new ConditionResult(false, [], [
            "La cible doit subir l’effet $label avec une intensité d’au moins $minimum.",
        ], blocking: true);
    }
}
