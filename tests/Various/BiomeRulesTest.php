<?php

namespace Tests\Various;

use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\ActionExecutorService;
use App\Service\BuildingService;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\MaterialService;
use App\Service\Map\SolidGroundService;
use Classes\View;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** Materials painted on cells or set by default on a biome, and building forbidden by a biome. */
#[Group('database')]
class BiomeRulesTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_biome_rules';

    private MaterialService $materials;

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeFixtures();
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN]);
        foreach ([Module::Biomes, Module::Materials, Module::BiomesBuilding, Module::SolidGround] as $module) {
            Modules::force($module, true);
        }

        $this->materials = new MaterialService($this->link);
        $this->materials->save('test_sable', 'Le sable compact', false, 'Le sable s\'effondre.', null, null);
        $this->materials->save('test_argile', 'L\'argile', true, null, '', 'galerie_test');
        // A desert on the cells 0..5, and a lake without material over its cells 4 and 5
        $admin = new BiomeAdminService($this->link);
        $desert = $admin->saveType(0, 'test_rules_desert', 'Désert', '#d9b36c');
        $admin->saveRules($desert, ['material' => 'test_sable', 'can_build' => 0, 'build_refusal' => null]);
        $lake = $admin->saveType(0, 'test_rules_lac', 'Lac', '#3366cc');
        $admin->saveRules($lake, ['material' => null, 'can_build' => 1, 'build_refusal' => null]);
        $admin->saveBiome(0, self::PLAN, $desert, 'Désert', '0,0 6,0 6,1 0,1', 0);
        $admin->saveBiome(0, self::PLAN, $lake, 'Lac', '4,0 6,0 6,1 4,1', 1);
    }

    protected function tearDown(): void
    {
        Modules::reset();
        $this->removeFixtures();
        parent::tearDown();
    }

    private function removeFixtures(): void
    {
        $this->link->executeStatement(
            "UPDATE players p JOIN coords c ON c.id = p.coords_id SET p.coords_id = ? WHERE c.plan = ? AND p.player_type = 'real'",
            [$this->coordsIdOn('gaia', 0, 0), self::PLAN]
        );
        foreach (['players_logs', 'map_materials'] as $table) {
            $this->link->executeStatement("DELETE t FROM {$table} t JOIN coords c ON c.id = t.coords_id WHERE c.plan = ?", [self::PLAN]);
        }
        $this->purgePlan($this->link, self::PLAN);
        $this->link->executeStatement("DELETE FROM biome_types WHERE name LIKE 'test_rules_%'");
        $this->link->executeStatement("DELETE FROM materials WHERE code LIKE 'test_%'");
    }

    public function testACellTakesItsPaintedMaterialThenItsBiomesThenRock(): void
    {
        $this->assertSame('Le sable compact', $this->materialAt(1));
        $this->assertSame('Le sable compact', $this->materialAt(4), 'the lake sets none: the desert under it');
        $this->assertSame('La roche', $this->materialAt(9), 'outside any biome');

        $this->paint('test_argile', 1);
        $this->assertSame('L\'argile', $this->materialAt(1));
        $this->paint('test_sable', 1);
        $this->assertSame('Le sable compact', $this->materialAt(1), 'one material per cell');

        Modules::force(Module::Materials, false);
        $this->assertSame('La roche', $this->materialAt(1));
        $this->assertNull($this->materials->digRefusal($this->at(1)), 'diggable as before');
    }

    public function testAMountainAtTheSurfaceStopsShotsAndPushes(): void
    {
        $shot = fn (int $z): ?string => (new BuildingService())->lineOfFireReport($this->at(8, $z), $this->at(10, $z))['blockerName'];

        $this->assertSame('La roche', $shot(-1), 'no ground underground');
        $this->assertNull($shot(0), 'open air');

        $this->paint('test_argile', 9, 0);
        $this->link->insert('map_tiles', ['name' => 'herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, 9, 0, 0)]);
        $this->assertSame('L\'argile', $shot(0), 'painted over a ground, at the surface');
        $this->assertFalse(View::is_free($this->at(9, 0)));

        Modules::force(Module::Materials, false);
        $this->assertNull($shot(0));
    }

    public function testAGalleryPaintedWhereDiggingIsForbiddenIsOpen(): void
    {
        $this->link->insert('map_tiles', ['name' => 'caverne', 'coords_id' => $this->coordsIdOn(self::PLAN, 1, 0, -1)]);

        $this->assertNull((new BuildingService())->lineOfFireReport($this->at(0), $this->at(2))['blocker']);
        $this->assertTrue(View::is_free($this->at(1)));
    }

    public function testAMaterialThatCannotBeDugRefusesForFree(): void
    {
        [$digger, $dig] = $this->digger(3, -1);
        $maxA = $digger->getRemaining('a');

        $this->assertTrue($dig(2)->isBlocked());
        $this->assertSame($maxA, PlayerFactory::legacy((int) $digger->id)->getRemaining('a'));
    }

    public function testDiggingAMountainOpensItOnTheGroundPreparedUnderIt(): void
    {
        [$digger, $dig] = $this->digger(8, 0);
        $this->assertTrue($dig(9)->isBlocked(), 'nothing to dig in the open air');

        foreach ([7, 9] as $x) {
            $this->paint('test_argile', $x, 0);
        }
        $this->link->insert('map_tiles', ['name' => 'herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, 9, 0, 0)]);

        $this->assertTrue($dig(9)->isSuccess());
        $this->assertTrue($dig(7)->isSuccess());
        $this->assertSame('herbe', $this->groundAt(9, 0), 'the ground that was under it');
        $this->assertSame('galerie_test', $this->groundAt(7, 0), 'the material\'s own');
        $this->assertFalse((new SolidGroundService($this->link))->isFull($this->at(9, 0)));
        $this->assertSame(0, $this->itemOrSkip('pierre')->get_n($digger), 'clay gives nothing');
    }

    public function testBuildingIsForbiddenToPlayersOnlyWhereTheTopmostBiomeSaysSo(): void
    {
        $refusal = fn (int $x, bool $editor = false): ?string => BuildingService::siteRefusal($this->link, 'mur_pierre', $this->at($x, 0), overScenery: $editor);

        $this->assertStringContainsString('on ne peut pas construire ici', (string) $refusal(1));
        $this->assertNull($refusal(1, true));
        $this->assertNull($refusal(4), 'the lake allows it');
        $this->assertNull($refusal(9));
    }

    public function testAMaterialInUseIsNotDeleted(): void
    {
        $this->paint('test_argile', 1);
        $this->assertSame(['cells' => 1, 'types' => []], $this->materials->usage()['test_argile']);
        $this->assertSame(['cells' => 0, 'types' => ['Désert']], $this->materials->usage()['test_sable']);

        $this->expectException(\RuntimeException::class);
        $this->materials->delete('test_argile');
    }

    /** @return array{\Classes\Player, callable(int): \App\Action\ActionResults} a digger at (x, 0), and their dig at another x */
    private function digger(int $x, int $z): array
    {
        $digger = $this->createRealPlayer('GmSapeur');
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, $x, 0, $z), $digger->id]);
        $digger->getCoords();
        $digger->get_caracs();

        return [$digger, fn (int $digX) => (new ActionExecutorService(
            $this->actionOrSkip('creuser'),
            $digger,
            $digger,
            input: ['digX' => (string) $digX, 'digY' => '0']
        ))->executeAction()];
    }

    private function paint(string $code, int $x, int $z = -1): void
    {
        $this->materials->paint($code, $this->coordsIdOn(self::PLAN, $x, 0, $z));
    }

    private function materialAt(int $x): string
    {
        return $this->materials->at($this->at($x))['label'];
    }

    private function groundAt(int $x, int $z): mixed
    {
        return $this->link->fetchOne('SELECT name FROM map_tiles WHERE coords_id = ?', [$this->coordsIdOn(self::PLAN, $x, 0, $z)]);
    }

    private function at(int $x, int $z = -1): object
    {
        return $this->tile($x, 0, self::PLAN, $z);
    }
}
