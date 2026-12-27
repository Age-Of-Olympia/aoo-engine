<?php

namespace Tests\Action\Combat;

use App\Service\Action\ActionEventLogger;
use App\Service\Action\ActionSimulationService;
use App\Service\Action\SimulationInputMapper;
use App\Service\ActionExecutorService;
use App\Service\Map\CharacterMoveService;
use App\Service\Map\BiomeEvents;
use Classes\Player;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

class InterventionTest extends LegacyPlayerFixtureTestCase
{
    /** @return array{Player,Player,Player} */
    private function fighters(): array
    {
        [$x, $y] = $this->farTile();
        $guard = $this->characterAt('GmGarde', $x + 1, $y);
        $target = $this->characterAt('GmProtege', $x, $y);
        $attacker = $this->characterAt('GmLanceur', $x - 3, $y);
        $attacker->caracs->fm = 150;
        $attacker->caracs->pui = 12;
        return [$guard, $target, $attacker];
    }

    private function protect(Player $guard, Player $target): void
    {
        $result = (new ActionExecutorService($this->actionOrSkip('intervention'), $guard, $target))->executeAction();
        self::assertTrue($result->isSuccess(), $this->refusalOf($result));
        self::assertStringContainsString($target->data->name, $result->getLogsArray()['target']);
        self::assertSame(1, $target->getEffectValue('intervention'));
    }

    public function testRequiresContactAndRedirectsTheEntireSpellAfterDodge(): void
    {
        [$guard, $target, $actor] = $this->fighters();
        foreach ([$guard, $actor] as $invalid) {
            $refused = (new ActionExecutorService($this->actionOrSkip('intervention'), $guard, $invalid))->executeAction();
            self::assertTrue($refused->isBlocked());
        }
        $a = $guard->getRemaining('a');
        $pm = $guard->getRemaining('pm');
        $this->protect($guard, $target);
        self::assertSame($a - 1, $guard->getRemaining('a'));
        self::assertSame($pm - 5, $guard->getRemaining('pm'));
        $guard->add_effect('dissipation', 1);
        $target->add_effect('dissipation', 1);
        $before = $target->getRemaining('pv');
        $guardPv = $guard->getRemaining('pv');
        $spell = $this->actionOrSkip('brulure');
        $first = (new ActionExecutorService($spell, $actor, $target))->executeAction();
        self::assertFalse($first->isSuccess());
        self::assertNull($first->protector);
        self::assertSame(1, $target->getEffectValue('intervention'));
        self::assertEmpty($target->have_effect('dissipation'));
        $second = (new ActionExecutorService($spell, $actor, $target))->executeAction();
        self::assertSame($guard->id, $second->protector?->id);
        self::assertTrue($second->isSuccess());
        self::assertLessThan($guardPv, $second->protector->getRemaining('pv'));
        self::assertSame(3, $guard->getEffectValue('brulure'));
        self::assertNotEmpty($guard->have_effect('dissipation'));
        self::assertSame($before, $target->getRemaining('pv'));
        self::assertEmpty($target->have_effect('brulure'));
        self::assertEmpty($target->have_effect('intervention'));
        ActionEventLogger::write($spell, $second, $actor, $target);
        foreach ([$actor, $guard, $target] as $person) {
            self::assertNotFalse($this->link->fetchOne("SELECT id FROM players_logs WHERE player_id=? AND text LIKE '%intervient pour protéger%'", [$person->id]));
        }
        $third = (new ActionExecutorService($spell, $actor, $target))->executeAction();
        self::assertNull($third->protector);
        self::assertSame(3, $target->getEffectValue('brulure'));
    }

    public function testReplacementDistanceAndPlaneChange(): void
    {
        [$guard, $target, $actor] = $this->fighters();
        $this->protect($guard, $target);
        $target->add_effect('intervention', 0, 1, false, false, $actor->getId());
        $move = new CharacterMoveService($this->link);
        $move->move($guard->id, $this->coordsIdOn('enfers', 1, 1), BiomeEvents::None);
        $move->move($actor->id, $this->coordsIdOn('gaia', 1234, 1234), BiomeEvents::None);
        self::assertSame($actor->getId(), $target->getEffects()[0]->getSourcePlayerId());
        $move->move($actor->id, $this->coordsIdOn('enfers', 1, 1), BiomeEvents::None);
        self::assertEmpty($target->have_effect('intervention'));
    }

