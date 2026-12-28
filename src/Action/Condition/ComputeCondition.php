<?php
namespace App\Action\Condition;

use App\Action\Combat\CombatResolver;
use App\Action\Combat\ReachForecast;
use App\Action\Combat\RollDetail;
use App\Action\OutcomeInstruction\LifeLossOutcomeInstruction;
use App\Action\OutcomeInstruction\MalusOutcomeInstruction;
use App\Action\RuleMessage;
use App\Action\Schema\ParameterField;
use App\Action\Schema\ParameterSchema;
use App\Action\Schema\SchemaSimulationInputs;
use App\Action\Schema\SimulationField;
use App\Entity\ActionCondition;
use App\Enum\FieldType;
use App\Enum\PassiveRule;
use App\Enum\RollDefense;
use App\Enum\RollReach;
use App\Interface\ActorInterface;
use App\Interface\DeclaresSimulationInputsInterface;
use App\Interface\HasParameterSchemaInterface;
use Classes\Dice;
use Classes\View;

/**
 * An opposed roll: the actor rolls on a trait, the target on its defence, the
 * higher total wins. The registry builds one per condition type (MeleeCompute,
 * DistancePureCompute...), each with its defence, its reach and whether the
 * roll is pure. A pure roll ignores effects, malus and dodge.
 */
class ComputeCondition extends BaseCondition implements HasParameterSchemaInterface, DeclaresSimulationInputsInterface
{
    private const DICE_FACES = 3;

    /** Shields that let couverture take over the ranged defence. */
    // Contact until check() measures it: BuffCompute never does.
    protected int $distance = 1;
    protected string $actorRollTrait;
    protected string $targetRollTrait;

    public function __construct(
        protected ?Dice $dice = null,
        public readonly RollDefense $defense = RollDefense::Trait,
        public readonly RollReach $reach = RollReach::None,
        public readonly bool $pure = false,
        public readonly string $throwName = 'Le tir',
    ) {
    }

    public static function parameterSchema(): ParameterSchema
    {
        return new ParameterSchema(
            new ParameterField('actorRollType', FieldType::TRAIT, "Caractéristique du jet de l'acteur", required: true),
            new ParameterField('targetRollType', FieldType::TRAIT_OR_INT, 'Caractéristique du jet de la cible', required: true, side: 'target'),
            new ParameterField('actorRollBonus', FieldType::INT, 'Bonus au jet acteur', default: 0),
            new ParameterField('targetRollBonus', FieldType::INT, 'Bonus au jet cible', default: 0),
            new ParameterField('actorAdvantage', FieldType::BOOL, 'Avantage acteur', default: false),
            new ParameterField('targetAdvantage', FieldType::BOOL, 'Avantage cible', default: false),
            new ParameterField('actorDisadvantage', FieldType::BOOL, 'Désavantage acteur', default: false),
            new ParameterField('targetDisadvantage', FieldType::BOOL, 'Désavantage cible', default: false),
        );
    }

    /**
     * The actor's fields from the schema; a defence on cc and agi asks for
     * those two instead of the row's target trait, as the roll reads them.
     */
    public function simulationInputs(array $params): array
    {
        $fields = SchemaSimulationInputs::derive(static::parameterSchema(), $params);
        if ($this->defense === RollDefense::Trait) {
            return $fields;
        }

        $fields = array_values(array_filter(
            $fields,
            static fn (SimulationField $field): bool => $field->side === SimulationField::SIDE_ACTOR,
        ));
        $fields[] = new SimulationField(SimulationField::KIND_TRAIT, SimulationField::SIDE_TARGET, 'cc', 'Cible — cc');
        $fields[] = new SimulationField(SimulationField::KIND_TRAIT, SimulationField::SIDE_TARGET, 'agi', 'Cible — agi');

        return $fields;
    }

