<?php

namespace Tests\Action\Combat;

use App\Entity\Action;
use App\Action\ActionResults;
use App\Action\Condition\ConditionRegistry;
use App\Action\OutcomeInstruction\LifeLossOutcomeInstruction;
use App\Entity\ActionCondition;
use App\Enum\RollDefense;
use App\Enum\RollReach;
use App\Interface\ActorInterface;
use Tests\Action\Mock\PlayerMock;
use App\Entity\ActionConditionPrecondition;
use App\Entity\ActionOutcome;
use App\Enum\OutcomeTrigger;
use App\Interface\NeedsTheBoardInterface;
use App\Entity\ActionTypeLog;
use App\Entity\ActionTypePrecondition;
use App\Entity\ActionTypeXp;
use App\Service\Action\ActionLogResolver;
use App\Service\Action\ActionSimulationService;
use App\Service\Action\ActionXpResolver;
use App\Service\Action\ActionTypeOutcomeResolver;
use App\Service\Action\ActionTypePreconditionResolver;
use App\Service\Action\ConditionPreconditionResolver;
use App\Service\Action\SimulationInput;
use App\Service\Action\SimulationWeaponCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('action-combat')]
class ActionSimulationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        // Constants the combat path reads, normally provided by config/constants.php
        // (loaded by config.php in the web context, absent under the test bootstrap).
        // CARACS mirrors the real key set: it is a process-global constant, so a
        // partial stub would corrupt any later test that builds a player from it.
        $constants = [
            'AUTO_FAIL' => false,
            'DMG_CRIT' => 5,
            'ACTION_XP' => 5,
            'ONE_DAY' => 86400,
            'CARACS' => [
                'a' => 'A', 'mvt' => 'Mvt', 'p' => 'P', 'pv' => 'PV', 'cc' => 'CC',
                'ct' => 'CT', 'f' => 'F', 'e' => 'E', 'agi' => 'Agi', 'pm' => 'PM',
                'fm' => 'FM', 'pui' => 'Pui', 'res' => 'Res', 'r' => 'R', 'rm' => 'RM', 'spd' => 'Spd', 'ae' => 'Ae', 'ac' => 'Ac',
            ],
        ];
        foreach ($constants as $name => $value) {
            if (!defined($name)) {
                define($name, $value);
            }
        }
    }

    /**
     * The sim service with a DB-free type-instruction resolver (no type-level
     * instructions configured), so these tests exercise the legacy automatic
     * path without hitting the database.
     *
     * @param array<int, ActionOutcome> $typeOutcomes
     */
    private function simulationService(array $typeOutcomes = []): ActionSimulationService
    {
        $instructionRepo = $this->createMock(EntityRepository::class);
        $instructionRepo->method('findBy')->willReturn($typeOutcomes);
        $emptyRepo = $this->createMock(EntityRepository::class);
        $emptyRepo->method('findBy')->willReturn([]); // no global/type/condition preconditions in combat sims

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            fn (string $class): EntityRepository => in_array($class, [ActionTypePrecondition::class, ActionConditionPrecondition::class, ActionTypeLog::class, ActionTypeXp::class], true)
                ? $emptyRepo
                : $instructionRepo
        );

        return new ActionSimulationService(
            typeOutcomeResolver: new ActionTypeOutcomeResolver($em),
            preconditionResolver: new ActionTypePreconditionResolver($em),
            conditionPreconditionResolver: new ConditionPreconditionResolver($em),
            weaponCatalog: new SimulationWeaponCatalog([]), // no real datas in the test env
            logResolver: new ActionLogResolver($em),
            xpResolver: new ActionXpResolver($em),
        );
    }

    /**
     * @param array<int, ActionTypePrecondition>      $globalPreconditions
     * @param array<int, ActionConditionPrecondition> $conditionPreconditions
     * @param array<string, object>                   $weapons
     */
    private function simulationServiceWith(array $globalPreconditions = [], array $conditionPreconditions = [], array $weapons = []): ActionSimulationService
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(function (string $class) use ($globalPreconditions, $conditionPreconditions): EntityRepository {
            $rows = match ($class) {
                ActionTypePrecondition::class => $globalPreconditions,
                ActionConditionPrecondition::class => $conditionPreconditions,
                default => [],
            };
            $repo = $this->createMock(EntityRepository::class);
            $repo->method('findBy')->willReturn($rows);

            return $repo;
        });

        return new ActionSimulationService(
            typeOutcomeResolver: new ActionTypeOutcomeResolver($em),
            preconditionResolver: new ActionTypePreconditionResolver($em),
            conditionPreconditionResolver: new ConditionPreconditionResolver($em),
            weaponCatalog: new SimulationWeaponCatalog($weapons),
            logResolver: new ActionLogResolver($em),
            xpResolver: new ActionXpResolver($em),
        );
    }

    private function simulationServiceWithXp(ActionTypeXp $xp): ActionSimulationService
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(function (string $class) use ($xp): EntityRepository {
            $repo = $this->createMock(EntityRepository::class);
            $repo->method('findBy')->willReturn($class === ActionTypeXp::class ? [$xp] : []);

            return $repo;
        });

        return new ActionSimulationService(
            typeOutcomeResolver: new ActionTypeOutcomeResolver($em),
            preconditionResolver: new ActionTypePreconditionResolver($em),
            conditionPreconditionResolver: new ConditionPreconditionResolver($em),
            weaponCatalog: new SimulationWeaponCatalog([]),
            logResolver: new ActionLogResolver($em),
            xpResolver: new ActionXpResolver($em),
        );
    }

    public function testASuccessfulAttackAwardsRankDerivedXpEndToEnd(): void
    {
        // The other sim tests wire an empty XP repo, so XP-from-combat was never
        // asserted through the real executor. 'attack' mode derives XP from the
        // rank gap (base − diff − upgrade), so this runs the real combat XP formula
        // through the executor — not a flat constant. Actor rank 5 vs target rank 3:
        // 5 − (5−3) − 0 = 3 (≥ min 2, diff ≤ cap, no faction/inactive reduction).
        $xp = (new ActionTypeXp())->setTypeKey('melee')->setMode('attack')
            ->setParams(['base' => 5, 'min' => 2, 'reducedXp' => 1, 'diffCap' => 3, 'targetFail' => 2]);

        $action = new Action('melee');
        $action->setName('frapper');
        $input = new SimulationInput(
            actorCaracs: ['cc' => 10],
            targetCaracs: ['cc' => 1],
            actorRank: 5,
            targetRank: 3,
        );

        $results = $this->simulationServiceWithXp($xp)->simulate($action, $input);

        $this->assertFalse($results->isBlocked());
        $this->assertSame(['actor' => 3, 'target' => 0], $results->getXpResultsArray());
    }

    /* --- the per-type defense formulas (kept; used by the real conditions) --- */

    public function testMeleeDefenseUsesMaxOfCcAndAgi(): void
    {
        $this->assertSame(8, RollDefense::meleeValue(5, 8));
    }

    public function testDistanceDefenseUsesTheWeightedBlend(): void
    {
        // floor(max(3/4*8 + 1/4*4, 1/4*8 + 3/4*4)) = floor(max(7, 5)) = 7
        $this->assertSame(7, RollDefense::rangedValue(8, 4));
    }

    public function testDistanceMalusDependsOnEquippedWeaponType(): void
    {
        $armed = static function (string $subtype): PlayerMock {
            $actor = new PlayerMock();
            $actor->emplacements = (object) ['main1' => (object) ['data' => (object) ['subtype' => $subtype]]];

            return $actor;
        };

        $this->assertSame(0, RollReach::Ranged->malus(2, $armed('tir')));
        $this->assertSame(2, RollReach::Ranged->malus(3, $armed('tir')));
        $this->assertSame(3, RollReach::Ranged->malus(4, $armed('tir')));
        $this->assertSame(3, RollReach::Ranged->malus(3, $armed('jet')));
        $this->assertSame(5, RollReach::Ranged->malus(4, $armed('jet')));
        $this->assertSame(10, RollReach::Ranged->threshold(4, new PlayerMock()));
    }

    /** The « Retrait » passive lowers the threshold of a spell, as it does for a technique. */
    public function testAThresholdPassiveLowersTheSpellThreshold(): void
    {
        $caster = $this->createStub(ActorInterface::class);
        $caster->method('traitBonus')->willReturnCallback(static fn (string $trait): int => $trait === 'seuil' ? 6 : 0);

        $this->assertSame(18, RollReach::Spell->threshold(4, new PlayerMock(), 4));
        $this->assertSame(12, RollReach::Spell->threshold(4, $caster, 4));
    }

    /* --- the real engine, driven through SimulatedPlayer (the fix) --- */

    private function meleeWith(ActionCondition ...$conditions): Action
    {
        $action = new Action('melee');
        $action->setName('melee');
        foreach ($conditions as $condition) {
            $action->addCondition($condition);
        }

        return $action;
    }

    private function condition(string $type, array $params): ActionCondition
    {
        $condition = new ActionCondition();
        $condition->setConditionType($type);
        $condition->setParameters($params);
        $condition->setBlocking(true);
        $condition->setExecutionOrder(0);

        return $condition;
    }

    public function testEquipmentOnAnySlotFeedsTheConditions(): void
    {
        // A helmet (tete slot) with spellMalus must fire AntiSpell, just like a
        // weapon would — proving non-main-hand equipment is really equipped.
        $action = $this->meleeWith($this->condition('SpellCompute', ['actorRollType' => 'cc', 'targetRollType' => 'cc']));
        $input = new SimulationInput(actorCaracs: ['cc' => 10], targetCaracs: ['cc' => 1], actorEquipment: ['tete' => 'casque']);

        $antiSpell = (new ActionConditionPrecondition())->setParentConditionType('SpellCompute')
            ->setPreconditionType('AntiSpell')->setOrderIndex(0)->setBlocking(true);
        $casque = ['casque' => (object) ['type' => 'equipement', 'emplacement' => 'tete', 'subtype' => 'casque', 'name' => 'Casque', 'spellMalus' => 1]];

        $results = $this->simulationServiceWith(conditionPreconditions: [$antiSpell], weapons: $casque)->simulate($action, $input);

        $this->assertTrue($results->isBlocked());
    }

    public function testTheEquipLimitExemptsRingMunitionAndTrophy(): void
    {
        $this->assertTrue(\Classes\Item::countsTowardEquipLimit('main1'));
        $this->assertTrue(\Classes\Item::countsTowardEquipLimit('tete'));
        $this->assertFalse(\Classes\Item::countsTowardEquipLimit('doigt'));
        $this->assertFalse(\Classes\Item::countsTowardEquipLimit('munition'));
        $this->assertFalse(\Classes\Item::countsTowardEquipLimit('trophee'));
    }

    public function testEquipLimitDropsNormalItemsBeyondTheCap(): void
    {
        // Slot order is gladius(main1), bouclier(main2), casque(tete), then
        // bottes(pieds). The boots are the 4th normal item and are dropped,
        // so their spellMalus must NOT fire AntiSpell.
        $action = new Action('buff');
        $action->setName('sort');
        $action->setDisplayName('Sort');
        $action->addCondition($this->condition('SpellCompute', ['actorRollType' => 'cc', 'targetRollType' => 'cc']));

        $input = new SimulationInput(
            actorCaracs: ['cc' => 30],
            targetCaracs: ['cc' => 1],
            actorWeapon: 'gladius',
            actorEquipment: ['main2' => 'bouclier', 'tete' => 'casque', 'pieds' => 'bottes'],
        );
        $antiSpell = (new ActionConditionPrecondition())->setParentConditionType('SpellCompute')
            ->setPreconditionType('AntiSpell')->setOrderIndex(0)->setBlocking(true);
        $weapons = [
            'gladius' => (object) ['type' => 'equipement', 'emplacement' => 'main1', 'subtype' => 'melee', 'name' => 'Gladius'],
            'bouclier' => (object) ['type' => 'equipement', 'emplacement' => 'main2', 'subtype' => 'bouclier', 'name' => 'Bouclier'],
            'casque' => (object) ['type' => 'equipement', 'emplacement' => 'tete', 'subtype' => 'casque', 'name' => 'Casque'],
            'bottes' => (object) ['type' => 'equipement', 'emplacement' => 'pieds', 'subtype' => 'bottes', 'name' => 'Bottes', 'spellMalus' => 1],
        ];

        $results = $this->simulationServiceWith(conditionPreconditions: [$antiSpell], weapons: $weapons)->simulate($action, $input);

        $this->assertStringNotContainsString('magie', $this->failureText($results));
    }

    public function testTheEnfersToggleBlocksTheAction(): void
    {
        $action = $this->meleeWith($this->condition('MeleeCompute', ['actorRollType' => 'cc', 'targetRollType' => 'cc']));
        $input = new SimulationInput(actorCaracs: ['cc' => 10], targetCaracs: ['cc' => 1], actorWeapon: 'melee', plan: 'enfers');

        $globalPlan = (new ActionTypePrecondition())->setTypeKey('')->setConditionType('Plan')
            ->setParameters(['plan' => 'enfers'])->setBlocking(true)->setOrderIndex(0);

        $results = $this->simulationServiceWith(globalPreconditions: [$globalPlan])->simulate($action, $input);

        $this->assertTrue($results->isBlocked());
    }

    public function testARealWeaponWithSpellMalusFiresTheAntiSpellPrecondition(): void
    {
        $action = $this->meleeWith($this->condition('SpellCompute', ['actorRollType' => 'cc', 'targetRollType' => 'cc']));
        // gladius is a real datas weapon with spellMalus => AntiSpell blocks.
        $input = new SimulationInput(actorCaracs: ['cc' => 10], targetCaracs: ['cc' => 1], actorWeapon: 'gladius');

        $antiSpell = (new ActionConditionPrecondition())->setParentConditionType('SpellCompute')
            ->setPreconditionType('AntiSpell')->setOrderIndex(0)->setBlocking(true);
        $gladius = ['gladius' => (object) ['type' => 'equipement', 'emplacement' => 'main1', 'subtype' => 'melee', 'name' => 'Gladius', 'spellMalus' => 1]];

        $results = $this->simulationServiceWith(conditionPreconditions: [$antiSpell], weapons: $gladius)->simulate($action, $input);

        $this->assertTrue($results->isBlocked());
        $this->assertStringContainsString('magie', $this->failureText($results));
    }

    public function testTheBerserkToggleShortCircuitsACompute(): void
    {
        $action = $this->meleeWith($this->condition('MeleeCompute', ['actorRollType' => 'cc', 'targetRollType' => 'cc']));
        $input = new SimulationInput(actorCaracs: ['cc' => 10], targetCaracs: ['cc' => 1], actorWeapon: 'melee', actorBerserk: true);

        $noBerserk = (new ActionConditionPrecondition())->setParentConditionType('MeleeCompute')
            ->setPreconditionType('NoBerserk')->setOrderIndex(0)->setBlocking(true);

        $results = $this->simulationServiceWith(conditionPreconditions: [$noBerserk])->simulate($action, $input);

        $this->assertTrue($results->isBlocked());
    }

    public function testMeleeIsBlockedAtDistanceFourByRequiresDistance(): void
    {
        $action = $this->meleeWith($this->condition('RequiresDistance', ['max' => 1]));
        $input = new SimulationInput(
            actorCaracs: ['cc' => 10],
            targetCaracs: ['cc' => 10],
            distance: 4,
            actorWeapon: 'melee',
            targetWeapon: 'melee',
        );

        $results = ($this->simulationService())->simulate($action, $input);

        $this->assertTrue($results->isBlocked());
        $this->assertStringContainsString('loin', $this->failureText($results));
    }

    public function testMeleeIsBlockedWithoutAMeleeWeapon(): void
    {
        $action = $this->meleeWith($this->condition('RequiresWeaponType', ['type' => ['melee']]));
        $input = new SimulationInput(
            actorCaracs: ['cc' => 10],
            targetCaracs: ['cc' => 10],
            distance: 1,
            actorWeapon: 'tir',
            targetWeapon: 'melee',
        );

        $results = ($this->simulationService())->simulate($action, $input);

        $this->assertTrue($results->isBlocked());
        $this->assertStringContainsString('arme', $this->failureText($results));
    }

    public function testFullHitAppliesLifeLossDamageWithoutTouchingTheDatabase(): void
    {
        // BuffAction (not an AttackAction) carries the LifeLoss instruction without
        // the adrenaline/object-effect auto-instructions, isolating the damage path.
        $action = new Action('buff');
        $action->setName('drain');
        $action->setDisplayName('Drain');
        $action->addAutomaticOutcomeInstruction(
            $this->lifeLoss(['actorDamagesTrait' => 'cc', 'targetDamagesTrait' => 'agi', 'autoCrit' => true])
        );
        $input = new SimulationInput(
            actorCaracs: ['cc' => 20],
            targetCaracs: ['agi' => 2],
        );

        $results = ($this->simulationService())->simulate($action, $input);

        $this->assertFalse($results->isBlocked());
        $damage = 0;
        foreach ($results->getOutcomesResultsArray() as $outcome) {
            $damage += (int) $outcome->getTotalDamages();
        }
        // cc 20 - agi 2 = 18, + forced crit 3 = 21; autoCrit pins the otherwise
        // 5%-random crit roll so the exact assertion can't flake.
        $this->assertSame(21, $damage);
    }

    public function testTypeLevelInstructionsAreRunByTheExecutor(): void
    {
        // A LifeLoss configured on the action's TYPE applies even though the
        // action carries no automatic/DB instructions of its own — proving the
        // gate runs the resolved type-level instructions.
        $typeOutcome = (new ActionOutcome())
            ->setTypeKey('buff')
            ->setTrigger(OutcomeTrigger::Always)
            ->addInstruction($this->lifeLoss(['actorDamagesTrait' => 'cc', 'targetDamagesTrait' => 'agi', 'autoCrit' => true]));

        $action = new Action('buff');
        $action->setName('drain');
        $action->setDisplayName('Drain');
        $input = new SimulationInput(actorCaracs: ['cc' => 20], targetCaracs: ['agi' => 2]);

        $results = ($this->simulationService([$typeOutcome]))->simulate($action, $input);

        $damage = 0;
        foreach ($results->getOutcomesResultsArray() as $outcome) {
            $damage += (int) $outcome->getTotalDamages();
        }
        // cc 20 - agi 2 = 18, + forced crit 3 = 21; autoCrit pins the otherwise
        // 5%-random crit roll so the exact assertion can't flake.
        $this->assertSame(21, $damage);
    }

    public function testATypeOutcomeOnFailureDoesNotRunOnASuccess(): void
    {
        $onFailure = (new ActionOutcome())
            ->setTypeKey('buff')
            ->setTrigger(OutcomeTrigger::Failure)
            ->addInstruction($this->lifeLoss(['actorDamagesTrait' => 'cc', 'targetDamagesTrait' => 'agi']));
        $action = new Action('buff');
        $action->setName('drain');
        $action->setDisplayName('Drain');

        $results = $this->simulationService([$onFailure])->simulate($action, new SimulationInput(actorCaracs: ['cc' => 20], targetCaracs: ['agi' => 2]));

        $this->assertTrue($results->isSuccess());
        $this->assertSame([], $results->getOutcomesResultsArray());
    }

    public function testTypeLevelAndDynamicAutomaticInstructionsBothRun(): void
    {
        // A type-level LifeLoss (inherited) AND a dynamically-added automatic
        // LifeLoss (the shape a compute condition's miss-malus uses) must BOTH
        // apply — the executor runs both sources, it doesn't pick one. This guards
        // against the earlier gate that skipped the dynamic ones for attacks.
        $typeOutcome = (new ActionOutcome())
            ->setTypeKey('buff')
            ->setTrigger(OutcomeTrigger::Always)
            ->addInstruction($this->lifeLoss(['actorDamagesTrait' => 'cc', 'targetDamagesTrait' => 'agi']));

        $action = new Action('buff');
        $action->setName('drain');
        $action->setDisplayName('Drain');
        $action->addAutomaticOutcomeInstruction(
            $this->lifeLoss(['actorDamagesTrait' => 'cc', 'targetDamagesTrait' => 'agi'])
        );
        $input = new SimulationInput(actorCaracs: ['cc' => 20], targetCaracs: ['agi' => 2]);

        $results = ($this->simulationService([$typeOutcome]))->simulate($action, $input);

        $damaging = 0;
        foreach ($results->getOutcomesResultsArray() as $o) {
            if ((int) $o->getTotalDamages() > 0) {
                $damaging++;
            }
        }
        $this->assertGreaterThanOrEqual(2, $damaging);
    }

    public function testAutomaticInstructionsGetterIsSafeOnAHydratedEntity(): void
    {
        // Doctrine builds entities without calling the constructor, leaving the
        // transient automaticOutcomeInstructions collection uninitialized — the
        // shape simulate() reads from a DB-loaded action in the admin panel.
        $action = (new \ReflectionClass(Action::class))->newInstanceWithoutConstructor();

        $this->assertCount(0, $action->getAutomaticOutcomeInstructions());
    }

    public function testDistributionRestoresTheActionsAutomaticInstructions(): void
    {
        // cc 1 vs agi 30 → the Compute roll misses on virtually every run, and a
        // miss adds a MalusOutcomeInstruction to the shared action; the count must
        // still return to its baseline after the whole distribution.
        $action = $this->meleeWith(
            $this->condition('MeleeCompute', ['actorRollType' => 'cc', 'targetRollType' => 'agi'])
        );
        $baseline = $action->getAutomaticOutcomeInstructions()->count();
        $input = new SimulationInput(
            actorCaracs: ['cc' => 1, 'agi' => 1],
            targetCaracs: ['cc' => 30, 'agi' => 30],
            actorWeapon: 'melee',
            targetWeapon: 'melee',
        );

        ($this->simulationService())->distribution($action, $input, 100);

        $this->assertSame($baseline, $action->getAutomaticOutcomeInstructions()->count());
    }

    /**
     * @param array<string, mixed> $params
     */
    private function lifeLoss(array $params): LifeLossOutcomeInstruction
    {
        $instruction = new LifeLossOutcomeInstruction();
        $instruction->setParameters($params);

        return $instruction;
    }

    private function failureText(ActionResults $results): string
    {
        $text = '';
        foreach ($results->getConditionsResultsArray() as $conditionResult) {
            if (!$conditionResult->isSuccess()) {
                $text .= implode(' ', $conditionResult->getConditionFailureMessages());
            }
        }

        return $text;
    }

    /** The simulator has no board: what reads it is taken as met, and looks nothing up. */
    public function testConditionsOfTheBoardAreMetInASimulation(): void
    {
        $registry = new ConditionRegistry();
        $types = array_filter(
            $registry->getTypes(),
            static fn (string $type): bool => $registry->getCondition($type) instanceof NeedsTheBoardInterface
        );
        $this->assertCount(7, $types);

        $action = $this->meleeWith(...array_map(fn (string $type): ActionCondition => $this->condition($type, []), array_values($types)));

        $results = $this->simulationService()->simulate($action, new SimulationInput());

        $this->assertTrue($results->isSuccess());
        $this->assertFalse($results->isBlocked());
    }
}
