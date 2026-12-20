<?php

namespace Tests\Player;

use App\Module\Module;
use App\Module\Modules;
use App\Service\EffectService;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\BiomeCrossingService;
use App\Service\Map\BiomeEvents;
use App\Service\Map\CharacterMoveService;
use Classes\View;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** Entering and leaving a biome: its message each way, its effect on entry. */
#[Group('database')]
class BiomeCrossingTest extends LegacyPlayerFixtureTestCase
{
    private const PLAN = 'test_crossing';
    private const TYPE = 'test_crossing_foret';
    private const POND_TYPE = 'test_crossing_mare';
    private const CAVERN_TYPE = 'test_crossing_caverne';
    private const EFFECT = 'test_crossing_brume';
    private const WET = 'test_crossing_mouille';

    /** Cells 0..2 on both axes; the walker waits outside, at (-1, 0) */
    private const ZONE = '0,0 3,0 3,3 0,3';

    private BiomeAdminService $admin;
    private int $typeId;
    private int $biomeId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeFixtures();
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN]);
        $this->link->executeStatement("INSERT INTO effects (name, label) VALUES (?, 'Brume'), (?, 'Mouillé')", [self::EFFECT, self::WET]);
        EffectService::clearCache();
        Modules::force(Module::Biomes, true);
        Modules::force(Module::BiomesCrossing, true);

        $this->admin = new BiomeAdminService($this->link);
        $this->typeId = $this->admin->saveType(0, self::TYPE, 'Forêt de test', '#336633');
        $this->admin->saveCrossing('biome_types', $this->typeId, $this->settings(['enter_effect' => self::EFFECT]));
        $this->biomeId = $this->admin->saveBiome(0, self::PLAN, $this->typeId, 'Bois de test', self::ZONE, 0)['id'];
    }

    protected function tearDown(): void
    {
        Modules::reset();
        $this->removeFixtures();
        parent::tearDown();
    }

    /** Also run first: a run stopped halfway leaves its rows behind */
    private function removeFixtures(): void
    {
        // Characters leave the plan before it goes (the parent tearDown deletes them), with the log lines written there
        $this->link->executeStatement(
            "UPDATE players p JOIN coords c ON c.id = p.coords_id SET p.coords_id = ? WHERE c.plan = ? AND p.player_type = 'real'",
            [$this->coordsIdOn('gaia', 0, 0), self::PLAN]
        );
        $this->link->executeStatement('DELETE l FROM players_logs l JOIN coords c ON c.id = l.coords_id WHERE c.plan = ?', [self::PLAN]);
        $this->purgePlan($this->link, self::PLAN);
        // The wood first: its levels name the cavern
        foreach ([self::TYPE, self::POND_TYPE, self::CAVERN_TYPE] as $type) {
            $this->link->executeStatement('DELETE FROM biome_types WHERE name = ?', [$type]);
        }
        $this->link->executeStatement('DELETE FROM effects WHERE name IN (?, ?)', [self::EFFECT, self::WET]);
        EffectService::clearCache();
    }

    public function testEnteringSaysItsMessageAndPutsItsEffectOn(): void
    {
        $walker = $this->walkerOutside();

        $this->assertSame(
            ['<strong class="biome-in" title="Entrée"><span class="ra ra-footprint"></span> Bois de test</strong> : Vous entrez dans le bois. Effet Brume <span class="ra ra-fairy-wand"></span>, jusqu\'à la sortie du biome.'],
            $this->crossing($walker, $this->tile(0, 0, self::PLAN))
        );
        $this->assertNotEmpty($walker->have_effect(self::EFFECT));
        $this->assertSame([], $this->crossing($walker, $this->tile(1, 1, self::PLAN)), 'a step inside the biome crosses nothing');

        $logged = $this->link->fetchFirstColumn("SELECT text FROM players_logs WHERE player_id = ? AND type = 'biome' ORDER BY id", [(int) $walker->id]);
        $this->assertSame(['<strong class="biome-in" title="Entrée"><span class="ra ra-footprint"></span> Bois de test</strong> : Vous entrez dans le bois. Effet Brume <span class="ra ra-fairy-wand"></span>, jusqu\'à la sortie du biome.'], $logged, 'the log keeps the same line');
    }

    public function testTheBannerTellsOnlyTheEffectsThatChange(): void
    {
        $this->pond(self::WET);
        $walker = $this->walkerOutside();

        $this->assertSame([], $walker->go($this->tile(0, 0, self::PLAN)), 'the window is the ground\'s');
        $this->assertSame(['Effet Brume , jusqu\'à la sortie du biome.'], $this->told($walker->biomeNotices), 'no entry text; the banner names the top biome');
        $walker->go($this->tile(1, 1, self::PLAN));
        $this->assertSame(['Effet Mouillé , jusqu\'à la sortie du biome. L\'effet Brume  prend fin.'], $this->told($walker->biomeNotices));
        $walker->go($this->tile(-1, 0, self::PLAN));
        $this->assertSame(['Mare : L\'effet Mouillé  prend fin.'], $this->told($walker->biomeNotices), 'out of every biome: the line names the biome left');
    }

    public function testAStepInsideTheBiomeTellsNothing(): void
    {
        $walker = $this->walkerOutside();
        $walker->go($this->tile(0, 0, self::PLAN));
        $walker->go($this->tile(1, 1, self::PLAN));

        $this->assertSame([], $walker->biomeNotices);
    }

    public function testLeavingSaysItsMessageAndEndsTheEffect(): void
    {
        $walker = $this->walkerOutside();
        $walker->go($this->tile(0, 0, self::PLAN));

        $this->assertSame(['<strong class="biome-out" title="Sortie"><span class="ra ra-trail"></span> Bois de test</strong> : Vous sortez du bois. L\'effet Brume <span class="ra ra-fairy-wand"></span> prend fin.'], $this->crossing($walker, $this->tile(-1, 0, self::PLAN)));
        $this->assertEmpty($walker->have_effect(self::EFFECT));
    }

    public function testStraightFromOneBiomeIntoAnotherEachLineNamesItsBiome(): void
    {
        $this->admin->saveBiome(0, self::PLAN, $this->typeId, 'Clairière', '-3,0 0,0 0,1 -3,1', 0);
        $walker = $this->walkerOutside();
        $walker->go($this->tile(0, 0, self::PLAN));

        $this->assertSame([
            '<strong class="biome-out" title="Sortie"><span class="ra ra-trail"></span> Bois de test</strong> : Vous sortez du bois. L\'effet Brume <span class="ra ra-fairy-wand"></span> prend fin.',
            '<strong class="biome-in" title="Entrée"><span class="ra ra-footprint"></span> Clairière</strong> : Vous entrez dans le bois. Effet Brume <span class="ra ra-fairy-wand"></span>, jusqu\'à la sortie du biome.',
        ], $this->crossing($walker, $this->tile(-1, 0, self::PLAN)));
    }

    public function testEnteringANestedBiomeDoesNotLeaveTheOneAroundIt(): void
    {
        // No effect of its own: the wood's stays on
        $this->pond(null);
        $walker = $this->walkerOutside();
        $walker->go($this->tile(0, 0, self::PLAN));

        $this->assertSame(['Mare : Plouf.'], $this->told($this->crossing($walker, $this->tile(1, 1, self::PLAN))));
        $this->assertNotEmpty($walker->have_effect(self::EFFECT));
        $this->assertSame(['Mare : Vous sortez de l\'eau.'], $this->told($this->crossing($walker, $this->tile(0, 0, self::PLAN))));
        $this->assertNotEmpty($walker->have_effect(self::EFFECT));
    }

    public function testTheNestedBiomesEffectReplacesTheOtherUntilItsExit(): void
    {
        $this->pond(self::WET);
        $walker = $this->walkerOutside();
        $walker->go($this->tile(0, 0, self::PLAN));

        $this->assertSame(
            ['Mare : Plouf. Effet Mouillé , jusqu\'à la sortie du biome. L\'effet Brume  prend fin.'],
            $this->told($this->crossing($walker, $this->tile(1, 1, self::PLAN)))
        );
        $this->assertNotEmpty($walker->have_effect(self::WET));
        $this->assertEmpty($walker->have_effect(self::EFFECT), 'effects do not add up');

        $this->assertSame(
            ['Mare : Vous sortez de l\'eau. L\'effet Mouillé  prend fin. Effet Brume , jusqu\'à la sortie du biome Bois de test.'],
            $this->told($this->crossing($walker, $this->tile(0, 0, self::PLAN)))
        );
        $this->assertEmpty($walker->have_effect(self::WET));
        $this->assertNotEmpty($walker->have_effect(self::EFFECT), 'the wood decides again');
    }

    public function testNoEffectOnTheNestedBiomeBlocksTheOneAroundIt(): void
    {
        $this->pond('');
        $walker = $this->walkerOutside();
        $walker->go($this->tile(0, 0, self::PLAN));

        $this->assertSame(['Mare : Plouf. L\'effet Brume  prend fin.'], $this->told($this->crossing($walker, $this->tile(1, 1, self::PLAN))));
        $this->assertEmpty($walker->have_effect(self::EFFECT));
    }

    public function testAnEffectLeftToRunOutIsNotPutBackByLeavingTheNestedBiome(): void
    {
        $this->admin->saveCrossing('biome_types', $this->typeId, $this->settings([
            'enter_effect' => self::EFFECT, 'enter_effect_turns' => 3, 'enter_effect_ends_on_exit' => false,
        ]));
        $this->pond(self::WET);
        $walker = $this->walkerOutside();
        $walker->go($this->tile(0, 0, self::PLAN));
        $walker->go($this->tile(1, 1, self::PLAN));
        $this->assertNotEmpty($walker->have_effect(self::EFFECT), 'it runs out on its own');

        $this->assertSame(
            ['Mare : Vous sortez de l\'eau. L\'effet Mouillé  prend fin.'],
            $this->told($this->crossing($walker, $this->tile(0, 0, self::PLAN)))
        );
    }

    public function testOutsideStraightIntoTheNestedBiomeEntersBoth(): void
    {
        $this->pond(self::WET);
        $walker = $this->walkerOutside();

        $this->assertSame(
            ['Bois de test : Vous entrez dans le bois.', 'Mare : Plouf. Effet Mouillé , jusqu\'à la sortie du biome.'],
            $this->told($this->crossing($walker, $this->tile(1, 1, self::PLAN))),
            'the outer one first; only the pond\'s effect'
        );
        $this->assertSame(
            ['Mare : Vous sortez de l\'eau. L\'effet Mouillé  prend fin.', 'Bois de test : Vous sortez du bois.'],
            $this->told($this->crossing($walker, $this->tile(-1, 0, self::PLAN)))
        );
        $this->assertEmpty($walker->have_effect(self::EFFECT));
    }

    public function testStairsEnterTheTypeFoundUnderTheBiome(): void
    {
        $cavern = $this->admin->saveType(0, self::CAVERN_TYPE, 'Caverne', '#555555');
        $this->admin->saveCrossing('biome_types', $cavern, $this->settings([
            'enter_message' => 'Il fait noir.', 'exit_message' => 'Le jour !', 'enter_effect' => self::WET,
        ]));
        $this->admin->saveLevels($this->typeId, [['z_min' => null, 'z_max' => -1, 'type_id' => $cavern]]);
        // Another wood of the same type, against the first one
        $this->admin->saveBiome(0, self::PLAN, $this->typeId, 'Bois voisin', '3,0 6,0 6,3 3,3', 0);
        $walker = $this->walkerOutside();
        $walker->go($this->tile(2, 0, self::PLAN));

        $this->assertSame(
            ['Caverne : Il fait noir. Effet Mouillé , jusqu\'à la sortie du biome. L\'effet Brume  prend fin.'],
            $this->told($this->crossing($walker, $this->tile(2, 0, self::PLAN, -1))),
            'down the stairs, still under the wood'
        );
        $under = $this->told($this->crossing($walker, $this->tile(3, 0, self::PLAN, -1)));
        $this->assertSame(['Bois de test : Vous sortez du bois.', 'Bois voisin : Vous entrez dans le bois.'], $under, 'the same cavern goes on');
        $this->assertNotEmpty($walker->have_effect(self::WET));

        $this->assertSame(
            ['Caverne : Le jour ! L\'effet Mouillé  prend fin. Effet Brume , jusqu\'à la sortie du biome Bois voisin.'],
            $this->told($this->crossing($walker, $this->tile(3, 0, self::PLAN)))
        );
    }

    public function testABiomeLimitedToItsLevelsIsNotThereOnTheOthers(): void
    {
        $this->admin->saveBiome($this->biomeId, self::PLAN, $this->typeId, 'Bois de test', self::ZONE, 0, null, 0, 0);
        $walker = $this->walkerOutside();
        $walker->go($this->tile(0, 0, self::PLAN));

        $this->assertCount(1, $this->crossing($walker, $this->tile(0, 0, self::PLAN, -1)), 'down the stairs: out of the wood');
        $this->assertEmpty($walker->have_effect(self::EFFECT));
    }

    public function testAnEffectLeftToRunOutStaysAfterTheExit(): void
    {
        $this->admin->saveCrossing('biome_types', $this->typeId, $this->settings([
            'enter_effect' => self::EFFECT, 'enter_effect_turns' => 3, 'enter_effect_ends_on_exit' => false,
        ]));
        $walker = $this->walkerOutside();
        $this->assertSame(['<strong class="biome-in" title="Entrée"><span class="ra ra-footprint"></span> Bois de test</strong> : Vous entrez dans le bois. Effet Brume <span class="ra ra-fairy-wand"></span>, pour 3 tours.'], $this->crossing($walker, $this->tile(0, 0, self::PLAN)));
        $this->assertSame(['<strong class="biome-out" title="Sortie"><span class="ra ra-trail"></span> Bois de test</strong> : Vous sortez du bois.'], $this->crossing($walker, $this->tile(-1, 0, self::PLAN)), 'nothing ends');

        $this->assertNotEmpty($walker->have_effect(self::EFFECT));
    }

    public function testABiomeReplacesWhatItsTypeSets(): void
    {
        $this->admin->saveCrossing('biomes', $this->biomeId, $this->settings([
            'enter_message' => 'Bienvenue au <b>bois</b> {effet} de test.', 'exit_message' => '', 'enter_effect' => '',
        ]));
        $walker = $this->walkerOutside();

        $this->assertSame(
            ['<strong class="biome-in" title="Entrée"><span class="ra ra-footprint"></span> Bois de test</strong> : Bienvenue au &lt;b&gt;bois&lt;/b&gt; {effet} de test.'],
            $this->crossing($walker, $this->tile(0, 0, self::PLAN)),
            'the admin\'s message shows as typed, never as HTML'
        );
        $this->assertEmpty($walker->have_effect(self::EFFECT), 'no effect in this biome');
        $this->assertSame(['<strong class="biome-out" title="Sortie"><span class="ra ra-trail"></span> Bois de test</strong> : Vous sortez du bois.'], $this->crossing($walker, $this->tile(-1, 0, self::PLAN)), 'an empty message: the type\'s');
    }

    public function testASilentPlacementCrossesNothingAndAnArrivalOnlyEnters(): void
    {
        $walker = $this->walkerOutside();
        $moves = new CharacterMoveService($this->link);

        $this->assertSame([], $moves->move((int) $walker->id, $this->coordsAt(0, 0), BiomeEvents::None)['messages']);
        $this->assertSame([], $moves->move((int) $walker->id, $this->coordsAt(-1, 0), BiomeEvents::None)['messages']);
        $this->assertEmpty($walker->have_effect(self::EFFECT));

        $this->assertSame(
            ['Effet Brume, jusqu\'à la sortie du biome.'],
            array_map('strval', $moves->move((int) $walker->id, $this->coordsAt(1, 1), BiomeEvents::Arrive)['messages'])
        );
    }

    public function testNothingHappensWithTheModuleOff(): void
    {
        Modules::force(Module::Biomes, false);
        $walker = $this->walkerOutside();

        $walker->go($this->tile(0, 0, self::PLAN));
        $this->assertSame([], $walker->biomeNotices);
        $this->assertEmpty($walker->have_effect(self::EFFECT));
    }

    public function testATesterCrossesWhileTheModuleIsOffForTheOthers(): void
    {
        $tester = $this->walkerOutside();
        Modules::force(Module::BiomesCrossing, false, [(int) $tester->id]);
        $other = $this->walkerOutside();

        $tester->go($this->tile(0, 0, self::PLAN));
        $other->go($this->tile(0, 0, self::PLAN));
        $this->assertNotSame([], $tester->biomeNotices);
        $this->assertSame([], $other->biomeNotices);
        $this->assertEmpty($other->have_effect(self::EFFECT));
    }

    public function testTurningTheModuleOffEndsTheEffectsItsExitWouldHaveEnded(): void
    {
        $tester = $this->walkerOutside();
        $other = $this->walkerOutside();
        $tester->go($this->tile(0, 0, self::PLAN));
        $other->go($this->tile(1, 1, self::PLAN));

        Modules::force(Module::BiomesCrossing, false, [(int) $tester->id]);
        (new BiomeCrossingService($this->link))->endStrandedEffects();

        $this->assertEmpty($other->have_effect(self::EFFECT));
        $this->assertNotEmpty($tester->have_effect(self::EFFECT), 'still on for the tester, who will see the exit');
    }

    public function testAnEffectGoneFromTheCatalogDoesNotStopTheStep(): void
    {
        $this->link->executeStatement('DELETE FROM effects WHERE name = ?', [self::EFFECT]);
        EffectService::clearCache();
        $walker = $this->walkerOutside();

        $this->assertSame(['<strong class="biome-in" title="Entrée"><span class="ra ra-footprint"></span> Bois de test</strong> : Vous entrez dans le bois.'], $this->crossing($walker, $this->tile(0, 0, self::PLAN)));
        $this->assertSame($this->coordsAt(0, 0), (int) $this->link->fetchOne('SELECT coords_id FROM players WHERE id = ?', [(int) $walker->id]));
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array{weather: ?string, enter_message: string, exit_message: string, enter_effect: ?string, enter_effect_turns: ?int, enter_effect_value: int, enter_effect_ends_on_exit: bool}
     */
    private function settings(array $overrides): array
    {
        return $overrides + [
            'weather' => null,
            'enter_message' => 'Vous entrez dans le bois.',
            'exit_message' => 'Vous sortez du bois.',
            'enter_effect' => '',
            'enter_effect_turns' => null,
            'enter_effect_value' => 1,
            'enter_effect_ends_on_exit' => true,
        ];
    }

    /** A pond on the middle cell of the wood, over it; $effect null: not set, '': none */
    private function pond(?string $effect): void
    {
        $type = $this->admin->saveType(0, self::POND_TYPE, 'Mare de test', '#3366cc');
        $this->admin->saveCrossing('biome_types', $type, $this->settings([
            'enter_message' => 'Plouf.', 'exit_message' => 'Vous sortez de l\'eau.', 'enter_effect' => $effect,
        ]));
        $this->admin->saveBiome(0, self::PLAN, $type, 'Mare', '1,1 2,1 2,2 1,2', 1);
    }

    /**
     * @param list<string> $lines
     * @return list<string> their text, without the markup
     */
    /**
     * @param list<string|\App\Action\RuleMessage> $lines log lines, or messages as the banner shows them
     * @return list<string> the lines without their markup
     */
    private function told(array $lines): array
    {
        $html = static fn (string|\App\Action\RuleMessage $line): string => is_string($line) ? $line : (new \App\View\RuleMessageView())->render($line);

        return array_map(static fn (string|\App\Action\RuleMessage $line): string => trim(strip_tags($html($line))), $lines);
    }

    /**
     * The biome lines a step writes in the walker's log: the whole story of
     * the crossing, where the window keeps only the effects that changed.
     *
     * @return list<string>
     */
    private function crossing(\Classes\Player $walker, object $cell): array
    {
        $last = (int) $this->link->fetchOne('SELECT COALESCE(MAX(id), 0) FROM players_logs');
        $walker->go($cell);

        return array_map('strval', $this->link->fetchFirstColumn(
            "SELECT text FROM players_logs WHERE player_id = ? AND type = 'biome' AND id > ? ORDER BY id",
            [(int) $walker->id, $last]
        ));
    }

    private function walkerOutside(): \Classes\Player
    {
        $walker = $this->createRealPlayer('GmBois');
        $walker->go($this->tile(-1, 0, self::PLAN));

        return $walker;
    }

    private function coordsAt(int $x, int $y): int
    {
        return (int) View::get_coords_id($this->tile($x, $y, self::PLAN));
    }
}
