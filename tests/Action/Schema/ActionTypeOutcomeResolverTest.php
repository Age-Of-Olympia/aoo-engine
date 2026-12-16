<?php

namespace Tests\Action\Schema;

use App\Action\Condition\ConditionObject;
use App\Action\MeleeAction;
use App\Action\OutcomeInstruction\ApplyStatusOutcomeInstruction;
use App\Action\SpellAction;
use App\Entity\Action;
use App\Entity\ActionOutcome;
use App\Enum\OutcomeTarget;
use App\Enum\OutcomeTrigger;
use App\Service\Action\ActionTypeOutcomeResolver;
use Classes\Player;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('action-schema')]
class ActionTypeOutcomeResolverTest extends TestCase
{
    /**
     * @param array<int, ActionOutcome> $stored every type outcome in the base
     */
    private function resolver(array $stored): ActionTypeOutcomeResolver
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(static fn (array $criteria): array => array_values(
            array_filter($stored, static fn (ActionOutcome $o): bool => in_array($o->getTypeKey(), $criteria['typeKey'], true))
        ));
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        return new ActionTypeOutcomeResolver($em);
    }

    private function adrenaline(string $typeKey, OutcomeTarget $applyTo): ActionOutcome
    {
        $instruction = new ApplyStatusOutcomeInstruction();
        $instruction->setParameters(['effect' => 'adrenaline', 'apply' => true, 'duration' => 2]);

        return (new ActionOutcome())
            ->setTypeKey($typeKey)
            ->setApplyTo($applyTo)
            ->setTrigger(OutcomeTrigger::Always)
            ->addInstruction($instruction);
    }

    /**
     * @return array<string, array{Action}>
     */
    public static function attacks(): array
    {
        return ['melee' => [new MeleeAction()], 'spell' => [new SpellAction()]];
    }

    #[DataProvider('attacks')]
    public function testAnAttacksAdrenalineReachesTheActorThenTheTarget(Action $attack): void
    {
        $resolver = $this->resolver([
            $this->adrenaline('attack', OutcomeTarget::Self),
            $this->adrenaline('attack', OutcomeTarget::Target),
        ]);

        $received = [];
        $actor = $this->playerRecording('Actor', $received);
        $target = $this->playerRecording('Target', $received);
        foreach ($resolver->resolve($attack) as $outcome) {
            foreach ($outcome->getInstructions() as $instruction) {
                $instruction->execute($actor, $target, new ConditionObject());
            }
        }

        $this->assertSame(['Actor: adrenaline', 'Target: adrenaline'], $received);
    }

    /**
     * @param array<int, string> $received
     */
    private function playerRecording(string $name, array &$received): Player
    {
        $player = $this->createMock(Player::class);
        $player->data = (object) ['name' => $name];
        $player->method('add_effect')->willReturnCallback(
            static function (string $effect) use ($name, &$received): array {
                $received[] = $name . ': ' . $effect;

                return [];
            }
        );

        return $player;
    }

    public function testTheActionGetsACopyAndTheStoredOutcomeIsLeftAlone(): void
    {
        $stored = $this->adrenaline('attack', OutcomeTarget::Self);
        $action = new MeleeAction();

        [$resolved] = $this->resolver([$stored])->resolve($action);
        $instruction = $resolved->getInstructions()->first();

        $this->assertSame($action, $instruction->getOutcome()->getAction());
        $this->assertSame(OutcomeTarget::Self, $resolved->getApplyTo());
        $this->assertSame(OutcomeTrigger::Always, $resolved->getTrigger());
        $this->assertNull($stored->getAction());
        $this->assertSame($stored, $stored->getInstructions()->first()->getOutcome());
        // Not among the action's own outcomes: what it can aim at is unchanged.
        $this->assertCount(0, $action->getOutcomes());
    }

    public function testTheBroadestTypeRunsFirst(): void
    {
        // Self marks the melee one, Target the attack one.
        $resolved = $this->resolver([
            $this->adrenaline('melee', OutcomeTarget::Self),
            $this->adrenaline('attack', OutcomeTarget::Target),
        ])->resolve(new MeleeAction());

        $this->assertSame(
            [OutcomeTarget::Target, OutcomeTarget::Self],
            array_map(static fn (ActionOutcome $o): OutcomeTarget => $o->getApplyTo(), $resolved)
        );
    }

    public function testAnotherTypesOutcomesAreNotInherited(): void
    {
        $this->assertSame([], $this->resolver([$this->adrenaline('buff', OutcomeTarget::Self)])->resolve(new MeleeAction()));
    }
}
