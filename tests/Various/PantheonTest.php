<?php
namespace Tests\Various;

use App\Action\Condition\ConditionObject;
use App\Action\OutcomeInstruction\PlayerOutcomeInstruction;
use App\Service\ChoirAccessService;
use App\Service\ChoirService;
use App\Service\CultAdminService;
use App\Service\CultService;
use App\Service\DivineChantService;
use App\Service\EffectService;
use App\Service\PantheonService;
use App\Service\PantheonSettingsService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyBootstrapTrait;

final class PantheonTest extends TestCase
{
    use LegacyBootstrapTrait;

    private const PLAYER=908823;
    private const GOD=-908821;
    private const OTHER=-908822;

    protected function setUp(): void
    {
        $db=$this->bootstrapLegacyOrSkip('cults');
        $db->beginTransaction();
        foreach ([self::PLAYER,self::GOD,self::OTHER] as $id) {
            $db->insert('players',['id'=>$id,'name'=>'Test'.$id,'race'=>'nain','player_type'=>$id<0?'npc':'real','pf'=>60]);
            if ($id<0) {
                CultService::register($id);
                $db->insert('player_gods',['player_id'=>self::PLAYER,'god_id'=>$id,'affinity'=>5]);
            }
        }
        PantheonService::favorite(self::PLAYER,self::GOD);
    }

    protected function tearDown(): void
    {
        if ($this->link?->isTransactionActive()) {
            $this->link->rollBack();
            EffectService::clearCache();
        }
    }

    public function testOnlyConquestAndFirstChallengeRewardTheConsecration(): void
    {
        $db = $this->link;
        $plan = 'test_consecration';
        $db->insert('plans', ['slug'=>$plan, 'name'=>'Test']);
        $third = -908829;
        $db->insert('players', ['id'=>$third,'name'=>'Troisième','race'=>'dieu','player_type'=>'npc']);
        CultService::register($third);
        $db->insert('player_gods', ['player_id'=>self::PLAYER,'god_id'=>$third,'affinity'=>5]);
        $v = PantheonSettingsService::all();
        $db->update('player_gods', ['affinity'=>$v['altar'],'max_affinity'=>$v['altar']], ['player_id'=>self::PLAYER]);
        $control = new \App\Service\AltarControlService();
        foreach ([self::GOD, self::GOD, self::OTHER, $third, self::OTHER] as $i=>$god) {
            $altar = 908840 + $i;
            $cell = ['plan'=>$plan,'x'=>10*$i,'y'=>0,'z'=>0];
            $db->insert('coords', $cell);
            $coords = (int)$db->lastInsertId();
            $db->insert('players', ['id'=>$altar,'coords_id'=>$coords,'race'=>'altar','player_type'=>'building','name'=>'Altar']);
            $db->insert('entity_cells', $cell+['player_id'=>$altar,'coords_id'=>$coords,'piece'=>0,'role'=>'block']);
            PantheonService::favorite(self::PLAYER, $god);
            $feedback = $control->consecrate(self::PLAYER, $altar, $god);
            self::assertSame($god, (int)$db->fetchOne('SELECT godId FROM players WHERE id=?', [$altar]));
            $score = $v['altar'] + ($god === $third ? 0 : $v['consecration']);
            self::assertSame([$score,$score], array_map('intval', $db->fetchNumeric(
                'SELECT affinity,max_affinity FROM player_gods WHERE player_id=? AND god_id=?', [self::PLAYER,$god]
            )));
            self::assertSame(!in_array($i,[0,2],true), str_contains($feedback,'inchangée'));
        }
    }

