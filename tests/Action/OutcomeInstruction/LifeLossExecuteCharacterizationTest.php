<?php

namespace Tests\Action\OutcomeInstruction;

use App\Entity\Action;
use App\Action\Condition\ConditionObject;
use App\Action\OutcomeInstruction\LifeLossOutcomeInstruction;
use App\Entity\ActionPassive;
use App\Enum\PassiveRule;
use App\Entity\PlayerEffect;
use App\Service\EffectService;
use Classes\Player;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Action\Mock\PassiveServiceStub;


/**
 * Black-box characterization of LifeLoss::execute() — pins the damage pipeline
 * (DamageCalculator + passive bonuses + crit + tooltip + drain) before the
 * god-method is split. autoCrit forces the crit branch so the result is
 * deterministic despite the method's internal rand()/random_int().
 */
#[Group('action-outcome')]
class LifeLossExecuteCharacterizationTest extends TestCase
{
    /**
     * @param array<string,int> $caracs
     * @param array<int,int>     $bonusCapture filled with every putBonus() argument
     * @param list<PlayerEffect> $effects
     */

    private function player(
        string $name,
        array $caracs,
        array &$bonusCapture,
        array $effects = [],
        ?int $id = null
    ): Player&MockObject {
        $id ??= ($name === 'Actor' ? 1 : 2);
        $player = $this->createMock(Player::class);
        $player->data = (object) ['name' => $name];
        $player->caracs = (object) $caracs;
        $player->id = $id;
        $player->playerPassiveService = new PassiveServiceStub();
        $player->method('getId')->willReturn($id);
        $player->method('getEffectValue')->willReturn(0);
        $player->method('getEffects')->willReturn($effects);
        // Simulé : la garde d'usure (WearService, DB) doit rester inerte ici.
        $player->method('isSimulated')->willReturn(true);
        $player->method('getRemaining')->willReturn(99);
        $player->method('putBonus')->willReturnCallback(function ($bonus) use (&$bonusCapture) {
            $bonusCapture[] = $bonus;
            return true;
        });

        return $player;
    }

    private function attPassive(string $trait): ActionPassive
    {
        $p = new ActionPassive();
        $p->setId(7);
        $p->setName('griffes');
        $p->setTraits([$trait]);
        $p->setType('att');
        $p->setCarac('fixed');
        $p->setValue(0.0);

        return $p;
    }

    private function defPassive(string $trait): ActionPassive
    {
        $p = new ActionPassive();
        $p->setId(8);
        $p->setName('cuir');
        $p->setTraits([$trait]);
        $p->setType('def');
        $p->setCarac('fixed');
        $p->setValue(0.0);

        return $p;
    }

    /**
     * @param array<string,mixed> $extraParams
     */
    private function instruction(array $extraParams = []): LifeLossOutcomeInstruction
    {
        $instruction = new LifeLossOutcomeInstruction();
        $instruction->setParameters(array_merge(
            ['actorDamagesTrait' => 'f', 'targetDamagesTrait' => 'e', 'autoCrit' => true],
            $extraParams,
        ));

        return $instruction;
    }

    public function testBaseDamageIsAttackMinusDefencePlusCrit(): void
    {
        $actorBonus = [];
        $targetBonus = [];
        $actor = $this->player('Actor', ['f' => 10], $actorBonus);
        $target = $this->player('Target', ['e' => 4], $targetBonus);

        $result = $this->instruction()->execute($actor, $target, new ConditionObject());

        // (10 - 4) + 3 crit = 9, applied as negative PV to the target.
        $this->assertContains(['pv' => -9], $targetBonus);
        $this->assertSame(9, $result->getTotalDamages());
        $message = $result->getOutcomeSuccessMessages()[1];
        $this->assertSame('Vous infligez 9 dégâts à Target.', (string) $message);
        $this->assertStringContainsString('F vs E : 10', $message->values['degats']->tooltip);
    }

