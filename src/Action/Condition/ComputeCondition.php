<?php
namespace App\Action\Condition;

use App\Action\Combat\CombatResolver;
use App\Action\Combat\RollDetail;
use App\Action\Combat\RollDetailView;
use App\Enum\FieldType;
use App\Interface\HasParameterSchemaInterface;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use App\Action\Schema\SchemaSimulationInputs;
use App\Action\Schema\SimulationField;

class ComputeCondition extends AbstractComputeCondition implements HasParameterSchemaInterface
{
    public static function parameterSchema(): ParameterSchema
    {
        // The simulator derives its caracs from this schema (SchemaSimulationInputs):
        // actorRollType on the actor, targetRollType on the target. The physical
        // subclasses (melee/distance) instead read a fixed cc/agi defense — see
        // physicalDefenseSimulationInputs() — so they declare inputs by hand.
        return new ParameterSchema(
            new ParameterField('actorRollType', FieldType::TRAIT, "Trait du jet de l'acteur", required: true),
            new ParameterField('targetRollType', FieldType::TRAIT_OR_INT, 'Trait du jet de la cible', required: true, side: 'target'),
            new ParameterField('actorRollBonus', FieldType::INT, 'Bonus au jet acteur', default: 0),
            new ParameterField('targetRollBonus', FieldType::INT, 'Bonus au jet cible', default: 0),
            new ParameterField('actorAdvantage', FieldType::BOOL, 'Avantage acteur', default: false),
            new ParameterField('targetAdvantage', FieldType::BOOL, 'Avantage cible', default: false),
            new ParameterField('actorDisadvantage', FieldType::BOOL, 'Désavantage acteur', default: false),
            new ParameterField('targetDisadvantage', FieldType::BOOL, 'Désavantage cible', default: false),
        );
    }

    /**
     * Inputs for the physical computes (melee, distance): the actor's roll trait
     * comes from the schema, but the defense is a fixed formula over the target's
     * cc and agi (see each computeTarget), independent of targetRollType — so both
     * caracs are always offered.
     *
     * @param array<string, mixed> $params
     * @return list<SimulationField>
     */
    protected static function physicalDefenseSimulationInputs(array $params): array
    {
        $fields = array_values(array_filter(
            SchemaSimulationInputs::derive(static::parameterSchema(), $params),
            static fn (SimulationField $field): bool => $field->side === SimulationField::SIDE_ACTOR,
        ));
        $fields[] = new SimulationField(SimulationField::KIND_TRAIT, SimulationField::SIDE_TARGET, 'cc', 'Cible — cc');
        $fields[] = new SimulationField(SimulationField::KIND_TRAIT, SimulationField::SIDE_TARGET, 'agi', 'Cible — agi');

        return $fields;
    }

    protected function computeActor($actor, $dice, $conditionObject)
    {
        $actorRoll = (new CombatResolver($dice))->rollDetailed(
            (int) $actor->caracs->{$this->actorRollTrait},
            (bool) $conditionObject->getActorAdvantage(),
            (bool) $conditionObject->getActorDisadvantage()
        );

        $bonus = (int) $conditionObject->getActorRollBonus();
        // Modificateurs du jet d'attaque portés par les effets (catalogue :
        // roll_attack_mod — ex-dexterite/maladresse codées en dur).
        $mods = (new \App\Service\EffectService())->modifierContributions($actor->getEffects(), 'getRollAttackMod');
        $distanceMalus = $this->getDistanceMalus($actor);
        $obstacleMalus = $conditionObject->getLineOfFireMalus();
        $total = array_sum($actorRoll->roll) + $bonus + $mods['pos'] - $mods['neg'] - $distanceMalus - $obstacleMalus;

        $detail = new RollDetail(
            name: $actor->data->name,
            rollSum: array_sum($actorRoll->roll),
            bonus: $bonus,
            positiveEffect: $mods['pos'],
            negativeEffect: $mods['neg'],
            distanceMalus: $distanceMalus,
            obstacleMalus: $obstacleMalus,
            total: $total,
            advantage: $actorRoll,
        );

        $conditionObject->setActorRoll($total);
        $conditionObject->setIsMagical($actor->hasMagicalItemEquipped());
        $conditionObject->setAttackEffects($actor->getEquipedItemsEffects());

        return array($actorRoll->roll, $total, (new RollDetailView())->renderActor($detail));
    }

    protected function computeTarget($target, $dice, $conditionObject)
    {
        $targetRollBonus = $conditionObject->getTargetRollBonus();
        $traitsArray = explode('/', $this->targetRollTrait);
        if (sizeof($traitsArray) == 1) {
            $targetRollTraitValue = $target->caracs->{$this->targetRollTrait};
        } else if (sizeof($traitsArray) == 2) {
            $option1 = $target->caracs->{$traitsArray[0]};
            $option2 = $target->caracs->{$traitsArray[1]};
            $targetRollTraitValue = max($option1, $option2);
        } else {
            return array(0, 0, "Impossible de calculer, erreur de paramétrage.");
        }
        
        $targetRoll = (new CombatResolver($dice))->rollDetailed(
            (int) $targetRollTraitValue,
            (bool) $conditionObject->getTargetAdvantage(),
            (bool) $conditionObject->getTargetDisadvantage()
        );
        $bonus = (int) $conditionObject->getTargetRollBonus();
        // Modificateurs du jet de défense portés par les effets (catalogue :
        // roll_defense_mod — ex-protection/vulnerabilite codées en dur).
        $mods = (new \App\Service\EffectService())->modifierContributions($target->getEffects(), 'getRollDefenseMod');
        $malus = (int) $target->data->malus;
        $total = array_sum($targetRoll->roll) - $malus + $bonus + $mods['pos'] - $mods['neg'];

        $detail = new RollDetail(
            name: $target->data->name,
            rollSum: array_sum($targetRoll->roll),
            bonus: $bonus,
            positiveEffect: $mods['pos'],
            negativeEffect: $mods['neg'],
            malus: $malus,
            total: $total,
            advantage: $targetRoll,
        );

        $conditionObject->setTargetRoll($total);

        return array($targetRoll->roll, $total, (new RollDetailView())->renderTarget($detail));
    }

}
