<?php

namespace Tests\Player;

use App\Module\Module;
use App\Module\Modules;
use App\Service\EffectService;
use App\Service\MapElementService;
use App\Service\RaceService;
use Classes\Element;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** Stepping on an element applies the effect its type names, not the one of its name. */
#[Group('database')]
class ElementTypeEffectTest extends LegacyPlayerFixtureTestCase
{
    protected function tearDown(): void
    {
        Modules::reset();
        $this->link->executeStatement("DELETE FROM map_elements WHERE name IN ('glu_test', 'colle_test')");
        $this->link->executeStatement("DELETE FROM element_types WHERE name = 'glu_test'");
        $this->link->executeStatement("DELETE FROM effects WHERE name IN ('glu_test', 'colle_test')");
        $this->link->executeStatement("UPDATE races SET bleeds = 'sang' WHERE bleeds = 'glu_test'");
        RaceService::clearCache();
        EffectService::clearCache();
        MapElementService::clearCache();
        parent::tearDown();
    }

    public function testTheTypeChoosesTheEffect(): void
    {
        $this->link->executeStatement("INSERT INTO effects (name, label) VALUES ('glu_test', 'Glu'), ('colle_test', 'Colle')");
        EffectService::clearCache();
        $elements = new MapElementService();
        $this->assertSame('glu_test', $elements->effectOf('glu_test'), 'no row: the effect of its own name');

        $elements->setEffect('glu_test', 'colle_test');
        $player = $this->createRealPlayer('GmGlu');
        $cell = $this->tile(1, 0);
        Element::put('glu_test', (int) \Classes\View::get_coords_id($cell), 4);
        $player->go($cell);

        $this->assertNotEmpty($player->have_effect('colle_test'));
        $this->assertEmpty($player->have_effect('glu_test'));

        $elements->setEffect('glu_test', null);
        $this->assertNull($elements->effectOf('glu_test'), 'decor, though an effect bears its name');
        $this->assertFalse($elements->isBuildableOver('glu_test'), 'decor blocks construction');
    }

    /** The type sets how long and how hard its effect lands, as a skill does. */
    public function testTheTypeSetsDurationAndIntensity(): void
    {
        $this->link->executeStatement("INSERT INTO effects (name, label) VALUES ('glu_test', 'Glu')");
        EffectService::clearCache();
        $elements = new MapElementService();
        $elements->setEffectStrength('glu_test', 3, 2);

        $player = $this->createRealPlayer('GmGluForte');
        $cell = $this->tile(2, 0);
        Element::put('glu_test', (int) \Classes\View::get_coords_id($cell), 4);
        $player->go($cell);

        $row = $this->link->fetchAssociative(
            "SELECT endTime, value FROM players_effects WHERE player_id = ? AND name = 'glu_test'",
            [(int) $player->id]
        );
        $this->assertSame(3, (int) $row['endTime']);
        $this->assertSame(2, (int) $row['value']);
        $this->assertSame('glu_test', $elements->effectOf('glu_test'), 'the new row keeps the effect of its own name');
    }

    /** The step tells what it took, at the type's intensity; the card keeps only what lasts. */
    public function testTheStepTellsWhatItTook(): void
    {
        $this->link->executeStatement(
            "INSERT INTO effects (name, label, loss_mods) VALUES ('glu_test', 'Glu', '{\"pv\":-15,\"mvt\":-1}')"
        );
        EffectService::clearCache();
        $elements = new MapElementService();
        $elements->setEffectStrength('glu_test', 3, 2);
        $elements->setLabel('glu_test', 'Lave');

        $player = $this->createRealPlayer('GmGluBrule');
        $cell = $this->tile(3, 0);
        Element::put('glu_test', (int) \Classes\View::get_coords_id($cell), 4);

        Modules::force(Module::GroundNotices, false);
        $this->assertSame(['Lave : vous avez perdu 30 PV et 2 Mvt.'], array_map('strval', $player->go($cell)), 'the detail is off');

        Modules::force(Module::GroundNotices, true);
        $this->assertSame(
            ['<b>Lave</b> : Effet Glu <span class="ra ra-fairy-wand"></span>, pour 3 tours. Vous avez perdu 30 PV et 2 Mvt.'],
            array_map((new \App\View\RuleMessageView())->render(...), $player->go($cell))
        );
        $this->assertSame('', (new EffectService())->describe('glu_test', 2, false), 'nothing lasting to show');
    }

    /** Walking on through the same water tells nothing again; lava, which burns at each step, does. */
    public function testOnlyTheFirstStepIntoAnElementTellsItsEffect(): void
    {
        $this->link->executeStatement(
            "INSERT INTO effects (name, label) VALUES ('glu_test', 'Glu'), ('colle_test', 'Colle')"
        );
        $this->link->executeStatement("UPDATE effects SET loss_mods = '{\"pv\":-1}' WHERE name = 'colle_test'");
        EffectService::clearCache();
        Modules::force(Module::GroundNotices, true);
        $player = $this->createRealPlayer('GmGluGue');
        foreach ([[4, 0], [5, 0]] as [$x, $y]) {
            Element::put('glu_test', (int) \Classes\View::get_coords_id($this->tile($x, $y)), 4);
        }
        foreach ([[6, 0], [7, 0]] as [$x, $y]) {
            Element::put('colle_test', (int) \Classes\View::get_coords_id($this->tile($x, $y)), 4);
        }

        $this->assertCount(1, $player->go($this->tile(4, 0)), 'the first step tells the effect');
        $this->assertSame([], $player->go($this->tile(5, 0)), 'the next one, with the effect still on, says nothing');
        $this->assertCount(1, $player->go($this->tile(6, 0)));
        $this->assertCount(1, $player->go($this->tile(7, 0)), 'a step that takes something always tells it');
    }

