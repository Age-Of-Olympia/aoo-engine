<?php

namespace Tests\Various;

use App\Discovery\Book;
use App\Discovery\CreatureBook;
use App\Discovery\Discoveries;
use App\Discovery\Page;
use App\Discovery\PlaceBook;
use App\Module\Module;
use App\Module\Modules;
use App\Monster\MonsterLife;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\BiomeEvents;
use App\Service\Map\CharacterMoveService;
use App\Service\PlayerService;
use App\View\NotebookView;
use Classes\Player;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\BundleFixtures;
use Tests\Support\PlanFixtureTrait;

class NotebookTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'plan_test_carnet';

    protected function setUp(): void
    {
        parent::setUp();
        BundleFixtures::load('monsters');
        $this->purgePlan($this->link, self::PLAN);
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => 'Plan du carnet']);
        foreach ([Module::Notebook, Module::Biomes, Module::BiomesCrossing, Module::Monsters] as $module) {
            Modules::force($module, true);
        }
    }

    protected function tearDown(): void
    {
        Modules::reset();
        parent::tearDown();
        $db = \App\Factory\EntityManagerFactory::getEntityManager()->getConnection();
        $this->purgePlan($db, self::PLAN);
        $db->executeStatement("DELETE FROM biome_types WHERE name = 'test_carnet_bois'");
    }

    public function testACreatureOpensItsPageWhenSeenAndFillsItWhenKilled(): void
    {
        $player = $this->createRealPlayer('GmCarnet');
        $player->get_data();
        $boar = new Player($this->createdPlayerIds[] = (new MonsterLife($this->link))->appear('sanglier', $this->coordsIdOn(self::PLAN, 0, 0)));
        $boar->get_data();
        $book = new CreatureBook($this->link);
        $this->assertSame([], $book->pages($player));

        $book->see($player, $boar);
        $book->see($player, $player);
        $this->assertSame([['Sanglier', ['Vu le ' . date('d/m/y')], true]], array_map(static fn (Page $page): array => [$page->title, $page->lines, $page->isSketch], $book->pages($player)));

        $boar->get_caracs();
        $boar->putBonus(['pv' => -1000]);
        PlayerService::ProcessTargetDeath($player, $boar);

        $page = $book->pages($player)[0];
        $this->assertStringEndsWith(', vaincu 1 fois', $page->lines[0]);
        $this->assertSame('img/items/viande_crue_mini.webp', $page->pinned['Viande crue']);
        $this->assertFalse($page->isSketch);
        $this->assertGreaterThanOrEqual(1, $book->size($player));
    }

    public function testEnteringAPlaceOpensItsPage(): void
    {
        $admin = new BiomeAdminService($this->link);
        $type = $admin->saveType(0, 'test_carnet_bois', 'Bois', '#224422');
        $admin->saveBiome(0, self::PLAN, $type, 'Bois du carnet', '0,0 3,0 3,3 0,3', 0);
        $player = $this->createRealPlayer('GmCarnet');
        $moves = new CharacterMoveService($this->link);

        $moves->move((int) $player->id, $this->coordsIdOn(self::PLAN, 9, 9));
        $this->assertSame([], (new PlaceBook($this->link))->pages($player));
        $moves->move((int) $player->id, $this->coordsIdOn(self::PLAN, 1, 1));

        $pages = (new PlaceBook($this->link))->pages($player);
        $this->assertSame([['Bois du carnet', ['Plan du carnet, le ' . date('d/m/y')]]], array_map(static fn (Page $page): array => [$page->title, $page->lines], $pages));
        $this->assertStringContainsString('<small>1 pour l\'instant</small>', NotebookView::render(new Player($player->id), 'places'), 'how many there are stays a secret');

        // Teleported there, nobody walked in: opening the notebook is enough
        $newcomer = $this->createRealPlayer('GmCarnetPose');
        $moves->move((int) $newcomer->id, $this->coordsIdOn(self::PLAN, 2, 2), BiomeEvents::None);
        Modules::force(Module::BiomesDisplay, true);
        $this->assertCount(1, (new PlaceBook($this->link))->pages(new Player($newcomer->id)));
    }

    public function testNothingIsWrittenWhileTheModuleIsOff(): void
    {
        Modules::force(Module::Notebook, false);
        $player = $this->createRealPlayer('GmCarnet');
        (new CreatureBook($this->link))->kill((int) $player->id, 'sanglier', ['Viande crue']);

        $this->assertSame([], (new Discoveries($this->link))->in((int) $player->id, Book::Creatures));
        $this->assertStringContainsString('fermé', NotebookView::render($player, ''));
    }
}
