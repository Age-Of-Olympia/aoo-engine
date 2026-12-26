<?php

namespace Tests\Various;

use App\Action\Condition\ConditionObject;
use App\Action\OutcomeInstruction\PurgeOutcomeInstruction;
use App\Factory\PlayerFactory;
use App\Service\CultService;
use App\Service\DivineChantService as Chant;
use App\Service\EffectService;
use App\Service\PantheonService;
use App\Service\PantheonSettingsService;
use App\Service\PlayerEffectService;
use App\Simulation\SimulationGuard;
use Classes\Log;
use DomainException;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyBootstrapTrait;

final class DivineChantTest extends TestCase
{
    use LegacyBootstrapTrait;

    private const SINGER = 908870;
    private const GOD = -908870;
    private const OTHER = -908871;
    private int $threshold;

    protected function setUp(): void
    {
        $db = $this->bootstrapLegacyOrSkip('cults');
        $db->beginTransaction();
        $this->threshold = PantheonSettingsService::all()['chant'];
        $this->place(self::SINGER, 0, 0);
        foreach ([self::GOD, self::OTHER] as $god) {
            $db->insert('players', ['id'=>$god, 'name'=>'Test'.$god, 'race'=>'nain', 'player_type'=>'npc']);
            CultService::register($god);
            $db->insert('player_gods', ['player_id'=>self::SINGER, 'god_id'=>$god, 'affinity'=>$this->threshold]);
        }
        PantheonService::favorite(self::SINGER, self::GOD);
        $this->resources(3, 4, 30);
    }

    protected function tearDown(): void
    {
        if ($this->link?->isTransactionActive()) {
            $this->link->rollBack();
        }
        EffectService::clearCache();
    }

    private function place(int $id, int $x, int $y, int $z = 0, string $type = 'real', string $plan = 'chant_test'): int
    {
        $this->link->insert('coords', compact('x','y','z','plan'));
        $cell = (int)$this->link->lastInsertId();
        $this->link->insert('players', ['id'=>$id, 'name'=>'Test'.$id, 'race'=>'nain', 'player_type'=>$type, 'coords_id'=>$cell]);
        return $cell;
    }

