<?php

namespace Tests\Various;

use App\Action\Combat\LethalHitProtection;
use App\Action\Condition\ConditionObject;
use App\Action\OutcomeInstruction\EffectDamageOutcomeInstruction;
use App\Action\OutcomeInstruction\LifeLossOutcomeInstruction;
use App\Action\OutcomeInstruction\ManaLossOutcomeInstruction;
use App\Entity\Effect;
use App\Service\EffectService;
use App\Simulation\SimulatedPlayer;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyBootstrapTrait;

class SalutTest extends TestCase
{
    use LegacyBootstrapTrait;

    protected function setUp(): void
    {
        $this->bootstrapLegacyOrSkip('actions');
    }

    /** @param array<string,int> $effects */
    private function player(int $id, array $effects = []): SimulatedPlayer
    {
        $coords = (object) ['x' => $id, 'y' => 0, 'z' => 0, 'plan' => 'gaia'];
        return new class($id, ['f' => 13, 'e' => 1], ['pv' => 10], $coords, effects: $effects) extends SimulatedPlayer {
            public function putBonus(mixed $bonus): bool
            {
                $this->turn->pv += $bonus['pv'] ?? 0;
                return true;
            }
        };
    }

    public function testTwoLethalHitsConsumeTwoChargesThenTheThirdKills(): void
    {
        $actor = $this->player(1);
        $target = $this->player(2, ['salut' => 2]);
        $hit = new LifeLossOutcomeInstruction();
        $hit->setParameters(['actorDamagesTrait' => 'f', 'targetDamagesTrait' => 'e', 'autoCrit' => true]);
        foreach ([[9, 1, 1], [0, 1, 0], [15, -14, 0]] as [$loss, $pv, $charges]) {
            $context = new ConditionObject();
            $result = $hit->execute($actor, $target, $context);
            self::assertSame($loss, $result->getTotalDamages());
            self::assertSame($loss, $context->getLifeloss());
            self::assertSame($pv, $target->getRemaining('pv'));
            self::assertSame($charges, $target->getEffectValue('salut'));
            if ($charges === 0) {
                self::assertEmpty($target->getEffects());
            }
        }
    }

    public function testAbsorptionPrecedesSurvivalAndExactLethalDamageTriggersIt(): void
    {
        $target = $this->player(2, ['salut' => 1, 'egide' => 1, 'brulure' => 20]);
        $spell = new EffectDamageOutcomeInstruction();
        $spell->setParameters(['effect' => 'brulure', 'divisor' => 2]);
        $spell->execute($this->player(1), $target, new ConditionObject());
        self::assertSame(1, $target->getRemaining('pv'));
        self::assertSame(1, $target->getEffectValue('salut'));
        self::assertSame(10, $target->getEffectValue('brulure'));
        [$damage, $message] = LethalHitProtection::resolve($target, 1);
        self::assertSame(0, $damage);
        self::assertStringContainsString('Salut', (string) $message);
        self::assertSame(0, $target->getEffectValue('salut'));
    }

    public function testCustomEffectsConsumeOnlyOneChargeBetweenThem(): void
    {
        $target = $this->player(2, ['a' => 0, 'b' => 2, 'c' => 1]);
        $effect = new Effect('protection');
        $effect->setLabel('Protection');
        $effect->setSurvivesLethalHits(true);
        self::assertTrue($effect->usesIntensity());
        $target->effectService = $this->createMock(EffectService::class);
        $target->effectService->method('getEffectByName')->willReturn($effect);
        [$damage] = LethalHitProtection::resolve($target, 10);
        self::assertSame(9, $damage);
        self::assertSame(1, $target->getEffectValue('b'));
        self::assertSame(1, $target->getEffectValue('c'));
        $effect->setSurvivesLethalHits(false);
        self::assertSame([10, null], LethalHitProtection::resolve($target, 10));
    }

    public function testDeflagrationConsumesBurnEvenWhenSalutSavesTheTarget(): void
    {
        $target = $this->player(2, ['salut' => 1, 'brulure' => 30]);
        $spell = new EffectDamageOutcomeInstruction();
        $spell->setParameters(['effect' => 'brulure', 'divisor' => 2]);
        $result = $spell->execute($this->player(1), $target, new ConditionObject());
        self::assertSame(9, $result->getTotalDamages());
        self::assertSame(1, $target->getRemaining('pv'));
        self::assertSame(15, $target->getEffectValue('brulure'));
        self::assertSame(0, $target->getEffectValue('salut'));
    }

    public function testManaSpillCanTriggerProtection(): void
    {
        $target = $this->player(2, ['salut' => 1]);
        $spell = new ManaLossOutcomeInstruction();
        $spell->setParameters(['lossType' => 'fixed', 'value' => 20]);
        $spell->execute($this->player(1), $target, new ConditionObject());
        self::assertSame(1, $target->getRemaining('pv'));
        self::assertEmpty($target->getEffects());
    }
}
