<?php
namespace App\Action\Condition;

use App\Entity\ActionCondition;
use App\Interface\ActorInterface;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterSchema;
use App\Service\Map\DigLimitService;
use App\Service\Map\MaterialService;
use App\Service\Map\SolidGroundService;

/**
 * Valide la case à creuser AVANT tout paiement (même règle que
 * BuildSite : un refus bloquant n'engage aucun coût) : digX/digY au
 * POST, souterrain (z < 0), adjacente ou sous ses pieds, pas déjà
 * creusée. L'instruction digtunnel ne fait ensuite que l'effet.
 */
class DigSiteCondition extends BaseCondition implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema();
    }

    public function check(ActorInterface $actor, ?ActorInterface $target, ActionCondition $condition, ConditionObject $conditionObject): ConditionResult
    {
        $digX = $conditionObject->input('digX');
        $digY = $conditionObject->input('digY');
        if (!is_numeric($digX) || !is_numeric($digY)) {
            return new ConditionResult(false, array(), ['Aucune case à creuser fournie.'], blocking: true);
        }

        $coords = $actor->getCoords(refresh: false);

        if (max(abs((int) $digX - (int) $coords->x), abs((int) $digY - (int) $coords->y)) > 1) {
            return new ConditionResult(false, array(), ['Cette case est trop loin pour creuser.'], blocking: true);
        }

        $cell = (object) ['x' => (int) $digX, 'y' => (int) $digY, 'z' => (int) $coords->z, 'plan' => (string) $coords->plan];
        if (!(new SolidGroundService())->isFull($cell)) {
            $refusal = $cell->z < 0 ? 'Cette case est déjà creusée.' : 'Il n\'y a rien à creuser ici.';
            return new ConditionResult(false, array(), [$refusal], blocking: true);
        }

        $refusal = (new MaterialService())->digRefusal($cell);
        if ($refusal !== null) {
            return new ConditionResult(false, array(), [$refusal], blocking: true);
        }
        $limit = (new DigLimitService())->refusal($cell);
        if ($limit !== null) {
            return new ConditionResult(false, array(), [$limit], blocking: true);
        }

        return new ConditionResult(true, array(), array());
    }
}
