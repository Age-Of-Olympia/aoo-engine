<?php

namespace App\Action\OutcomeInstruction;

use App\Entity\OutcomeInstruction;
use App\Action\Condition\ConditionObject;
use App\Interface\ActorInterface;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterSchema;
use Doctrine\ORM\Mapping as ORM;


#[ORM\Entity]
class AddRaceActionsOutcomeInstruction extends OutcomeInstruction implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema();
    }

    public function execute(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject): OutcomeResult {

        (new \App\Service\PlayerActionsService())
            ->grantRaceStarterPack($actor->id, $actor->data->race);

        return new OutcomeResult(true, array(), array());
    }

}
