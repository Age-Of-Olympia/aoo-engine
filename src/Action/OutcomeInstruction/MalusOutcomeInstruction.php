<?php

namespace App\Action\OutcomeInstruction;

use App\Entity\OutcomeInstruction;
use App\Action\Condition\ConditionObject;
use App\Enum\FieldType;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use Doctrine\ORM\Mapping as ORM;
use Classes\Player;

#[ORM\Entity]
class MalusOutcomeInstruction extends OutcomeInstruction implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('rollDivisor', FieldType::INT, 'Diviseur du jet (0 = 1D3 seul)', default: 0),
            new ParameterField('bonusMalus', FieldType::INT, 'Bonus de malus infligé', default: 0),
            new ParameterField('to', FieldType::ENUM, 'Appliquer à', default: 'target', options: ['actor' => 'Acteur', 'target' => 'Cible']),
        );
    }

    public function execute(Player $actor, Player $target, ConditionObject $conditionObject): OutcomeResult {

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

        $to = $params["to"] ?? "target";

        $malusTot = $this->computeMalusTotal($baseRoll, $difference, false, $bonusMalus);
        $subject = $this->resolveSubject($to, $actor, $target);
        if ($subject !== null) {
            $inepuisable = $subject->playerPassiveService->triggerByName($subject->getId(), "inepuisable");
            $malusTot = $this->computeMalusTotal($baseRoll, $difference, $inepuisable, $bonusMalus);
            $subject->put_malus($malusTot);
        }

        if ($bonusMalus !== 0) {
            $malusText = ($malusText ?? (string) $baseRoll) . ' + ' . $bonusMalus . ' (Bonus compétence)';
        }
        $malusTotalTxt = $malusText !== null ? $malusText . ' = ' . $malusTot : $baseRoll;
        $subjectName = ($subject ?? $target)->data->name;
        $outcomeMalusMessages = array();
        $outcomeMalusMessages[0] = 'Votre action inflige '. $malusTotalTxt .' malus à ' . $subjectName . '.';

        return new OutcomeResult(true, $outcomeMalusMessages, array());
    }

    public function computeRollDifference(int $actorRoll, int $targetRoll, int $divisor): int
    {
        return max(0, (int) floor(($actorRoll - $targetRoll) / $divisor));
    }

    public function computeMalusTotal(int $baseRoll, int $difference, bool $inepuisable, int $bonusMalus = 0): int
    {
        $total = $baseRoll + $difference + $bonusMalus;

        return $inepuisable ? $total - 1 : $total;
    }
}
