<?php

namespace Tests\Action\ImportExport;

use App\Action\MeleeAction;
use App\Action\OutcomeInstruction\LifeLossOutcomeInstruction;
use App\Entity\Action;
use App\Entity\ActionCondition;
use App\Entity\ActionOutcome;
use App\Entity\CharacterRace;
use App\Entity\Race;
use App\Enum\OutcomeTarget;
use App\Enum\OutcomeTrigger;
use App\Service\ImportExport\ActionExporter;
use App\Service\ImportExport\ActionImporter;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[Group('import-export')]
class ActionImporterCommitTest extends TestCase
{
    /** @var array<int, object> */
    private array $persisted = [];

    /**
     * @return array<string, array{array<string, mixed>, OutcomeTrigger|null}> [what the bundle says, trigger or null if refused]
     */
    public static function bundledTriggers(): array
    {
        return [
            'always, whatever the boolean says' => [['runsOn' => 'always', 'onSuccess' => true], OutcomeTrigger::Always],
            'older bundle, success' => [['onSuccess' => true], OutcomeTrigger::Success],
            'older bundle, failure' => [['onSuccess' => false], OutcomeTrigger::Failure],
            'unknown value' => [['runsOn' => 'sometimes'], null],
        ];
    }

    /**
     * @param array<string, mixed> $bundled
     */
    #[DataProvider('bundledTriggers')]
    public function testReadsWhenAnOutcomeRuns(array $bundled, ?OutcomeTrigger $expected): void
    {
        $outcome = $bundled + ['name' => null, 'applyTo' => 'target', 'instructions' => []];

        $report = (new ActionImporter($this->entityManager(existing: null, knownRaces: ['Nain'])))
            ->import([$this->fullPayload(['outcomes' => [$outcome]])]);

        if ($expected === null) {
            $this->assertCount(1, $report->rejected());
            return;
        }
        $this->assertSame($expected, $this->persistedAction()->getOutcomes()->first()->getTrigger());
    }

    public function testCreatesANewActionWithItsChildrenAndCommits(): void
    {
        $em = $this->entityManager(existing: null, knownRaces: ['Nain']);
        $em->expects($this->once())->method('beginTransaction');
        $em->expects($this->once())->method('flush');
        $em->expects($this->once())->method('commit');
        $em->expects($this->never())->method('rollback');

        $report = (new ActionImporter($em))->import([$this->fullPayload()]);

        $this->assertSame(['attaquer'], $report->created());
        $this->assertSame([], $report->rejected());

        $action = $this->persistedAction();
        $this->assertInstanceOf(MeleeAction::class, $action);
        $this->assertSame('attaquer', $action->getName());
        $this->assertSame('sword', $action->getIcon());
        $this->assertSame('Frappe', $action->getText());
        $this->assertSame(2, $action->getLevel());

        $this->assertCount(1, $action->getConditions());
        $condition = $action->getConditions()->first();
        $this->assertSame('Plan', $condition->getConditionType());
        $this->assertSame(['min' => 2], $condition->getParameters());

        $this->assertCount(1, $action->getOutcomes());
        $outcome = $action->getOutcomes()->first();
        $this->assertCount(1, $outcome->getInstructions());
        $instruction = $outcome->getInstructions()->first();
        $this->assertInstanceOf(LifeLossOutcomeInstruction::class, $instruction);
        $this->assertSame(['amount' => 5], $instruction->getParameters());

        $this->assertCount(1, $action->getRaces());
    }

    public function testUpdatesAnExistingActionAndReplacesItsChildrenWholesale(): void
    {
        $existing = $this->meleeNamed('attaquer');
        $stale = new ActionCondition();
        $stale->setConditionType('NoBerserk');
        $stale->setExecutionOrder(0);
        $existing->addCondition($stale);

        $em = $this->entityManager(existing: $existing, knownRaces: ['Nain']);
        $em->expects($this->once())->method('commit');
        $em->expects($this->never())->method('rollback');

        $report = (new ActionImporter($em))->import([$this->fullPayload()]);

        $this->assertSame(['attaquer'], $report->updated());
        $this->assertCount(1, $existing->getConditions());
        $this->assertSame('Plan', $existing->getConditions()->first()->getConditionType());
    }

