<?php

namespace App\Action\OutcomeInstruction;

use App\Entity\OutcomeInstruction;
use App\Action\Condition\ConditionObject;
use App\Enum\FieldType;
use App\Interface\ActorInterface;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class RemoveMalusOutcomeInstruction extends OutcomeInstruction implements HasParameterSchemaInterface
{
    // The malus removed scales off the actor's `actorCarac` ($actor->caracs->{...}
    // / caracDivisor) — always the actor, even when the target receives it.
    // The simulator derives that input from the TRAIT field below; a fixed-only
    // config (fixedMalus, no trait) surfaces nothing.
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('actorCarac', FieldType::TRAIT, 'Caractéristique source', default: 0),
            new ParameterField('caracDivisor', FieldType::INT, 'Diviseur de la caractéristique', default: 1),
            new ParameterField('fixedMalus', FieldType::INT, 'Malus fixe', default: 0),
        );
    }

    public function execute(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject): OutcomeResult {

        $params = $this->getParameters();
        $actorCarac = $params['actorCarac'] ?? 0;
        $divisor = (int) ($params['caracDivisor'] ?? 1);
        $hasCarac = !empty($actorCarac);

        $caracValue = $hasCarac ? (float) $actor->caracs->{$actorCarac} : 0.0;
        $malus = $this->computeMalusToRemove((int) ($params['fixedMalus'] ?? 0), $hasCarac, $caracValue, $divisor);

        $receiver = $this->receiver($actor, $target);
        $receiver->put_malus(-$malus);

        $outcomeMalusMessages = array();
        $outcomeMalusMessages[0] = 'Votre action retire '. $malus .' malus à ' . $receiver->data->name . '.';

        return new OutcomeResult(true, $outcomeMalusMessages, array());
    }

    public function computeMalusToRemove(int $fixedMalus, bool $hasCarac, float $caracValue, int $divisor): int
    {
        $malus = $fixedMalus;

        if ($hasCarac) {
            $malus = (int) floor($caracValue / $divisor);
        }

        return $malus;
    }

}