    public function testAegisAbsorbsAfterCriticalAndEncaisseWithoutHealing(): void
    {
        $service = new EffectService();
        self::assertTrue($service->getEffectByName('egide')?->usesIntensity());
        self::assertSame('dégâts finaux −3', $service->describe('egide', 3));
        $encaisse = new PlayerEffect();
        $encaisse->setName('encaisse');
        $encaisse->setValue(1);
        $aegis = new PlayerEffect();
        $aegis->setName('egide');

        // 10 - 4 + 3 critical = 9. Encaisse removes 2, then Égide can absorb up to 7.
        foreach ([0=>7, 3=>4, 7=>0, 20=>0] as $intensity=>$remaining) {
            $aegis->setValue($intensity);
            $actorBonus = $targetBonus = [];
            $actor = $this->player('Actor', ['f'=>10], $actorBonus);
            $target = $this->player('Target', ['e'=>4], $targetBonus, [$encaisse, $aegis]);
            if ($remaining === 0) {
                $actor->expects(self::never())->method('put_assist');
            }
            $context = new ConditionObject();
            $result = $this->instruction(['drain'=>true, 'siphon'=>true])->execute($actor, $target, $context);
            self::assertSame($remaining, $result->getTotalDamages());
            self::assertSame($remaining, $context->getLifeloss());
            self::assertSame($remaining ? [['pv'=>-$remaining]] : [], $targetBonus);
            self::assertSame([['pv'=>intdiv($remaining, 3)], ['pm'=>intdiv($remaining, 3)]], $actorBonus);
            $tooltip = $result->getOutcomeSuccessMessages()[1]->values['degats']->tooltip;
            self::assertSame('F vs E : 10 - 4' . ($intensity ? ' + 3 (Critique)' : '') . ' = 9 - 2 (Encaisse)'
                . ($intensity ? ' - '.min(7, $intensity).' (Égide)' : ''), $tooltip);
        }
    }

    public function testAegisCanCancelTheMinimumHitEvenOnACritical(): void
    {
        $actorBonus = $targetBonus = [];
        $aegis = new PlayerEffect();
        $aegis->setName('egide');
        $aegis->setValue(4);
        $actor = $this->player('Actor', ['f'=>1], $actorBonus);
        $target = $this->player('Target', ['e'=>20], $targetBonus, [$aegis]);
        $result = $this->instruction()->execute($actor, $target, new ConditionObject());
        self::assertSame(0, $result->getTotalDamages());
        self::assertSame([], $targetBonus);
        self::assertStringContainsString(' → 1 (minimum) + 3 (Critique) - 4 (Égide)', $result->getOutcomeSuccessMessages()[1]->values['degats']->tooltip);
    }

    public function testDistanceDamageExemptionUsesTheDamageComponent(): void
    {
        $definition = (new EffectService())->getEffectByName('position_allongee');
        self::assertNotNull($definition);
        $initialExemptions = $definition->getRemoveMalusDistance();
        $carried = new PlayerEffect();
        $carried->setName($definition->getName());
        $carried->setValue(1);

        $actorBonus = [];
        $targetBonus = [];
        $actor = $this->player('Actor', ['f' => 10], $actorBonus, [$carried]);
        // An unused ID makes distance use the mock coordinates instead of stored cells.
        $target = $this->player('Target', ['e' => 4], $targetBonus, id: -2000000000);
        $actor->method('getCoords')->willReturn((object) ['x' => 0, 'y' => 0, 'z' => 0, 'plan' => 'gaia']);
        $target->method('getCoords')->willReturn((object) ['x' => 4, 'y' => 0, 'z' => 0, 'plan' => 'gaia']);
        $actor->emplacements = (object) ['main1' => (object) ['data' => (object) ['subtype' => 'tir']]];
        $actor->method('getEmplacements')->willReturn($actor->emplacements);

        try {
            $definition->setRemoveMalusDistance(['tir' => ['touche']]);
            $result = $this->instruction(['distance' => true])->execute($actor, $target, new ConditionObject());
            self::assertSame(7, $result->getTotalDamages());

            $definition->setRemoveMalusDistance(['tir' => ['dmg']]);
            $result = $this->instruction(['distance' => true])->execute($actor, $target, new ConditionObject());
            self::assertSame(9, $result->getTotalDamages());
        } finally {
            $definition->setRemoveMalusDistance($initialExemptions);
        }
    }

