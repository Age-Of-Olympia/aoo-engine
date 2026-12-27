<?php

namespace App\Action\OutcomeInstruction;

use App\Action\Combat\LethalHitProtection;
use App\Action\Combat\DamageCalculator;
use App\Action\Combat\DamageModifiers;
use App\Action\Combat\DamageRoll;
use App\Action\Condition\ConditionObject;
use App\Action\MessagePart;
use App\Action\RuleMessage;
use App\Enum\FieldType;
use App\Enum\PassiveRule;
use App\Enum\RollReach;
use App\Service\Action\ActionTypeRegistry;
use App\Enum\TextStyle;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use App\Entity\OutcomeInstruction;
use App\Interface\ActorInterface;
use Doctrine\ORM\Mapping as ORM;
use Classes\View;

#[ORM\Entity]
class LifeLossOutcomeInstruction extends OutcomeInstruction implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        // Attack/defense traits feed the damage roll off the fighters' caracs, so
        // the simulator derives its inputs from this schema (SchemaSimulationInputs).
        // The target reads defense + defense-bonus; everything else is the actor.
        // A bonus set to a fixed number (or a [trait, divisor] pair) is handled there.
        return new ParameterSchema(
            new ParameterField('actorDamagesTrait', FieldType::TRAIT, "Caractéristique d'attaque", required: true),
            new ParameterField('targetDamagesTrait', FieldType::TRAIT, 'Caractéristique de défense', required: true, side: 'target'),
            new ParameterField('bonusDamagesTrait', FieldType::TRAIT_OR_INT, 'Bonus de dégâts'),
            new ParameterField('bonusMalus', FieldType::INT, 'Bonus de malus infligé', default: 0),
            new ParameterField('bonusTargetTraitDamages', FieldType::TRAIT_OR_INT, 'Bonus de dégâts dépendant de l\'état de la cible'),
            new ParameterField('bonusDefenseTrait', FieldType::TRAIT_OR_INT, 'Bonus de défense', side: 'target'),
            new ParameterField('distance', FieldType::BOOL, 'Influence de la distance', default: false),
            new ParameterField('saut', FieldType::BOOL, 'Influence du saut', default: false),
            new ParameterField('drain', FieldType::BOOL, 'Drain (PV)', default: false),
            new ParameterField('siphon', FieldType::BOOL, 'Siphon (PM)', default: false),
            new ParameterField('autoCrit', FieldType::BOOL, 'Critique automatique', default: false),
        );
    }

    public function execute(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject): OutcomeResult
    {
        $params = $this->getParameters();
        $declaredActorTrait = $params['actorDamagesTrait'] ?? 0;
        $actorTrait = ($conditionObject->getIsMagical() === true) ? 'pui' : $declaredActorTrait;
        $targetTrait = $params['targetDamagesTrait'] ?? 0;

        // Read before the ignored equipment comes off: it can be the weapon itself.
        $demolition = $this->demolition($actor, $target);
        $this->ignoreEquipment($target, $params['targetIgnore'] ?? false);
        $this->ignoreEquipment($actor, $params['actorIgnore'] ?? false);

        [$passiveDamages, $malusBonus] = $this->collectActorDamageBonuses(
            $actor,
            $conditionObject,
            $this->traitsForPassives($actorTrait, $declaredActorTrait, $conditionObject)
        );
        $malusBonus += (int) ($params['bonusMalus'] ?? 0);
        [$passiveDefense, $encaisse] = $this->collectTargetDefenseBonuses($target, $conditionObject, $targetTrait);

        if (empty($actorTrait) || empty($targetTrait)) {
            return new OutcomeResult(true, outcomeSuccessMessages: [], outcomeFailureMessages: [], totalDamages: 0);
        }

        $damage = $this->rollDamage($actor, $target, $params, $actorTrait, $targetTrait, $passiveDamages, $passiveDefense, $encaisse, $demolition, $conditionObject->interceptedDistance);
        [$applied, $survival] = LethalHitProtection::resolve($target, $damage->total);
        if ($applied > 0) {
            $target->putBonus(['pv' => -$applied]);
        }
        $wearLines = $this->wear($actor, $target);

        $messages = [];
        if ($damage->crit > 0) {
            $messages[] = new RuleMessage('Critique ! Dégâts augmentés ! +{ajout} !', ['ajout' => $damage->crit], isAlert: true);
        }
        $messages[] = new RuleMessage('Vous infligez {degats} dégâts à {cible}.', [
            'degats' => new MessagePart((string) $applied, $damage->tooltip() . ($survival ? ' → ' . $applied . ' (survie)' : ''), style: TextStyle::Underlined),
            'cible' => $target->data->name,
        ]);
        if ($survival !== null) {
            $messages[] = $survival;
        }
        // A structure never dodges, so it takes no malus.
        if (!$this->isStructure($target)) {
            $messages[] = $this->applyMalus($target, $applied, $malusBonus);
        }

        $conditionObject->setLifeloss($applied);

        if ($params['drain'] ?? false) {
            $drain = $this->computeLeech($applied);
            $actor->putBonus(['pv' => $drain]);
            $messages[] = $actor->data->name . ' draine ' . $drain . ' PV.';
        }
        if ($params['siphon'] ?? false) {
            $siphon = $this->computeLeech($applied);
            $actor->putBonus(['pm' => $siphon]);
            $messages[] = $actor->data->name . ' siphone ' . $siphon . ' PM.';
        }

        if ($applied > 0 && $actor->getId() !== $target->getId()) {
            $actor->put_assist($target, $applied);
        }

        return new OutcomeResult(true, outcomeSuccessMessages: [...$messages, ...$wearLines], outcomeFailureMessages: [], totalDamages: $applied);
    }

    /**
     * Attack against defence, then distance, the minimum of 1, the critical hit,
     * the reduction, absorption and demolition, in that order.
     *
     * @param array<string, mixed> $params
     */
    private function rollDamage(
        ActorInterface $actor,
        ActorInterface $target,
        array $params,
        string $actorTrait,
        string $targetTrait,
        int $passiveDamages,
        int $passiveDefense,
        bool $encaisse,
        int $demolition,
        ?int $interceptedDistance,
    ): DamageRoll {
        $bonusDamagesParam = $params['bonusDamagesTrait'] ?? 0;
        // [trait, divisor]: one point per divisor points of the actor's trait
        $bonusDamagesTrait = is_array($bonusDamagesParam)
            ? floor($actor->caracs->{$bonusDamagesParam[0]} / $bonusDamagesParam[1])
            : $bonusDamagesParam;
        $bonusDefenseTrait = $params['bonusDefenseTrait'] ?? 0;

        $attack = is_numeric($actorTrait) ? $actorTrait : $actor->caracs->{$actorTrait};
        $defense = is_numeric($targetTrait) ? $targetTrait : $target->caracs->{$targetTrait};
        $bonusDamages = (is_numeric($bonusDamagesTrait) ? $bonusDamagesTrait : $actor->caracs->{$bonusDamagesTrait})
            + $this->targetStateBonus($target, $params['bonusTargetTraitDamages'] ?? 0);
        $bonusDefense = is_numeric($bonusDefenseTrait) ? $bonusDefenseTrait : $target->caracs->{$bonusDefenseTrait};

        $effectService = new \App\Service\EffectService();
        $actorEffects = $actor->getEffects();
        $dealtMods = $effectService->modifierContributions($actorEffects, 'getDamageDealtMod');
        $targetEffects = $target->getEffects();
        $takenMods = $effectService->modifierContributions($targetEffects, 'getDamageTakenMod');

        $total = (new DamageCalculator())->rawDamage((int) $attack, (int) $defense, new DamageModifiers(
            bonusDamages: (int) $bonusDamages,
            othersDamages: $passiveDamages,
            agressivite: $dealtMods['pos'],
            faiblesse: $dealtMods['neg'],
            bonusDefense: (int) $bonusDefense,
            othersDefense: $passiveDefense,
            armure: $takenMods['neg'],
            fragilite: $takenMods['pos'],
        ));

        $cellsLost = null;
        $cellsGained = null;
        if (($params['distance'] ?? false) || ($params['saut'] ?? false)) {
            $distance = $interceptedDistance ?? View::get_distance_to_entity($actor->getCoords(), $target->getId(), $target->getCoords());
            $cellCount = $distance - 1;
            if ($params['distance'] ?? false) {
                $cellsLost = RollReach::rangedDamageMalus($distance, $actor);
                $weaponType = $actor->getEmplacements()->main1->data->subtype ?? null;
                if ($cellsLost > 0 && is_string($weaponType) && $weaponType !== ''
                    && $effectService->removesDistanceMalus($actorEffects, $weaponType, 'dmg')
                ) {
                    $cellsLost = 0;
                }
                $total -= $cellsLost;
            }
            if ($params['saut'] ?? false) {
                $cellsGained = (int) floor(0.5 * $cellCount);
                $total += $cellsGained;
            }
        }
        $minimumApplied = $total < 1;
        $total = max(1, $total);

        $crit = (random_int(1, 100) <= DMG_CRIT || ($params['autoCrit'] ?? false)) ? 3 : 0;
        $total += $crit;

        // An effect's factor wins; without one, a triggered passive (PassiveRule::LastStand) gives the Encaisse effect's.
        $takenFactor = $effectService->damageTakenFactor($targetEffects);
        if ($takenFactor >= 1 && $encaisse) {
            $takenFactor = $effectService->getEffectByName('encaisse')?->getDamageTakenFactor() ?? 1.0;
        }
        $beforeReduction = null;
        if ($takenFactor < 1) {
            $beforeReduction = $total;
            $total = $this->computeDamageTaken($total, $takenFactor);
        }

        // Absorption precedes the check for a lethal hit.
        $absorption = $effectService->modifierContributions($targetEffects, 'absorbsDamage');
        $absorbed = min($total, $absorption['pos']);

        return new DamageRoll(
            actorTrait: $actorTrait,
            targetTrait: $targetTrait,
            attack: (int) $attack,
            defense: (int) $defense,
            // Shown at zero or more when the target has a defence bonus; the damage still counts it.
            bonusDamages: (int) ($bonusDefense > 0 ? max($bonusDamages, 0) : $bonusDamages),
            bonusDamagesTrait: is_numeric($bonusDamagesTrait) ? null : $bonusDamagesTrait,
            passiveDamages: $passiveDamages,
            bonusDefense: (int) $bonusDefense,
            bonusDefenseTrait: is_numeric($bonusDefenseTrait) ? null : $bonusDefenseTrait,
            dealtMods: $dealtMods,
            takenMods: $takenMods,
            cellsLost: $cellsLost,
            cellsGained: $cellsGained,
            crit: $crit,
            beforeReduction: $beforeReduction,
            demolition: $demolition,
            total: $total - $absorbed + $demolition,
            minimumApplied: $minimumApplied,
            absorbed: $absorbed,
            absorptionLabels: $absorption['posLabels'],
        );
    }

    /** The weapon's anti-structure bonus (pickaxe, ram...): added last, so nothing reduces it. */
    private function demolition(ActorInterface $actor, ActorInterface $target): int
    {
        if (!$this->isStructure($target)) {
            return 0;
        }

        return max(0, (int) ($actor->emplacements->main1->data->demolition ?? 0));
    }

    private function isStructure(ActorInterface $target): bool
    {
        return \App\Enum\EntityCategory::fromPlayerType($target->data->player_type ?? 'real') === \App\Enum\EntityCategory::Structure;
    }

    /**
     * The hit wears the weapon and the protections that take it right away: a
     * die roll cannot wait for the next turn. WearService writes without the
     * SimulationGuard, hence the check here.
     *
     * @return list<RuleMessage>
     */
    private function wear(ActorInterface $actor, ActorInterface $target): array
    {
        if ($actor->isSimulated() || $target->isSimulated()) {
            return [];
        }

        $wear = new \App\Service\WearService();
        $lines = $wear->wearWeaponOnAttack($actor->id);
        foreach ($wear->wearProtectionOnHit($target->id) as $line) {
            $lines[] = new RuleMessage('{porteur} : ' . $line->sentence, ['porteur' => $target->data->name] + $line->values);
        }

        return $lines;
    }

    /** The attack adds 1 to 3 malus, the damage takes half of itself off, the passives move it. */
    private function applyMalus(ActorInterface $target, int $damage, int $malusBonus): RuleMessage
    {
        $attackMalus = random_int(1, 3);
        $recovered = $this->computeRecoverMalus($damage);
        $reduced = $target->playerPassiveService->passiveByRule($target->getId(), PassiveRule::MalusTakenReduced);
        if ($reduced !== null) {
            $target->playerPassiveService->markTriggered($reduced);
            $malusBonus -= (int) $reduced->getValue();
        }

        $change = $attackMalus - $recovered + $malusBonus;
        $target->put_malus($change);

        return new RuleMessage($change > 0 ? '{cible} subit {nombre} {malus}.' : '{cible} récupère {nombre} {malus}.', [
            'cible' => $target->data->name,
            'nombre' => abs($change),
            'malus' => new MessagePart('malus', 'Attaque : ' . $attackMalus . ', Dégâts : -' . $recovered . ', Bonus : ' . $malusBonus, style: TextStyle::Underlined),
        ]);
    }

    /**
     * Damage from the target's state: [trait, per] gives +1 per $per points the
     * target is missing on $trait ('malus' reads the malus counter); a bare
     * number is a flat bonus.
     */
    private function targetStateBonus(ActorInterface $target, mixed $param): int
    {
        if (!is_array($param)) {
            return (int) $param;
        }
        [$trait, $per] = $param;
        $missing = $trait === 'malus'
            ? (int) $target->data->malus
            : $target->caracs->{$trait} - $target->getRemaining($trait);
        return (int) floor($missing / $per);
    }

    /**
     * A magical hit uses Pui for damage; non-spell attack passives may also match the declared attack trait.
     *
     * @return list<mixed>
     */
    private function traitsForPassives(mixed $actorTrait, mixed $declaredActorTrait, ConditionObject $conditionObject): array
    {
        if ($actorTrait !== $declaredActorTrait && $this->isNonSpellAttackAction($conditionObject)) {
            return [$actorTrait, $declaredActorTrait];
        }

        return [$actorTrait];
    }

    private function isNonSpellAttackAction(ConditionObject $conditionObject): bool
    {
        $action = $conditionObject->getAction();
        if ($action === null) {
            return false;
        }
        $types = new ActionTypeRegistry();

        return $types->isA($action, 'attack')
            && !$types->isA($action, 'spell')
            && !$types->isA($action, 'cursespell');
    }

    /**
     * Attack-passive bonuses the actor contributes to a hit.
     *
     * @param list<mixed> $actorTraits
     * @return array{0: int, 1: int} [othersDamages, malusBonus]
     */
    private function collectActorDamageBonuses(ActorInterface $actor, ConditionObject $conditionObject, array $actorTraits): array
    {
        $othersDamages = 0;
        $malusBonus = 0;
        foreach ($actor->playerPassiveService->getPassivesByPlayerId($actor->getId()) as $actorPassive) {
            if($actorPassive->getRule() === PassiveRule::MalusDealtIncreased && $actor->playerPassiveService->checkPassiveConditionsByPlayerById($actor,$actorPassive,$conditionObject)){
                $malusBonus += $actor->playerPassiveService->getComputedValueByPlayerIdById($actor->id,$actorPassive->getId());
            }
            else if (array_intersect($actorTraits, $actorPassive->getTraits()) !== [] && ($actorPassive->getType() == "att" || $actorPassive->getType() == "mixte" ) && $actor->playerPassiveService->checkPassiveConditionsByPlayerById($actor,$actorPassive,$conditionObject)) {
                $othersDamages += $actor->playerPassiveService->getComputedValueByPlayerIdById($actor->id,$actorPassive->getId());
            }
        }

        return [$othersDamages, $malusBonus];
    }

    /**
     * Defence-passive bonuses the target contributes, and whether "encaisser" triggers.
     *
     * @return array{0: int, 1: bool} [othersDefense, encaisse]
     */
    private function collectTargetDefenseBonuses(ActorInterface $target, ConditionObject $conditionObject, mixed $targetTraitDamagesTaken): array
    {
        $othersDefense = 0;
        $encaisse = false;
        foreach ($target->playerPassiveService->getPassivesByPlayerId($target->getId()) as $targetPassive) {
            if (in_array($targetTraitDamagesTaken, $targetPassive->getTraits()) && ($targetPassive->getType() == "def" || $targetPassive->getType() == "mixte" ) && $target->playerPassiveService->checkPassiveConditionsByPlayerById($target,$targetPassive,$conditionObject)) {
                if($targetPassive->getRule() === PassiveRule::LastStand){
                    // The threshold is read, not applied: the passive only takes effect under it.
                    if($target->getRemaining('pv') <= $target->playerPassiveService->getComputedValueByPlayerIdById($target->id,$targetPassive->getId(),false)){
                        $encaisse = true;
                        $target->playerPassiveService->markTriggered($targetPassive);
                    }
                }
                else{
                    $othersDefense += $target->playerPassiveService->getComputedValueByPlayerIdById($target->id,$targetPassive->getId());
                }
            }
        }

        return [$othersDefense, $encaisse];
    }


    public function computeDamageTaken(int $damage, float $factor = 0.75): int
    {
        $reduction = $damage * (1 - $factor);
        $roundedReduction = floor($reduction);
        
        return max(1, (int) ($damage - $roundedReduction));
    }

    public function computeRecoverMalus(int $damage): int
    {
        return (int) floor($damage / 2);
    }

    public function computeLeech(int $damage): int
    {
        return (int) floor($damage / 3);
    }

    /**
     * The hit is computed without the listed equipment: the caracs are read with
     * it taken off, then it goes back on.
     *
     * @param list<string>|false $ignore slots or item kinds, false for none
     */
    private function ignoreEquipment(ActorInterface $player, array|false $ignore): void
    {
        if (empty($ignore)) {
            return;
        }

        $itemToEquip = \App\Service\EquipmentSlotService::wornItems($player->getEmplacements(), $ignore);
        foreach($itemToEquip as $item){
            // unequip
            $player->equip($item, true);
        }
        // A two-handed item leaves both hands, even when only one is ignored.
        foreach((array) $player->getEmplacements() as $slot => $item){
            if(in_array($item, $itemToEquip, true)){
                unset($player->getEmplacements()->{$slot});
            }
        }
        // update caracs & refresh equipment
        $player->get_caracs();
        // store caracs without ignored equipement
        $caracsCp = clone $player->caracs;
        // re equip
        foreach($itemToEquip as $emp=>$item){
            $player->equip($item, true);
        }
    
        // apply caracs without ignored equipement. at this point if ignoring hands, "poing" is equiped in $player but not in db
        $player->caracs = $caracsCp;
    }
}

