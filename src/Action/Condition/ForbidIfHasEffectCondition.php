<?php

namespace App\Action\Condition;

use App\Action\MessagePart;
use App\Action\RuleMessage;
use App\Entity\ActionCondition;
use App\Interface\ActorInterface;
use App\Action\Condition\ConditionObject;
use App\Enum\FieldType;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use App\Service\EffectService;

class ForbidIfHasEffectCondition extends BaseCondition implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('actorEffect', FieldType::EFFECT, "Effet interdit sur l'acteur"),
            new ParameterField('targetEffect', FieldType::EFFECT, 'Effet interdit sur la cible'),
            new ParameterField('actorEffects', FieldType::EFFECT, "Effets interdits (acteur)", multiple: true),
            new ParameterField('targetEffects', FieldType::EFFECT, 'Effets interdits (cible)', multiple: true),
        );
    }

    public function check(ActorInterface $actor, ?ActorInterface $target, ActionCondition $condition, ConditionObject $conditionObject): ConditionResult
    {
        $params = $condition->getParameters() ?? []; // e.g. { "actorEffect": "adrenaline" }

        $messages = $this->refusals($actor, 'Vous êtes', $params['actorEffect'] ?? '', $params['actorEffects'] ?? []);
        if ($target !== null) {
            array_push($messages, ...$this->refusals($target, $target->get_data()->name . ' est', $params['targetEffect'] ?? '', $params['targetEffects'] ?? []));
        }

        return new ConditionResult($messages === [], array(), $messages);
    }

    /**
     * One line per forbidden effect the bearer carries.
     *
     * @param string       $bearerIs "Vous êtes", "Dorna est"
     * @param list<string> $others
     * @return list<RuleMessage>
     */
    private function refusals(ActorInterface $bearer, string $bearerIs, string $effectName, array $others): array
    {
        $effects = new EffectService();
        $messages = [];
        foreach (array_filter([$effectName, ...$others]) as $name) {
            if ($bearer->have_effect($name)) {
                $messages[] = new RuleMessage('{porteur} sous l\'effet {effet}', [
                    'porteur' => $bearerIs,
                    'effet' => new MessagePart($effects->getLabel($name), icon: $effects->getIcon($name)),
                ]);
            }
        }

        return $messages;
    }
}
