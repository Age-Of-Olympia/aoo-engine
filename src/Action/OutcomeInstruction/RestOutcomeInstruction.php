<?php

namespace App\Action\OutcomeInstruction;

use App\Entity\OutcomeInstruction;
use App\Action\Condition\ConditionObject;
use App\Interface\DeclaresSimulationInputsInterface;
use App\Interface\ActorInterface;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterSchema;
use App\Action\Schema\SimulationField;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class RestOutcomeInstruction extends OutcomeInstruction implements HasParameterSchemaInterface, DeclaresSimulationInputsInterface
{
    /**
     * Recovery is recup PV = remaining(a) × R / 4, recup PM = remaining(a) × RM
     * / 4, malus = remaining(mvt) / 3 — fixed reads, no parameters. Surface every
     * input so the simulated rest matches the game.
     */
    public static function simulationInputs(array $params): array
    {
        return [
            new SimulationField(SimulationField::KIND_TRAIT, SimulationField::SIDE_ACTOR, 'r', 'Acteur — r'),
            new SimulationField(SimulationField::KIND_TRAIT, SimulationField::SIDE_ACTOR, 'rm', 'Acteur — rm'),
            new SimulationField(SimulationField::KIND_REMAINING, SimulationField::SIDE_ACTOR, 'a', 'Acteur — a'),
            new SimulationField(SimulationField::KIND_REMAINING, SimulationField::SIDE_ACTOR, 'mvt', 'Acteur — mvt'),
        ];
    }

    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema();
    }

    public function execute(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject): OutcomeResult {
        
        // Rest passives (meditation, recuperation, retablissement) add their
        // computed value per action spent, on the trait they restore.
        $actions = $actor->getRemaining("a");
        $recupPV = floor($actions*$actor->caracs->r/4) + $actions * $actor->traitBonus('pv', null, $conditionObject);
        $recupPM = floor($actions*$actor->caracs->rm/4) + $actions * $actor->traitBonus('pm', null, $conditionObject);
        $recupMalus = floor($actor->getRemaining("mvt")/3) + $actions * $actor->traitBonus('malus', null, $conditionObject);

        $actor->putBonus(array('pv'=>$recupPV));
        $actor->putBonus(array('pm'=>$recupPM));
        $actor->put_malus(-$recupMalus);

        $outcomeMalusMessages = array();
        $outcomeMalusMessages[] = 'Votre repos vous retire '. $recupMalus .' malus.';
        $outcomeMalusMessages[] = 'Votre repos vous rend '. $recupPV .' PV.';
        $outcomeMalusMessages[] = 'Votre repos vous rend '. $recupPM .' PM.';

        return new OutcomeResult(true, $outcomeMalusMessages, $outcomeMalusMessages);
    }

}