    public function testActorAttackPassiveAddsToDamage(): void
    {
        $actorBonus = [];
        $targetBonus = [];
        $actor = $this->player('Actor', ['f' => 10], $actorBonus);
        $actor->playerPassiveService->passives = [$this->attPassive('f')];
        $actor->playerPassiveService->computedValue = 5;
        $target = $this->player('Target', ['e' => 4], $targetBonus);

        $this->instruction()->execute($actor, $target, new ConditionObject());

        // (10 - 4) + 5 passive + 3 crit = 14
        $this->assertContains(['pv' => -14], $targetBonus);
    }

    public function testAMagicalMeleeHitKeepsTheAttackPassivesOfItsDeclaredTrait(): void
    {
        $actorBonus = [];
        $targetBonus = [];
        $actor = $this->player('Actor', ['f' => 10, 'pui' => 10], $actorBonus);
        $actor->playerPassiveService->passives = [$this->attPassive('f')];
        $actor->playerPassiveService->computedValue = 5;
        $target = $this->player('Target', ['e' => 4], $targetBonus);

        $this->instruction()->execute($actor, $target, (new ConditionObject())->setIsMagical(true)->setAction(new Action('melee')));

        // Pui 10 - 4, + 5 from the F passive, + 3 crit
        $this->assertContains(['pv' => -14], $targetBonus);
    }

    public function testAMagicalSpellHitIgnoresTheAttackPassivesOfItsDeclaredTrait(): void
    {
        $actorBonus = [];
        $targetBonus = [];
        $actor = $this->player('Actor', ['f' => 10, 'pui' => 10], $actorBonus);
        $actor->playerPassiveService->passives = [$this->attPassive('f')];
        $actor->playerPassiveService->computedValue = 5;
        $target = $this->player('Target', ['e' => 4], $targetBonus);

        $this->instruction()->execute($actor, $target, (new ConditionObject())->setIsMagical(true)->setAction(new Action('spell')));

        // Pui 10 - 4, + 3 crit
        $this->assertContains(['pv' => -9], $targetBonus);
    }

    public function testTargetDefencePassiveReducesDamage(): void
    {
        $actorBonus = [];
        $targetBonus = [];
        $actor = $this->player('Actor', ['f' => 10], $actorBonus);
        $target = $this->player('Target', ['e' => 4], $targetBonus);
        $target->playerPassiveService->passives = [$this->defPassive('e')];
        $target->playerPassiveService->computedValue = 2;

        $this->instruction()->execute($actor, $target, new ConditionObject());

        // (10 - 4) - 2 defence + 3 crit = 7
        $this->assertContains(['pv' => -7], $targetBonus);
    }

    public function testDrainHealsTheActorByAThirdOfTheDamage(): void
    {
        $actorBonus = [];
        $targetBonus = [];
        $actor = $this->player('Actor', ['f' => 10], $actorBonus);
        $target = $this->player('Target', ['e' => 4], $targetBonus);

        $this->instruction(['drain' => true])->execute($actor, $target, new ConditionObject());

        // damage 9 → leech floor(9/3) = 3 PV back to the actor
        $this->assertContains(['pv' => 3], $actorBonus);
    }

