<?php

namespace App\Action\OutcomeInstruction;

use App\Entity\OutcomeInstruction;
use App\Action\Condition\ConditionObject;
use App\Enum\FieldType;
use App\Interface\ActorInterface;
use App\Interface\HasParameterSchemaInterface;
use App\Service\PlanAdminService;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use Doctrine\ORM\Mapping as ORM;
use Classes\View;

#[ORM\Entity]
class TeleportOutcomeInstruction extends OutcomeInstruction implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('coords', FieldType::STRING, 'Destination', help: 'target, projected, opposite, dist-opposite, harpoon, ou "x,y,z,plan"'),
            new ParameterField('pushActorTrait', FieldType::TRAIT, 'Trait de poussée du lanceur', default: 'f'),
            new ParameterField('pushActorBonus', FieldType::INT, 'Bonus de poussée du lanceur', default: 0),
        );
    }

    public function execute(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject): OutcomeResult {
        $params =$this->getParameters();
        // e.g. { "coords": "target" }

        $coords = $params['coords'];
        $pushActorTrait = (string) ($params['pushActorTrait'] ?? 'f');
        $pushActorBonus = (int) ($params['pushActorBonus'] ?? 0);
        $outcomeSuccessMessages = array();
        switch ($coords) {
            case 'target':
                // Copies: the helper moves the coords it is given to the free cell.
                $goCoords = clone $target->coords;
                $coordsId = View::get_free_coords_id_arround($goCoords);
                $outcomeSuccessMessages[0] = $actor->data->name . ' saute sur ' .$target->data->name. ' !';
                $actor->go($coordsId);
                break;
            case 'projected':
                $goCoords = clone $actor->coords;
                $coordsId = View::get_free_coords_id_arround($goCoords);
                $target->go($coordsId);
                $outcomeSuccessMessages[0] = $target->data->name . ' est projeté !';
                break;
            case 'opposite':
                // Mirror the actor through the target: one cell per cell of distance.
                $outcomeSuccessMessages[0] = $this->push($actor, $target, $conditionObject, [
                    $target->coords->x - $actor->coords->x,
                    $target->coords->y - $actor->coords->y,
                    $target->coords->z - $actor->coords->z,
                ], $pushActorTrait, $pushActorBonus);
                break;
            case 'dist-opposite':
                // One cell further from the actor, whatever the distance.
                $outcomeSuccessMessages[0] = $this->push($actor, $target, $conditionObject, [
                    self::direction($target->coords->x, $actor->coords->x),
                    self::direction($target->coords->y, $actor->coords->y),
                    self::direction($target->coords->z, $actor->coords->z),
                ], $pushActorTrait, $pushActorBonus);
                break;
            case 'harpoon':
                // One cell closer to the actor.
                $outcomeSuccessMessages[0] = $this->push($actor, $target, $conditionObject, [
                    -self::direction($target->coords->x, $actor->coords->x),
                    -self::direction($target->coords->y, $actor->coords->y),
                    -self::direction($target->coords->z, $actor->coords->z),
                ], $pushActorTrait, $pushActorBonus);
                break;
            default:
                $explodedCoord = explode(',', $coords);
                $coordX = $explodedCoord[0] == "x"?$actor->coords->x:$explodedCoord[0];
                $coordY = $explodedCoord[1] == "y"?$actor->coords->y:$explodedCoord[1];
                $coordZ = $explodedCoord[2] == "z"?$actor->coords->z:$explodedCoord[2];
                $plan = $explodedCoord[3] == "plan"?$actor->coords->plan:$explodedCoord[3];
                // go() would create coords on an unknown plan: refuse instead.
                if (!(new PlanAdminService())->planExists((string) $plan)) {
                    error_log('[tp] action ' . ($this->getOutcome()?->getAction()?->getName() ?? '?') . ' vers un plan inconnu : ' . $plan);
                    return new OutcomeResult(false, outcomeSuccessMessages: array(), outcomeFailureMessages: array(
                        'Cette téléportation mène vers un plan inexistant (« ' . $plan . ' »). Signalez ce bug à l\'équipe.'
                    ));
                }
                $tpCoords = (object) array(
                    'x'=>$coordX,
                    'y'=>$coordY,
                    'z'=>$coordZ,
                    'plan'=>$plan
                );
                $actor->go($tpCoords);
                break;
        }

        $this->getOutcome()->getAction()->setRefreshScreen(true);

        return new OutcomeResult(true, outcomeSuccessMessages:$outcomeSuccessMessages, outcomeFailureMessages: array());
    }

    /** Push roll, then move the target by [dx, dy, dz] when that cell is free. */
    private function push(
        ActorInterface $actor,
        ActorInterface $target,
        ConditionObject $conditionObject,
        array $delta,
        string $pushActorTrait,
        int $pushActorBonus
    ): string {
        $goCoords = (object) array(
            'x' => $target->coords->x + $delta[0],
            'y' => $target->coords->y + $delta[1],
            'z' => $target->coords->z + $delta[2],
            'plan' => $target->coords->plan);
        if (!View::is_free($goCoords)) {
            return $target->data->name . ' est bloqué et ne bouge pas.';
        }
        if (!$actor->getPush($target, $conditionObject, $pushActorTrait, $pushActorBonus)) {
            return $target->data->name . ' reste stable.';
        }
        $target->go($goCoords);
        // Pushed off an edge: the target falls, it chose nothing
        $falls = new \App\Service\Map\FallService();
        if ($target instanceof \Classes\Player && $falls->isEmpty($goCoords)
            && !$target->effectService->grantsFlight($target->getEffects()) && $falls->landing($goCoords) !== null) {
            $falls->fall($target);

            return $target->data->name . ' est repoussé dans le vide et tombe !';
        }
        return $target->data->name . ' est repoussé !';
    }

    private static function direction(int|float $target, int|float $actor): int
    {
        return match (true) {
            $target > $actor => 1,
            $target < $actor => -1,
            default => 0,
        };
    }

}
