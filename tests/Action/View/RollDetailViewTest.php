<?php

namespace Tests\Action\View;

use App\Action\Combat\AdvantageRoll;
use App\Action\Combat\RollDetail;
use App\ReadModel\RollMessage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('action-combat')]
class RollDetailViewTest extends TestCase
{
    private RollMessage $view;

    protected function setUp(): void
    {
        $this->view = new RollMessage();
    }

    public function testRenderActorWithEffectsAndBonus(): void
    {
        $detail = new RollDetail(name: 'Actor', rollSum: 10, bonus: 2, positiveEffect: 3, negativeEffect: 1, total: 14, isActor: true);

        $this->assertSame(
            'Jet Actor = <span style="text-decoration: underline;" flow="up" tooltip="Effets : 3 - 1 Bonus de compétence : 2 ">14</span>',
            (new \App\View\RuleMessageView())->render($this->view->message($detail))
        );
    }

    public function testRenderActorWithNoModifiers(): void
    {
        $detail = new RollDetail(name: 'Actor', rollSum: 10, total: 10, isActor: true);

        // Nothing to detail: no tooltip, rather than an empty bubble on hover
        $this->assertSame(
            'Jet Actor = <span style="text-decoration: underline;">10</span>',
            (new \App\View\RuleMessageView())->render($this->view->message($detail))
        );
    }

    public function testRenderActorWithDistanceMalus(): void
    {
        $detail = new RollDetail(name: 'Actor', rollSum: 10, distanceMalus: 3, total: 7, isActor: true);

        $this->assertSame(
            'Jet Actor = <span style="text-decoration: underline;" flow="up" tooltip=" - 3 (Distance), ">7</span>',
            (new \App\View\RuleMessageView())->render($this->view->message($detail))
        );
    }

    public function testRenderTargetWithEffectsBonusAndMalus(): void
    {
        $detail = new RollDetail(name: 'Target', rollSum: 6, bonus: 2, positiveEffect: 3, negativeEffect: 1, malus: 2, total: 8);

        $this->assertSame(
            'Jet Target = 6 + 4 (<span style="text-decoration: underline;" flow="up" tooltip="Effets : 3 - 1 Bonus de compétence : 2 ">Autre</span>) - 2 (Malus) = 8',
            (new \App\View\RuleMessageView())->render($this->view->message($detail))
        );
    }

    public function testRenderTargetWithNoModifiers(): void
    {
        $detail = new RollDetail(name: 'Target', rollSum: 6, total: 6);

        $this->assertSame('Jet Target = 6', (new \App\View\RuleMessageView())->render($this->view->message($detail)));
    }

    public function testRenderActorPutsAdvantageInTotalTooltip(): void
    {
        $advantage = new AdvantageRoll([12], AdvantageRoll::MODE_ADVANTAGE, 12, 7);
        $detail = new RollDetail(name: 'Actor', rollSum: 12, total: 12, advantage: $advantage, isActor: true);

        $this->assertSame(
            'Jet Actor = <span style="text-decoration: underline;" flow="up" tooltip="Avantage : jets 12 et 7, 12 retenu">12</span>',
            (new \App\View\RuleMessageView())->render($this->view->message($detail))
        );
    }

    public function testRenderActorAppendsAdvantageAfterModifiers(): void
    {
        $advantage = new AdvantageRoll([10], AdvantageRoll::MODE_ADVANTAGE, 10, 4);
        $detail = new RollDetail(name: 'Actor', rollSum: 10, bonus: 2, total: 12, advantage: $advantage, isActor: true);

        $this->assertSame(
            'Jet Actor = <span style="text-decoration: underline;" flow="up" tooltip="Bonus de compétence : 2 Avantage : jets 10 et 4, 10 retenu">12</span>',
            (new \App\View\RuleMessageView())->render($this->view->message($detail))
        );
    }

    public function testRenderTargetWrapsRollSumInDisadvantageTooltip(): void
    {
        $disadvantage = new AdvantageRoll([4], AdvantageRoll::MODE_DISADVANTAGE, 4, 15);
        $detail = new RollDetail(name: 'Target', rollSum: 4, total: 4, advantage: $disadvantage);

        $this->assertSame(
            'Jet Target = <span style="text-decoration: underline;" flow="up" tooltip="Désavantage : jets 4 et 15, 4 retenu">4</span>',
            (new \App\View\RuleMessageView())->render($this->view->message($detail))
        );
    }

    public function testRenderIgnoresUnmodifiedAdvantageRoll(): void
    {
        $unmodified = new AdvantageRoll([6], null, 6, null);
        $detail = new RollDetail(name: 'Target', rollSum: 6, total: 6, advantage: $unmodified);

        $this->assertSame('Jet Target = 6', (new \App\View\RuleMessageView())->render($this->view->message($detail)));
    }

    public function testRenderTargetWithEsquiveAndMalus(): void
    {
        $detail = new RollDetail(name: 'Target', rollSum: 6, malus: 1, esquive: 4, total: 9);

        $this->assertSame(
            'Jet Target = 6 + 4 (<span style="text-decoration: underline;" flow="up" tooltip="Esquive : 4 ">Autre</span>) - 1 (Malus) = 9',
            (new \App\View\RuleMessageView())->render($this->view->message($detail))
        );
    }

    public function testAPureTargetRollShowsItsBonusAndTotal(): void
    {
        $detail = new RollDetail(name: 'Target', rollSum: 21, bonus: 3, total: 24, isPure: true);

        $this->assertSame(
            'Jet Target = 21 + 3 (<span style="text-decoration: underline;" flow="up" tooltip="Bonus de compétence : 3 ">Autre</span>) = 24 (Jet pur)',
            (new \App\View\RuleMessageView())->render($this->view->message($detail))
        );
    }

    public function testAPureRollWithoutModifiers(): void
    {
        $detail = new RollDetail(name: 'Target', rollSum: 21, total: 21, isPure: true);

        $this->assertSame('Jet Target = 21 (Jet pur)', (new \App\View\RuleMessageView())->render($this->view->message($detail)));
    }

    public function testReadAsTextARollGivesItsTotal(): void
    {
        $this->assertSame('Jet Actor = 14', (string) new RollDetail(name: 'Actor', rollSum: 10, total: 14, isActor: true));
    }
}