    public function testRejectionRollsBackWithoutFlushingOrCommitting(): void
    {
        $em = $this->entityManager(existing: null, knownRaces: []);
        $em->expects($this->once())->method('beginTransaction');
        $em->expects($this->once())->method('rollback');
        $em->expects($this->never())->method('flush');
        $em->expects($this->never())->method('commit');

        $report = (new ActionImporter($em))->import([$this->fullPayload(['type' => 'bogus'])]);

        $this->assertTrue($report->hasRejections());
        $this->assertSame([], $this->persisted);
    }

    public function testStiTypeChangeOnAnExistingActionRollsBack(): void
    {
        $em = $this->entityManager(existing: $this->meleeNamed('attaquer'), knownRaces: []);
        $em->expects($this->once())->method('rollback');
        $em->expects($this->never())->method('commit');

        $report = (new ActionImporter($em))->import([$this->fullPayload(['type' => 'spell'])]);

        $this->assertStringContainsString('Changement de type', $report->rejected()[0]['reason']);
    }

    public function testAbstractActionTypeIsRejectedNotInstantiated(): void
    {
        $em = $this->entityManager(existing: null, knownRaces: []);
        $em->expects($this->once())->method('rollback');
        $em->expects($this->never())->method('commit');

        $report = (new ActionImporter($em))->import([$this->fullPayload(['type' => 'attack'])]);

        $this->assertStringContainsString('non instanciable', $report->rejected()[0]['reason']);
        $this->assertSame([], $this->persisted);
    }

    public function testDuplicateNameWithinTheBatchIsRejectedAndRollsBack(): void
    {
        $em = $this->entityManager(existing: null, knownRaces: ['Nain']);
        $em->expects($this->once())->method('rollback');
        $em->expects($this->never())->method('commit');

        $report = (new ActionImporter($em))->import([$this->fullPayload(), $this->fullPayload()]);

        $this->assertTrue($report->hasRejections());
        $this->assertStringContainsString('Doublon', $report->rejected()[0]['reason']);
    }

    public function testImportsTheLegacyApplyToSelfBooleanFromOldBundles(): void
    {
        // Bundles exported before the tri-state carry applyToSelf true/false.
        $payload = $this->fullPayload();
        unset($payload['outcomes'][0]['applyTo']);
        $payload['outcomes'][0]['applyToSelf'] = true;

        $em = $this->entityManager(existing: null, knownRaces: ['Nain']);
        $report = (new ActionImporter($em))->import([$payload]);

        $this->assertSame([], $report->rejected());
        $this->assertSame(OutcomeTarget::Self, $this->persistedAction()->getOutcomes()->first()->getApplyTo());
    }

    public function testImportsTheLegacyBothValueAsTheTarget(): void
    {
        $payload = $this->fullPayload();
        $payload['outcomes'][0]['applyTo'] = 'both';

        $em = $this->entityManager(existing: null, knownRaces: ['Nain']);
        $report = (new ActionImporter($em))->import([$payload]);

        $this->assertSame([], $report->rejected());
        $this->assertSame(OutcomeTarget::Target, $this->persistedAction()->getOutcomes()->first()->getApplyTo());
    }

    public function testAnUnknownApplyToValueIsRejectedAndRollsBack(): void
    {
        $payload = $this->fullPayload();
        $payload['outcomes'][0]['applyTo'] = 'everyone';

        $em = $this->entityManager(existing: null, knownRaces: ['Nain']);
        $em->expects($this->once())->method('rollback');
        $em->expects($this->never())->method('commit');

        $report = (new ActionImporter($em))->import([$payload]);

        $this->assertStringContainsString('applyTo', $report->rejected()[0]['reason']);
        $this->assertSame([], $this->persisted);
    }