    public function testSelfInterceptionDoesNotChainEvenOnAMiss(): void
    {
        [$guard, $target] = $this->fighters();
        $this->protect($guard, $target);
        $guard->add_effect('intervention', 0, 1, false, false, $target->getId());
        $guard->caracs->fm = 1;
        $this->movePlayerTo($guard->id, $target->coords->x + 5, $target->coords->y);
        $guard->getCoords(true);
        $result = (new ActionExecutorService($this->actionOrSkip('brulure'), $guard, $target))->executeAction();
        self::assertSame($guard, $result->protector);
        self::assertFalse($result->isSuccess());
        self::assertEmpty($target->have_effect('intervention'));
        self::assertNotEmpty($guard->have_effect('intervention'));
    }

    public function testLethalInterceptionKillsOnlyTheProtectorAndEndsTheirOtherProtection(): void
    {
        [$guard, $target, $actor] = $this->fighters();
        $this->protect($guard, $target);
        $actor->add_effect('intervention', 0, 1, false, false, $guard->getId());
        $guard->putBonus(['pv' => 1 - $guard->getRemaining('pv')]);
        $before = $target->getRemaining('pv');
        $executor = new ActionExecutorService($this->actionOrSkip('brulure'), $actor, $target);
        $result = $executor->executeAction();
        self::assertSame($guard->getId(), $result->protector?->getId());
        self::assertCount(1, $executor->getDeathReports());
        self::assertSame($before, $this->loadedCharacter($target->id)->getRemaining('pv'));
        self::assertEmpty($actor->have_effect('intervention'));
    }

    public function testRefusalAndSupportLeaveProtectionIntact(): void
    {
        [$guard, $target, $actor] = $this->fighters();
        $this->protect($guard, $target);
        $refused = (new ActionExecutorService($this->actionOrSkip('brulure'), $guard, $target))->executeAction();
        self::assertTrue($refused->isBlocked());
        self::assertNull($refused->protector);
        $support = (new ActionExecutorService($this->actionOrSkip('soin'), $guard, $target))->executeAction();
        self::assertNull($support->protector);
        self::assertSame(1, $target->getEffectValue('intervention'));
        $this->sowCatalogAction('sans_jet_intervention', 'spell');
        $direct = (new ActionExecutorService($this->actionOrSkip('sans_jet_intervention'), $actor, $target))->executeAction();
        self::assertFalse($direct->isBlocked());
        self::assertNull($direct->protector);
        self::assertSame(1, $target->getEffectValue('intervention'));
    }

    public function testTwoIndependentTargetsCanBothHitTheSameProtector(): void
    {
        [$guard, $target, $actor] = $this->fighters();
        $this->protect($guard, $target);
        $spell = $this->actionOrSkip('brulure');
        $before = $target->getRemaining('pv');
        foreach ([$target, $guard] as $aim) {
            $result = (new ActionExecutorService($spell, $actor, $this->loadedCharacter($aim->id)))->executeAction();
            self::assertTrue($result->isSuccess());
        }
        self::assertSame(6, $guard->getEffectValue('brulure'));
        self::assertSame($before, $this->loadedCharacter($target->id)->getRemaining('pv'));
    }

    public function testSimulatorUsesTheProtectorsOwnEffectsAndMalus(): void
    {
        $input = (new SimulationInputMapper())->fromPost([
            'intervention' => 1, 'distance' => 3,
            'actor_trait' => ['fm' => 120, 'pui' => 15],
            'target_trait' => ['fm' => 250],
            'protector_trait' => ['fm' => 5, 'res' => 1],
            'protector_malus' => 4,
            'protector_effect_name' => ['egide'], 'protector_effect_value' => [100],
        ]);
        $results = (new ActionSimulationService())->simulate($this->actionOrSkip('brulure'), $input);
        self::assertTrue($results->isSuccess());
        self::assertSame(4, $results->protector?->data->malus);
        self::assertSame(0, $results->getOutcomesResultsArray()[0]->getTotalDamages());
    }
}
