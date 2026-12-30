<?php

namespace Tests\Various;

use App\Module\Module;
use App\Module\Modules;
use App\Monster\Carcasses;
use App\Monster\MonsterCatalog;
use App\Monster\MonsterLife;
use App\Monster\MonsterMind;
use App\Monster\MonsterRepository;
use App\Monster\MonsterSenses;
use App\Monster\MonsterSpawn;
use App\Monster\MonsterTurns;
use App\Monster\State;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\BiomeEvents;
use App\Service\Map\BiomeGrowthService;
use App\Service\Map\CharacterMoveService;
use App\Service\PlayerService;
use App\Board\CellObserver;
use App\Board\EntityReader;
use App\Board\Sight;
use App\Service\Action\ActionRunResult;
use App\Service\Action\ActionRunService;
use App\Service\Map\Step\StepRequest;
use App\Service\Map\Step\StepService;
use App\Service\Map\Step\StepStatus;
use App\ReadModel\MonsterSigns;
use App\View\Observe\MonsterMarkView;
use App\View\Entity\EntityParts;
use App\ReadModel\EntityProfile;
use Classes\Player;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\BundleFixtures;
use Tests\Support\PlanFixtureTrait;

/** Monsters on a bare field of 13 × 13 cells. */
class MonsterPlayTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'plan_test_monstres';
    private const SIDE = 6;
    private const HOUR = 3600;

    private MonsterRepository $monsters;

    /** Shared rows some tests change, by table, with their key */
    private const SHARED = ['items' => 'id', 'admin_settings' => 'name', 'cooking_ingredients' => 'item_id', 'monster_types' => 'race_id'];

    /** @var array<string, array<int|string, array<string, mixed>>> those rows as they were, by table and key */
    private array $shared = [];

    protected function setUp(): void
    {
        parent::setUp();
        BundleFixtures::load('monsters');
        foreach (self::SHARED as $table => $key) {
            $this->shared[$table] = $this->rowsOf($table, $key);
        }
        $this->purgePlan($this->link, self::PLAN);
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN]);
        foreach (range(-self::SIDE, self::SIDE) as $x) {
            foreach (range(-self::SIDE, self::SIDE) as $y) {
                $this->link->insert('map_tiles', ['name' => 'herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, $x, $y)]);
            }
        }
        Modules::force(Module::Biomes, true);
        Modules::force(Module::Monsters, true);
        $this->monsters = new MonsterRepository($this->link);
    }

    protected function tearDown(): void
    {
        Modules::reset();
        foreach ($this->shared as $table => $before) {
            $key = self::SHARED[$table];
            $now = $this->rowsOf($table, $key);
            foreach (array_diff_key($now, $before) as $added) {
                $this->link->delete($table, [$key => $added[$key]]);
            }
            foreach ($before as $id => $row) {
                if ($row !== ($now[$id] ?? null)) {
                    $this->link->update($table, $row, [$key => $row[$key]]);
                }
            }
        }
        parent::tearDown();
        $db = \App\Factory\EntityManagerFactory::getEntityManager()->getConnection();
        $this->purgePlan($db, self::PLAN);
        $db->executeStatement("DELETE FROM biome_types WHERE name = 'test_monstres_foret'");
        $db->executeStatement('UPDATE monster_types SET carcass = NULL');
    }

    /** @return array<int|string, array<string, mixed>> */
    private function rowsOf(string $table, string $key): array
    {
        return array_column($this->link->fetchAllAssociative("SELECT * FROM {$table}"), null, $key);
    }

    public function testItSpotsThenWaitsBeforeBiting(): void
    {
        $player = $this->playerAt(2, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $this->spendActions($spider);

        $said = $this->senses()->playerStepped($player);

        $this->assertSame(['Araignée géante vous a repéré et se rapproche, à l\'ouest !'], $said);
        $this->assertSame(1, $this->distance($spider, $player), 'it came closer at once');
        $this->assertSame(State::Hunting, $this->monsters->find($spider)->state);
        $this->assertSame(['Araignée géante vous guette, tout près.'], $this->senses()->playerStepped($player), 'it waits beside the player');
        $this->assertSame([], $this->senses()->playerStepped($player), 'told once');

        $now = time();
        $this->play($spider, $now);
        $this->assertSame(0, $this->attacksOn($player), 'three hours have not passed');

        $wakesAt = (int) $this->link->fetchOne('SELECT next_turn_time FROM turns WHERE player_id = ?', [$spider]);
        $this->assertEqualsWithDelta($now + 3 * self::HOUR, $wakesAt, 5, 'its turn waits for the end of the delay');

        (new MonsterTurns($this->monsters))->play($spider, $wakesAt);
        $this->assertTrue($this->senses()->isSpared((int) $player->id), 'nobody else hunts someone just bitten');
        $this->assertGreaterThan(0, $this->attacksOn($player));
        $this->assertMatchesRegularExpression('/^Araignée géante vous (mord|attaque)/', (string) $this->link->fetchOne(
            "SELECT text FROM players_logs WHERE player_id = ? AND type = 'monster' ORDER BY id DESC LIMIT 1",
            [$player->id]
        ), 'one line in the victim\'s journal');
    }

    public function testItLeavesAPlayerWhoDidNotComeBack(): void
    {
        $player = $this->playerAt(1, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $this->spendActions($spider);
        $this->senses()->playerStepped($player);
        $later = time() + 30 * self::HOUR;

        $this->play($spider, $later);

        $this->assertSame(0, $this->attacksOn($player));
        $this->assertNull($this->monsters->find($spider)->targetId);
    }

    public function testAnAttackIsAnsweredOnceEvenByAnAbsentPlayersPrey(): void
    {
        $player = $this->playerAt(1, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $this->wake($spider);
        $this->senses()->attackedBy($spider, $player);
        $later = time() + 30 * self::HOUR;

        $this->play($spider, $later);
        $this->assertSame(1, $this->attacksOn($player), 'its answer');

        $this->play($spider, $later + 18 * self::HOUR);
        $this->assertSame(1, $this->attacksOn($player), 'then it leaves');
    }

    public function testDuringTheRespiteAMonsterOnlyWatchesWhoeverWalksUpToIt(): void
    {
        $player = $this->playerAt(2, 0);
        $biter = $this->monsterAt('loup', 20, 20);
        $bear = $this->monsterAt('ours', 0, 0);
        $this->monsters->recordAttack((int) $player->id, $biter, time());

        $this->assertSame(['Ours vous suit des yeux, à l\'ouest, sans approcher pour l\'instant.'], $this->senses()->playerStepped($player));
        $this->assertSame(State::Watching, $this->monsters->find($bear)->state);
        $this->assertSame(1, $this->attacksOn($player), 'it does not strike');
        $this->assertSame([], $this->senses()->playerStepped($player), 'told once');

        (new CharacterMoveService($this->link))->move((int) $player->id, $this->coordsIdOn(self::PLAN, 1, 0), BiomeEvents::None);
        $player = new Player($player->id);
        $this->senses()->playerActed($player, $bear);
        $this->assertSame(State::Hunting, $this->monsters->find($bear)->state, 'attacked, it answers all the same');
        $this->assertSame(2, $this->attacksOn($player));
    }

    public function testTheRespiteDoesNotCoverWhoeverStaysBesideAFierceOne(): void
    {
        $player = $this->playerAt(1, 0);
        $bear = $this->monsterAt('ours', 0, 0);
        $this->monsters->recordAttack((int) $player->id, $this->monsterAt('loup', 20, 20), time());
        $this->senses()->playerStepped($player);

        $this->assertSame(['Ours gronde : reculez, ou il attaque !'], $this->senses()->playerStepped($player));
        $this->assertSame(1, $this->attacksOn($player), 'warned first');
        $this->senses()->playerStepped($player);
        $this->assertSame(State::Hunting, $this->monsters->find($bear)->state);
        $this->senses()->playerStepped($player);
        $this->assertSame(2, $this->attacksOn($player));
    }

    public function testTheRespiteDoesNotCoverWhoeverSleepsBesideAFierceOne(): void
    {
        $player = $this->playerAt(1, 0);
        $bear = $this->monsterAt('ours', 0, 0);
        $this->monsters->recordAttack((int) $player->id, $this->monsterAt('loup', 20, 20), time());

        $this->play($bear, time());

        $this->assertSame(State::Hunting, $this->monsters->find($bear)->state);
    }

    public function testAWatchingPackSaysSoOnceAndHuntsWhenTheRespiteEnds(): void
    {
        $player = $this->playerAt(2, 0);
        $biter = $this->monsterAt('ours', 20, 20);
        $pack = [$this->monsterAt('loup', 0, 0), $this->monsterAt('loup', 0, 1), $this->monsterAt('loup', 1, 1)];
        $this->monsters->recordAttack((int) $player->id, $biter, time());

        $this->assertCount(1, $this->senses()->playerStepped($player));
        foreach ($pack as $wolf) {
            $this->assertSame(State::Watching, $this->monsters->find($wolf)->state);
        }

        $this->play($pack[0], time());
        $this->assertNotSame(State::Watching, $this->monsters->find($pack[0])->state, 'its own turn goes on as usual');

        $this->link->update('monster_attacks', ['attacked_at' => time() - 60 * self::HOUR], ['player_id' => $player->id]);
        $this->senses()->playerStepped($player);
        $this->assertSame(State::Hunting, $this->monsters->find($pack[1])->state, 'the respite is over');
    }

    public function testDuringTheRespiteASleeperStaysAsleepAndATimidOneRuns(): void
    {
        $player = $this->playerAt(1, 0);
        $biter = $this->monsterAt('loup', 20, 20);
        $spider = $this->monsterAt('araignee', 0, 0);
        $boar = $this->monsterAt('sanglier', 3, 0);
        $this->monsters->recordAttack((int) $player->id, $biter, time());

        $said = $this->senses()->playerStepped($player);

        $this->assertContains('Araignée géante ouvre un œil, puis se rendort.', $said);
        $this->assertSame(State::Asleep, $this->monsters->find($spider)->state);
        $this->assertSame(State::Fleeing, $this->monsters->find($boar)->state);
    }

    public function testAHunterThatWaitsBesideThePlayerSaysSoOnce(): void
    {
        $player = $this->playerAt(1, 0);
        $bear = $this->monsterAt('ours', 0, 0);
        $this->spendActions($bear);
        $this->senses()->spot($this->monsters->find($bear), $player);

        $this->assertSame(['Ours vous guette, tout près.'], $this->senses()->playerActed($player));
        $this->assertSame([], $this->senses()->playerActed($player), 'told once');
        $this->assertSame(0, $this->attacksOn($player));
    }

    public function testAHunterHeldByTheLimitsWarnsOnItsOwnTurn(): void
    {
        $player = $this->playerAt(1, 0);
        $wolf = $this->monsterAt('loup', 20, 20);
        $bear = $this->monsterAt('ours', 0, 0);
        $this->spendActions($bear);
        $this->senses()->spot($this->monsters->find($bear), $player);
        $this->link->update('monsters', ['spotted_at' => time() - 5 * self::HOUR], ['player_id' => $bear]);
        foreach (range(1, 4) as $ignored) {
            $this->monsters->recordAttack((int) $player->id, $wolf, time());
        }

        $this->play($bear, time());

        $this->assertSame(4, $this->attacksOn($player), 'the player had enough for now');
        $this->assertSame('Ours vous guette, tout près.', $this->link->fetchOne(
            "SELECT text FROM players_logs WHERE player_id = ? AND type = 'monster' ORDER BY id DESC LIMIT 1",
            [$player->id]
        ));
    }

    public function testItsNextTurnIsAFullTurnAway(): void
    {
        $spider = $this->monsterAt('araignee', 0, 0);
        $now = time();
        $this->link->update('turns', ['next_turn_time' => $now - 100 * self::HOUR], ['player_id' => $spider]);

        (new MonsterTurns($this->monsters))->play($spider, $now);

        $this->assertSame($now + 18 * self::HOUR, (int) $this->link->fetchOne('SELECT next_turn_time FROM turns WHERE player_id = ?', [$spider]));
    }

    public function testAFewHoursLateIsNotAway(): void
    {
        $player = $this->playerAt(1, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $this->spendActions($spider);
        $this->senses()->playerStepped($player);

        // The player's turn is due in 12 hours: two hours late
        $this->play($spider, time() + 14 * self::HOUR);

        $this->assertSame(2, $this->attacksOn($player));
    }

    public function testASpiderStaysAroundItsLair(): void
    {
        $spider = $this->monsters->find($this->monsterAt('araignee', 0, 0));

        $this->assertSame(1, $this->monsters->distanceToTerritory($spider, 4, 0, 1));
        $this->assertNull($this->monsters->distanceToTerritory($spider, 5, 0, 1));
    }

    public function testAnAttackedMonsterDoesNotWait(): void
    {
        $player = $this->playerAt(1, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $this->wake($spider);

        $this->senses()->attackedBy($spider, $player);
        $this->play($spider, time());

        $this->assertSame(1, $this->attacksOn($player), 'at once');
    }

    public function testAFourthMonsterWaitsItsTurn(): void
    {
        $player = $this->playerAt(0, 0);
        $now = time();
        $this->link->executeStatement('UPDATE players_bonus SET n = 0 WHERE player_id = ?', [$player->id]);
        foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$x, $y]) {
            $spider = $this->monsterAt('araignee', $x, $y);
            $monster = $this->monsters->find($spider);
            $this->senses()->spot($monster, $player);
            $this->link->update('monsters', ['spotted_at' => $now - 5 * self::HOUR, 'state' => 'chasse'], ['player_id' => $spider]);
            $this->link->insert('players_bonus', ['player_id' => $spider, 'name' => 'a', 'n' => 0]);
            $this->play($spider, $now);
        }

        $attacks = $this->monsters->attacksOn((int) $player->id, $now - self::HOUR);
        $this->assertLessThanOrEqual(3, count($attacks['attackers']));
        $this->assertLessThanOrEqual(4, $attacks['attacks']);
    }

    public function testAPackSharesItsPreyAndIsBolderThanOneWolf(): void
    {
        $player = $this->playerAt(3, 0);
        $first = $this->monsterAt('loup', 0, 0);
        $this->senses()->spot($this->monsters->find($first), $player);
        $balanceAlone = $this->mind()->balance($this->monsters->find($first));

        $second = $this->monsterAt('loup', 0, 1);
        $third = $this->monsterAt('loup', 0, 2);
        $this->senses()->spot($this->monsters->find($first), $player);

        $this->assertGreaterThan(2 * $balanceAlone, $this->mind()->balance($this->monsters->find($first)));
        foreach ([$second, $third] as $ally) {
            $this->assertSame((int) $player->id, $this->monsters->find($ally)->targetId);
        }
    }

    public function testAHuntComesToAnEnd(): void
    {
        $player = $this->playerAt(1, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $this->spendActions($spider);
        $this->senses()->playerStepped($player);
        $this->link->update('monsters', ['spotted_at' => time() - 40 * self::HOUR], ['player_id' => $spider]);

        $this->play($spider, time());

        $this->assertSame(0, $this->attacksOn($player));
        $this->assertFalse($this->monsters->find($spider)->state->hasTarget());
    }

    public function testTheFireKeepsBeastsAway(): void
    {
        (new MonsterCatalog($this->link))->saveFires([['name' => 'torche_sol', 'kind' => MonsterCatalog::BUILDING, 'reach' => '1']]);
        $player = $this->playerAt(1, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $this->createdPlayerIds[] = (new \App\Service\BuildingService())->place('torche_sol', $this->tile(2, 0, self::PLAN), null, '');
        $this->senses()->playerStepped($player);

        $keeps = (new \App\Monster\MonsterRules())->get(\App\Monster\MonsterRules::FIRE_DISTANCE);
        $fromFire = fn (): int => \App\Monster\Terrain::gap((int) (new Player($spider))->getCoords()->x, (int) (new Player($spider))->getCoords()->y, 2, 0);
        $this->play($spider, time() + 4 * self::HOUR);
        $this->play($spider, time() + 5 * self::HOUR);
        $this->assertSame(0, $this->attacksOn($player));
        $this->assertGreaterThan($keeps + 1, $fromFire(), 'nobody steps out, strikes it and steps back');
        $this->assertStringContainsString('RPGAwesome', MonsterMarkView::onBoard('players1', 0, 0, MonsterSigns::statesOn(self::PLAN)[$spider]));

        // The player walks out of the light: it does not come during their turn, only during its own
        (new CharacterMoveService($this->link))->move((int) $player->id, $this->coordsIdOn(self::PLAN, 2, 3), BiomeEvents::None);
        $player = new Player($player->id);
        $this->senses()->playerStepped($player);
        $this->assertGreaterThan($keeps + 1, $fromFire());
        $this->assertSame(0, $this->attacksOn($player));
        foreach ([6, 10, 14] as $hours) {
            $this->play($spider, time() + $hours * self::HOUR);
        }
        $this->assertGreaterThan(0, $this->attacksOn($player));
    }

    public function testStruckFromBesideAFireItAnswersThenBacksOff(): void
    {
        (new MonsterCatalog($this->link))->saveFires([['name' => 'torche_sol', 'kind' => MonsterCatalog::BUILDING, 'reach' => '1']]);
        $player = $this->playerAt(1, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $this->createdPlayerIds[] = (new \App\Service\BuildingService())->place('torche_sol', $this->tile(2, 0, self::PLAN), null, '');
        $this->wake($spider);

        $said = $this->senses()->attackedBy($spider, $player);

        $this->assertSame(1, $this->attacksOn($player));
        $this->assertGreaterThan(1, $this->distance($spider, $player), 'one blow, not a second one');
        $this->assertStringContainsString('tenu à distance par le feu', $said[count($said) - 1]);
    }

    public function testOneThatDoesNotFearFireSaysSo(): void
    {
        (new MonsterCatalog($this->link))->saveFires([['name' => 'torche_sol', 'kind' => MonsterCatalog::BUILDING, 'reach' => '1']]);
        $player = $this->playerAt(1, 0);
        $bear = $this->monsterAt('ours', 0, 0);
        $this->spendActions($bear);
        $this->createdPlayerIds[] = (new \App\Service\BuildingService())->place('torche_sol', $this->tile(2, 0, self::PLAN), null, '');
        $this->senses()->spot($this->monsters->find($bear), $player);

        $this->assertSame(['Ours vous guette, tout près, sans craindre le feu.'], $this->senses()->playerActed($player));
    }

    public function testStrikingOneOfAPackRousesTheOthersEvenOnceItIsDead(): void
    {
        $player = $this->playerAt(1, 0);
        $biter = $this->monsterAt('ours', 20, 20);
        [$victim, $other] = [$this->monsterAt('loup', 0, 0), $this->monsterAt('loup', 0, 1)];
        $this->monsters->recordAttack((int) $player->id, $biter, time());
        $this->senses()->playerStepped($player);
        $this->assertSame(State::Watching, $this->monsters->find($other)->state);
        $dead = new Player($victim);
        $dead->get_data();
        (new MonsterLife($this->link))->die($dead);

        $this->senses()->playerActed($player, $victim);

        $this->assertTrue($this->monsters->find($other)->state->hasTarget(), 'respite or not');
    }

    public function testATorchProtectsWhoWearsItNotWhoCarriesIt(): void
    {
        (new MonsterCatalog($this->link))->saveFires([['name' => 'torche', 'kind' => MonsterCatalog::WORN]]);
        $player = $this->playerAt(1, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $torch = (int) $this->link->fetchOne("SELECT MIN(id) FROM items WHERE name = 'torche'");
        \Classes\Item::get_item_by_name('torche')->add_item($player, 1);
        $worn = fn (string $slot): int => (int) $this->link->update('players_items', ['equiped' => $slot], ['player_id' => $player->id, 'item_id' => $torch]);
        $this->assertSame(1, $worn('main1'));
        $this->senses()->playerStepped($player);

        $this->play($spider, time() + 4 * self::HOUR);
        $this->assertSame(0, $this->attacksOn($player));

        $worn('');
        // The torch drove it away: it comes back first
        foreach ([5, 9, 13] as $hours) {
            $this->play($spider, time() + $hours * self::HOUR);
        }
        $this->assertGreaterThan(0, $this->attacksOn($player), 'in the bag, it protects nobody');
    }

    public function testTheListOfFiresTravelsAndRefusesWhatDoesNotExist(): void
    {
        $catalog = new MonsterCatalog($this->link);
        $catalog->saveFires([
            ['name' => 'torche', 'kind' => MonsterCatalog::WORN, 'reach' => '3'],
            ['name' => 'torche_sol', 'kind' => MonsterCatalog::BUILDING, 'reach' => '2'],
            ['name' => '', 'kind' => MonsterCatalog::BUILDING, 'reach' => ''],
        ]);
        $fires = [['name' => 'torche_sol', 'kind' => MonsterCatalog::BUILDING, 'reach' => 2], ['name' => 'torche', 'kind' => MonsterCatalog::WORN, 'reach' => 0]];
        $this->assertSame($fires, $catalog->fires());
        $this->assertSame($fires, array_column((new \App\Service\ImportExport\MonsterExporter())->exportAll(), 'lines', 'name')['monster_fires']);

        $this->expectException(\InvalidArgumentException::class);
        $catalog->saveFires([['name' => 'torche', 'kind' => MonsterCatalog::BUILDING, 'reach' => '1']]);
    }

    public function testAPackRaisesOneAlert(): void
    {
        $player = $this->playerAt(3, 0);
        $this->link->executeStatement('INSERT INTO players_bonus (player_id, name, n) VALUES (?, "pv", -45)', [$player->id]);
        $this->monsterAt('loup', 0, 0);
        $this->monsterAt('loup', 0, 1);

        $said = $this->senses()->playerStepped(new Player($player->id));

        $this->assertCount(1, array_filter($said, static fn (string $line): bool => str_contains($line, 'repéré')));
        $this->assertStringStartsWith('Loup (avec 1 autre) vous a repéré', $said[0]);
    }

    public function testOneOutOfSightIsHeardNotNamed(): void
    {
        // Further than anyone of rank 1 sees
        $player = $this->playerAt(12, 0);
        $boar = $this->monsterAt('sanglier', 0, 0);
        $monster = $this->monsters->find($boar);
        $monster->state = State::Fleeing;
        $monster->targetId = (int) $player->id;
        $voice = new \App\Monster\MonsterVoice($this->monsters);

        $this->assertSame('Quelque chose s\'enfuit, à l\'ouest.', $voice->spotted($monster, $player, 0, true, false, false, time() - self::HOUR));
        $this->assertSame([(int) $player->id], array_map(intval(...), $this->link->fetchFirstColumn("SELECT target_id FROM players_logs WHERE player_id = ? AND type = 'monster'", [$player->id])), 'no link to it');
        $this->assertNull($voice->spotted($monster, $player, 0, true, false, false, time() - self::HOUR), 'heard once');

        // Seen before it ran, then after it: it has a name, and keeps it
        $monster->cameFrom = [11, 0];
        $this->assertSame('Sanglier fait demi-tour et rentre chez lui.', $voice->turnsBack($monster));
        $monster->cameFrom = null;
        $this->assertSame('Sanglier fait demi-tour et rentre chez lui.', $voice->turnsBack($monster));
    }

    public function testAHunterTurnsOnWhoeverComesBesideItOnceATurn(): void
    {
        $prey = $this->playerAt(4, 0);
        $troll = $this->monsterAt('troll', 0, 0);
        $this->hunts($troll, $prey);
        $follower = $this->playerAt(1, 0);

        $this->assertStringContainsString('Troll vous a repéré', $this->senses()->playerStepped($follower)[0]);
        $this->assertSame((int) $follower->id, $this->monsters->find($troll)?->targetId);
        $this->assertContains(['monster', 'Troll se détourne de vous.'], $this->monsterLinesReadBy($prey));

        // Back beside it, the first one is out of luck: two players do not play ball with it
        $at = (new Player($troll))->getCoords();
        (new CharacterMoveService($this->link))->move((int) $follower->id, $this->coordsIdOn(self::PLAN, (int) $at->x + 6, (int) $at->y), BiomeEvents::None);
        $this->hunts($troll, new Player($follower->id));
        (new CharacterMoveService($this->link))->move((int) $prey->id, $this->coordsIdOn(self::PLAN, (int) $at->x - 1, (int) $at->y), BiomeEvents::None);
        $this->senses()->playerStepped(new Player($prey->id));
        $this->assertSame((int) $follower->id, $this->monsters->find($troll)?->targetId);
    }

    public function testOneThatWasStruckKeepsItsPreyAndOthersReadWhom(): void
    {
        $prey = $this->playerAt(3, 0);
        $troll = $this->monsterAt('troll', 0, 0);
        $this->hunts($troll, $prey);
        $this->link->update('monsters', ['provoked' => 1], ['player_id' => $troll]);
        $this->link->update('players', ['name' => 'GmProie'], ['id' => $prey->id]);

        $witness = $this->playerAt(0, 2);
        $this->assertContains('Troll chasse GmProie, au sud.', $this->senses()->playerStepped($witness));
        $this->assertSame((int) $prey->id, $this->monsters->find($troll)?->targetId);
        $this->assertNotContains('Troll chasse GmProie, au sud.', $this->senses()->playerStepped($witness), 'once a turn');

        // The prey is out of the reader's sight, not the monster
        (new CharacterMoveService($this->link))->move((int) $prey->id, $this->coordsIdOn(self::PLAN, 12, 0), BiomeEvents::None);
        $this->assertContains('Troll chasse quelqu\'un, au nord.', $this->senses()->playerStepped($this->playerAt(0, -2)));
        $this->assertSame([], $this->monsterLinesReadBy($this->playerAt(0, 13)), 'who does not see it reads nothing');
    }

    public function testOnItsTurnItHuntsTheClosestPlayer(): void
    {
        $prey = $this->playerAt(4, 0);
        $troll = $this->monsterAt('troll', 0, 0);
        $this->hunts($troll, $prey);
        $closer = $this->playerAt(0, 2);

        $this->play($troll, time() + 4 * self::HOUR);

        // Not its target afterwards: a good roll, and it leaves them for dead
        $this->assertContains(['monster', 'Troll se détourne de vous.'], $this->monsterLinesReadBy($prey));
        $this->assertGreaterThan(0, $this->attacksOn($closer));
        $this->assertSame(0, $this->attacksOn($prey));
    }

    /** What a monster does to someone is told to them alone; its blows show to whoever sees it. */
    public function testOthersReadItsBlowsAndNothingElse(): void
    {
        $victim = $this->playerAt(1, 0);
        $witness = $this->playerAt(0, 2);
        $far = $this->playerAt(30, 0);
        $troll = $this->monsterAt('troll', 0, 0);
        $this->hunts($troll, $victim);
        foreach ([$victim, $witness, $far] as $one) {
            // Where one stood when it happened: the feed reads it from the moves
            $this->link->executeStatement("INSERT INTO players_logs (player_id, target_id, text, hiddenText, type, plan, time, coords_id, coords_computed) SELECT p.id, p.id, 'posé', '', 'move', c.plan, ?, c.id, CONCAT_WS('_', c.x, c.y, c.z, c.plan) FROM players p JOIN coords c ON c.id = p.coords_id WHERE p.id = ?", [time() - 5, $one->id]);
        }

        $this->senses()->playerStepped($victim);

        $this->assertNotSame([], $this->monsterLinesReadBy($victim));
        $this->assertSame(['monster'], array_values(array_unique(array_column($this->monsterLinesReadBy($victim), 0))), 'told once, in their own words');
        $this->assertSame(['monster_attack'], array_column($this->monsterLinesReadBy($witness), 0));
        $this->assertMatchesRegularExpression('/^Troll \w+ GmChasseur\S*( : -\d+ PV|, sans succès)\.$/u', $this->monsterLinesReadBy($witness)[0][1]);
        $this->assertSame([], $this->monsterLinesReadBy($far));
    }

    /** @return list<array{string, string}> type and text */
    private function monsterLinesReadBy(Player $one): array
    {
        $lines = [];
        foreach (\Classes\Log::get(new Player($one->id), type: 'light') as $row) {
            if (str_starts_with((string) $row->type, 'monster')) {
                $lines[] = [(string) $row->type, (string) $row->text];
            }
        }

        return $lines;
    }

    public function testAFearfulOneRunsAwayAtOnceAndKeepsStrengthForLater(): void
    {
        $player = $this->playerAt(2, 0);
        $boar = $this->monsterAt('sanglier', 0, 0);
        $senses = $this->senses();

        $said = $senses->playerStepped($player);

        $this->assertSame(['Sanglier vous a vu et s\'enfuit, à l\'ouest.'], $said);
        $this->assertSame($said[0], $this->link->fetchOne("SELECT text FROM players_logs WHERE player_id = ? AND type = 'monster'", [$player->id]));
        $this->assertSame(State::Fleeing, $this->monsters->find($boar)->state);
        $this->assertSame(2 + 3, $this->distance($boar, $player), 'half of its 5 movements');
        $path = $senses->pathsSeenBy($player)[$boar];
        $this->assertSame([0, 0], $path[0]);
        $this->assertSame([[0, 0], [-1], [-2], [-3]], [$path[0], [$path[1][0]], [$path[2][0]], [$path[3][0]]], 'cell by cell');

        $this->assertSame([], $this->senses()->playerStepped(new Player($player->id)), 'out of its sight: it saves its strength');

        (new CharacterMoveService($this->link))->move((int) $player->id, $this->coordsIdOn(self::PLAN, -1, 0), BiomeEvents::None);
        $this->assertSame([], $this->senses()->playerStepped(new Player($player->id)));
        $this->assertSame([], $this->senses()->playerStepped(new Player($player->id)));
    }

    public function testItRunsAroundAnotherPlayerWhoComesInSight(): void
    {
        $player = $this->playerAt(4, 0);
        $other = $this->playerAt(-4, 0);
        $boar = $this->monsterAt('sanglier', 0, 0);

        $this->senses()->playerStepped($player);

        $here = $this->monsters->find($boar);
        $this->assertNotSame(0, $here->y, 'neither player is on that way');
        $this->assertGreaterThanOrEqual(4, min($this->distance($boar, $player), $this->distance($boar, $other)));
    }

    public function testAFleeingOneRunsFromASecondPlayerToo(): void
    {
        $first = $this->playerAt(3, 0);
        $boar = $this->monsterAt('sanglier', 0, 0);
        $this->senses()->playerStepped($first);
        $here = $this->monsters->find($boar);
        $second = $this->playerAt($here->x, $here->y + 1);

        $said = $this->senses()->playerStepped($second);

        $this->assertStringStartsWith('Sanglier vous a vu et s\'enfuit', $said[0]);
        $this->assertGreaterThan(1, $this->distance($boar, $second));
        $this->assertSame((int) $second->id, $this->monsters->find($boar)->targetId, 'the closest is the one it minds');

        // The first one is not forgotten
        $before = $this->monsters->find($boar);
        (new CharacterMoveService($this->link))->move((int) $first->id, $this->coordsIdOn(self::PLAN, $before->x + 1, $before->y), BiomeEvents::None);
        $this->senses()->playerStepped(new Player($first->id));
        $after = $this->monsters->find($boar);
        $this->assertNotSame([$before->x, $before->y], [$after->x, $after->y]);
    }

    public function testASecondPlayerMayScareAHunterButNeverDrawsIt(): void
    {
        $prey = $this->playerAt(3, 0);
        $this->link->insert('players_bonus', ['player_id' => $prey->id, 'name' => 'pv', 'n' => -45]);
        $wolf = $this->monsterAt('loup', 0, 0);
        $this->spendActions($wolf);
        $this->senses()->playerStepped(new Player($prey->id));
        $this->assertSame(State::Hunting, $this->monsters->find($wolf)->state, 'alone and wounded: a prey');
        // Unsure of itself: still a prey alone, too much for it with help
        $balance = $this->mind()->balance($this->monsters->find($wolf));
        $this->link->update('monsters', ['misjudgement' => (int) round(100 * 0.2 / $balance)], ['player_id' => $wolf]);
        $this->assertSame(State::Hunting, $this->mind()->judge($this->monsters->find($wolf)));

        $said = $this->senses()->playerStepped($this->playerAt(3, 1));

        $wolfNow = $this->monsters->find($wolf);
        $this->assertSame([State::Fleeing, (int) $prey->id], [$wolfNow->state, $wolfNow->targetId]);
        $this->assertStringStartsWith('Loup prend peur en vous voyant', $said[0]);
        $this->assertSame('Loup renonce à vous chasser.', $this->link->fetchOne("SELECT text FROM players_logs WHERE player_id = ? AND type = 'monster' ORDER BY id DESC LIMIT 1", [$prey->id]));

        $bear = $this->monsterAt('ours', -3, 0);
        $this->strikesBack('ours', 0);
        $this->senses()->attackedBy($bear, $prey);
        $this->senses()->playerStepped($this->playerAt(-4, 0));
        $this->assertSame((int) $prey->id, $this->monsters->find($bear)->targetId, 'walking past does not draw it');
    }

    public function testTwoPlayersActingAtOnceWaitForEachOther(): void
    {
        $player = $this->playerAt(2, 0);
        $boar = $this->monsterAt('sanglier', 0, 0);
        $lock = md5($this->link->getDatabase() . ':monsters:' . self::PLAN . ':0');
        $other = \Doctrine\DBAL\DriverManager::getConnection($this->link->getParams());
        $this->assertSame(1, (int) $other->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]));

        $this->assertSame([], $this->senses()->playerStepped($player), 'someone else has the hand');
        $this->assertSame(State::Wandering, $this->monsters->find($boar)->state);

        $other->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        $this->assertCount(1, $this->senses()->playerStepped($player));
    }

    public function testAnyActionStirsThoseThatSeeIt(): void
    {
        $player = $this->playerAt(3, 0);
        $boar = $this->monsterAt('sanglier', 0, 0);

        $said = $this->senses()->playerActed($player);

        $this->assertSame(['Sanglier vous a vu et s\'enfuit, à l\'ouest.'], $said);
        $this->assertGreaterThan(3, $this->distance($boar, $player));
    }

    public function testItAnswersAFewBlowsThenTakesThem(): void
    {
        $player = $this->playerAt(1, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $this->wake($spider);
        $this->strikesBack('araignee', 2);

        $this->assertCount(1, $this->senses()->playerActed($player, $spider), 'one answer, not a second one for being seen');
        $this->assertSame(1, $this->attacksOn($player));
        $this->senses()->playerActed(new Player($player->id), $spider);
        $this->assertSame(2, $this->attacksOn($player));
        $this->assertSame(
            ['Araignée géante ne riposte pas.'],
            $this->senses()->playerActed(new Player($player->id), $spider)
        );
        $this->assertSame([], $this->senses()->playerActed(new Player($player->id), $spider), 'said once in its turn');
    }

    public function testAShooterShowsItselfFirstAndBacksAwayOnlyFromContact(): void
    {
        $race = "race_id = (SELECT id FROM races WHERE name = 'araignee')";
        $this->link->executeStatement("UPDATE monster_types SET attack_action = 'test_dard', attack_range = 4 WHERE {$race}");
        $this->link->executeStatement("UPDATE races SET ct = 30 WHERE name = 'araignee'");
        try {
            $player = $this->playerAt(2, 0);
            $spider = $this->monsterAt('araignee', 0, 0);
            $this->assertStringContainsString(' vous a repéré et vous vise de loin, ', $this->senses()->playerStepped($player)[0]);
            $this->assertSame(2, $this->distance($spider, $player), 'it can shoot from there: it stays');
            $this->assertSame(0, $this->attacksOn($player), 'no shot out of nowhere');

            $this->assertMatchesRegularExpression('/, à l\'ouest.*(PV|manque)\.$/', $this->senses()->playerActed($player)[0] ?? '', 'then it shoots, and one reads where from');
            $this->assertSame(1, $this->attacksOn($player));

            (new CharacterMoveService($this->link))->move((int) $player->id, $this->coordsIdOn(self::PLAN, 1, 0), BiomeEvents::None);
            $player = new Player($player->id);
            $this->senses()->playerStepped($player);
            $this->assertGreaterThan(1, $this->distance($spider, $player), 'it gives ground to whoever comes beside it');
            $shots = $this->attacksOn($player);

            // A wall on every side of the player: no shot, whatever the cell
            $before = (int) (new Player($player->id))->getCoords()->x;
            foreach ([[-1, -1], [-1, 0], [-1, 1], [0, -1], [0, 1], [1, -1], [1, 0], [1, 1]] as [$dx, $dy]) {
                $this->createdPlayerIds[] = (new \App\Service\BuildingService())->place('mur_pierre', $this->tile($before + $dx, $dy, self::PLAN), null, '');
            }
            $this->play($spider, time() + 5 * self::HOUR);
            $this->assertSame($shots, $this->attacksOn($player));
        } finally {
            $this->link->executeStatement("UPDATE monster_types SET attack_action = 'melee', attack_range = 1 WHERE {$race}");
            $this->link->executeStatement("UPDATE races SET ct = 1 WHERE name = 'araignee'");
        }
    }

    public function testItsTurnWaitsForTheRestAfterItsLastAttack(): void
    {
        $player = $this->playerAt(1, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $this->wake($spider);
        $this->senses()->attackedBy($spider, $player);
        $now = time();

        $this->play($spider, $now + self::HOUR);

        $wakesAt = (int) $this->link->fetchOne('SELECT next_turn_time FROM turns WHERE player_id = ?', [$spider]);
        $this->assertEqualsWithDelta($now + 4.5 * self::HOUR, $wakesAt, 5, 'a quarter of its turn after its last attack');
    }

    public function testAHunterShowsItselfThenBitesAWalkerOnceATurn(): void
    {
        $player = $this->playerAt(2, 0);
        $spider = $this->monsterAt('araignee', 0, 0);

        $this->assertCount(1, $this->senses()->playerStepped($player));
        $this->assertSame(0, $this->attacksOn($player), 'one step to see it come');

        $said = $this->senses()->playerStepped(new Player($player->id));
        $this->assertMatchesRegularExpression('/^Araignée géante vous (mord|attaque)/', $said[0]);
        $this->assertSame(1, $this->attacksOn($player), 'one action');

        $this->senses()->playerStepped(new Player($player->id));
        $this->assertSame(1, $this->attacksOn($player), 'it keeps the other for a blow');
        $this->senses()->playerActed(new Player($player->id), $spider);
        $this->assertSame(2, $this->attacksOn($player));
    }

    public function testItNeverKillsOnItsOwnTurn(): void
    {
        $player = $this->playerAt(1, 0);
        $bear = $this->monsterAt('ours', 0, 0);
        $this->senses()->attackedBy($bear, $player);
        $this->link->executeStatement("DELETE FROM players_bonus WHERE player_id = ? AND name = 'pv'", [$player->id]);
        $player->get_caracs();
        $this->link->insert('players_bonus', ['player_id' => $player->id, 'name' => 'pv', 'n' => 1 - (int) $player->caracs->pv]);
        $before = $this->attacksOn($player);

        $this->play($bear, time() + 5 * self::HOUR);

        $this->assertSame($before, $this->attacksOn($player));
        $this->assertSame(State::Returning, $this->monsters->find($bear)->state);
        $this->assertGreaterThan(1, $this->distance($bear, $player), 'and it goes');
        $this->senses()->playerStepped(new Player($player->id));
        $this->assertSame(State::Returning, $this->monsters->find($bear)->state, 'it does not come back for more');
        $this->assertSame('Ours vous laisse pour mort.', $this->link->fetchOne("SELECT text FROM players_logs WHERE player_id = ? AND type = 'monster' ORDER BY id DESC LIMIT 1", [$player->id]));
    }

    public function testAHunterSaysWhenItCatchesUp(): void
    {
        $player = $this->playerAt(3, 0);
        $bear = $this->monsterAt('ours', 0, 0);
        $hunter = $this->monsters->find($bear);
        [$hunter->state, $hunter->targetId, $hunter->lastX, $hunter->lastY, $hunter->spottedAt] = [State::Hunting, (int) $player->id, 3, 0, time() - self::HOUR];
        $this->monsters->save($hunter);

        $this->assertContains('Ours arrive sur vous, à l\'ouest !', $this->senses()->playerStepped($player));
        $this->assertSame(0, $this->attacksOn($player), 'one step to react');
        $this->senses()->playerStepped(new Player($player->id));
        $this->assertSame(1, $this->attacksOn($player));
    }

    public function testItTurnsBackFromWhoeverLeavesItsGround(): void
    {
        $player = $this->playerAt(4, 0);
        $bear = $this->monsterAt('ours', 0, 0);
        $ground = "monster_types SET territory_radius = %d, chase_range = %d WHERE race_id = (SELECT id FROM races WHERE name = 'ours')";
        [$radius, $chase] = array_values($this->link->fetchAssociative("SELECT territory_radius, chase_range FROM monster_types WHERE race_id = (SELECT id FROM races WHERE name = 'ours')"));
        $this->link->executeStatement('UPDATE ' . sprintf($ground, 1, 1));
        try {
            $hunter = $this->monsters->find($bear);
            [$hunter->state, $hunter->targetId, $hunter->lastX, $hunter->lastY, $hunter->spottedAt] = [State::Hunting, (int) $player->id, 2, 0, time() - self::HOUR];
            $this->monsters->save($hunter);

            $this->assertContains('Ours fait demi-tour et rentre chez lui.', $this->senses()->playerStepped($player));
            $this->assertSame(State::Returning, $this->monsters->find($bear)->state);
        } finally {
            $this->link->executeStatement('UPDATE ' . sprintf($ground, $radius, $chase));
        }
    }

    public function testTheCardWarnsBeforeTheFight(): void
    {
        $card = MonsterMarkView::onCard($this->playerAt(3, 0), $this->monsterAt('troll', 0, 0));

        $this->assertStringContainsString('Plus fort que vous', $card);
        $this->assertStringContainsString('Frappe très fort', $card);
        $this->assertStringContainsString('Ne craint pas le feu', $card);
    }

    public function testTheNewBoardShowsWhatAMonsterIsDoing(): void
    {
        $player = $this->playerAt(3, 0);
        $troll = $this->monsterAt('troll', 0, 0);
        $this->hunts($troll, $player);
        $markSeenBy = function (?int $viewerId) use ($troll): ?array {
            $seen = (new EntityReader($this->link))->inSight(Sight::around(self::PLAN, 3, 0, 0, 4), $viewerId, ring: true);

            return array_column($seen, 'mark', 'id')[$troll];
        };

        $this->assertNotNull($markSeenBy((int) $player->id));
        $this->assertNull($markSeenBy(null), 'not in the map editor');
        $this->assertContains('Plus fort que vous', array_column((new CellObserver($this->link))->observe($player, 0, 0)->card['signs'] ?? [], 'label'));
    }

    /** Both boards go through these two services: the monsters answer there. */
    public function testAStepOrABlowStirsTheMonsters(): void
    {
        $player = $this->playerAt(2, 0);
        $this->hunts($this->monsterAt('troll', 0, 0), $player);

        $step = (new StepService())->step(new Player($player->id), new StepRequest(1, 0));
        $this->assertContains($step->status, [StepStatus::Moved, StepStatus::Died]);
        $this->assertNotFalse($this->link->fetchOne("SELECT 1 FROM players_logs WHERE player_id = ? AND type = 'monster'", [$player->id]), 'the hunter strikes on arrival');

        $sleeper = $this->monsterAt('troll', 0, 3);
        $this->link->update('monsters', ['state' => State::Asleep->value], ['player_id' => $sleeper]);
        $run = (new ActionRunService())->run($this->playerAt(1, 3), 'melee', $sleeper, $this->tile(0, 3, self::PLAN));
        $this->assertSame(ActionRunResult::RAN, $run->status, $run->message);
        $this->assertNotSame(State::Asleep, $this->monsters->find($sleeper)?->state, 'the blow wakes it');
    }

    public function testASleeperDoesNotAnswerTheBlowThatWakesIt(): void
    {
        $player = $this->playerAt(1, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $this->link->update('monsters', ['state' => State::Asleep->value], ['player_id' => $spider]);

        $this->assertContains('Araignée géante se réveille en sursaut !', $this->senses()->playerActed($player, $spider));
        $this->assertSame(0, $this->attacksOn($player));
        $this->senses()->playerActed(new Player($player->id), $spider);
        $this->assertSame(1, $this->attacksOn($player), 'the next one is answered');
    }

    public function testAHuntedMonsterStrikesBackAndACorneredOneToo(): void
    {
        $player = $this->playerAt(6, 5);
        $boar = $this->monsterAt('sanglier', 6, 6);
        $this->monsterAt('lievre', 5, 6);
        $this->monsterAt('lievre', 5, 5);

        $said = $this->senses()->attackedBy($boar, $player);

        $this->assertSame(State::Fleeing, $this->monsters->find($boar)->state);
        $this->assertStringContainsString('ne trouve pas d\'issue', $said[0]);
        $this->assertCount(2, $said, 'nowhere to run: it bites');
        $this->assertSame(1, $this->attacksOn($player));

        $bear = $this->monsterAt('ours', 6, 4);
        $this->assertCount(1, $this->senses()->attackedBy($bear, $player));
        $this->assertSame(2, $this->attacksOn($player));
    }

    public function testAHunterThatFollowsSaysSoOnceItIsSpent(): void
    {
        $player = $this->playerAt(-4, 0);
        $bear = $this->monsterAt('ours', -6, 0);
        $this->senses()->playerStepped($player);
        $said = [];
        foreach (range(-3, 4) as $x) {
            (new CharacterMoveService($this->link))->move((int) $player->id, $this->coordsIdOn(self::PLAN, $x, 0), BiomeEvents::None);
            array_push($said, ...$this->senses()->playerStepped(new Player($player->id)));
        }

        $this->assertSame(
            ['Ours vous suit, à l\'ouest (à bout de souffle).'],
            array_values(array_filter($said, static fn (string $line): bool => str_contains($line, 'suit')))
        );
        $this->assertSame(1, (int) $this->link->fetchOne("SELECT COUNT(*) FROM players_logs WHERE player_id = ? AND text LIKE 'Ours vous suit%'", [$player->id]));
        $this->assertGreaterThan(1, $this->distance($bear, $player));
    }

    public function testABlowStartsTheHuntAfresh(): void
    {
        $this->strikesBack('ours', 2);
        $player = $this->playerAt(1, 0);
        $bear = $this->monsterAt('ours', 0, 0);
        $this->senses()->attackedBy($bear, $player);
        $this->link->update('monsters', ['spotted_at' => time() - 37 * self::HOUR], ['player_id' => $bear]);
        $this->senses()->attackedBy($bear, $player);

        $this->play($bear, time());

        $this->assertSame(2, $this->attacksOn($player));
        $this->assertTrue($this->monsters->find($bear)->state->hasTarget());
    }

    public function testAPredatorOutrunHuntsAgainWhenYouComeBack(): void
    {
        $player = $this->playerAt(1, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $this->senses()->attackedBy($spider, $player);
        (new CharacterMoveService($this->link))->move((int) $player->id, $this->coordsIdOn(self::PLAN, 6, 0), BiomeEvents::None);
        $this->play($spider, time() + 5 * self::HOUR);
        $this->assertSame(State::Fleeing, $this->monsters->find($spider)->state);
        $this->assertSame('Araignée géante renonce à vous atteindre.', $this->link->fetchOne("SELECT text FROM players_logs WHERE player_id = ? AND type = 'monster' ORDER BY id DESC LIMIT 1", [$player->id]));

        $here = $this->monsters->find($spider);
        (new CharacterMoveService($this->link))->move((int) $player->id, $this->coordsIdOn(self::PLAN, $here->x + 1, $here->y), BiomeEvents::None);
        $said = $this->senses()->playerStepped(new Player($player->id));

        $this->assertSame(['Araignée géante vous reprend en chasse, à l\'ouest !'], $said);
        $this->assertSame(State::Hunting, $this->monsters->find($spider)->state);
    }

    public function testNoneTakesAPlayersLastWayOut(): void
    {
        $player = $this->playerAt(0, 0);
        foreach ([[-1, 0], [-1, 1], [0, 1], [1, 1], [1, 0], [-1, -1], [0, -1]] as [$x, $y]) {
            $this->monsterAt('lievre', $x, $y);
        }
        $bear = $this->monsterAt('ours', 3, -3);
        $monster = $this->monsters->find($bear);

        // (1, -1) is the only free cell left beside the player
        (new \App\Monster\MonsterWalk($this->monsters))->along($monster, new Player($bear), \App\Monster\Terrain::around($monster, 6), [[2, -2], [1, -1]], null);

        $this->assertSame(2, $this->distance($bear, $player), 'it stops one step short');
    }

    public function testAWoundedOneLimps(): void
    {
        $player = $this->playerAt(2, 0);
        $boar = $this->monsterAt('sanglier', 0, 0);
        $pv = (new Player($boar))->getRemaining('pv');
        $this->link->insert('players_bonus', ['player_id' => $boar, 'name' => 'pv', 'n' => -intdiv($pv, 2)]);

        $this->senses()->playerStepped($player);
        $this->senses()->playerStepped($player);

        $this->assertSame(2 + 1, $this->distance($boar, $player), 'a third of its 5 movements, once');
    }

    public function testItDropsItsLootAndLeavesTheBoard(): void
    {
        $player = $this->playerAt(1, 0);
        $boar = $this->monsterAt('sanglier', 0, 0);
        $target = new Player($boar);
        $target->get_data();
        $target->getCoords();
        $target->putBonus(['pv' => -500]);
        $player->get_data();
        $player->put_assist($target, 30);
        $xpBefore = (int) $this->link->fetchOne('SELECT xp FROM progression WHERE player_id = ?', [$player->id]);

        $report = PlayerService::ProcessTargetDeath($player, $target);

        $this->assertMatchesRegularExpression('/^Sanglier laisse tomber : .*Viande crue x\d.* \(en 0,0\)\.$/', (string) $report->loot);
        $this->assertStringContainsString((string) $report->loot, (string) $this->link->fetchOne("SELECT text FROM players_logs WHERE player_id = ? AND type = 'loot' ORDER BY id DESC LIMIT 1", [$player->id]));
        $this->assertNull($this->monsters->find($boar));
        $this->assertNull($this->link->fetchOne('SELECT coords_id FROM players WHERE id = ?', [$boar]) ?: null, 'not in the Enfers');
        $this->assertGreaterThanOrEqual(2, (int) $this->link->fetchOne(
            "SELECT mi.n FROM map_items mi JOIN items i ON i.id = mi.item_id WHERE i.name = 'viande_crue' AND mi.coords_id = ?",
            [$this->coordsIdOn(self::PLAN, 0, 0)]
        ));
        $this->assertSame($xpBefore + 20, (int) $this->link->fetchOne('SELECT xp FROM progression WHERE player_id = ?', [$player->id]), 'the XP its type sets');
    }

    public function testItsCarcassKeepsTheLootForWhoeverStandsBesideIt(): void
    {
        $this->link->executeStatement("UPDATE monster_types t JOIN races r ON r.id = t.race_id SET t.carcass = 'torche_sol' WHERE r.name = 'sanglier'");
        $carcasses = new Carcasses($this->link);
        $cell = $this->tile(0, 0, self::PLAN);
        $boar = $this->monsterAt('sanglier', 0, 0);
        $dead = new Player($boar);
        $dead->get_data();
        $spoils = (new MonsterLife($this->link))->die($dead);

        $carcass = $carcasses->at($cell);
        $this->assertNotNull($carcass);
        $this->createdPlayerIds[] = $carcass['id'];
        $this->assertSame('Carcasse (Sanglier)', $carcass['name']);
        $this->assertStringStartsWith('Sanglier laisse une carcasse à dépecer : ', (string) $spoils?->sentence());
        $this->assertFalse($this->link->fetchOne('SELECT 1 FROM map_items WHERE coords_id = ?', [$this->coordsIdOn(self::PLAN, 0, 0)]), 'nothing on the ground');
        $this->assertNotFalse($this->link->fetchOne('SELECT 1 FROM entity_decay WHERE player_id = ?', [$carcass['id']]), 'left alone, it rots');
        $loot = $carcasses->contentsOf($carcass['id']);
        $this->assertNotSame([], $loot);
        $this->assertSame('', EntityParts::statusHtml(EntityProfile::of($this->playerAt(2, 2), $carcass['id'])), 'nobody built it');

        try {
            $carcasses->butcher($this->playerAt(3, 0), $cell);
            $this->fail('too far');
        } catch (\RuntimeException $e) {
            $this->assertSame('Approchez-vous pour la dépecer.', $e->getMessage());
        }

        $told = fn (Player $by): ?array => (new CellObserver($this->link))->observe($by, 0, 0)?->carcass;
        $this->assertSame(['withinReach' => false, 'entries' => []], $told($this->playerAt(3, 0)), 'from afar, only that there is one');

        $hunter = $this->playerAt(1, 1);
        $this->assertCount(count($loot), $told($hunter)['entries'] ?? []);
        $this->assertTrue($carcasses->butcher($hunter, $cell));
        foreach ($loot as $stack) {
            $this->assertSame($stack['n'], (int) $this->link->fetchOne('SELECT n FROM players_items WHERE player_id = ? AND item_id = ?', [$hunter->id, $stack['item_id']]));
        }
        $this->assertNull($carcasses->at($cell), 'empty, it goes');
        $this->assertStringContainsString('a dépecé une carcasse', (string) $this->link->fetchOne("SELECT text FROM players_logs WHERE player_id = ? AND type = 'loot' ORDER BY id DESC LIMIT 1", [$hunter->id]));
    }

    public function testTheCarcassGoesBesideWhatHoldsTheCell(): void
    {
        $this->link->executeStatement("UPDATE monster_types t JOIN races r ON r.id = t.race_id SET t.carcass = 'torche_sol' WHERE r.name = 'loup'");
        $this->playerAt(0, 0);
        $carcasses = new Carcasses($this->link);

        $cell = $carcasses->leave('torche_sol', 'Loup', $this->tile(0, 0, self::PLAN), [['item_id' => 1, 'name' => 'or', 'label' => 'Or', 'n' => 2]]);

        $this->assertNotNull($cell);
        $this->createdPlayerIds[] = $carcasses->at($cell)['id'] ?? 0;
        $this->assertSame(1, max(abs($cell->x), abs($cell->y)));
    }

    public function testItsLootFallsWhereNoCellTakesACarcass(): void
    {
        foreach (range(-2, 2) as $x) {
            foreach (range(-2, 2) as $y) {
                $this->createdPlayerIds[] = (new \App\Service\BuildingService())->place('torche_sol', $this->tile($x, $y, self::PLAN), null, '');
            }
        }
        $meat = (int) $this->link->fetchOne("SELECT MIN(id) FROM items WHERE name = 'viande_crue'");

        $cell = (new Carcasses($this->link))->leave('torche_sol', 'Loup', $this->tile(0, 0, self::PLAN), [['item_id' => $meat, 'name' => 'viande_crue', 'label' => 'Viande crue', 'n' => 2]]);

        $this->assertNull($cell);
        $this->assertSame(2, (int) $this->link->fetchOne('SELECT n FROM map_items WHERE item_id = ? AND coords_id = ?', [$meat, $this->coordsIdOn(self::PLAN, 0, 0)]));
    }

    public function testAFullBagLeavesTheRestInTheCarcass(): void
    {
        $this->link->executeStatement("UPDATE monster_types t JOIN races r ON r.id = t.race_id SET t.carcass = 'torche_sol' WHERE r.name = 'loup'");
        $carcasses = new Carcasses($this->link);
        $cell = $this->tile(0, 0, self::PLAN);
        $meat = (int) $this->link->fetchOne("SELECT MIN(id) FROM items WHERE name = 'bois'");
        $carcasses->leave('torche_sol', 'Loup', $cell, [['item_id' => $meat, 'name' => 'bois', 'label' => 'Bois', 'n' => 2]]);
        $id = $carcasses->at($cell)['id'] ?? 0;
        $this->createdPlayerIds[] = $id;
        $hunter = $this->playerAt(1, 0);
        foreach ($this->link->fetchFirstColumn("SELECT MIN(id) FROM items WHERE name <> 'bois' AND id NOT IN (SELECT item_id FROM monster_loot) AND id > 1 GROUP BY name LIMIT 40") as $itemId) {
            $this->link->executeStatement('INSERT IGNORE INTO players_items (player_id, item_id, n) VALUES (?, ?, 1)', [$hunter->id, $itemId]);
        }

        try {
            $carcasses->butcher($hunter, $cell);
            $this->fail('the bag is full');
        } catch (\RuntimeException $e) {
            $this->assertSame('Votre sac est plein.', $e->getMessage());
        }
        $this->assertSame(2, $carcasses->contentsOf($id)[0]['n'], 'nothing is lost');
    }

    public function testAWornPouchHoldsWhatMonstersDropAndNothingElse(): void
    {
        $bag = new \App\Service\ContainerService();
        $id = (int) $this->playerAt(1, 0)->id;
        $parts = array_map('intval', $this->link->fetchFirstColumn('SELECT DISTINCT item_id FROM monster_loot ORDER BY item_id LIMIT 3'));
        $this->assertCount(3, $parts);
        $pouch = (int) $this->link->fetchOne("SELECT MIN(id) FROM items WHERE name = 'torche'");
        $this->link->update('items', ['capacity' => 2, 'emplacement' => 'taille', 'holds' => 'monster_loot'], ['id' => $pouch]);
        $this->assertSame(3, $bag->newLinesFor($id, $parts), 'without a pouch each part takes a line');

        $this->link->insert('players_items', ['player_id' => $id, 'item_id' => $pouch, 'n' => 1, 'equiped' => 'taille']);
        $this->assertSame(1, $bag->newLinesFor($id, $parts), 'two go into the pouch');
        $this->assertTrue($bag->stackNeedsRoom($id, (int) $this->link->fetchOne("SELECT MIN(id) FROM items WHERE name = 'bois'")), 'wood does not');
        foreach ($parts as $part) {
            $this->link->insert('players_items', ['player_id' => $id, 'item_id' => $part, 'n' => 1]);
        }
        $this->assertSame(1, $bag->lineCountOf($id));
        $this->assertCount(2, (new \App\Service\WornBagService())->layout($id)['bags'][0]['items']);
        $this->assertSame(1, $bag->linesFreedBy($id, [$parts[0]]), 'the overflow moves into the pouch');
        $this->assertSame(1, $bag->linesFreedBy($id, $parts));

        $this->link->update('players_items', ['equiped' => ''], ['player_id' => $id, 'item_id' => $pouch]);
        $this->assertSame(4, $bag->lineCountOf($id), 'in the bag, it holds nothing');
    }

    public function testEachWornBagKeepsItsOwnSortOfThing(): void
    {
        $id = (int) $this->playerAt(1, 0)->id;
        $item = fn (string $name): int => (int) $this->link->fetchOne('SELECT MIN(id) FROM items WHERE name = ?', [$name]);
        [$loot, $herbs, $material] = [$item('torche'), $item('pioche'), $item('bois')];
        $part = (int) $this->link->fetchOne('SELECT MIN(item_id) FROM monster_loot');
        $plant = $item('menthe');
        $this->link->executeStatement("REPLACE INTO cooking_ingredients (item_id, kind, food, strength) VALUES (?, 'plante', 0, 1), (?, 'monstre', 0, 1)", [$plant, $part]);
        $this->link->update('items', ['type' => 'matiere'], ['id' => $material]);
        $this->link->update('items', ['capacity' => 1, 'emplacement' => 'taille', 'holds' => 'cooking'], ['id' => $loot]);
        $this->link->update('items', ['capacity' => 1, 'emplacement' => 'dos', 'holds' => 'cooking:plante'], ['id' => $herbs]);
        foreach ([$part => '', $plant => '', $material => '', $loot => 'taille', $herbs => 'dos'] as $itemId => $slot) {
            $this->link->insert('players_items', ['player_id' => $id, 'item_id' => $itemId, 'n' => 1, 'equiped' => $slot]);
        }

        $layout = (new \App\Service\WornBagService())->layout($id);
        $inBags = array_column($layout['bags'], 'items', 'holds');
        ksort($inBags);
        $this->assertSame(['cooking' => [$part], 'cooking:plante' => [$plant]], $inBags, 'the part has one bag to go to: it is placed first');
        $this->assertSame([$material], $layout['rest']);
        $this->assertSame(1, (new \App\Service\ContainerService())->lineCountOf($id));

        $_SESSION['playerId'] = $id;
        ob_start();
        \App\View\Inventory\InventoryView::renderInventory(grid: true);
        $blocks = array_slice(explode('<section class="inventory-bag">', (string) ob_get_clean()), 1);
        $shown = array_map(static fn (string $block): array => preg_match_all('/ data-id="(\d+)"\s+data-instance-id/', $block, $found) ? array_map('intval', $found[1]) : [], $blocks);
        $this->assertEqualsCanonicalizing([$loot, $herbs], $shown[0], 'worn');
        $this->assertMatchesRegularExpression('#class="item-cell-slot"><span[^>]*taille\.jpeg[^>]*></span><b>Taille</b></span>#', $blocks[0]);
        $this->assertStringNotContainsString('taille.jpeg', explode('Libres', $blocks[0])[1], 'a slot in use is not free');
        $this->assertEqualsCanonicalizing([[$part], [$plant]], [$shown[1], $shown[2]], 'one block per bag');
        $this->assertEqualsCanonicalizing([$material, $item(\App\Service\GoldService::ITEM)], $shown[3]);

        ob_start();
        \App\View\Inventory\InventoryView::renderInventory();
        $this->assertSame(6, substr_count((string) ob_get_clean(), '<tr class="item-case"'), 'the counters list each item once too');
    }

    public function testItStrikesBackWithoutActionsAsManyTimesEachTurnOfItsAttacker(): void
    {
        $player = $this->playerAt(1, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $this->wake($spider);
        $this->spendActions($spider);

        foreach ([1, 1] as $answers) {
            $this->senses()->playerActed(new Player($player->id), $spider);
            $this->assertSame($answers, $this->attacksOn($player), 'one strike back, though it has no action left');
        }
        $this->assertSame(0, (new Player($spider))->getRemaining('a'), 'and it cost none');

        // The player's next turn
        $this->link->executeStatement('UPDATE monster_attacks SET attacked_at = attacked_at - ? WHERE player_id = ?', [20 * self::HOUR, $player->id]);
        $this->senses()->playerActed(new Player($player->id), $spider);
        $this->assertSame(2, (int) $this->link->fetchOne('SELECT COUNT(*) FROM monster_attacks WHERE player_id = ? AND is_answer = 1', [$player->id]));
    }

    public function testTheLightOfAFireFeelsSafeOnceATurn(): void
    {
        (new MonsterCatalog($this->link))->saveFires([['name' => 'torche_sol', 'kind' => MonsterCatalog::BUILDING, 'reach' => '1']]);
        $player = $this->playerAt(0, 0);
        $this->createdPlayerIds[] = (new \App\Service\BuildingService())->place('torche_sol', $this->tile(2, 0, self::PLAN), null, '');
        $read = fn (): int => (int) $this->link->fetchOne("SELECT COUNT(*) FROM players_logs WHERE player_id = ? AND text = 'Ici, vous vous sentez en sécurité.'", [$player->id]);
        $this->senses()->playerStepped($player);
        $this->assertSame(0, $read());

        (new CharacterMoveService($this->link))->move((int) $player->id, $this->coordsIdOn(self::PLAN, 1, 0), BiomeEvents::None);
        $this->assertSame([], $this->senses()->playerStepped(new Player($player->id)), 'in the events only');
        $this->senses()->playerActed(new Player($player->id));
        $this->assertSame(1, $read());
    }

    public function testAFireDoesNotFeelSafeWithATrollAfterYou(): void
    {
        (new MonsterCatalog($this->link))->saveFires([['name' => 'torche_sol', 'kind' => MonsterCatalog::BUILDING, 'reach' => '1']]);
        $player = $this->playerAt(1, 0);
        $this->createdPlayerIds[] = (new \App\Service\BuildingService())->place('torche_sol', $this->tile(2, 0, self::PLAN), null, '');
        $this->hunts($this->monsterAt('troll', -3, 0), $player);

        $this->senses()->playerStepped($player);
        $this->assertFalse($this->link->fetchOne("SELECT 1 FROM players_logs WHERE player_id = ? AND text LIKE 'Ici, vous%'", [$player->id]));
    }

    public function testStruckWithNoMovementLeftItDoesNotPretendToFlee(): void
    {
        $player = $this->playerAt(1, 0);
        $boar = $this->monsterAt('sanglier', 0, 0);
        $this->hunts($boar, $player);
        $this->link->insert('players_bonus', ['player_id' => $boar, 'name' => 'mvt', 'n' => -20]);

        $this->assertContains('Sanglier cherche à fuir, sans y parvenir.', $this->senses()->playerActed($player, $boar));
    }

    public function testABagCanBeWornOnTopOfTheEquipmentLimit(): void
    {
        $player = $this->playerAt(1, 0);
        $id = (int) $player->id;
        $gear = [];
        foreach (['torche' => 'tete', 'pioche' => 'main1', 'gladius' => 'tronc', 'arc' => 'taille'] as $name => $slot) {
            $this->link->update('items', ['emplacement' => $slot, 'type' => 'equipement'], ['name' => $name]);
            $gear[$name] = \Classes\Item::get_item_by_name($name);
            $gear[$name]->add_item($player, 1);
        }
        $wear = function (string $name) use ($id): \App\Enum\EquipResult {
            $player = new \Classes\Player($id);
            $player->get_data();
            $player->get_caracs();
            $item = new \Classes\Item((int) \Classes\Item::get_item_by_name($name)->id);
            $item->get_data();

            return $player->equip($item);
        };
        foreach (['torche', 'pioche', 'gladius'] as $name) {
            $this->assertSame(\App\Enum\EquipResult::Equip, $wear($name));
        }
        $this->assertSame(\App\Enum\EquipResult::NoRoom, $wear('arc'));

        $this->link->update('items', ['off_limit' => 1], ['name' => 'arc']);
        $this->assertSame(\App\Enum\EquipResult::Equip, $wear('arc'));
        $this->assertSame(0, \Classes\Item::get_free_emplacement(new \Classes\Player($id)));
        $this->link->update('items', ['off_limit' => 1], ['name' => 'torche']);
        $this->assertSame(1, \Classes\Item::get_free_emplacement(new \Classes\Player($id)), 'it gives its place back');
    }

    public function testAnItemsLinesTravelInABundleAndAnOlderOneLeavesThem(): void
    {
        $capacity = fn (): mixed => $this->link->fetchOne("SELECT capacity FROM items WHERE name = 'torche'");
        $importer = (new \App\Service\ImportExport\ImporterRegistry())->importerFor('item');
        $this->link->update('items', ['capacity' => 6, 'holds' => 'type:matiere'], ['name' => 'torche']);
        $torch = (new \App\Service\ImportExport\ItemExporter($this->link))->exportOne('torche');
        $torch = $torch[0] ?? $torch;
        $this->assertSame([6, 'type:matiere'], [$torch['capacity'], $torch['holds']]);

        $this->assertSame([], $importer->import([['capacity' => 4] + $torch])->rejected());
        $this->assertEquals(4, $capacity());
        unset($torch['capacity']);
        $importer->import([$torch]);
        $this->assertEquals(4, $capacity());
    }

    public function testATorchBurnsDownOnlyWhileItHoldsOneOff(): void
    {
        (new MonsterCatalog($this->link))->saveFires([['name' => 'torche', 'kind' => MonsterCatalog::WORN]]);
        $this->link->update('items', ['wear_triggers' => 'fire', 'wear_rate' => 60, 'durability_max' => 100, 'emplacement' => 'main1'], ['name' => 'torche']);
        $player = $this->playerAt(1, 0);
        $torch = \Classes\Item::get_item_by_name('torche');
        $torch->add_item($player, 1);
        $player->get_caracs();
        $player->equip($torch);
        $instance = $this->instanceHeldBy((int) $player->id, (int) $torch->id);
        $wear = new \App\Service\WearService();
        $this->assertSame([], $wear->applyNewTurnWear((int) $player->id), 'worn with nothing around, it lasts');

        $spider = $this->monsterAt('araignee', 0, 0);
        $this->senses()->playerStepped($player);
        foreach ([40, 0] as $turn => $left) {
            $this->play($spider, time() + (4 + $turn) * self::HOUR);
            $this->assertSame(0, $this->attacksOn($player));
            $wear->applyNewTurnWear((int) $player->id);
            $this->assertSame($left, $this->remainingLifeOf($instance));
        }
        foreach ([7, 11, 15] as $hours) {
            $this->play($spider, time() + $hours * self::HOUR);
        }
        $this->assertGreaterThan(0, $this->attacksOn($player), 'burnt out, it holds nothing off');
    }

    public function testItNeverGainsExperience(): void
    {
        $wolf = new Player($this->monsterAt('loup', 0, 0));
        $wolf->get_data();
        $wolf->put_xp(5000);

        $this->assertSame(['xp' => 0, 'rank' => 2], array_map('intval', $this->link->fetchAssociative('SELECT xp, `rank` FROM progression WHERE player_id = ?', [$wolf->id])));
    }

    public function testMonstersAppearAwayFromPlayersAndLeavePlantsAlone(): void
    {
        $admin = new BiomeAdminService($this->link);
        $typeId = $admin->saveType(0, 'test_monstres_foret', 'Forêt', '#224422');
        $biomeId = $admin->saveBiome(0, self::PLAN, $typeId, 'Bois', '-6,-6 7,-6 7,7 -6,7', 0)['id'];
        $wolf = (int) $this->link->fetchOne("SELECT id FROM races WHERE name = 'loup'");
        $plant = (int) $this->link->fetchOne("SELECT id FROM races WHERE type_kind = 'plant' ORDER BY id LIMIT 1");
        $admin->savePopulation($biomeId, $wolf, 1, 2, 0, 0);
        $admin->savePopulation($biomeId, $plant, 1, 1, 0, 0);
        Modules::force(Module::BiomesGrowth, true);

        $born = (new MonsterSpawn($this->link, static fn (): int => 1))->spawnNight();
        $this->createdPlayerIds = [...$this->createdPlayerIds, ...$born];
        $this->assertCount(3, $born, '2 per 100 of 169 cells');
        $this->assertCount(1, (new BiomeGrowthService($this->link, static fn (): int => 1))->growNight(), 'one plant, no wolf');

        (new MonsterLife($this->link))->remove($born[0]);
        $this->playerAt(0, 0);
        $this->assertSame([], (new MonsterSpawn($this->link, static fn (): int => 1))->spawnNight(), 'a player sees the whole field');
    }

    private function playerAt(int $x, int $y): Player
    {
        $player = $this->createRealPlayer('GmChasseur');
        $this->link->executeStatement('INSERT INTO accounts (player_id, last_login_time) VALUES (?, ?) ON DUPLICATE KEY UPDATE last_login_time = VALUES(last_login_time)', [$player->id, time()]);
        // In the middle of its turn, not away
        $this->link->update('turns', ['next_turn_time' => time() + 12 * self::HOUR], ['player_id' => $player->id]);
        (new CharacterMoveService($this->link))->move((int) $player->id, $this->coordsIdOn(self::PLAN, $x, $y), BiomeEvents::None);

        return new Player($player->id);
    }

    private function monsterAt(string $race, int $x, int $y): int
    {
        return $this->createdPlayerIds[] = (new MonsterLife($this->link))->appear($race, $this->coordsIdOn(self::PLAN, $x, $y));
    }

    private function wake(int $id): void
    {
        $this->link->update('monsters', ['state' => State::Wandering->value], ['player_id' => $id]);
    }

    private function hunts(int $id, Player $player): void
    {
        $coords = $player->getCoords();
        $this->link->update('monsters', ['state' => State::Hunting->value, 'target_id' => $player->id, 'last_x' => $coords->x, 'last_y' => $coords->y, 'spotted_at' => time()], ['player_id' => $id]);
    }

    private function strikesBack(string $race, int $times): void
    {
        $this->link->executeStatement('UPDATE monster_types SET strike_backs = ? WHERE race_id = (SELECT id FROM races WHERE name = ?)', [$times, $race]);
    }

    /** None left until its next turn: it cannot strike on contact */
    private function spendActions(int $id): void
    {
        $this->link->insert('players_bonus', ['player_id' => $id, 'name' => 'a', 'n' => -2]);
    }

    public function testTheBoardMarksWhatAMonsterDoes(): void
    {
        $this->playerAt(3, 0);
        $spider = $this->monsterAt('araignee', 0, 0);
        $mark = static fn (): string => MonsterMarkView::onBoard('players1', 0, 0, MonsterSigns::statesOn(self::PLAN)[$spider] ?? null);
        foreach (['guet' => '>?!<', 'endormi' => '>z<', 'fuite' => 'RPGAwesome'] as $state => $sign) {
            $this->link->update('monsters', ['state' => $state], ['player_id' => $spider]);
            $this->assertStringContainsString($sign, $mark(), $state);
        }
        $this->link->update('monsters', ['state' => 'chasse', 'last_x' => 3, 'last_y' => 0], ['player_id' => $spider]);
        $this->assertStringContainsString('>!<', $mark(), 'its prey is three cells away');
        $this->link->update('monsters', ['last_x' => 1], ['player_id' => $spider]);
        $this->assertStringContainsString('>!!<', $mark(), 'its prey is within reach');
        $this->spendActions($spider);
        $this->assertStringContainsString('>!!<', $mark(), 'whether it has a blow left is a surprise');
        foreach (['balade', 'retour'] as $state) {
            $this->link->update('monsters', ['state' => $state], ['player_id' => $spider]);
            $this->assertSame('', $mark(), $state);
        }
    }

    private function mind(): MonsterMind
    {
        return new MonsterMind($this->monsters);
    }

    /** Senses that always notice and never misjudge */
    private function senses(): MonsterSenses
    {
        return new MonsterSenses($this->monsters, static fn (int $min, int $max): int => $min < 0 ? 0 : $min);
    }

    private function play(int $id, int $time): void
    {
        $this->link->update('turns', ['next_turn_time' => $time - 1], ['player_id' => $id]);
        (new MonsterTurns($this->monsters))->play($id, $time);
    }

    private function distance(int $monsterId, Player $player): int
    {
        $coords = (new Player($player->id))->getCoords();

        return $this->monsters->find($monsterId)->distanceTo((int) $coords->x, (int) $coords->y);
    }

    private function attacksOn(Player $player): int
    {
        return $this->monsters->attacksOn((int) $player->id, 0)['attacks'];
    }
}
