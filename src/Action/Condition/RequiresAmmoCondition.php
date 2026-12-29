<?php
namespace App\Action\Condition;

use App\Entity\ActionCondition;
use App\Interface\ActorInterface;
use App\Action\Condition\ConditionObject;
use App\Enum\FieldType;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use App\Service\ItemInstanceService;
use Classes\Db;
use Classes\Item;
use Classes\View;

class RequiresAmmoCondition extends BaseCondition implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('itemId', FieldType::ITEM, 'Munition requise', help: "Laisser vide pour utiliser la munition de l'arme équipée."),
            new ParameterField('itemQuantity', FieldType::INT, 'Quantité consommée', default: 1),
        );
    }

    public bool $toRemove = false;

    public function check(ActorInterface $actor, ?ActorInterface $target, ActionCondition $condition, ConditionObject $conditionObject): ConditionResult
    {
        /* Remise à zéro : l'instance est partagée entre occurrences d'une
         * même action, un échec ne doit pas hériter du toRemove d'une
         * occurrence précédente (même garde que RequiresItemCondition). */
        $this->toRemove = false;

        $result = new ConditionResult(true, array(), array());
        $details = array();
        $costIsAffordable = false;

        $params = $condition->getParameters();
        $itemId = $params["itemId"] ?? null; // { "itemId" : 86 }

        if ($itemId == null) {
            $munition = $actor->getMunition($actor->emplacements->main1, true);
            if ($actor->emplacements->main1->data->subtype == 'tir' && $munition == null) { 
                array_push($details, "Pas assez de munitions.");
            } else {
                $costIsAffordable = true;
                $this->toRemove = true;
            }
            
        } else {
            $item = new Item($itemId);
            $item->get_data();
            // The equipped list is keyed by catalogue id
            $itemsEquiped = $item->get_item_list($actor, false, true);
            if (!isset($itemsEquiped[$itemId])) {
                array_push($details, "Pas de ".$item->data->name . ' équipé.');
            } else {
                $costIsAffordable = true;
                $this->toRemove = true;
            }

        }

        if (!$costIsAffordable) {
            $result = new ConditionResult(false, array(), $details);
        }

        return $result;
    }

    public function toRemove(): bool {
        return $this->toRemove;
    }

    public function applyCosts(ActorInterface $actor, ?ActorInterface $target, ActionCondition $conditionToPay): array
    {
        $result = array();

        $params = $conditionToPay->getParameters();
        $itemId = $params["itemId"] ?? null;
        $itemQuantity = $params["itemQuantity"] ?? 1;


        if ($itemId == null) {
            $munition = $actor->getMunition($actor->emplacements->main1, true);
            if($actor->emplacements->main1->data->subtype == 'tir') {
                $munition->add_item($actor, -1);
                $text = "Vous avez dépensé une munition.";
                array_push($result, $text);
            }
    
            if($actor->emplacements->main1->data->subtype == 'jet'){
                $distance = $target !== null ? View::get_distance_to_entity($actor->getCoords(), $target->getId(), $target->getCoords()) : 0;
                $weapon = $actor->emplacements->main1;
                $fragile = !empty($weapon->row->fragile) || !empty($weapon->data->fragile);
                if ($target !== null && $fragile) {
                    $instanceId = (int) ($weapon->row->instance_id ?? $weapon->instance_id ?? 0);
                    $itemInstances = new ItemInstanceService();
                    $destroyed = $actor->isSimulated();

                    if (!$actor->isSimulated()) {
                        $destroyed = $instanceId > 0
                            ? $itemInstances->destroy($instanceId)
                            : $itemInstances->consumeLegacyEquippedUnit(
                                $actor->getId(),
                                (int) $weapon->id,
                                (string) ($weapon->row->equiped ?? '')
                            );
                    }

                    if ($destroyed) {
                        $conditionToPay->getAction()->setRefreshScreen(true);
                    }

                    $text = $destroyed
                        ? 'Vous détruisez ' . $weapon->data->name . ' en le lançant.'
                        : 'Vous lancez ' . $weapon->data->name . ', mais il reste équipé.';
                    array_push($result, $text);
                } elseif($target !== null && $distance > 2){
                    // A simulation must not drop the weapon onto the real map; still report the loss.
                    if (!$actor->isSimulated()) {
                        $dropCoords = clone $target->coords;
                        $coordsId = View::get_free_coords_id_arround($dropCoords, $p=1);
                        $this->landOnCell($weapon, $actor, $coordsId);

                        \App\Service\Map\BoardChanges::cell($dropCoords);
                        $conditionToPay->getAction()->setRefreshScreen(true);
                    }

                    $text = 'Vous perdez '. $actor->emplacements->main1->data->name .'.';
                    array_push($result, $text);
                } else {
                    $text = 'Vous gardez '. $actor->emplacements->main1->data->name .'.';
                    array_push($result, $text);
                }
    
            }
        } else {
            $item = new Item($itemId);
            $item->get_data();
            $item->add_item($actor, -$itemQuantity);
            $text = 'Vous dépensez '. $itemQuantity. ' ' . $item->data->name .'.';
            array_push($result, $text);
        }

        return $result;
    }

    /**
     * What was thrown lands on the cell, and leaves the hand. An exemplar
     * falls itself, with its wear and its name; an intact one is a plain unit
     * again once out of the hand, and falls as such.
     */
    private function landOnCell(Item $weapon, ActorInterface $actor, int $coordsId): void
    {
        $instanceId = (int) ($weapon->row->instance_id ?? 0);
        $itemInstances = new ItemInstanceService();

        if ($instanceId !== 0 && !$itemInstances->unequipInstance($instanceId)) {
            $itemInstances->dropAt($instanceId, $coordsId);

            return;
        }

        $leftTheHand = $instanceId === 0
            ? $itemInstances->consumeLegacyEquippedUnit($actor->getId(), (int) $weapon->id, (string) ($weapon->row->equiped ?? ''))
            : $weapon->add_item($actor, -1);

        // Nothing lands that did not leave the hand: it would be a copy
        if (!$leftTheHand) {
            return;
        }

        /* Upsert: the unique key merges the thrown weapon into the tile's
         * existing stack line, if any. */
        (new Db())->exe(
            'INSERT INTO map_items (item_id, coords_id, n) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE n = n + 1',
            [$weapon->id, $coordsId]
        );
    }
}
