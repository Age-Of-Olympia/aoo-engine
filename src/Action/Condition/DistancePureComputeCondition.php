<?php
namespace App\Action\Condition;

use App\Interface\ActorInterface;

class DistancePureComputeCondition extends ComputePureCondition
{

    protected function getDistanceTreshold(ActorInterface $actor) : int {
        return floor(($this->distance) * 2.5);
    }

    protected function computeTarget($target, $dice, $conditionObject)
    {
        $trait1 = $target->caracs->cc;
        $trait2 = $target->caracs->agi;
        $targetRollTraitValue = floor(max(3/4 * $trait1 + 1/4 * $trait2, 1/4 * $trait1 + 3/4 * $trait2));

        $targetRollTraitValue = $this->passiveDefense($target, 'reflexes_fulgurants', $targetRollTraitValue, floor(6/7 * $trait2 + 1/7 * $trait1));
        if($target->playerPassiveService->hasPassiveByPlayerIdByName($target->getId(),"couverture")){
            $equipedItems = $target->getEquipedItems();
            foreach($equipedItems as $item){
                if(in_array($item->name, ["bouclier_parma","bouclier_clipeus","bouclier_ancile","targe","bouclier_lianes","targe_renforcee"] )){
                    $targetRollTraitValue = $this->passiveDefense($target, 'couverture', $targetRollTraitValue, floor(6/7 * $trait1 + 1/7 * $trait2));
                }
            }
        }

        return $this->rollPureDefense($target->data->name, (int) $targetRollTraitValue, $dice, $conditionObject);
    }

    protected function getDistanceMalus(): int {
        $distanceMalus = 0;
        $cellCount = $this->distance - 1;
        if($cellCount > 2){
            $distanceMalus = ($cellCount - 2) * 3;
        }
        return $distanceMalus;
    }
}