    private function resources(int $a, int $mvt, int $pf): void
    {
        $this->link->update('players', ['pf'=>$pf], ['id'=>self::SINGER]);
        $actor = PlayerFactory::legacy(self::SINGER);
        $actor->get_caracs();
        foreach (compact('a','mvt') as $name=>$value) {
            $this->link->executeStatement('INSERT INTO players_bonus(player_id,name,n) VALUES (?,?,?)
                ON DUPLICATE KEY UPDATE n=VALUES(n)', [self::SINGER,$name,$value-$actor->caracs->$name]);
        }
    }

    private function equipInstrument(string $name, int $player = self::SINGER): void
    {
        $item = \Classes\Item::get_item_by_name($name);
        $item->get_data();
        self::assertSame('instrument', $item->data->type);
        self::assertSame('instrument', $item->data->emplacement);
        $this->link->insert('players_items', ['player_id'=>$player,'item_id'=>$item->id,'n'=>1]);
        $actor = PlayerFactory::legacy($player);
        $actor->get_caracs();
        self::assertSame(\App\Enum\EquipResult::Equip, $actor->equip($item));
    }

    public function testNewInstrumentUsesItsConfiguredBonusAndRechecksItBeforeSpending(): void
    {
        $this->link->insert('items', ['name'=>'flute_test','type'=>'instrument','emplacement'=>'instrument',
            'stats_in_db'=>1,'instrument_bonus'=>'half_faith','text'=>'Une flûte de roseau.']);
        $this->equipInstrument('flute_test');
        $preview = Chant::perform(self::SINGER,self::GOD,true);
        self::assertSame(15, $preview['faith']);
        $this->link->update('items', ['instrument_bonus'=>'intensity'], ['name'=>'flute_test']);
        $this->reject(fn()=>Chant::perform(self::SINGER,self::GOD,true,$preview));
        $new = Chant::perform(self::SINGER,self::GOD,true);
        self::assertSame(30, $new['faith']);
        self::assertSame(5, $new['intensity']);
        $item = \Classes\Item::get_item_by_name('flute_test');
        $data = $item->get_data();
        self::assertSame('Une flûte de roseau.', $data->text);
        self::assertSame(['<span class="tx-bonus">Intensité +1</span>'], \Classes\Item::get_item_carac($data, []));
        $this->link->update('items', ['instrument_bonus'=>''], ['name'=>'flute_test']);
        self::assertSame(4, Chant::perform(self::SINGER,self::GOD,true)['intensity']);
        self::assertSame([], \Classes\Item::get_item_carac(\Classes\Item::get_item_by_name('flute_test')->get_data(), []));
    }

    private function xp(int $player): int
    {
        return (int)$this->link->fetchOne('SELECT xp FROM progression WHERE player_id=?', [$player]);
    }

    public function testChantReadsTheEditedLinearRuleAndIgnoresArtificialIntensity(): void
    {
        $editor = new \App\Service\Action\ActionTypeXpEditService();
        $original = $editor->configForType('divine_chant');
        self::assertSame('linear', $original['mode']);
        try {
            $editor->save('divine_chant', 'linear', ['baseNonZero'=>2,'perAction'=>3,'baseZero'=>20]);
            $this->equipInstrument('aulos');
            $before = $this->xp(self::SINGER);
            $preview = Chant::perform(self::SINGER,self::GOD,true);
            self::assertSame(5, $preview['intensity']);
            $result = Chant::perform(self::SINGER,self::GOD,true,$preview);
            self::assertSame($before + 11, $this->xp(self::SINGER));
            self::assertStringContainsString('Vous gagnez 11 XP', $result['details']);
        } finally {
            $editor->save('divine_chant', $original['mode'], $original['params']);
        }
    }

    public function testAllInstrumentBonusesApplyTogether(): void
    {
        $this->link->update('items', ['instrument_bonus'=>'intensity,radius,free_movement,half_faith,duration'], ['name'=>'aulos']);
        $this->equipInstrument('aulos');
        $this->resources(3,0,15);
        $this->place(908871,2,2);
        $preview = Chant::perform(self::SINGER,self::GOD,true);
        self::assertSame(0, $preview['movement']);
        self::assertSame(15, $preview['faith']);
        self::assertSame(5, $preview['intensity']);
        self::assertSame(2, $preview['radius']);
        self::assertSame(1, $preview['duration']);
        $item = \Classes\Item::get_item_by_name('aulos');
        self::assertCount(5, \Classes\Item::get_item_carac($item->get_data(), []));
        $result = Chant::perform(self::SINGER,self::GOD,true,$preview);
        self::assertSame(0, $result['pf']);
        self::assertStringContainsString('Vous avez dépensé 15 points de foi.', $result['details']);
        self::assertStringNotContainsString(' Mvt.', $result['details']);
        self::assertStringContainsString('Vous gagnez 4 XP', $result['details']);
        $effects = new PlayerEffectService();
        self::assertSame(4, $effects->getEffectValueByPlayerIdByEffectName(908871,Chant::key(self::GOD)));
        self::assertSame(1, $effects->getEffectsByPlayerId(908871)[0]->getEndTime());
    }

    public function testInstrumentCanBeEquippedAndReplacedBeyondTheThreeItemLimit(): void
    {
        $actor = PlayerFactory::legacy(self::SINGER);
        foreach (['tete', 'tronc', 'pieds'] as $slot) {
            $this->link->insert('items', ['name'=>'test_'.$slot, 'type'=>'equipement', 'emplacement'=>$slot]);
            $this->link->insert('players_items', ['player_id'=>self::SINGER, 'item_id'=>$this->link->lastInsertId(),
                'n'=>1, 'equiped'=>$slot]);
        }
        self::assertSame(0, \Classes\Item::get_free_emplacement($actor));
        $this->equipInstrument('carnyx');
        $this->equipInstrument('aulos');
        self::assertCount(4, \Classes\Item::get_equiped_list($actor));
        self::assertSame('aulos', Chant::perform(self::SINGER,self::GOD,true)['instrument']);
        self::assertSame(0, \Classes\Item::get_free_emplacement($actor));
    }

    public function testBrokenInstrumentDoesNotModifyTheChant(): void
    {
        $this->equipInstrument('carnyx');
        self::assertSame(3, \Classes\Item::get_free_emplacement(PlayerFactory::legacy(self::SINGER)));
        $this->link->executeStatement("INSERT INTO players_bonus (player_id,name,n)
            SELECT p.id,'pv',-it.durability_max FROM item_instances i JOIN players p ON p.id=i.entity_id
            JOIN items it ON it.id=i.item_id WHERE p.holder_id=? AND p.slot='instrument'
            ON DUPLICATE KEY UPDATE n=VALUES(n)", [self::SINGER]);
        $preview = Chant::perform(self::SINGER,self::GOD,true);
        self::assertNull($preview['instrument']);
        self::assertSame(30,$preview['faith']);
    }

    public function testInstrumentSwapAndRealCosts(): void
    {
        $this->equipInstrument('carnyx');
        $this->resources(3,4,14);
        $this->reject(fn()=>Chant::perform(self::SINGER,self::GOD,true));
        $this->resources(3,4,15);
        $preview = Chant::perform(self::SINGER,self::GOD,true);
        self::assertSame(15, $preview['faith']);
        self::assertSame(0, Chant::perform(self::SINGER,self::GOD,true,$preview)['pf']);
        $this->resources(1,4,10);
        $old = Chant::perform(self::SINGER,self::GOD,true);
        self::assertSame(5, $old['faith']);
        $this->equipInstrument('phorminx');
        $this->reject(fn()=>Chant::perform(self::SINGER,self::GOD,true,$old));
        $this->resources(1,0,10);
        $preview = Chant::perform(self::SINGER,self::GOD,true);
        self::assertSame(0, $preview['movement']);
        self::assertSame(10, $preview['faith']);
        self::assertCount(1, \Classes\Item::get_equiped_list(self::SINGER));
        Chant::perform(self::SINGER,self::GOD,true,$preview);
        $actor = PlayerFactory::legacy(self::SINGER);
        $actor->get_caracs();
        self::assertSame(0, $actor->getRemaining('a'));
        self::assertSame(0, (int)$actor->data->pf);
    }

    public function testAulosAndCymbaleDoNotStack(): void
    {
        $this->equipInstrument('aulos');
        $this->resources(0,4,30);
        $this->reject(fn()=>Chant::perform(self::SINGER,self::GOD,true));
        $this->resources(3,4,30);
        $preview = Chant::perform(self::SINGER,self::GOD,false);
        self::assertSame(5, $preview['intensity']);
        self::assertSame(30, $preview['faith']);
        Chant::perform(self::SINGER,self::GOD,false,$preview);
        $effects = new PlayerEffectService();
        self::assertSame(5, $effects->getEffectValueByPlayerIdByEffectName(self::SINGER,Chant::key(self::GOD)));
        $this->equipInstrument('cymbale');
        $this->resources(3,4,30);
        $preview = Chant::perform(self::SINGER,self::GOD,false);
        self::assertSame(4, $preview['intensity']);
        self::assertSame(1, $preview['duration']);
        Chant::perform(self::SINGER,self::GOD,false,$preview);
        self::assertSame(1, $effects->getEffectsByPlayerId(self::SINGER)[0]->getEndTime());
    }

    public function testCornemuseIncludesAllFourCornersOnlyOnTheSameLevel(): void
    {
        $this->equipInstrument('cornemuse');
        $effects = new PlayerEffectService();
        $id = 908900;
        for ($x=-2; $x<=2; ++$x) {
            for ($y=-2; $y<=2; ++$y) {
                if ($x || $y) {
                    $this->place($id++, $x, $y);
                }
            }
        }
        $this->equipInstrument('aulos',908900);
        $this->place($id,3,0);
        $this->place($id+1,0,-3);
        $this->place($id+2,1,1,1);
        $preview = Chant::perform(self::SINGER,self::GOD,true);
        self::assertSame(2,$preview['radius']);
        Chant::perform(self::SINGER,self::GOD,true,$preview);
        for ($i=908900; $i<$id+3; ++$i) {
            self::assertSame($i<$id ? 3 : 0, $effects->getEffectValueByPlayerIdByEffectName($i,Chant::key(self::GOD)));
        }
    }

    public function testRevelationsGenerateOnePrivateLogPerReader(): void
    {
        $reader = 908871;
        $this->place($reader, 1, 0);
        $this->link->insert('player_gods', ['player_id'=>$reader,'god_id'=>self::GOD,'affinity'=>$this->threshold]);
        foreach ([1, 2] as $i) {
            $entry = \App\Service\RevelationAdminService::save(self::GOD, 0, [
                'title'=>"Secret $i", 'body'=>'Récit', 'threshold'=>$this->threshold+$i, 'display_order'=>$i,
            ]);
            \App\Service\RevelationAdminService::publish(self::GOD, $entry, true);
        }
        $preview = Chant::perform(self::SINGER,self::GOD,true);
        Chant::perform(self::SINGER,self::GOD,true,$preview);
        self::assertContains('revelation', \Classes\Log::PRIVATE_TYPES);
        $logs = $this->link->fetchAllAssociative("SELECT player_id,target_id,text FROM players_logs
            WHERE type='revelation' AND player_id IN (?,?) ORDER BY player_id", [self::SINGER,$reader]);
        self::assertCount(2, $logs);
        self::assertSame(array_column($logs,'player_id'), array_column($logs,'target_id'));
        self::assertStringContainsString('2 nouvelles révélations', $logs[0]['text']);
        self::assertStringContainsString('Une nouvelle révélation', $logs[1]['text']);
        foreach ([self::SINGER, $reader] as $id) {
            $viewer = PlayerFactory::legacy($id);
            $viewer->getCoords();
            $events = array_filter(\Classes\Log::get($viewer), static fn($row) => $row->type === 'revelation');
            self::assertSame([$id], array_map('intval', array_column($events, 'player_id')));
        }
    }

    private function reject(callable $attempt): void
    {
        try {
            $attempt();
            self::fail('Le chant aurait dû être refusé.');
        } catch (DomainException $e) {
            self::assertNotEmpty($e->getMessage());
        }
    }

    public function testZoneCostsAffinityAndReplacement(): void
    {
        $effects = new PlayerEffectService();
        $name = Chant::key(self::GOD);
        $old = Chant::key(self::OTHER);
        $cells = [];
        foreach ([[-1,-1],[0,-1],[1,-1],[-1,0],[1,0],[-1,1],[0,1],[1,1]] as $i=>[$x,$y]) {
            $id = 908850+$i;
            $cells[] = $this->place($id,$x,$y,0,$i===0 ? 'npc' : 'real');
            if ($i < 3) {
                $this->link->insert('player_gods',['player_id'=>$id,'god_id'=>self::GOD,'affinity'=>[1,-1,0][$i]]);
            }
        }
        $this->link->insert('player_gods',['player_id'=>908850,'god_id'=>self::OTHER,'affinity'=>12]);
        $this->place(908858,2,0);
        $this->place(908859,0,0,1);
        $this->place(908860,0,0,0,'real','elsewhere');
        $this->place(908861,1,1,0,'building','buildings');
        $this->place(908862,3,0);
        foreach ([908861,908862] as $id) {
            foreach ([0,1] as $i) {
                $this->link->insert('entity_cells',['player_id'=>$id,'coords_id'=>$cells[$i],'plan'=>'chant_test','x'=>$i-1,'y'=>-1]);
            }
        }
        $effects->addEffectByPlayerId(908850,$name,6,9,false);
        $effects->addEffectByPlayerId(908851,$old,7,10,false);
        $effects->addEffectByPlayerId(908851,'feu',2,1,false);
        $preview = Chant::perform(self::SINGER,self::GOD,true);
        self::assertSame(4, $preview['intensity']);
        $before = $this->xp(self::SINGER);
        $neighbor = $this->xp(908850);
        SimulationGuard::run(fn()=>Chant::perform(self::SINGER,self::GOD,true,$preview));
        self::assertSame($before, $this->xp(self::SINGER));
        self::assertSame([], $effects->getEffectsByPlayerId(self::SINGER));
        Chant::perform(self::SINGER,self::GOD,true,$preview);
        $scores = PantheonService::cards(self::SINGER);
        self::assertSame($this->threshold+5, (int)$scores[self::GOD]['affinity']);
        self::assertSame($this->threshold-2, (int)$scores[self::OTHER]['affinity']);
        self::assertSame(2, (int)PantheonService::cards(908850)[self::GOD]['affinity']);
        self::assertSame(12, (int)PantheonService::cards(908850)[self::OTHER]['affinity']);
        self::assertSame(0, (int)PantheonService::cards(908851)[self::GOD]['affinity']);
        self::assertSame(1, (int)PantheonService::cards(908852)[self::GOD]['affinity']);
        self::assertSame([], PantheonService::cards(908862));
        self::assertSame(1, (int)$this->link->fetchOne(
            'SELECT penalty FROM pending_god_penalties WHERE player_id=908862 AND god_id=?', [self::GOD]));
        self::assertSame(0, (int)$this->link->fetchOne(
            'SELECT COUNT(*) FROM pending_god_penalties WHERE player_id BETWEEN 908858 AND 908861'));
        foreach ([4,2,3,3,3,3,3,3,0,0,0,0,3] as $i=>$value) {
            self::assertSame($value, $effects->getEffectValueByPlayerIdByEffectName(908850+$i,$name));
        }
        self::assertFalse($effects->hasEffectByPlayerIdByEffectName(908851,$old));
        self::assertTrue($effects->hasEffectByPlayerIdByEffectName(908851,'feu'));
        self::assertSame(0,$effects->getEffectsByPlayerId(908850)[0]->getEndTime());
        $actor = PlayerFactory::legacy(self::SINGER);
        $actor->get_caracs();
        self::assertSame(0,$actor->getRemaining('a'));
        self::assertSame(0,$actor->getRemaining('mvt'));
        self::assertSame(0,(int)$actor->data->pf);
        self::assertSame(4,$actor->getEffectValue($name));
        $logs = $this->link->fetchAllAssociative(
            "SELECT text, hiddenText FROM players_logs WHERE player_id=? AND type='action'", [self::SINGER]
        );
        self::assertCount(1, $logs);
        self::assertSame('Test908870 a chanté le chant divin de Test-908870.', $logs[0]['text']);
        $witness = PlayerFactory::legacy(908851);
        $witness->getCoords();
        Log::put($witness, $witness, 'Déplacement', 'move', '', time()-60);
        Log::setPlanReader(static fn() => (object)['player_visibility'=>true]);
        $read = static function (\Classes\Player $viewer, string $mode): string {
            $events = array_values(array_filter(Log::get($viewer, THREE_DAYS, $mode),
                static fn($row) => $row->type === 'action' && (int)$row->player_id === self::SINGER));
            self::assertCount(1, $events);
            self::assertStringNotContainsString('data-self', $events[0]->hiddenText);
            return $events[0]->hiddenText;
        };
        try {
            $details = $read($actor, 'light');
            self::assertSame($details, $read($actor, ''));
            $public = $read($witness, 'light');
            self::assertSame($public, $read($witness, ''));
            self::assertStringNotContainsString('Vous', $public);
            self::assertSame(str_replace(['Vous avez dépensé', 'Vous gagnez'],
                ['Test908870 a dépensé', 'Test908870 gagne'], $details), $public);
        } finally {
            Log::setPlanReader(null);
        }
        self::assertStringStartsWith(\App\View\ActionResultsView::SUCCESS_HEADER, $details);
        self::assertSame($before + 4, $this->xp(self::SINGER));
        self::assertSame($neighbor, $this->xp(908850));
        self::assertStringContainsString('Vous avez dépensé 3 A.', $details);
        self::assertStringContainsString('Vous avez dépensé 4 Mvt.', $details);
        self::assertStringContainsString('Vous avez dépensé 30 points de foi.', $details);
        self::assertSame(1, substr_count($details, 'Vous gagnez 4 XP'));
        self::assertSame(10, substr_count($details, 'fai-s-music'));
        self::assertSame(1, substr_count($details, 'Test908862 pour'));
        self::assertStringNotContainsString('Test908861 pour', $details);
        self::assertStringContainsString('(x4) est appliqué à Test908870 pour 0 tours.', $details);
        self::assertStringContainsString('(x2) est appliqué à Test908851 pour 0 tours.', $details);
        $this->reject(fn()=>Chant::perform(self::SINGER,self::GOD,true,$preview));
        self::assertSame($before + 4, $this->xp(self::SINGER));
        $actor->purge_effects();
        self::assertSame([], $actor->getEffects());
    }

    public function testHarmfulPortraitAtZeroAndPurge(): void
    {
        $this->resources(1,4,10);
        $this->place(908850,1,1);
        $this->link->insert('player_gods',['player_id'=>908850,'god_id'=>self::OTHER,'affinity'=>-1]);
        CultService::configure(self::OTHER,null,'#123456',['nature'=>'harmful','duration'=>'2','description'=>'Écho.']);
        $effects = new PlayerEffectService();
        $effects->addEffectByPlayerId(self::SINGER,Chant::key(self::GOD),5,7,false);
        $preview = Chant::perform(self::SINGER,self::OTHER,false);
        $result = Chant::perform(self::SINGER,self::OTHER,false,$preview);
        self::assertStringContainsString('Vous gagnez 2 XP', $result['details']);
        self::assertStringContainsString('(x0) est appliqué à Test908870 pour 2 tours.', $result['details']);
        self::assertStringContainsString('(x2) est appliqué à Test908850 pour 2 tours.', $result['details']);
        self::assertSame(self::GOD,PantheonService::preferred(self::SINGER));
        self::assertSame($this->threshold+5, (int)PantheonService::cards(self::SINGER)[self::OTHER]['affinity']);
        self::assertSame(0, (int)PantheonService::cards(908850)[self::OTHER]['affinity']);
        $name = Chant::key(self::OTHER);
        $actor = PlayerFactory::legacy(self::SINGER);
        $actor->get_data();
        self::assertCount(1,$actor->getEffects());
        self::assertSame($name,$actor->getEffects()[0]->getName());
        self::assertSame(0,$actor->getEffects()[0]->getValue());
        self::assertSame('Chant (Test'.self::OTHER.') (0) : Écho.',(new EffectService())->summary($name,0));
        $purge = (new PurgeOutcomeInstruction())->setParameters(['intensity'=>1]);
        $purge->execute($actor,$actor,new ConditionObject());
        self::assertCount(0,$actor->getEffects());
        $neighbor = PlayerFactory::legacy(908850);
        $neighbor->get_data();
        self::assertSame(2,$neighbor->getEffectValue($name));
        $purge->execute($neighbor,$neighbor,new ConditionObject());
        self::assertSame(1,$neighbor->getEffectValue($name));
        self::assertSame(2,$neighbor->getEffects()[0]->getEndTime());
        $purge->execute($neighbor,$neighbor,new ConditionObject());
        self::assertCount(0,$neighbor->getEffects());
    }

    public function testCustomChantGainsAndDelayedDiscovery(): void
    {
        $db = $this->link;
        $settings = ['chant_gain'=>8,'chant_others'=>-3,'chant_received'=>2] + PantheonSettingsService::all();
        PantheonSettingsService::save($settings, true);
        $this->place(908850,1,1);
        $this->place(908851,0,1);
        $db->insert('player_gods',['player_id'=>908851,'god_id'=>self::GOD,'affinity'=>-1]);
        $db->insert('coords',['plan'=>'chant_test','x'=>5,'y'=>5,'z'=>0]);
        $db->insert('players',['id'=>908852,'name'=>'Temple','race'=>'temenos',
            'player_type'=>'building','coords_id'=>$db->lastInsertId()]);
        $db->insert('buildings',['player_id'=>908852]);
        CultService::configure(self::GOD,908852,'#123456');
        foreach ([1,2] as $round) {
            $this->resources(1,4,10);
            $preview = Chant::perform(self::SINGER,self::GOD,true);
            Chant::perform(self::SINGER,self::GOD,true,$preview);
            self::assertSame([], PantheonService::cards(908850));
            self::assertSame(0, PantheonService::preferred(908850));
            self::assertSame(2*$round, (int)$db->fetchOne(
                'SELECT penalty FROM pending_god_penalties WHERE player_id=908850 AND god_id=?', [self::GOD]));
            self::assertSame($round === 1 ? 0 : 2,
                (new PlayerEffectService())->getEffectValueByPlayerIdByEffectName(908851,Chant::key(self::GOD)));
            self::assertSame(-1+2*$round, (int)PantheonService::cards(908851)[self::GOD]['affinity']);
        }
        $scores = PantheonService::cards(self::SINGER);
        self::assertSame($this->threshold+16, (int)$scores[self::GOD]['affinity']);
        self::assertSame($this->threshold-6, (int)$scores[self::OTHER]['affinity']);
        self::assertStringContainsString('affinité en attente +4', PantheonService::discover(908850,908852));
        self::assertSame(9, (int)PantheonService::cards(908850)[self::GOD]['affinity']);
        self::assertSame(9, (int)$db->fetchOne(
            'SELECT max_affinity FROM player_gods WHERE player_id=908850 AND god_id=?', [self::GOD]));
        self::assertFalse($db->fetchOne('SELECT penalty FROM pending_god_penalties WHERE player_id=908850'));
    }

    public function testPendingGainsAndPenaltiesShareOneBoundedBalance(): void
    {
        $this->place(908850,1,1);
        $settings = ['chant_received'=>1200] + PantheonSettingsService::all();
        PantheonSettingsService::save($settings, true);
        $balance = fn() => (int)$this->link->fetchOne(
            'SELECT penalty FROM pending_god_penalties WHERE player_id=908850 AND god_id=?', [self::GOD]);
        PantheonService::vary(908850,self::GOD,'destruction');
        PantheonService::vary(908850,self::GOD,'chant_received');
        self::assertSame(1000, $balance());
        PantheonSettingsService::save(['cap'=>500] + $settings, true);
        self::assertSame(500, $balance());
        PantheonService::vary(908850,self::GOD,'destruction');
        self::assertSame(425, $balance());
        self::assertSame([], PantheonService::cards(908850));
    }

    public function testRefusalsAndRevalidation(): void
    {
        $preview = Chant::perform(self::SINGER,self::GOD,true);
        foreach ([[0,4,30],[3,3,30],[3,4,29],[2,4,30]] as [$a,$mvt,$pf]) {
            $this->resources($a,$mvt,$pf);
            $this->reject(fn()=>Chant::perform(self::SINGER,self::GOD,true,$preview));
            self::assertSame($pf,(int)$this->link->fetchOne('SELECT pf FROM players WHERE id=?',[self::SINGER]));
        }
        $this->resources(3,4,30);
        PantheonService::favorite(self::SINGER,self::OTHER);
        $this->reject(fn()=>Chant::perform(self::SINGER,self::GOD,true,$preview));
        $this->reject(fn()=>Chant::perform(self::SINGER,-9999999,false));
        PantheonService::favorite(self::SINGER,self::GOD);
        $this->link->update('player_gods',['affinity'=>$this->threshold-1],['player_id'=>self::SINGER,'god_id'=>self::GOD]);
        $this->reject(fn()=>Chant::perform(self::SINGER,self::GOD,true,$preview));
        self::assertSame($this->threshold-1, (int)PantheonService::cards(self::SINGER)[self::GOD]['affinity']);
        self::assertSame($this->threshold, (int)PantheonService::cards(self::SINGER)[self::OTHER]['affinity']);
        self::assertSame([], (new PlayerEffectService())->getEffectsByPlayerId(self::SINGER));
    }
}