    public function testIsMagicalSwapsActorTraitFromForceToPuissance(): void
    {
        $actorBonus = [];
        $targetBonus = [];

        // On donne à l'acteur 2 en Force ('f') mais 20 en Puissance ('pui')
        $actor = $this->player('Actor', ['f' => 2, 'pui' => 20], $actorBonus);
        $target = $this->player('Target', ['e' => 4], $targetBonus);

        // L'instruction demande initialement de la Force ('f')
        $instruction = $this->instruction(['actorDamagesTrait' => 'f']);

        // On active le drapeau magique dans le ConditionObject
        $conditionObject = new ConditionObject();
        $conditionObject->setIsMagical(true);

        $result = $instruction->execute($actor, $target, $conditionObject);

        // Si l'attaque était restée sur la Force : (2 - 4) + 3 crit = 1 dégât (car flooré à 1 min).
        // Comme isMagical bascule sur la Puissance ('pui') : (20 - 4) + 3 crit = 19 dégâts.
        $this->assertSame(19, $result->getTotalDamages());
        $this->assertContains(['pv' => -19], $targetBonus);

        // Optionnel : On s'assure que le tooltip de log affiche bien la caractéristique 'Pui'
        $message = $result->getOutcomeSuccessMessages()[1];
        $this->assertStringContainsString('Pui vs E :', $message->values['degats']->tooltip);
    }

    public function testTooltipListsEveryBonus(): void
    {
        $actorBonus = [];
        $targetBonus = [];
        $actor = $this->player('Actor', ['f' => 10], $actorBonus);
        $actor->playerPassiveService->passives = [$this->attPassive('f')];
        $actor->playerPassiveService->computedValue = 5;
        $target = $this->player('Target', ['e' => 4], $targetBonus);

        $result = $this->instruction(['bonusDamagesTrait' => 2, 'bonusDefenseTrait' => 1])
            ->execute($actor, $target, new ConditionObject());

        // (10 - 4) + 2 bonus + 5 passive - 1 defence bonus + 3 crit = 15
        $this->assertSame(15, $result->getTotalDamages());
        $this->assertSame(
            'F vs E : 10 + 2 (Bonus) + 5 (Bonus compétence) - 4 - 1 (Bonus défense)',
            $result->getOutcomeSuccessMessages()[1]->values['degats']->tooltip
        );
    }

    public function testNegativeBonusCountsButIsHiddenWhenTheTargetHasADefenceBonus(): void
    {
        $actorBonus = [];
        $targetBonus = [];
        $actor = $this->player('Actor', ['f' => 10], $actorBonus);
        $target = $this->player('Target', ['e' => 4], $targetBonus);

        $result = $this->instruction(['bonusDamagesTrait' => -3, 'bonusDefenseTrait' => 1])
            ->execute($actor, $target, new ConditionObject());

        // (10 - 4) - 3 bonus - 1 defence bonus + 3 crit = 5: the -3 counts, the tooltip drops it.
        $this->assertSame(5, $result->getTotalDamages());
        $this->assertSame(
            'F vs E : 10 - 4 - 1 (Bonus défense)',
            $result->getOutcomeSuccessMessages()[1]->values['degats']->tooltip
        );
    }

    public function testDurCuireTakesTheEncaisseFactorUnderItsThreshold(): void
    {
        $actorBonus = [];
        $targetBonus = [];
        $actor = $this->player('Actor', ['f' => 10], $actorBonus);
        $target = $this->player('Target', ['e' => 4], $targetBonus);
        $durCuire = $this->defPassive('e');
        $durCuire->setRule(PassiveRule::LastStand);
        $target->playerPassiveService->passives = [$durCuire];
        $target->playerPassiveService->computedValue = 100; // threshold above the 99 PV left

        $result = $this->instruction()->execute($actor, $target, new ConditionObject());

        // 9 before, times the catalogue Encaisse factor 0.75: 7
        $this->assertSame(7, $result->getTotalDamages());
        $this->assertSame(
            'F vs E : 10 - 4 = 9 - 2 (Encaisse)',
            $result->getOutcomeSuccessMessages()[1]->values['degats']->tooltip
        );
    }