    public function testSimulatedWorshipPrayerAndConsecrationUseDiscoveredGods(): void
    {
        $service = new \App\Service\Action\ActionSimulationService();
        $mapper = new \App\Service\Action\SimulationInputMapper();
        $actions = new \App\Service\ActionService();
        $run = static fn(string $name, array $post) => $service->simulate(
            $actions->getActionByName($name), $mapper->fromPost($post)
        );
        $v = PantheonSettingsService::all();
        $post = ['favorite'=>self::OTHER, 'affinity'=>[self::GOD=>$v['altar'], self::OTHER=>0], 'faith'=>50];
        $form = (new \App\View\Action\SimulationPanelView())->form($actions->getActionByName('consacrer'), $post);
        self::assertStringContainsString('name="affinity['.self::OTHER.']" value="0"', $form);
        self::assertStringContainsString('name="plan_gods[]"', $form);
        self::assertFalse($run('prier', [])->isSuccess());
        $prayer = $run('prier', $post);
        self::assertTrue($prayer->isSuccess(), print_r($prayer->getConditionsResultsArray(),true));
        self::assertStringContainsString('Test'.self::OTHER, serialize($prayer->getOutcomesResultsArray()));
        self::assertFalse($run('prier', ['chosen_god'=>-1234567]+$post)->isSuccess());
        self::assertStringNotContainsString('name="chosen_god"', $form);
        self::assertFalse($run('consacrer', ['favorite'=>0]+$post)->isSuccess());
        self::assertFalse($run('consacrer', ['affinity'=>[self::OTHER=>-1,self::GOD=>500]]+$post)->isSuccess());
        $post['favorite'] = self::GOD;
        self::assertFalse($run('consacrer', ['chosen_god'=>self::OTHER,'affinity'=>[self::GOD=>500,self::OTHER=>500]]+$post)->isSuccess());
        self::assertFalse($run('consacrer', ['altar_god'=>self::OTHER]+$post)->isSuccess());
        self::assertFalse($run('consacrer', ['faith'=>49]+$post)->isSuccess());
        $first = $run('consacrer', $post);
        self::assertTrue($first->isSuccess(), print_r($first->getConditionsResultsArray(),true));
        self::assertStringContainsString('+'.$v['consecration'].' d’affinité', serialize($first->getOutcomesResultsArray()));
        self::assertStringContainsString('Altar consacré à Test'.self::GOD, serialize($first->getOutcomesResultsArray()));
        $repeat = $run('consacrer', ['plan_gods'=>[self::GOD]]+$post);
        self::assertStringContainsString('+0 d’affinité', serialize($repeat->getOutcomesResultsArray()));
        self::assertFalse($run('venerer', ['chosen_god'=>self::OTHER]+$post)->isSuccess());
        $discover = $run('venerer', ['chosen_god'=>self::OTHER, 'affinity'=>[self::OTHER=>'']]);
        self::assertTrue($discover->isSuccess(), print_r($discover->getConditionsResultsArray(),true));
        foreach ([-73, 2, $v['cap']] as $pending) {
            $result = $run('venerer', ['chosen_god'=>self::OTHER,'pending_affinity'=>$pending]);
            $score = min($v['cap'], $v['discovery'] + $pending);
            self::assertStringContainsString("affinité $score", serialize($result->getOutcomesResultsArray()));
        }
        self::assertSame(0, (int)$this->link->fetchOne('SELECT COUNT(*) FROM player_gods WHERE player_id=900000001'));
    }

    private function score(int $score): void
    {
        $this->link->update('player_gods',['affinity'=>$score],['player_id'=>self::PLAYER,'god_id'=>self::GOD]);
        ChoirAccessService::sync(self::PLAYER);
    }

