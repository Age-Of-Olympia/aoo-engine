<?php

namespace Tests\Action\Compute;

use App\Entity\Action;
use App\Action\Condition\ComputeCondition;
use App\Action\Condition\ConditionObject;
use App\Action\Condition\ConditionRegistry;
use App\Entity\ActionCondition;
use App\Entity\ActionPassive;
use App\Enum\PassiveRule;
use App\Service\Action\SimulationFormBuilder;
use Classes\Dice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Action\Mock\PassiveServiceStub;
use Tests\Action\Mock\PlayerMock;

/**
 * Baseline of the ten roll types where the actor's roll meets the target's
 * defence roll, read through the registry: how many dice each side rolls, the
 * totals, the success and the failure lines. BuffCompute rolls against a
 * threshold, not a target: only its simulator fields are here.
 *
 * Scenarios: contact, 4 cells, reflexes_fulgurants, couverture with a shield;
 * the same four with the target's cc and agi swapped (agile-*); 2, 3 and 6
 * cells; and "boosted", at 2 cells, with an effect on each side, an attack
 * passive bonus, attack advantage and a defence passive giving advantage.
 *
 * The dice record how many dice they are asked to roll, so the defence formula,
 * the distance malus and the threshold all show up in the baseline.
 */
#[Group('action-combat')]
class ComputeTypesBaselineTest extends TestCase
{
    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function cases(): array
    {
        $cases = [];
        foreach (self::BASELINE as $type => $scenarios) {
            foreach ($scenarios as $scenario => $expected) {
                $cases[$type . ' ' . $scenario] = [$type, $scenario, $expected];
            }
        }

        return $cases;
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('cases')]
    public function testRollMatchesItsBaseline(string $type, string $scenario, array $expected): void
    {
        $this->assertSame($expected, self::observe($type, $scenario));
    }

    /** The simulator asks for these inputs, per type. */
    public function testSimulatorFieldsMatchTheirBaseline(): void
    {
        $fields = [];
        foreach (array_keys(self::SIMULATOR_FIELDS) as $type) {
            $action = new Action('melee');
            $condition = new ActionCondition();
            $condition->setConditionType($type);
            $condition->setParameters(['actorRollType' => 'force', 'targetRollType' => 'agi']);
            $action->addCondition($condition);
            $fields[$type] = array_map(
                static fn ($field): string => $field->id(),
                (new SimulationFormBuilder())->fieldsFor($action),
            );
        }

        $this->assertSame(self::SIMULATOR_FIELDS, $fields);
    }

    /** @return array<string, mixed> */
    private static function observe(string $type, string $scenario): array
    {
        // agile-* swaps the target's cc and agi, so a formula that mixes them up shows.
        $agile = str_starts_with($scenario, 'agile-');
        $situation = $agile ? substr($scenario, strlen('agile-')) : $scenario;

        $action = new Action('melee');
        $action->setName('attaquer');
        $condition = new ActionCondition();
        $condition->setConditionType($type);
        $condition->setParameters(['actorRollType' => 'force', 'targetRollType' => 'force', 'actorAdvantage' => $situation === 'boosted']);
        $condition->setAction($action);
        $conditionObject = new ConditionObject();
        $conditionObject->setAction($action);

        // Ids with no cells, so the distance is measured between the coordinates below.
        $actor = new PlayerMock(900001, 'Actor');
        $actor->caracs = (object) ['force' => 7];
        $target = new class (900002, 'Target') extends PlayerMock {
            /** @var array<int, object> */
            public array $worn = [];

            /** @return array<int, object> */
            public function getEquipedItems(): array
            {
                return $this->worn;
            }
        };
        $target->caracs = (object) ['force' => 5, 'cc' => $agile ? 4 : 8, 'agi' => $agile ? 8 : 4, 'esquive' => 2];
        $target->data->malus = 1;
        $distance = match (true) {
            $situation === 'contact' => null,
            str_starts_with($situation, 'distance-') => (int) substr($situation, strlen('distance-')),
            $situation === 'boosted' => 2,
            default => 4,
        };
        if ($distance !== null) {
            $target->coords = (object) ['x' => $distance, 'y' => 0, 'z' => 0, 'plan' => 'test_plan'];
        }
        if ($situation === 'reflexes' || $situation === 'covered') {
            // Catalogue weight: 6 counts the main characteristic 6/7 and the other 1/7.
            $target->playerPassiveService->rulePassives = [
                PassiveServiceStub::rulePassive(PassiveRule::RangedDodgeAgility, 6),
                PassiveServiceStub::rulePassive(PassiveRule::RangedDodgeShield, 6),
            ];
        }
        if ($situation === 'covered') {
            // Couverture needs an item of subtype bouclier, whatever its name.
            $target->worn = [(object) ['name' => 'bouclier_miroir', 'subtype' => 'bouclier']];
        }
        if ($situation === 'boosted') {
            // Catalogue effects: dexterite adds 1 per level to the attack, vulnerabilite takes 1 off the defence.
            $actor->effects = ['dexterite' => 2];
            $target->effects = ['vulnerabilite' => 1];
            $actor->playerPassiveService->passives = [self::passive(1, 'att', 'fixed')];
            $actor->playerPassiveService->computedValue = 3;
            $target->playerPassiveService->passives = [self::passive(2, 'def', 'advantage')];
        }

        $dice = new class extends Dice {
            /** @var list<int> */
            public array $asked = [];
            /** @var list<int> actor first, then target; two each when they roll with advantage */
            private array $faces = [10, 6, 3, 9];

            public function __construct()
            {
                parent::__construct(3);
            }

            /**
             * @param int $d
             * @return list<int>
             */
            public function roll($d)
            {
                $this->asked[] = (int) $d;

                return [array_shift($this->faces)];
            }
        };

        $result = self::handler($type, $dice)->check($actor, $target, $condition, $conditionObject);

        return [
            'success' => $result->isSuccess(),
            'rolledOn' => $dice->asked,
            'actorTotal' => $conditionObject->getActorRoll(),
            'targetTotal' => $conditionObject->getTargetRoll(),
            'failure' => array_map('strval', $result->getConditionFailureMessages()),
        ];
    }