    public function testStructureTakesDemolitionAfterTheReductionAndNoMalus(): void
    {
        $actorBonus = [];
        $targetBonus = [];
        $actor = $this->player('Actor', ['f' => 10], $actorBonus);
        $actor->emplacements = (object) ['main1' => (object) ['data' => (object) ['demolition' => 4]]];
        $target = $this->player('Target', ['e' => 4], $targetBonus);
        $target->data->player_type = 'building';
        $durCuire = $this->defPassive('e');
        $durCuire->setRule(PassiveRule::LastStand);
        $target->playerPassiveService->passives = [$durCuire];
        $target->playerPassiveService->computedValue = 100;
        $target->playerPassiveService->rulePassives = [PassiveServiceStub::rulePassive(PassiveRule::MalusTakenReduced, 1)]; // must not be asked
        $target->expects($this->never())->method('put_malus');

        $result = $this->instruction()->execute($actor, $target, new ConditionObject());

        // 9 reduced to 7, then + 4 demolition that nothing reduces
        $this->assertSame(11, $result->getTotalDamages());
        $messages = $result->getOutcomeSuccessMessages();
        $this->assertCount(2, $messages, 'Crit and damage only: a structure takes no malus.');
        $this->assertSame(
            'F vs E : 10 - 4 = 9 - 2 (Encaisse) + 4 (Démolition)',
            $messages[1]->values['degats']->tooltip
        );
    }

    public function testMessagesComeInOrderWithTheMalusRoll(): void
    {
        $actorBonus = [];
        $targetBonus = [];
        $malus = [];
        $actor = $this->player('Actor', ['f' => 10], $actorBonus);
        $target = $this->player('Target', ['e' => 4], $targetBonus);
        $target->method('put_malus')->willReturnCallback(function ($change) use (&$malus) {
            $malus[] = $change;
        });

        $result = $this->instruction(['drain' => true, 'siphon' => true])
            ->execute($actor, $target, new ConditionObject());

        $messages = $result->getOutcomeSuccessMessages();
        $this->assertCount(5, $messages);
        $this->assertSame('Critique ! Dégâts augmentés ! +3 !', (string) $messages[0]);
        $this->assertSame('Vous infligez 9 dégâts à Target.', (string) $messages[1]);
        // A roll of 1 to 3, minus floor(9 / 2) = 4 recovered: the target always recovers here.
        $this->assertMatchesRegularExpression('/^Target récupère [123] malus\.$/', (string) $messages[2]);
        $this->assertMatchesRegularExpression('/^Attaque : [123], Dégâts : -4, Bonus : 0$/', $messages[2]->values['malus']->tooltip);
        $this->assertSame('Actor draine 3 PV.', $messages[3]);
        $this->assertSame('Actor siphone 3 PM.', $messages[4]);
        $this->assertCount(1, $malus);
        $this->assertContains($malus[0], [-3, -2, -1]);
        $this->assertContains(['pm' => 3], $actorBonus);
    }

    public function testInepuisableAndMaitreBretteurMoveTheMalus(): void
    {
        $actorBonus = [];
        $targetBonus = [];
        $actor = $this->player('Actor', ['f' => 10], $actorBonus);
        $bretteur = $this->attPassive('f');
        $bretteur->setRule(PassiveRule::MalusDealtIncreased);
        $actor->playerPassiveService->passives = [$bretteur];
        $actor->playerPassiveService->computedValue = 2;
        $target = $this->player('Target', ['e' => 4], $targetBonus);
        $target->playerPassiveService->rulePassives = [PassiveServiceStub::rulePassive(PassiveRule::MalusTakenReduced, 1)];

        $result = $this->instruction()->execute($actor, $target, new ConditionObject());

        // malus_inflige_augmente adds to the malus, not to the damage: still 9.
        $this->assertSame(9, $result->getTotalDamages());
        $this->assertMatchesRegularExpression('/, Bonus : 1$/', $result->getOutcomeSuccessMessages()[2]->values['malus']->tooltip);
    }
}