    public function testChantExistsWithoutModifiersAndCanBeEditedAndEmptied(): void
    {
        $default = ['description' => '', 'modifiers' => []];
        self::assertSame($default, DivineChantService::settings(self::GOD));
        self::assertSame('beneficial', CultService::getCult(self::GOD)['chant_nature']);
        self::assertSame(0, (int)CultService::getCult(self::GOD)['chant_duration']);
        $service = new EffectService();
        $key = DivineChantService::key(self::GOD);
        $initial = $service->getEffectByName($key);
        self::assertSame('Chant (Test'.self::GOD.')', $initial->getLabel());
        self::assertSame('fai-s-music', $initial->getIcon());

        $chant = ['nature' => 'harmful', 'duration' => '2', 'description' => 'Écho',
            'modifiers' => [['key' => 'damage_dealt_mod', 'value' => '-2'], ['key' => 'f', 'value' => '+1']]];
        CultService::configure(self::GOD, null, '#123456', $chant);
        self::assertSame('harmful', CultService::getCult(self::GOD)['chant_nature']);
        self::assertSame(2, (int)CultService::getCult(self::GOD)['chant_duration']);
        self::assertSame(-2, $service->getEffectByName($key)->getDamageDealtMod());
        self::assertSame(['description' => 'Écho', 'modifiers' => ['damage_dealt_mod' => -2, 'f' => 1]],
            DivineChantService::settings(self::GOD));
        self::assertSame($default, DivineChantService::settings(self::OTHER));

        unset($chant['modifiers']);
        $chant['description'] = '';
        CultService::configure(self::GOD, null, '#123456', $chant);
        self::assertSame($default, DivineChantService::settings(self::GOD));
        self::assertSame($initial->getId(), $service->getEffectByName($key)->getId());
    }

    public function testDecimalChantModifiersRoundMagnitudeDownBeforeApplyingSign(): void
    {
        CultService::configure(self::GOD, null, '#123456', [
            'nature' => 'beneficial', 'duration' => '0', 'description' => '',
            'modifiers' => [
                ['key' => 'mvt', 'value' => '0,5'],
                ['key' => 'roll_attack_mod', 'value' => '+0.5'],
                ['key' => 'damage_taken_mod', 'value' => '-0,5'],
            ],
        ]);
        \App\Factory\EntityManagerFactory::getEntityManager()->clear();
        EffectService::clearCache();
        $service = new EffectService();
        $key = DivineChantService::key(self::GOD);
        $carried = new \App\Entity\PlayerEffect();
        $carried->setName($key);
        self::assertSame(0.5, DivineChantService::settings(self::GOD)['modifiers']['mvt']);
        self::assertSame(0.5, $service->getCaracMods()[$key]['mvt']);
        self::assertSame('', $service->describe($key, 0));
        self::assertStringContainsString('Mvt max +1', $service->describe($key, 3));
        foreach ([0, 0, 1, 1, 2] as $intensity => $expected) {
            $carried->setValue($intensity);
            self::assertSame($expected, $service->modifierContributions([$carried], 'getRollAttackMod')['pos']);
            self::assertSame($expected, $service->modifierContributions([$carried], 'getDamageTakenMod')['neg']);
        }
        self::assertSame(-1, EffectService::scaledModifier(-0.5, 3));
        self::assertSame(29, EffectService::scaledModifier(0.29, 100));
        self::assertSame(-29, EffectService::scaledModifier(-0.29, 100));

        $player = \App\Factory\PlayerFactory::legacy(self::PLAYER);
        $player->get_caracs();
        $base = $player->caracs->mvt;
        $this->link->insert('players_effects', ['player_id' => self::PLAYER, 'name' => $key, 'value' => 3]);
        $player->get_caracs();
        self::assertSame($base + 1, $player->caracs->mvt);
    }

    public function testInvalidChantDoesNotChangeTheCult(): void
    {
        $before = CultService::getCult(self::GOD);
        $row = ['key' => 'f', 'value' => '1'];
        foreach ([
            ['duration' => '-1'], ['nature' => 'unknown'],
            ['modifiers' => [$row, $row]],
            ['modifiers' => [['key' => 'f', 'value' => '0,0']]],
            ['modifiers' => [['key' => 'f', 'value' => '1,2.3']]],
            ['modifiers' => [['key' => 'f', 'value' => '0.1234567']]],
            ['modifiers' => [['key' => 'icon', 'value' => '1']]],
            ['modifiers' => [['key' => 'damage_taken_mod', 'value' => '128']]],
        ] as $invalid) {
            try {
                CultService::configure(self::GOD, null, '#123456',
                    $invalid + ['nature' => 'beneficial', 'duration' => '0', 'description' => 'Écho']);
                self::fail('Le chant aurait dû être refusé.');
            } catch (\InvalidArgumentException) {
                self::assertSame($before, CultService::getCult(self::GOD));
            }
        }
    }

