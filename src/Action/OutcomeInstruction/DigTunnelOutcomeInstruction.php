<?php

namespace App\Action\OutcomeInstruction;

use App\Action\Condition\ConditionObject;
use App\Entity\OutcomeInstruction;
use App\Enum\FieldType;
use App\Interface\ActorInterface;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use Classes\Db;
use Classes\Item;
use Classes\View;
use Doctrine\ORM\Mapping as ORM;

/**
 * Creuse une galerie (la tuile de sol du paramètre `tile`, 'caverne' par défaut) sur la case PLEINE visée (sous terre, ou une matière peinte à n'importe quel niveau)
 * — l'action `creuser`, déclenchée par le déplacement (go.php POSTe
 * digX/digY avant d'invoquer le moteur ; le mouvement démarre des
 * actions, cadrage du 2026-07-19). La case est relue ici avec les mêmes
 * gardes, qu'on arrive par go.php ou par un POST direct d'action.php :
 * même plan, même z, adjacente (ou sous ses pieds), pas déjà
 * creusée — un POST forgé ne creuse que ce qu'un pas légitime creuserait.
 *
 * Sans Pioche en main, creuser inflige MALUS_PER_MINE (la confirmation
 * préalable est le rôle de go.php — annuler ne dépense rien). L'XP (1,
 * = XP_PER_MINE) vient de la règle du type 'search' — pas de put_xp ici.
 */
#[ORM\Entity]
class DigTunnelOutcomeInstruction extends OutcomeInstruction implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('tile', FieldType::TILE, 'Tuile de sol creusée', default: 'caverne'),
        );
    }

    public function execute(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject): OutcomeResult
    {
        $digX = $conditionObject->input('digX');
        $digY = $conditionObject->input('digY');
        if (!is_numeric($digX) || !is_numeric($digY)) {
            return new OutcomeResult(false, outcomeSuccessMessages: array(), outcomeFailureMessages: ['Aucune case à creuser fournie.']);
        }

        if (!isset($actor->coords)) {
            $actor->getCoords();
        }

        if ($actor->isSimulated()) {
            return new OutcomeResult(true, outcomeSuccessMessages: ['Creuserait la case (' . (int) $digX . ', ' . (int) $digY . ').'], outcomeFailureMessages: array());
        }

        $z = (int) $actor->coords->z;
        if (max(abs((int) $digX - (int) $actor->coords->x), abs((int) $digY - (int) $actor->coords->y)) > 1) {
            return new OutcomeResult(false, outcomeSuccessMessages: array(), outcomeFailureMessages: ['Cette case est trop loin pour creuser.']);
        }

        $goCoords = (object) ['x' => (int) $digX, 'y' => (int) $digY, 'z' => $z, 'plan' => (string) $actor->coords->plan];
        $coordsId = View::get_coords_id($goCoords);
        if ($coordsId === null) {
            return new OutcomeResult(false, outcomeSuccessMessages: array(), outcomeFailureMessages: ['Coordonnées invalides.']);
        }

        $db = new Db();
        if (!(new \App\Service\Map\SolidGroundService())->isFull($goCoords)) {
            return new OutcomeResult(false, outcomeSuccessMessages: array(), outcomeFailureMessages: ['Il n\'y a rien à creuser ici.']);
        }

        $messages = [];
        $limits = new \App\Service\Map\DigLimitService();

        // La bascule visuelle et la confirmation sont côté go.php ; ici la
        // règle : sans Pioche en main, l'effort laisse un malus.
        if (!isset($actor->emplacements->main1)) {
            $actor->get_caracs();
        }
        if (($actor->emplacements->main1->data->name ?? '') != 'Pioche') {
            $actor->put_malus(MALUS_PER_MINE);
            $messages[] = 'Creuser sans Pioche, qu\'est-ce que ça fatigue ! (malus)';
        }

        $material = (new \App\Service\Map\MaterialService())->at($goCoords);
        $itemName = $material['dig_item'] ?? 'pierre';
        $found = '';
        // An item deleted since the material was set gives nothing
        $item = $itemName === '' ? null : Item::get_item_by_name($itemName);
        if ($item) {
            $fell = \App\Service\GroundLootService::giveOrDrop($actor, $item, 1);
            $found = ' et trouvez 1 ' . str_replace('_', ' ', $itemName) . ($fell ? \App\Service\GroundLootService::FELL : '');
        }

        // A ground prepared under a painted material shows up as it is
        $db->exe('DELETE FROM map_materials WHERE coords_id = ?', $coordsId);
        if ((int) $db->exe('SELECT COUNT(*) AS n FROM map_tiles WHERE coords_id = ?', $coordsId)->fetch_object()->n === 0) {
            $tile = $material['dug_tile'] ?? $this->getParameters()['tile'] ?? 'caverne';
            $db->insert('map_tiles', ['name' => $tile, 'coords_id' => $coordsId]);
        }

        $limits->record($coordsId, $actor->getId());
        array_unshift($messages, 'Vous creusez la galerie' . $found . '.');

        return new OutcomeResult(true, outcomeSuccessMessages: $messages, outcomeFailureMessages: array());
    }
}