    public function check(ActorInterface $actor, ?ActorInterface $target, ActionCondition $condition, ConditionObject $conditionObject): ConditionResult
    {
        if (!$target) {
            return new ConditionResult(false, ["Aucune cible spécifiée."], []);
        }

        $params = $condition->getParameters();
        $this->actorRollTrait = $params['actorRollType'] ?? null;
        $this->targetRollTrait = $params['targetRollType'] ?? null;
        $conditionObject->setActorRollBonus($params['actorRollBonus'] ?? 0);
        $conditionObject->setTargetRollBonus($params['targetRollBonus'] ?? 0);
        $conditionObject->setActorAdvantage($params['actorAdvantage'] ?? false);
        $conditionObject->setTargetAdvantage($params['targetAdvantage'] ?? false);
        $conditionObject->setActorDisadvantage($params['actorDisadvantage'] ?? false);
        $conditionObject->setTargetDisadvantage($params['targetDisadvantage'] ?? false);

        $this->applyActorPassives($actor, $conditionObject);
        $this->applyTargetPassives($target, $conditionObject);

        $this->distance = View::get_distance_to_entity($actor->getCoords(), $target->getId(), $target->getCoords());

        $actionLevel = (int) ($condition->getAction()?->getLevel() ?? 0);
        $result = $this->computeAttack($actor, $target, $conditionObject, $actionLevel);

        if (!$result->isSuccess()) {
            $condition->getAction()->addAutomaticOutcomeInstruction(new MalusOutcomeInstruction());
        }

        if ($this->isJump($condition)) {
            $result = $this->appendJumpDistanceResult($result, $actor, $target, $conditionObject);
        }

        return $result;
    }

    private function appendJumpDistanceResult(
        ConditionResult $result,
        ActorInterface $actor,
        ?ActorInterface $target,
        ConditionObject $conditionObject,
    ): ConditionResult {
        if ($target === null || !($actor instanceof \Classes\Player) || $actor->isSimulated()) {
            return $result;
        }

        $jumpRoll = (new CombatResolver($this->dice))->rollDetailed(
            self::landingDice($actor),
            (bool) $conditionObject->getActorAdvantage(),
            (bool) $conditionObject->getActorDisadvantage()
        );
        $rollSum = array_sum($jumpRoll->roll);
        $modifiers = $this->actorRollModifiers($actor, $conditionObject);
        $total = $rollSum
            + $modifiers['bonus']
            + $modifiers['positiveEffect']
            - $modifiers['negativeEffect']
            - $modifiers['lineOfFireMalus'];
        $threshold = self::landingThreshold($this->distance);
        $detail = new RollDetail(
            name: $actor->data->name,
            label: 'Jet de réception',
            rollSum: $rollSum,
            bonus: $modifiers['bonus'],
            positiveEffect: $modifiers['positiveEffect'],
            negativeEffect: $modifiers['negativeEffect'],
            obstacleMalus: $conditionObject->getObstacleMalus(),
            characterMalus: $conditionObject->getCharacterMalus(),
            total: $total,
            advantage: $jumpRoll,
            isActor: true,
            isPure: $this->pure,
        );
        $lostPv = min($this->distance, max(0, $threshold - $total));
        if ($lostPv > 0) {
            $actor->putBonus(['pv' => -$lostPv]);
        }
        $message = self::landingMessage($actor->data->name, $result->isSuccess(), $total, $threshold, $lostPv);

        $successMessages = $result->getConditionSuccessMessages() ?? [];
        $failureMessages = $result->getConditionFailureMessages() ?? [];
        if ($result->isSuccess()) {
            $successMessages[] = $detail;
            $successMessages[] = $message;
        } else {
            $failureMessages[] = $detail;
            $failureMessages[] = $message;
        }

        return new ConditionResult($result->isSuccess(), $successMessages, $failureMessages, $result->isBlocking());
    }