    public function testCultColorAcceptsAnySixDigitHexAndRejectsOtherValues(): void
    {
        CultService::configure(self::GOD, null, '#19AcB5');
        self::assertSame('#19AcB5', CultService::getCult(self::GOD)['color']);
        foreach (['#abc', '#12345678', 'red', '#12345z', "#123456\n"] as $invalid) {
            try {
                CultService::configure(self::GOD, null, $invalid);
                self::fail('Couleur invalide acceptée.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('#19AcB5', CultService::getCult(self::GOD)['color']);
            }
        }
    }

    public function testTemenosShowsTheAssignedGodPortraitUntilDetached(): void
    {
        $db = $this->link;
        $db->insert('coords', ['plan'=>'pantheon_test','x'=>3,'y'=>1,'z'=>0]);
        $db->insert('players', ['id'=>908824,'name'=>'Sanctuaire','race'=>'temenos',
            'player_type'=>'building','coords_id'=>$db->lastInsertId()]);
        $db->insert('buildings', ['player_id'=>908824]);
        $db->update('players', ['portrait'=>'img/portraits/divinite.jpeg'], ['id'=>self::OTHER]);
        $viewer = \App\Factory\PlayerFactory::legacy(self::PLAYER);
        $viewer->get_data();
        $profile = static fn() => \App\View\Entity\EntityProfile::of($viewer, 908824);
        $original = $profile()->portraitUrl();

        CultService::configure(self::OTHER, 908824, '#83232d');
        $assigned = $profile();
        self::assertSame(self::OTHER, (int) $assigned->god->id);
        self::assertSame('img/portraits/divinite.jpeg', $assigned->portraitUrl());

        CultService::configure(self::OTHER, null, '#000000');
        self::assertNull($profile()->god);
        self::assertSame($original, $profile()->portraitUrl());
    }

    public function testUnassignedTempleAndPendingPenalty(): void
    {
        $db=$this->link;
        $db->delete('player_gods',['player_id'=>self::PLAYER,'god_id'=>self::OTHER]);
        PantheonService::vary(self::PLAYER,self::OTHER,'destruction');
        self::assertArrayNotHasKey(self::OTHER,PantheonService::cards(self::PLAYER));
        $db->insert('coords',['plan'=>'pantheon_test','x'=>1,'y'=>1,'z'=>0]);
        $db->insert('players',['id'=>908824,'name'=>'Sanctuaire','race'=>'temenos',
            'player_type'=>'building','coords_id'=>$db->lastInsertId()]);
        $db->insert('buildings',['player_id'=>908824]);
        CultService::configure(self::OTHER,908824,'#83232d');
        PantheonService::discover(self::PLAYER,908824);
        self::assertSame(-70,(int)PantheonService::cards(self::PLAYER)[self::OTHER]['affinity']);
        self::assertSame(self::GOD,PantheonService::preferred(self::PLAYER));
        self::assertFalse((new \App\Service\BuildingService())->vanish(908824));
        (new \App\Service\Decay\StructureDecayService())->enrol(908824);
        self::assertFalse($db->fetchOne('SELECT 1 FROM entity_decay WHERE player_id=908824'));
        CultService::configure(self::OTHER,null,'#000000');
        self::assertTrue(CultService::isTemenos(908824));
        self::assertNull(CultService::getCultByTemenos(908824));
        $this->expectException(\InvalidArgumentException::class);
        PantheonService::discover(self::PLAYER,908824);
    }

    public function testWithdrawalKeepsTheCharacterAndItsFollowersFaith(): void
    {
        $db=$this->link;
        $db->insert('coords',['plan'=>'pantheon_test','x'=>2,'y'=>1,'z'=>0]);
        $db->update('players',['coords_id'=>$db->lastInsertId()],['id'=>self::GOD]);
        (new \App\Service\CultAdminService())->remove(self::GOD);
        self::assertSame(self::OTHER,PantheonService::preferred(self::PLAYER));
        self::assertSame(60,(int)$db->fetchOne('SELECT pf FROM players WHERE id=?',[self::PLAYER]));
        self::assertFalse(CultService::isGod(self::GOD));
        self::assertFalse((new EffectService())->exists(DivineChantService::key(self::GOD)));
        self::assertSame('npc',$db->fetchOne('SELECT player_type FROM players WHERE id=?',[self::GOD]));
    }

    public function testMapAndPortraitPrayersOmitTheAffinityBreakdown(): void
    {
        $actor = \App\Factory\PlayerFactory::legacy(self::PLAYER);
        $actor->get_data();
        $prayer = new PlayerOutcomeInstruction();
        $prayer->setParameters(['carac'=>'foi']);

        $portrait = new ConditionObject(['godId'=>(string) self::OTHER]);
        $portrait->chosenGod = self::OTHER;
        $messages = $prayer->execute($actor, $actor, $portrait)->getOutcomeSuccessMessages();
        self::assertSame('', $portrait->faithFeedback);
        self::assertStringContainsString('Vous priez Test'.self::OTHER, $messages[0]);
        self::assertStringContainsString('Points de Foi', $messages[0]);
        self::assertStringNotContainsString('Test'.self::GOD, implode(' ', $messages));
        self::assertContains((int) $actor->data->pf, [61, 62, 63]);
        $cards = PantheonService::cards(self::PLAYER);
        self::assertSame(7, (int) $cards[self::OTHER]['affinity']);
        self::assertSame(4, (int) $cards[self::GOD]['affinity']);

        $map = new ConditionObject();
        $map->chosenGod = self::GOD;
        $messages = $prayer->execute($actor, $actor, $map)->getOutcomeSuccessMessages();
        self::assertSame('', $map->faithFeedback);
        self::assertStringContainsString('Points de Foi', $messages[0]);
        self::assertStringNotContainsString('Test'.self::OTHER, implode(' ', $messages));
        $cards = PantheonService::cards(self::PLAYER);
        self::assertSame(6, (int) $cards[self::GOD]['affinity']);
        self::assertSame(6, (int) $cards[self::OTHER]['affinity']);
    }

    public function testPrayerUpdatesAffinitiesAndRespectsTheCap(): void
    {
        PantheonService::vary(self::PLAYER,self::OTHER,'prayer');
        $cards=PantheonService::cards(self::PLAYER);
        self::assertSame(4,(int)$cards[self::GOD]['affinity']);
        self::assertSame(7,(int)$cards[self::OTHER]['affinity']);
        self::assertSame(self::GOD,PantheonService::resolve(self::PLAYER,null));
        $this->score(1000);
        PantheonService::vary(self::PLAYER,self::GOD,'prayer');
        self::assertSame(1000,(int)PantheonService::cards(self::PLAYER)[self::GOD]['affinity']);
        $this->expectException(\InvalidArgumentException::class);
        PantheonService::resolve(self::PLAYER,999999);
    }

    public function testConsecrationThreshold(): void
    {
        $this->score(0);
        self::assertSame(self::GOD,PantheonService::resolve(self::PLAYER,null,true));
        $this->score(-1);
        $this->expectException(\InvalidArgumentException::class);
        PantheonService::resolve(self::PLAYER,null,true);
    }

    public function testChantThresholdIsSavedAndShown(): void
    {
        $defaults = PantheonSettingsService::all();
        self::assertSame(100, $defaults['chant']);
        self::assertSame(150, $defaults['reward']);
        self::assertArrayHasKey('chant', PantheonSettingsService::LABELS);

        $custom = ['altar'=>10, 'chant'=>12, 'reward'=>15, 'choir'=>20,
            'chant_gain'=>7, 'chant_others'=>-3, 'chant_received'=>2] + $defaults;
        PantheonSettingsService::save($custom, false);
        $settings = PantheonSettingsService::all();
        self::assertEquals($custom, $settings);

        $viewer = \App\Factory\PlayerFactory::legacy(self::PLAYER);
        $viewer->get_data();
        ob_start();
        try {
            \App\View\PantheonView::render($viewer, [], $settings, 'test');
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertStringContainsString('10 points pour consacrer un Altar neutre à votre divinité favorite', strip_tags($html));
        self::assertStringContainsString('12 points pour entonner le chant divin', strip_tags($html));
        self::assertStringContainsString('10 PF par action', $html);
        self::assertStringContainsString('Chant lancé · +7 points avec la divinité chantée et -3 points', strip_tags($html));
        self::assertStringContainsString('Chant reçu · +2 points', strip_tags($html));

        // A pre-chant installation can already have custom thresholds below 100.
        $this->link->delete('admin_settings', ['name'=>'pantheon_chant']);
        $legacy = PantheonSettingsService::all();
        self::assertSame(15, $legacy['chant']);
        PantheonSettingsService::save($legacy, false);
    }

    public function testChantThresholdMustBeBetweenConsecrationAndRewards(): void
    {
        $settings = PantheonSettingsService::all();
        $settings['altar'] = 50;
        PantheonSettingsService::save($settings, false);
        foreach ([49, 151] as $invalid) {
            try {
                PantheonSettingsService::save(['chant'=>$invalid] + $settings, false);
                self::fail('Seuil de chant incohérent accepté.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('chant divin', $exception->getMessage());
                self::assertEquals($settings, PantheonSettingsService::all());
            }
        }
    }

    public function testAffinityAwardIsVisibleInPerceptionAndPreservesThePeak(): void
    {
        $service = new CultAdminService();
        $this->link->insert('coords', ['plan'=>'test_plan', 'x'=>1, 'y'=>1, 'z'=>0]);
        $this->link->update('players', ['coords_id'=>$this->link->lastInsertId()], ['id'=>self::PLAYER]);
        $this->score(-5);
        self::assertArrayHasKey(self::PLAYER, $service->affinityRecipients());
        self::assertArrayNotHasKey(self::GOD, $service->affinityRecipients());
        $service->awardAffinity(self::GOD, self::PLAYER, 15, 'Bravo <Cradek> !');
        $event = $this->link->fetchAssociative("SELECT * FROM players_logs WHERE player_id=? AND type='special' ORDER BY id DESC LIMIT 1", [self::PLAYER]);
        self::assertSame('Bravo &lt;Cradek&gt; !', $event['text']);
        self::assertSame('1_1_0_test_plan', $event['coords_computed']);
        $logs = new \Tests\Logs\Mock\TestDatabase();
        foreach ([11=>1, 12=>3] as $witness=>$cell) {
            $logs->insertLog(['type'=>'move', 'player_id'=>$witness, 'coords_id'=>$cell, 'time'=>$event['time']-1]);
        }
        unset($event['id']);
        $logs->insertLog($event);
        $service->awardAffinity(self::GOD, self::PLAYER, -20, 'Déception.');
        $loss = $this->link->fetchAssociative("SELECT * FROM players_logs WHERE player_id=? AND type='special' ORDER BY id DESC LIMIT 1", [self::PLAYER]);
        self::assertSame('Déception.', $loss['text']);
        unset($loss['id']);
        $logs->insertLog($loss);
        \Classes\Log::setDbInstance($logs);
        \Classes\Log::setPlanReader(static fn() => (object)['player_visibility'=>true]);
        try {
            $events = static function (int $viewer, string $mode): array {
                $rows = \Classes\Log::get(new \Tests\Logs\Mock\PlayerMock($viewer), THREE_DAYS, $mode);
                return array_values(array_filter($rows, static fn(object $row) => $row->type === 'special'));
            };
            foreach (['light', ''] as $mode) {
                foreach ([self::PLAYER=>['Vous perdez', 'Vous gagnez'], 11=>['Test908823 perd', 'Test908823 gagne']] as $viewer=>[$lossVerb, $gainVerb]) {
                    $rows = $events($viewer, $mode);
                    self::assertSame(['Déception.', 'Bravo &lt;Cradek&gt; !'], array_column($rows, 'text'));
                    self::assertSame("$lossVerb 20 affinité avec Test-908821.", strip_tags($rows[0]->hiddenText));
                    self::assertSame("$gainVerb 15 affinité avec Test-908821.", strip_tags($rows[1]->hiddenText));
                    self::assertSame('', \App\View\Hud\FeedRenderer::renderDetail(false, $rows[1]->hiddenText));
                    self::assertStringContainsString('<summary>Détails</summary>', \App\View\Hud\FeedRenderer::renderDetail(true, $rows[1]->hiddenText));
                }
                self::assertSame([], $events(12, $mode));
            }
        } finally {
            \Classes\Log::resetTestInstances();
        }
        self::assertSame([-10,10], array_map('intval', $this->link->fetchNumeric(
            'SELECT affinity,max_affinity FROM player_gods WHERE player_id=? AND god_id=?', [self::PLAYER,self::GOD]
        )));
        self::assertSame(5, (int) PantheonService::cards(self::PLAYER)[self::OTHER]['affinity']);
    }

    public function testAwardUnlocksRevelationsWithASeparatePrivateNotice(): void
    {
        $entry = \App\Service\RevelationAdminService::save(self::GOD, 0, [
            'title'=>'Secret', 'body'=>'Récit', 'threshold'=>10, 'display_order'=>1,
        ]);
        \App\Service\RevelationAdminService::publish(self::GOD, $entry, true);
        $service = new CultAdminService();
        $service->awardAffinity(self::GOD, self::PLAYER, 5, 'Bravo.');
        $service->awardAffinity(self::GOD, self::PLAYER, -5, 'Déception.');
        $service->awardAffinity(self::GOD, self::PLAYER, 5, 'Bravo.');
        $notices = $this->link->fetchFirstColumn("SELECT text FROM players_logs WHERE player_id=? AND type='revelation'", [self::PLAYER]);
        self::assertCount(1, $notices);
        self::assertStringContainsString('Une nouvelle révélation', $notices[0]);
    }

    public function testPendingAwardAndLimits(): void
    {
        $service = new CultAdminService();
        $this->link->delete('player_gods', ['player_id'=>self::PLAYER, 'god_id'=>self::OTHER]);
        $service->awardAffinity(self::OTHER, self::PLAYER, -10, 'Échec.');
        $service->awardAffinity(self::OTHER, self::PLAYER, 15, 'Succès.');
        self::assertArrayNotHasKey(self::OTHER, PantheonService::cards(self::PLAYER));
        $settings = PantheonSettingsService::all();
        self::assertSame($settings['discovery']+5, PantheonService::previewDiscovery(self::PLAYER, self::OTHER)['score']);
        $this->score($settings['cap']-1);
        self::assertStringContainsString('gagne 1 affinité', $service->awardAffinity(self::GOD, self::PLAYER, 15, 'Bravo.'));
        foreach ([[1,'Bravo.'],[-1,'  '],[0,'Bravo.']] as [$delta,$message]) {
            try {
                $service->awardAffinity(self::GOD, self::PLAYER, $delta, $message);
                self::fail('Variation invalide acceptée.');
            } catch (\InvalidArgumentException) {
                self::assertSame($settings['cap'], (int) PantheonService::cards(self::PLAYER)[self::GOD]['affinity']);
            }
        }
        self::assertSame(3, (int)$this->link->fetchOne("SELECT COUNT(*) FROM players_logs WHERE player_id=? AND type='special'", [self::PLAYER]));
    }

    public function testCultFollowersRequirePositiveAffinityAndShowItInsteadOfFaith(): void
    {
        $this->link->insert('accounts', ['player_id'=>self::PLAYER, 'last_login_time'=>time()]);
        $service = new \App\Service\CultAdminService();
        foreach ([-5, 0, 42] as $score) {
            $this->score($score);
            $rows = $service->followers(self::GOD);
            self::assertCount($score > 0 ? 1 : 0, $rows);
            if ($score > 0) {
                self::assertSame(42, $rows[0]['affinity']);
                self::assertArrayNotHasKey('pf', $rows[0]);
            }
            self::assertSame(5, $service->followers(self::OTHER)[0]['affinity']);
        }
    }

    public function testRewardsUseAffinityEvenForANonFavoriteWithNoFaithPoints(): void
    {
        $db=$this->link;
        $plan=array_key_first((new \App\Service\PlanService())->forSeason());
        self::assertNotNull($plan);
        $db->insert('coords',['plan'=>$plan,'x'=>908823,'y'=>0,'z'=>0]);
        $coords=$db->lastInsertId();
        $db->update('players',['coords_id'=>$coords,'pf'=>0],['id'=>self::PLAYER]);
        $db->insert('accounts',['player_id'=>self::PLAYER,'last_login_time'=>time()]);
        $db->insert('players',['id'=>908827,'name'=>'Autel','race'=>'altar','player_type'=>'building','coords_id'=>$coords,'godId'=>self::GOD]);
        $db->insert('entity_cells',['player_id'=>908827,'coords_id'=>$coords,'plan'=>$plan,'x'=>908823,'y'=>0,'z'=>0,'piece'=>0,'role'=>'block']);
        PantheonService::favorite(self::PLAYER,self::OTHER);
        $service=new \App\Service\FaithRewardDistributionService();
        foreach ([149,150] as $score) {
            $this->score($score);
            $db->delete('admin_settings',['name'=>'faith_last_distribution_month']);
            $result=$service->distributeMonthly();
            self::assertSame(self::GOD,$result['god_id']);
            self::assertSame($score===149?0:1,$result['followers']);
            self::assertTrue($service->distributeMonthly()['skipped']);
        }
    }

    public function testChoirPeriodsAndArchive(): void
    {
        foreach ([249,250,249,250] as $i=>$score) {
            $this->score($score);
            $this->link->delete('choir_throttle',['player_id'=>self::GOD]);
            ChoirService::exchange(self::GOD,self::GOD,0,chr(65+$i));
        }
        $rows=ChoirService::exchange(self::PLAYER,self::GOD);
        self::assertSame(['B','D'],array_column($rows,'body'));
        self::assertSame('#000000',$rows[0]['color']);
        $rows=ChoirService::exchange(self::PLAYER,self::GOD,0,'<b>texte</b>');
        self::assertNull($rows[2]['color']);
        self::assertArrayNotHasKey('player_id',$rows[2]);
        self::assertArrayNotHasKey('player_id',$rows[0]);
        $authors = [self::GOD,self::GOD,self::GOD,self::GOD,self::PLAYER];
        self::assertSame($authors, array_map('intval', $this->link->fetchFirstColumn(
            'SELECT player_id FROM choir_messages WHERE god_id=? ORDER BY seq', [self::GOD]
        )));
        $this->link->executeStatement('UPDATE choir_messages SET sent=UTC_TIMESTAMP()-INTERVAL 10 DAY WHERE god_id=?',[self::GOD]);
        self::assertSame([],ChoirService::exchange(self::PLAYER,self::GOD));
        self::assertSame(5,ChoirService::archive());
        self::assertSame($authors, array_map('intval', $this->link->fetchFirstColumn(
            'SELECT player_id FROM choir_messages_archive WHERE god_id=? ORDER BY seq', [self::GOD]
        )));
        self::assertSame(0,ChoirService::archive());
        $this->score(249);
        $this->expectException(\DomainException::class);
        ChoirService::exchange(self::PLAYER,self::GOD);
    }

    public function testThresholdChangeDoesNotRevealHistory(): void
    {
        $this->score(249);
        ChoirService::exchange(self::GOD,self::GOD,0,'Avant');
        PantheonSettingsService::save(['choir'=>249]+PantheonSettingsService::DEFAULTS,false);
        self::assertSame([],ChoirService::exchange(self::PLAYER,self::GOD));
        self::assertSame('Après',ChoirService::exchange(self::PLAYER,self::GOD,0,'Après')[0]['body']);
        $this->expectException(\InvalidArgumentException::class);
        ChoirService::exchange(self::PLAYER,self::GOD,0,'Trop tôt');
    }
}
