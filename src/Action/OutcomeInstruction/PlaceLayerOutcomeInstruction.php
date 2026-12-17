<?php

namespace App\Action\OutcomeInstruction;

use App\Entity\OutcomeInstruction;
use App\Action\Condition\BuildSitePick;
use App\Action\Condition\ConditionObject;
use App\Enum\FieldType;
use App\Interface\ActorInterface;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use Classes\Db;
use Classes\View;
use Doctrine\ORM\Mapping as ORM;

/**
 * Pose une COUCHE de sol (route…) sur une case adjacente — le pendant
 * de PlaceStructure pour ce qui ne devient pas une entité-obstacle :
 * une route se marche, elle n'occupe pas la case. Remplace le dernier
 * usage de build.php.
 *
 * Même choix de case que PlaceStructure (build_picker.js → BuildSite,
 * sinon première case libre adjacente) ; refuse une case qui porte
 * déjà cette couche.
 */
#[ORM\Entity]
class PlaceLayerOutcomeInstruction extends OutcomeInstruction implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('layer', FieldType::STRING, 'Couche (table map_*)', required: true, help: 'ex. routes — écrit dans map_{couche}'),
            new ParameterField('name', FieldType::STRING, 'Nom posé', required: true, help: "ex. route — le sprite img/{couche}/{nom}"),
        );
    }

    public function execute(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject): OutcomeResult
    {
        $params = $this->getParameters() ?? [];
        // Blindage du nom de table : la couche vient des paramètres d'action
        // (admin), jamais d'une entrée joueur — mais un identifiant strict
        // coûte une ligne.
        $layer = preg_replace('/[^a-z_]/', '', (string) ($params['layer'] ?? ''));
        $name = (string) ($params['name'] ?? '');

        if ($layer === '' || $name === '') {
            return new OutcomeResult(false, outcomeSuccessMessages: array(), outcomeFailureMessages: ['Couche ou nom manquant.']);
        }

        if (!isset($actor->coords)) {
            $actor->getCoords();
        }

        if ($actor->isSimulated()) {
            return new OutcomeResult(true, outcomeSuccessMessages: ['Poserait : ' . $name . '.'], outcomeFailureMessages: array());
        }

        $goCoords = clone $actor->coords;

        if (BuildSitePick::requested($conditionObject)) {
            $picked = $conditionObject->getBuildCoords() ?? BuildSitePick::resolve($conditionObject, $actor->coords);

            if ($picked === null) {
                return new OutcomeResult(false, outcomeSuccessMessages: array(), outcomeFailureMessages: [BuildSitePick::REFUSAL]);
            }

            $goCoords = $picked;
        } else {
            View::get_free_coords_id_arround($goCoords, 1);
        }

        $laid = (new \App\Service\Map\GroundLayerService())->lay($layer, $name, $goCoords, (int) $actor->id);

        if (!$laid['ok']) {
            return new OutcomeResult(false, outcomeSuccessMessages: array(), outcomeFailureMessages: [$laid['message']]);
        }

        $this->getOutcome()?->getAction()?->setRefreshScreen(true);

        return new OutcomeResult(true, outcomeSuccessMessages: [$laid['message']], outcomeFailureMessages: array());
    }
}
