<?php
namespace App\Action\Condition;

use App\Interface\ActorInterface;
use App\Action\Combat\CombatResolver;
use App\Action\Combat\RollDetail;
use App\Action\Combat\RollDetailView;
use App\Interface\DeclaresSimulationInputsInterface;
use App\Service\EffectService;

class DistanceComputeCondition extends ComputeCondition implements DeclaresSimulationInputsInterface
{
    public static function targetDefenseValue(int $cc, int $agi): int
    {
        return (int) floor(max(3 / 4 * $cc + 1 / 4 * $agi, 1 / 4 * $cc + 3 / 4 * $agi));
    }

    public static function simulationInputs(array $params): array
    {
        return self::physicalDefenseSimulationInputs($params);
    }

    public static function distanceMalusFor(int $distance, ?string $weaponType): int
    {
        $distanceBeyondTwo = $distance - 2;
        if ($distanceBeyondTwo <= 0) {
            return 0;
        }

        $malusPerCell = match ($weaponType) {
            'tir' => 1.5,
            'jet' => 2.5,
            default => 2.5,
        };

        return (int) ceil($malusPerCell * $distanceBeyondTwo);
    }

    public static function distanceMalusForActor(int $distance, ActorInterface $actor): int
    {
        $weaponType = $actor->getEmplacements()->main1->data->subtype ?? null;
        $malus = self::distanceMalusFor($distance, $weaponType);
        if ($malus > 0 && $weaponType !== null
            && (new EffectService())->removesDistanceMalus($actor->getEffects(), $weaponType, 'touche')
        ) {
            return 0;
        }

        return $malus;
    }

    public static function distanceThresholdFor(int $distance): int
    {
        return (int) ceil($distance * 2.5);
    }

    protected function getDistanceTreshold(ActorInterface $actor) : int {
        return self::distanceThresholdFor($this->distance);
    }

    protected function computeTarget($target, $dice, $conditionObject)
    {
        $trait1 = $target->caracs->cc;
        $trait2 = $target->caracs->agi;
        $targetRollTraitValue = self::targetDefenseValue((int) $trait1, (int) $trait2);
        
        $targetRollTraitValue = $this->passiveDefense($target, 'reflexes_fulgurants', $targetRollTraitValue, floor(6/7 * $trait2 + 1/7 * $trait1));
        if($target->playerPassiveService->hasPassiveByPlayerIdByName($target->getId(),"couverture")){
            $equipedItems = $target->getEquipedItems();
            foreach($equipedItems as $item){
                if(in_array($item->name, ["bouclier_parma","bouclier_clipeus","bouclier_ancile","targe","bouclier_lianes","targe_renforcee"] )){
                    $targetRollTraitValue = $this->passiveDefense($target, 'couverture', $targetRollTraitValue, floor(6/7 * $trait1 + 1/7 * $trait2));
                }
            }
        }

        $targetRoll = (new CombatResolver($dice))->rollDetailed(
            (int) $targetRollTraitValue,
            (bool) $conditionObject->getTargetAdvantage(),
            (bool) $conditionObject->getTargetDisadvantage()
        );
        $bonus = (int) $conditionObject->getTargetRollBonus();
        // Modificateurs du jet de défense portés par les effets (catalogue).
        $mods = (new \App\Service\EffectService())->modifierContributions($target->getEffects(), 'getRollDefenseMod');
        $esquive = (int) ($target->caracs->esquive ?? 0);
        $malus = (int) $target->data->malus;
        $total = array_sum($targetRoll->roll) - $malus + $bonus + $mods['pos'] - $mods['neg'] + $esquive;

        $detail = new RollDetail(
            name: $target->data->name,
            rollSum: array_sum($targetRoll->roll),
            bonus: $bonus,
            positiveEffect: $mods['pos'],
            negativeEffect: $mods['neg'],
            malus: $malus,
            esquive: $esquive,
            total: $total,
            advantage: $targetRoll,
        );

        $conditionObject->setTargetRoll($total);

        return array($targetRoll->roll, $total, (new RollDetailView())->renderTarget($detail));
    }

    
    protected function getDistanceMalus(ActorInterface $actor): int {
        return self::distanceMalusForActor($this->distance, $actor);
    }
}