    /** The step tells which carried effect the element's effect put out. */
    public function testTheStepTellsWhatItCancelled(): void
    {
        $this->link->executeStatement("INSERT INTO effects (name, label) VALUES ('glu_test', 'Glu'), ('colle_test', 'Colle')");
        EffectService::clearCache();
        $effects = new EffectService();
        $effects->replaceControls($effects->getEffectByName('glu_test'), ['colle_test']);
        (new MapElementService())->setLabel('glu_test', 'Eau');

        $player = $this->createRealPlayer('GmGluEteint');
        $player->add_effect('colle_test', 5);
        $cell = $this->tile(4, 0);
        Element::put('glu_test', (int) \Classes\View::get_coords_id($cell), 4);

        Modules::force(Module::GroundNotices, false);
        $this->assertSame(['Eau : l\'effet Colle prend fin.'], array_map('strval', $player->go($cell)), 'the detail is off');

        $player->end_effect('glu_test');
        $player->add_effect('colle_test', 3);
        Modules::force(Module::GroundNotices, true);
        $this->assertSame(
            ['<b>Eau</b> : Effet Glu <span class="ra ra-fairy-wand"></span>, pour 1 tour. L\'effet Colle <span class="ra ra-fairy-wand"></span> prend fin.'],
            array_map((new \App\View\RuleMessageView())->render(...), $player->go($cell))
        );
        $this->assertEmpty($player->have_effect('colle_test'));
    }

    public function testFluidIsSetWithoutTouchingTheEffect(): void
    {
        $this->link->executeStatement("INSERT INTO effects (name, label) VALUES ('glu_test', 'Glu')");
        EffectService::clearCache();
        $elements = new MapElementService();
        $this->assertTrue($elements->isFluid('glu_test'), 'no row: fluid');

        $elements->setFluid('glu_test', false);
        $this->assertFalse($elements->isFluid('glu_test'));
        $this->assertSame('glu_test', $elements->effectOf('glu_test'), 'the new row keeps the effect of its own name');
    }

    public function testOpacityIsClampedAndEmptyRestoresTheDefault(): void
    {
        $elements = new MapElementService();
        $this->assertNull($elements->opacityOf('glu_test'), 'no row: the image default');

        $elements->setOpacity('glu_test', 140);
        $this->assertSame(100, $elements->opacityOf('glu_test'));

        $elements->setOpacity('glu_test', null);
        $this->assertNull($elements->opacityOf('glu_test'));
    }

    public function testOneSinksFullyIntoAnElementUnlessItsTypeSaysOtherwise(): void
    {
        $elements = new MapElementService();
        $this->assertSame(100, $elements->sinksOf('glu_test'), 'no row: all the way');

        $elements->setSinks('glu_test', 40);
        $this->assertSame(40, $elements->sinksOf('glu_test'));

        $elements->setSinks('glu_test', -5);
        $this->assertSame(0, $elements->sinksOf('glu_test'));
    }

    public function testTheLabelFallsBackOnTheCode(): void
    {
        $elements = new MapElementService();
        $this->assertSame('Glu test', $elements->labelOf('glu_test'), 'no row: the code, as a word');

        $elements->setLabel('glu_test', 'Glu collante');
        $this->assertSame('Glu collante', $elements->labelOf('glu_test'));

        $elements->setLabel('glu_test', '');
        $this->assertSame('Glu test', $elements->labelOf('glu_test'), 'emptied: the code again');
    }

    /** A wound spills the race's element as often and as long as its type says. */
    public function testTheTypeSetsSpillChanceAndLifetime(): void
    {
        $this->link->executeStatement("UPDATE races SET bleeds = 'glu_test' WHERE name = 'nain'");
        RaceService::clearCache();
        $elements = new MapElementService();
        $player = $this->createRealPlayer('GmGluSaigne');
        $cell = $this->tile(5, 0);
        $player->go($cell);
        $coordsId = (int) \Classes\View::get_coords_id($cell);
        $endTime = fn () => $this->link->fetchOne("SELECT endTime FROM map_elements WHERE name = 'glu_test' AND coords_id = ?", [$coordsId]);

        $elements->setSpill('glu_test', 2, 0);
        $player->putBonus(['pv' => -1]);
        $this->assertFalse($endTime(), 'no chance: nothing spilled');

        $elements->setSpill('glu_test', 2, 150);
        $this->assertSame(100, $elements->spillChanceOf('glu_test'));
        $player->putBonus(['pv' => -1]);
        $this->assertEqualsWithDelta(time() + 2 * \App\Service\TurnScheduleService::referenceTurnSeconds(), (int) $endTime(), 5);
    }
}
