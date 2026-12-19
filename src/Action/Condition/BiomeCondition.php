<?php

namespace App\Action\Condition;

use App\Action\Schema\ParameterSchema;
use App\Entity\ActionCondition;
use App\Interface\ActorInterface;
use App\Interface\NeedsTheBoardInterface;
use App\Service\Action\ActionTypeRegistry;
use App\Service\Map\BiomeRulesService;

/** Refuses an action the biome types of the actor's cell don't allow. */
class BiomeCondition extends BaseCondition implements NeedsTheBoardInterface
{
    /** No parameter: the biome types hold the lists */
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema();
    }

    public function check(ActorInterface $actor, ?ActorInterface $target, ActionCondition $condition, ConditionObject $conditionObject): ConditionResult
    {
        $action = $condition->getAction();
        $refusal = $action === null || $actor->coords === null ? null : (new BiomeRulesService())->actionRefusal(
            $actor->coords,
            (string) $action->getName(),
            array_values((new ActionTypeRegistry())->typeKeysForAction($action))
        );

        return $refusal === null
            ? new ConditionResult(true, [], [])
            : new ConditionResult(false, [], [$refusal], blocking: true);
    }
}
