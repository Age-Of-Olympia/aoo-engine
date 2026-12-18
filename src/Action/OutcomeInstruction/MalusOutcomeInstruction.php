<?php

namespace App\Action\OutcomeInstruction;

use App\Entity\OutcomeInstruction;
use App\Action\Condition\ConditionObject;
use App\Enum\FieldType;
use App\Enum\PassiveRule;
use App\Interface\ActorInterface;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class MalusOutcomeInstruction extends OutcomeInstruction implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('rollDivisor', FieldType::INT, 'Diviseur du jet (0 = 1D3 seul)', default: 0),
        );
    }

    public function execute(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject): OutcomeResult {

        $baseRoll = random_int(1, 3);
        $params = $this->getParameters();

        $difference = 0;
        $malusText = null;
        if (!empty($params['rollDivisor'])) {
            $difference = $this->computeRollDifference(
                (int) $conditionObject->getActorRoll(),
                (int) $conditionObject->getTargetRoll(),
                (int) $params['rollDivisor']
            );
            $malusText = $baseRoll . ' + ' . $difference . ' (Jet)';
        }

        $receiver = $this->receiver($actor, $target);
        $reduced = $receiver->playerPassiveService->passiveByRule($receiver->getId(), PassiveRule::MalusTakenReduced);
        if ($reduced !== null) {
            $receiver->playerPassiveService->markTriggered($reduced);
        }
        $malusTot = $this->computeMalusTotal($baseRoll, $difference, (int) $reduced?->getValue());
        $receiver->put_malus($malusTot);

        $malusTotalTxt = $malusText !== null ? $malusText . ' = ' . $malusTot : $baseRoll;
        $outcomeMalusMessages = array();
        $outcomeMalusMessages[0] = 'Votre action inflige '. $malusTotalTxt .' malus à ' . $receiver->data->name . '.';

        return new OutcomeResult(true, $outcomeMalusMessages, array());
    }

    public function computeRollDifference(int $actorRoll, int $targetRoll, int $divisor): int
    {
        return max(0, (int) floor(($actorRoll - $targetRoll) / $divisor));
    }

    public function computeMalusTotal(int $baseRoll, int $difference, int $reduction): int
    {
        return $baseRoll + $difference - $reduction;
    }
}