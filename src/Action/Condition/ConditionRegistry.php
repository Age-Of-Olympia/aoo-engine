<?php
namespace App\Action\Condition;

use App\Enum\RollDefense;
use App\Enum\RollReach;
use App\Interface\ConditionInterface;

class ConditionRegistry
{
    /** @var array<string, ConditionInterface> */
    private array $conditions = [];

    public function __construct()
    {
        // For each known Condition Type, we store an instance:
        $this->conditions = [
            'Plan' => new PlanCondition(),
            'Biome' => new BiomeCondition(),
            'Obstacle' => new ObstacleCondition(),
            'RequiresDistance'    => new RequiresDistanceCondition(),
            'RequiresTraitValue' => new RequiresTraitValueCondition(),
            'RequiresWeaponType' => new RequiresWeaponTypeCondition(),
            'RequiresWeaponCraftedWith' => new RequiresWeaponCraftedWithCondition(),
            'NoBerserk' => new NoBerserkCondition(),
            'ForbidIfHasEffect'   => new ForbidIfHasEffectCondition(),
            'RequiresTargetEffect' => new RequiresTargetEffectCondition(),
            'RequiresAmmo' => new RequiresAmmoCondition(),
            'RequiresResource' => new RequiresResourceCondition(),
            'RequiresDamagedTarget' => new RequiresDamagedTargetCondition(),
            'Push' => new PushCondition(),
            'RequiresRepairableTarget' => new RequiresRepairableTargetCondition(),
            'RepairBill' => new RepairBillCondition(),
            'RequiresLockControl' => new RequiresLockControlCondition(),
            'RequiresInscriptionRight' => new RequiresInscriptionRightCondition(),
            'InscriptionText' => new InscriptionTextCondition(),
            'RequiresItem' => new RequiresItemCondition(),
            'ItemPick' => new ItemPickCondition(),
            'BuildSite' => new BuildSiteCondition(),
            'DigSite' => new DigSiteCondition(),
            'RequiresBuilding' => new RequiresBuildingCondition(),
            'RequiresPlanBuilding' => new RequiresPlanBuildingCondition(),
            'RequiresFaction' => new RequiresFactionCondition(),
            'ChestSite' => new ChestSiteCondition(),
            'RequiresConstructionSite' => new RequiresConstructionSiteCondition(),
            'TargetType' => new TargetTypeCondition(),
            'TargetRace' => new TargetRaceCondition(),
            'RequiresFaith' => new RequiresFaithCondition(),

            // Opposed rolls. MeleePureCompute rolls on the row's trait, and
            // SpellCompute says "La technique": both as they always have.
            'Compute' => new ComputeCondition(),
            'ComputePure' => new ComputeCondition(pure: true),
            'MeleeCompute' => new ComputeCondition(defense: RollDefense::Melee, reach: RollReach::Melee, throwName: 'L\'attaque'),
            'MeleePureCompute' => new ComputeCondition(pure: true),
            'DistanceCompute' => new ComputeCondition(defense: RollDefense::Ranged, reach: RollReach::Ranged),
            'DistancePureCompute' => new ComputeCondition(defense: RollDefense::Ranged, reach: RollReach::Ranged, pure: true),
            'SpellCompute' => new ComputeCondition(reach: RollReach::Spell, throwName: 'Le sort'),
            'BuffCompute' => new BuffComputeCondition(),
            'SpellPureCompute' => new ComputeCondition(reach: RollReach::Spell, pure: true, throwName: 'Le sort'),
            'TechniqueCompute' => new ComputeCondition(reach: RollReach::Technique, throwName: 'La technique'),
            'TechniquePureCompute' => new ComputeCondition(reach: RollReach::Technique, pure: true, throwName: 'La technique'),

            'Dodge' => new DodgeCondition(),
            'RequiresGodAffiliation' => new RequiresGodAffiliationCondition(),
            'AntiSpell' => new AntiSpellCondition(),

            'Option' => new OptionCondition(),
        ];
    }

    public function getCondition(string $type): ?ConditionInterface
    {
        return $this->conditions[$type] ?? null;
    }

    /**
     * @return array<int, string>
     */
    public function getTypes(): array
    {
        return array_keys($this->conditions);
    }
}