    /** A passive on the force roll: a fixed bonus, or advantage. */
    private static function passive(int $id, string $type, string $carac): ActionPassive
    {
        $passive = new ActionPassive();
        $passive->setId($id);
        $passive->setName('passif_' . $id);
        $passive->setTraits(['force']);
        $passive->setType($type);
        $passive->setCarac($carac);
        $passive->setValue(0.0);

        return $passive;
    }

    /** The registry's handler for this type, rolling with the given dice. */
    private static function handler(string $type, Dice $dice): ComputeCondition
    {
        $registered = (new ConditionRegistry())->getCondition($type);
        assert($registered instanceof ComputeCondition);

        return new ComputeCondition($dice, $registered->defense, $registered->reach, $registered->pure, $registered->throwName);
    }

    private const SIMULATOR_FIELDS = [
        'Compute' => ['target|trait|agi'],
        'ComputePure' => ['target|trait|agi'],
        'MeleeCompute' => ['target|trait|cc', 'target|trait|agi'],
        'MeleePureCompute' => ['target|trait|agi'],
        'DistanceCompute' => ['target|trait|cc', 'target|trait|agi'],
        'DistancePureCompute' => ['target|trait|cc', 'target|trait|agi'],
        'SpellCompute' => ['target|trait|agi'],
        'SpellPureCompute' => ['target|trait|agi'],
        'TechniqueCompute' => ['target|trait|agi'],
        'TechniquePureCompute' => ['target|trait|agi'],
        'BuffCompute' => ['actor|trait|force'],
    ];

