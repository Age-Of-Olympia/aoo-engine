<?php
namespace App\Action\Condition;

use Classes\View;

use App\Entity\ActionCondition;
use App\Interface\ActorInterface;
use App\Action\Condition\ConditionObject;
use App\Interface\DeclaresSimulationInputsInterface;
use App\Enum\FieldType;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use App\Action\Schema\SimulationField;

class RequiresDistanceCondition extends BaseCondition implements HasParameterSchemaInterface, DeclaresSimulationInputsInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('min', FieldType::INT, 'Distance minimale', default: 0),
            new ParameterField('max', FieldType::INT, 'Distance maximale', default: 0),
        );
    }

    public function simulationInputs(array $params): array
    {
        return [new SimulationField(SimulationField::KIND_DISTANCE, SimulationField::SIDE_SHARED, 'distance', 'Distance (cases)')];
    }

    /**
     * Zero and null both mean "no limit" for the minimum; without a minimum,
     * no maximum means the actor's own cell.
     *
     * @param array{min?: ?int, max?: ?int} $params
     */
    public static function accepts(array $params, int $distance): bool
    {
        $min = $params['min'] ?? null;
        $max = $params['max'] ?? null;

        return $min == null
            ? $distance <= (int) $max
            : $distance >= $min && ($max == null || $distance <= $max);
    }

    public function check(ActorInterface $actor, ?ActorInterface $target, ActionCondition $condition, ConditionObject $conditionObject): ConditionResult
    {
        $result = new ConditionResult(true, array(), array());
        if (!$target) {
            $errorMessage[0] = "Aucune cible n'a été spécifiée.";
            return new ConditionResult(false, array(), $errorMessage);
        }

        $params = $condition->getParameters(); // e.g. { "max": 1 }
        $maxDist = $params['max'] ?? null;
        $minDist = $params['min'] ?? null;

        /* To the ENTITY: one is next to an object as soon as one is next to
         * any of its cells. */
        $distance = View::get_distance_to_entity($actor->getCoords(), $target->getId(), $target->getCoords());

        if (self::accepts($params, $distance)) {
            return $result;
        }

        if ($minDist == null) {
            $errorMessage[0] = "La cible est trop loin ! (distance $distance > max $maxDist)";
            return new ConditionResult(false, array(), $errorMessage);
        }

        if ($maxDist == null) {
            $errorMessage[0] = "La cible est trop proche ! (distance $distance < min $minDist)";
            return new ConditionResult(false, array(), $errorMessage);
        }

        $errorMessage[0] = "La cible n'est pas à la bonne distance ! (distance $distance < min $minDist ou distance $distance > max $maxDist)";
        return new ConditionResult(false, array(), $errorMessage);
    }

}