    /**
     * What the actor's dice can reach at each distance: the landing for a
     * jump, else the threshold of the roll. Null for a roll that has none.
     */
    public function reachForecast(ActorInterface $actor, ActionCondition $condition): ?ReachForecast
    {
        $isJump = $this->isJump($condition);
        if (!$isJump && !$this->reach->hasThreshold()) {
            return null;
        }

        $action = $condition->getAction();
        $params = $condition->getParameters();
        $this->actorRollTrait = $params['actorRollType'];
        $conditionObject = (new ConditionObject())->setAction($action)->setActorRollBonus($params['actorRollBonus'] ?? 0);
        $this->applyActorPassives($actor, $conditionObject);
        $modifiers = $this->actorRollModifiers($actor, $conditionObject);
        $modifier = $modifiers['bonus'] + $modifiers['positiveEffect'] - $modifiers['negativeEffect'];

        $dice = $isJump ? self::landingDice($actor) : max(0, (int) $actor->caracs->{$this->actorRollTrait});
        $level = (int) ($action?->getLevel() ?? 0);

        return new ReachForecast(
            $dice + $modifier,
            $dice * self::DICE_FACES + $modifier,
            $isJump
                ? self::landingThreshold(...)
                : fn (int $distance): int => $this->reachesWithoutRolling($distance)
                    ? PHP_INT_MIN
                    : $this->reach->threshold($distance, $actor, $level) + $this->reach->malus($distance, $actor),
            $isJump,
        );
    }

    private function reachesWithoutRolling(int $distance): bool
    {
        return $distance <= 1 && !$this->reach->thresholdAtContact();
    }

    private static function landingDice(ActorInterface $actor): int
    {
        return max(0, intdiv((int) $actor->caracs->cc + (int) $actor->caracs->agi, 2));
    }

    private static function landingThreshold(int $distance): int
    {
        return RollReach::triangular($distance + 1);
    }

    /** A missed attack leaves the jumper where it was, and it can still get hurt: the sentence says both. */
    private static function landingMessage(string $jumper, bool $attackHits, int $total, int $threshold, int $lostPv): RuleMessage
    {
        $sentence = match (true) {
            $attackHits && $lostPv === 0 => '{nom} se réceptionne parfaitement',
            $attackHits => '{nom} se réceptionne mal et perd {pv} PV en tombant',
            $lostPv === 0 => '{nom} rate son saut et reste sur place, sans se blesser',
            default => '{nom} rate son saut, glisse et perd {pv} PV en tombant',
        };

        return new RuleMessage(
            $sentence . ' (réception : {total}, minimum {seuil}).',
            ['nom' => $jumper, 'pv' => $lostPv, 'total' => $total, 'seuil' => $threshold],
            isAlwaysShown: true,
        );
    }