    public function testRoundTripExportThenImportRebuildsTheActionFieldByField(): void
    {
        $source = $this->sampleAction();
        $exported = (new ActionExporter())->toArray($source);

        $em = $this->entityManager(existing: null, knownRaces: ['Nain', 'Elfe']);
        (new ActionImporter($em))->import([$exported]);

        $rebuilt = $this->persistedAction();
        $this->assertSame((new ActionExporter())->toArray($rebuilt), $exported);
    }

    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function fullPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'attaquer',
            'type' => 'melee',
            'icon' => 'sword',
            'displayName' => 'Attaquer',
            'text' => 'Frappe',
            'level' => 2,
            'race' => null,
            'category' => null,
            'cost' => null,
            'prerequisites' => null,
            'races' => ['Nain'],
            'conditions' => [
                ['type' => 'Plan', 'executionOrder' => 0, 'blocking' => false, 'parameters' => ['min' => 2]],
            ],
            'outcomes' => [
                [
                    'name' => null,
                    'onSuccess' => true,
                    'applyTo' => 'target',
                    'instructions' => [
                        ['type' => 'lifeloss', 'orderIndex' => 0, 'parameters' => ['amount' => 5]],
                    ],
                ],
            ],
        ], $overrides);
    }

    private function sampleAction(): MeleeAction
    {
        $action = $this->meleeNamed('attaquer');
        $action->setRace('hs');
        $action->setCategory('warrior');

        $condition = new ActionCondition();
        $condition->setConditionType('Plan');
        $condition->setExecutionOrder(0);
        $condition->setBlocking(true);
        $condition->setParameters(['min' => 2, 'type' => ['tir', 'jet']]);
        $action->addCondition($condition);

        $instruction = new LifeLossOutcomeInstruction();
        $instruction->setParameters(['actorDamagesTrait' => 'f', 'amount' => 3]);
        $instruction->setOrderIndex(0);
        $outcome = new ActionOutcome();
        $outcome->setName('hit');
        $outcome->setTrigger(OutcomeTrigger::Success);
        $outcome->setApplyTo(OutcomeTarget::Target);
        $outcome->addInstruction($instruction);
        $action->addOutcome($outcome);

        $action->addRace($this->namedRace('Elfe'));
        $action->addRace($this->namedRace('Nain'));

        return $action;
    }

    private function meleeNamed(string $name): MeleeAction
    {
        $action = new MeleeAction();
        $action->setName($name);
        $action->setIcon('sword');
        $action->setDisplayName('Attaquer');
        $action->setText('Frappe');
        $action->setLevel(2);

        return $action;
    }

    private function namedRace(string $name): Race
    {
        $race = new CharacterRace();
        $race->setName($name);

        return $race;
    }

    private function persistedAction(): Action
    {
        foreach ($this->persisted as $entity) {
            if ($entity instanceof Action) {
                return $entity;
            }
        }

        $this->fail('No Action was persisted.');
    }

    /**
     * @param array<int, string> $knownRaces
     */
    private function entityManager(?Action $existing, array $knownRaces): EntityManagerInterface&MockObject
    {
        $this->persisted = [];

        $actionRepo = $this->createMock(EntityRepository::class);
        $actionRepo->method('findOneBy')->willReturn($existing);

        $raceRepo = $this->createMock(EntityRepository::class);
        $raceRepo->method('findOneBy')->willReturnCallback(
            fn (array $criteria): ?Race => in_array($criteria['name'] ?? null, $knownRaces, true)
                ? $this->namedRace((string) $criteria['name'])
                : null
        );

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class): EntityRepository => $class === Race::class ? $raceRepo : $actionRepo
        );
        $em->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });

        return $em;
    }
}
