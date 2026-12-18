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
            new ParameterField('bonusMalus', FieldType::INT, 'Bonus de malus infligé', default: 0),
        );
    }

    public function execute(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject): OutcomeResult {

        $baseRoll = random_int(1, 3);
        $params = $this->getParameters();
        $bonusMalus = (int) ($params['bonusMalus'] ?? 0);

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
        $malusTot = $this->computeMalusTotal($baseRoll, $difference, (int) $reduced?->getValue(), $bonusMalus);
        $receiver->put_malus($malusTot);

        if ($bonusMalus !== 0) {
            $malusText = ($malusText ?? (string) $baseRoll) . ' + ' . $bonusMalus . ' (Bonus compétence)';
        }
        $malusTotalTxt = $malusText !== null ? $malusText . ' = ' . $malusTot : $baseRoll;
        $outcomeMalusMessages = array();
        $outcomeMalusMessages[0] = 'Votre action inflige '. $malusTotalTxt .' malus à ' . $receiver->data->name . '.';

        return new OutcomeResult(true, $outcomeMalusMessages, array());
    }

    public function computeRollDifference(int $actorRoll, int $targetRoll, int $divisor): int
    {
        return max(0, (int) floor(($actorRoll - $targetRoll) / $divisor));
    }

    public function computeMalusTotal(int $baseRoll, int $difference, int $reduction, int $bonusMalus = 0): int
    {
        return $baseRoll + $difference + $bonusMalus - $reduction;
    }
}