    /** A melee roll whose action jumps on the target. */
    private function isJump(ActionCondition $condition): bool
    {
        if (!in_array($condition->getConditionType(), ['MeleeCompute', 'MeleePureCompute'], true)) {
            return false;
        }

        foreach ($condition->getAction()?->getOutcomes() ?? [] as $outcome) {
            foreach ($outcome->getInstructions() as $instruction) {
                if ($instruction instanceof LifeLossOutcomeInstruction
                    && ($instruction->getParameters()['saut'] ?? false)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function applyActorPassives(ActorInterface $actor, ConditionObject $conditionObject): void
    {
        foreach ($actor->playerPassiveService->getPassivesByPlayerId($actor->getId()) as $actorPassive) {
            if (in_array($this->actorRollTrait, $actorPassive->getTraits()) && ($actorPassive->getType() == "att" || $actorPassive->getType() == "mixte")) {
                if ($actor->playerPassiveService->checkPassiveConditionsByPlayerById($actor, $actorPassive, $conditionObject)) {
                    if ($actorPassive->getCarac() == "advantage") {
                        $conditionObject->setActorAdvantage(true);
                        $actor->playerPassiveService->markTriggered($actorPassive);
                    } else {
                        $conditionObject->addActorRollBonus($actor->playerPassiveService->getComputedValueByPlayerIdById($actor->id, $actorPassive->getId()));
                    }
                }
            }
        }
    }

    private function applyTargetPassives(ActorInterface $target, ConditionObject $conditionObject): void
    {
        foreach ($target->playerPassiveService->getPassivesByPlayerId($target->getId()) as $targetPassive) {
            if (in_array($this->targetRollTrait, $targetPassive->getTraits()) && ($targetPassive->getType() == "def" || $targetPassive->getType() == "mixte")) {
                if ($target->playerPassiveService->checkPassiveConditionsByPlayerById($target, $targetPassive, $conditionObject)) {
                    if ($targetPassive->getCarac() == "advantage") {
                        $conditionObject->setTargetAdvantage(true);
                        $target->playerPassiveService->markTriggered($targetPassive);
                    } else {
                        $conditionObject->addTargetRollBonus($target->playerPassiveService->getComputedValueByPlayerIdById($target->id, $targetPassive->getId()));
                    }
                }
            }
        }
    }

    private function computeAttack(ActorInterface $actor, ActorInterface $target, ConditionObject $conditionObject, int $actionLevel): ConditionResult
    {
        $dice = $this->dice ?? new Dice(self::DICE_FACES);

        [, $actorTotal, $actorDetail] = $this->computeActor($actor, $dice, $conditionObject);
        $conditionDetailsSuccess[0] = $actorDetail;
        [, $targetTotal, $targetDetail] = $this->computeTarget($target, $dice, $conditionObject);
        if (\App\Enum\EntityCategory::fromPlayerType($target->data->player_type ?? 'real') !== \App\Enum\EntityCategory::Structure) {
            $conditionDetailsSuccess[1] = $targetDetail;
        }

        $threshold = $this->reach->threshold($this->distance, $actor, $actionLevel);
        $reachesTarget = $this->reachesWithoutRolling($this->distance) || $actorTotal >= $threshold;

        $rollResult = (new CombatResolver())->resolve($actorTotal, $targetTotal, $reachesTarget);
        $success = !AUTO_FAIL && $rollResult->hit;

        $conditionDetailsFailure = [];
        if (!$success) {
            $conditionDetailsFailure = $conditionDetailsSuccess;
            if (!$reachesTarget) {
                $conditionDetailsFailure[] = $this->throwName . " n'atteint pas sa cible ! Il fallait un jet supérieur à " . $threshold . ".";
            }
        }

        return new ConditionResult($success, $conditionDetailsSuccess, $conditionDetailsFailure);
    }

    /** @return array{0: list<int>, 1: int, 2: RollDetail} */
    protected function computeActor(ActorInterface $actor, Dice $dice, ConditionObject $conditionObject): array
    {
        $actorRoll = (new CombatResolver($dice))->rollDetailed(
            (int) $actor->caracs->{$this->actorRollTrait},
            (bool) $conditionObject->getActorAdvantage(),
            (bool) $conditionObject->getActorDisadvantage()
        );
        $rollSum = array_sum($actorRoll->roll);
        $modifiers = $this->actorRollModifiers($actor, $conditionObject);
        $distanceMalus = $this->reach->malus($this->distance, $actor);
        $total = $rollSum
            + $modifiers['bonus']
            + $modifiers['positiveEffect']
            - $modifiers['negativeEffect']
            - $distanceMalus
            - $modifiers['lineOfFireMalus'];

        $detail = new RollDetail(
            name: $actor->data->name,
            rollSum: $rollSum,
            bonus: $modifiers['bonus'],
            positiveEffect: $modifiers['positiveEffect'],
            negativeEffect: $modifiers['negativeEffect'],
            distanceMalus: $distanceMalus,
            obstacleMalus: $conditionObject->getObstacleMalus(),
            characterMalus: $conditionObject->getCharacterMalus(),
            total: $total,
            advantage: $actorRoll,
            isActor: true,
            isPure: $this->pure,
        );

        $conditionObject->setActorRoll($total);
        $conditionObject->setIsMagical($actor->hasMagicalItemEquipped());
        $conditionObject->setAttackEffects($actor->getEquipedItemsEffects());

        return [$actorRoll->roll, $total, $detail];
    }

    /**
     * The actor-side modifiers shared by the attack and the landing after a
     * jump. The distance malus is not one of them: it weighs on the attack
     * alone, the landing threshold already grows with the distance.
     *
     * @return array{bonus: int, positiveEffect: int, negativeEffect: int, lineOfFireMalus: int}
     */
    private function actorRollModifiers(ActorInterface $actor, ConditionObject $conditionObject): array
    {
        $effects = $this->pure
            ? ['pos' => 0, 'neg' => 0]
            : (new \App\Service\EffectService())->modifierContributions($actor->getEffects(), 'getRollAttackMod');

        return [
            'bonus' => (int) $conditionObject->getActorRollBonus(),
            'positiveEffect' => $effects['pos'],
            'negativeEffect' => $effects['neg'],
            'lineOfFireMalus' => $conditionObject->getLineOfFireMalus(),
        ];
    }

    /** @return array{0: list<int>, 1: int, 2: RollDetail|string} */
    private function computeTarget(ActorInterface $target, Dice $dice, ConditionObject $conditionObject): array
    {
        $defenseValue = $this->defenseValue($target);
        if ($defenseValue === null) {
            return [[], 0, "Impossible de calculer, erreur de paramétrage."];
        }

        $targetRoll = (new CombatResolver($dice))->rollDetailed(
            $defenseValue,
            (bool) $conditionObject->getTargetAdvantage(),
            (bool) $conditionObject->getTargetDisadvantage()
        );
        $rollSum = array_sum($targetRoll->roll);
        $bonus = (int) $conditionObject->getTargetRollBonus();
        $mods = ['pos' => 0, 'neg' => 0];
        $malus = 0;
        $esquive = 0;
        if (!$this->pure) {
            $mods = (new \App\Service\EffectService())->modifierContributions($target->getEffects(), 'getRollDefenseMod');
            $malus = (int) $target->data->malus;
            // Dodge only counts against a weapon: melee or ranged.
            $esquive = $this->defense === RollDefense::Trait ? 0 : (int) ($target->caracs->esquive ?? 0);
        }
        $total = $rollSum - $malus + $bonus + $mods['pos'] - $mods['neg'] + $esquive;

        $detail = new RollDetail(
            name: $target->data->name,
            rollSum: $rollSum,
            bonus: $bonus,
            positiveEffect: $mods['pos'],
            negativeEffect: $mods['neg'],
            malus: $malus,
            esquive: $esquive,
            total: $total,
            advantage: $targetRoll,
            isPure: $this->pure,
        );

        $conditionObject->setTargetRoll($total);

        return [$targetRoll->roll, $total, $detail];
    }

    /** The value the target rolls on, or null when the row names more than two traits. */
    private function defenseValue(ActorInterface $target): ?int
    {
        $cc = (int) ($target->caracs->cc ?? 0);
        $agi = (int) ($target->caracs->agi ?? 0);

        return match ($this->defense) {
            RollDefense::Melee => RollDefense::meleeValue($cc, $agi),
            RollDefense::Ranged => $this->rangedDefense($target, $cc, $agi),
            RollDefense::Trait => $this->traitDefense($target),
        };
    }

    private function traitDefense(ActorInterface $target): ?int
    {
        $traits = explode('/', $this->targetRollTrait);
        if (count($traits) > 2) {
            return null;
        }

        return (int) max(array_map(static fn (string $trait) => $target->caracs->{$trait}, $traits));
    }

    /** Each passive, when it triggers, replaces the value with a higher one. */
    private function rangedDefense(ActorInterface $target, int $cc, int $agi): int
    {
        $value = RollDefense::rangedValue($cc, $agi);
        $value = $this->passiveDefense($target, PassiveRule::RangedDodgeAgility, $value, $agi, $cc);

        if (self::wearsShield($target)) {
            $value = $this->passiveDefense($target, PassiveRule::RangedDodgeShield, $value, $cc, $agi);
        }

        return $value;
    }

    private static function wearsShield(ActorInterface $actor): bool
    {
        foreach ($actor->getEquipedItems() as $item) {
            if (($item->subtype ?? '') === 'bouclier') {
                return true;
            }
        }

        return false;
    }

    /** The passive's value is the weight of $main against $other. */
    private function passiveDefense(ActorInterface $target, PassiveRule $rule, int $current, int $main, int $other): int
    {
        $passive = $target->playerPassiveService->passiveByRule($target->getId(), $rule);
        if ($passive === null) {
            return $current;
        }

        $withPassive = RollDefense::weightedValue($passive->getValue(), $main, $other);
        if ($withPassive <= $current) {
            return $current;
        }

        $target->playerPassiveService->markTriggered($passive);

        return $withPassive;
    }
}