    private const BASELINE = [
        'Compute' => [
            'contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'range' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'reflexes' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'covered' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'agile-contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'agile-range' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'agile-reflexes' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'agile-covered' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'distance-2' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'distance-3' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'distance-6' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'boosted' => ['success' => true, 'rolledOn' => [7, 7, 5, 5], 'actorTotal' => 15, 'targetTotal' => 7, 'failure' => []],
        ],
        'ComputePure' => [
            'contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'range' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'reflexes' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'covered' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'agile-contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'agile-range' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'agile-reflexes' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'agile-covered' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'distance-2' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'distance-3' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'distance-6' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'boosted' => ['success' => true, 'rolledOn' => [7, 7, 5, 5], 'actorTotal' => 13, 'targetTotal' => 9, 'failure' => []],
        ],
        'MeleeCompute' => [
            'contact' => ['success' => true, 'rolledOn' => [7, 8], 'actorTotal' => 10, 'targetTotal' => 7, 'failure' => []],
            'range' => ['success' => false, 'rolledOn' => [7, 8], 'actorTotal' => -2, 'targetTotal' => 7, 'failure' => ['Jet Actor = -2', 'Jet Target = 7', 'L\'attaque n\'atteint pas sa cible ! Il fallait un jet supérieur à 0.']],
            'reflexes' => ['success' => false, 'rolledOn' => [7, 8], 'actorTotal' => -2, 'targetTotal' => 7, 'failure' => ['Jet Actor = -2', 'Jet Target = 7', 'L\'attaque n\'atteint pas sa cible ! Il fallait un jet supérieur à 0.']],
            'covered' => ['success' => false, 'rolledOn' => [7, 8], 'actorTotal' => -2, 'targetTotal' => 7, 'failure' => ['Jet Actor = -2', 'Jet Target = 7', 'L\'attaque n\'atteint pas sa cible ! Il fallait un jet supérieur à 0.']],
            'agile-contact' => ['success' => true, 'rolledOn' => [7, 8], 'actorTotal' => 10, 'targetTotal' => 7, 'failure' => []],
            'agile-range' => ['success' => false, 'rolledOn' => [7, 8], 'actorTotal' => -2, 'targetTotal' => 7, 'failure' => ['Jet Actor = -2', 'Jet Target = 7', 'L\'attaque n\'atteint pas sa cible ! Il fallait un jet supérieur à 0.']],
            'agile-reflexes' => ['success' => false, 'rolledOn' => [7, 8], 'actorTotal' => -2, 'targetTotal' => 7, 'failure' => ['Jet Actor = -2', 'Jet Target = 7', 'L\'attaque n\'atteint pas sa cible ! Il fallait un jet supérieur à 0.']],
            'agile-covered' => ['success' => false, 'rolledOn' => [7, 8], 'actorTotal' => -2, 'targetTotal' => 7, 'failure' => ['Jet Actor = -2', 'Jet Target = 7', 'L\'attaque n\'atteint pas sa cible ! Il fallait un jet supérieur à 0.']],
            'distance-2' => ['success' => true, 'rolledOn' => [7, 8], 'actorTotal' => 10, 'targetTotal' => 7, 'failure' => []],
            'distance-3' => ['success' => false, 'rolledOn' => [7, 8], 'actorTotal' => 4, 'targetTotal' => 7, 'failure' => ['Jet Actor = 4', 'Jet Target = 7']],
            'distance-6' => ['success' => false, 'rolledOn' => [7, 8], 'actorTotal' => -20, 'targetTotal' => 7, 'failure' => ['Jet Actor = -20', 'Jet Target = 7', 'L\'attaque n\'atteint pas sa cible ! Il fallait un jet supérieur à 0.']],
            'boosted' => ['success' => true, 'rolledOn' => [7, 7, 8, 8], 'actorTotal' => 15, 'targetTotal' => 9, 'failure' => []],
        ],
        'MeleePureCompute' => [
            'contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'range' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'reflexes' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'covered' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'agile-contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'agile-range' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'agile-reflexes' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'agile-covered' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'distance-2' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'distance-3' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'distance-6' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'boosted' => ['success' => true, 'rolledOn' => [7, 7, 5, 5], 'actorTotal' => 13, 'targetTotal' => 9, 'failure' => []],
        ],
        'DistanceCompute' => [
            'contact' => ['success' => true, 'rolledOn' => [7, 7], 'actorTotal' => 10, 'targetTotal' => 7, 'failure' => []],
            'range' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 7, 'targetTotal' => 7, 'failure' => ['Jet Actor = 7', 'Jet Target = 7', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 10.']],
            'reflexes' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 7, 'targetTotal' => 7, 'failure' => ['Jet Actor = 7', 'Jet Target = 7', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 10.']],
            'covered' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 7, 'targetTotal' => 7, 'failure' => ['Jet Actor = 7', 'Jet Target = 7', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 10.']],
            'agile-contact' => ['success' => true, 'rolledOn' => [7, 7], 'actorTotal' => 10, 'targetTotal' => 7, 'failure' => []],
            'agile-range' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 7, 'targetTotal' => 7, 'failure' => ['Jet Actor = 7', 'Jet Target = 7', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 10.']],
            'agile-reflexes' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 7, 'targetTotal' => 7, 'failure' => ['Jet Actor = 7', 'Jet Target = 7', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 10.']],
            'agile-covered' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 7, 'targetTotal' => 7, 'failure' => ['Jet Actor = 7', 'Jet Target = 7', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 10.']],
            'distance-2' => ['success' => true, 'rolledOn' => [7, 7], 'actorTotal' => 10, 'targetTotal' => 7, 'failure' => []],
            'distance-3' => ['success' => true, 'rolledOn' => [7, 7], 'actorTotal' => 10, 'targetTotal' => 7, 'failure' => []],
            'distance-6' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 1, 'targetTotal' => 7, 'failure' => ['Jet Actor = 1', 'Jet Target = 7', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 15.']],
            'boosted' => ['success' => true, 'rolledOn' => [7, 7, 7, 7], 'actorTotal' => 15, 'targetTotal' => 9, 'failure' => []],
        ],
        'DistancePureCompute' => [
            'contact' => ['success' => true, 'rolledOn' => [7, 7], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'range' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 7, 'targetTotal' => 6, 'failure' => ['Jet Actor = 7', 'Jet Target = 6', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 10.']],
            'reflexes' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 7, 'targetTotal' => 6, 'failure' => ['Jet Actor = 7', 'Jet Target = 6', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 10.']],
            'covered' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 7, 'targetTotal' => 6, 'failure' => ['Jet Actor = 7', 'Jet Target = 6', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 10.']],
            'agile-contact' => ['success' => true, 'rolledOn' => [7, 7], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'agile-range' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 7, 'targetTotal' => 6, 'failure' => ['Jet Actor = 7', 'Jet Target = 6', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 10.']],
            'agile-reflexes' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 7, 'targetTotal' => 6, 'failure' => ['Jet Actor = 7', 'Jet Target = 6', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 10.']],
            'agile-covered' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 7, 'targetTotal' => 6, 'failure' => ['Jet Actor = 7', 'Jet Target = 6', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 10.']],
            'distance-2' => ['success' => true, 'rolledOn' => [7, 7], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'distance-3' => ['success' => true, 'rolledOn' => [7, 7], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'distance-6' => ['success' => false, 'rolledOn' => [7, 7], 'actorTotal' => 1, 'targetTotal' => 6, 'failure' => ['Jet Actor = 1', 'Jet Target = 6', 'Le tir n\'atteint pas sa cible ! Il fallait un jet supérieur à 15.']],
            'boosted' => ['success' => true, 'rolledOn' => [7, 7, 7, 7], 'actorTotal' => 13, 'targetTotal' => 9, 'failure' => []],
        ],
        'SpellCompute' => [
            'contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'range' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'reflexes' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'covered' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'agile-contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'agile-range' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'agile-reflexes' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'agile-covered' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'distance-2' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'distance-3' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'distance-6' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 20.']],
            'boosted' => ['success' => true, 'rolledOn' => [7, 7, 5, 5], 'actorTotal' => 15, 'targetTotal' => 7, 'failure' => []],
        ],
        'SpellPureCompute' => [
            'contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'range' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'reflexes' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'covered' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'agile-contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'agile-range' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'agile-reflexes' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'agile-covered' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'distance-2' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'distance-3' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'distance-6' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'Le sort n\'atteint pas sa cible ! Il fallait un jet supérieur à 20.']],
            'boosted' => ['success' => true, 'rolledOn' => [7, 7, 5, 5], 'actorTotal' => 13, 'targetTotal' => 9, 'failure' => []],
        ],
        'TechniqueCompute' => [
            'contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'range' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'reflexes' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'covered' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'agile-contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'agile-range' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'agile-reflexes' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'agile-covered' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'distance-2' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'distance-3' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => []],
            'distance-6' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 5, 'failure' => ['Jet Actor = 10', 'Jet Target = 5', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 20.']],
            'boosted' => ['success' => true, 'rolledOn' => [7, 7, 5, 5], 'actorTotal' => 15, 'targetTotal' => 7, 'failure' => []],
        ],
        'TechniquePureCompute' => [
            'contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'range' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'reflexes' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'covered' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'agile-contact' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'agile-range' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'agile-reflexes' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'agile-covered' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 12.']],
            'distance-2' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'distance-3' => ['success' => true, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => []],
            'distance-6' => ['success' => false, 'rolledOn' => [7, 5], 'actorTotal' => 10, 'targetTotal' => 6, 'failure' => ['Jet Actor = 10', 'Jet Target = 6', 'La technique n\'atteint pas sa cible ! Il fallait un jet supérieur à 20.']],
            'boosted' => ['success' => true, 'rolledOn' => [7, 7, 5, 5], 'actorTotal' => 13, 'targetTotal' => 9, 'failure' => []],
        ],
    ];
}
