<?php

namespace Tests\Various;

use App\Service\Map\BiomeAdminService;
use App\Service\Map\BiomeAutoRulesService;
use App\Service\Map\GroundBlendService;
use App\Service\TerrainTransitionService;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

class GroundBlendServiceTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'plan_test_fondus';

    private string $root;
    private GroundBlendService $blends;
    /** @var array<string, mixed> */
    private array $terrains;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgePlan($this->link, self::PLAN);
        $this->root = sys_get_temp_dir() . '/aoo_fondus_' . getmypid();
        mkdir($this->root . '/img/tiles', 0777, true);
        foreach (['test_fondu_herbe' => 0x00FF00, 'test_fondu_sable' => 0xFFFF00] as $name => $colour) {
            $image = imagecreatetruecolor(50, 50);
            imagefill($image, 0, 0, $colour);
            imagepng($image, $this->root . '/img/tiles/' . $name . '.png');
        }
        $this->terrains = (new TerrainTransitionService())->loadTerrains();
        $this->blends = new GroundBlendService($this->link, new TerrainTransitionService($this->root));
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN, 'bg' => 'img/tiles/test_fondu_herbe.png']);
        $admin = new BiomeAdminService($this->link);
        $rule = static fn (int $type): array => ['type' => $type, 'trees' => false];
        (new BiomeAutoRulesService($this->link))->save(self::PLAN, ['ground' => [
            'test_fondu_sable' => $rule($admin->saveType(0, 'test_fondu_sable', 'Sable', '#ddcc88')),
            'test_fondu_herbe' => $rule($admin->saveType(0, 'test_fondu_herbe', 'Herbe', '#88aa44')),
        ]]);
        // One sand tile in a square of 5 by 5 cells, of which only the west column has a ground
        $this->lay('test_fondu_sable', 2, 2);
        foreach (range(0, 4) as $y) {
            $this->lay('test_fondu_herbe', 0, $y);
        }
        $this->lay('test_fondu_herbe', 4, 0);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->root . '/img/tiles/*') ?: []);
        array_map(rmdir(...), [$this->root . '/img/tiles', $this->root . '/img', $this->root]);
        (new TerrainTransitionService())->saveTerrains($this->terrains + [TerrainTransitionService::GROUND_LAYER => ['colors' => [], 'tiles' => []]]);
        $this->purgePlan($this->link, self::PLAN);
        $this->link->executeStatement('DELETE FROM biome_auto_rules WHERE plan = ?', [self::PLAN]);
        $this->link->executeStatement("DELETE FROM biome_types WHERE name LIKE 'test\\_fondu\\_%'");
        parent::tearDown();
    }

    public function testAPatchStaysAndItsNeighboursBlendIntoIt(): void
    {
        $before = $this->map();
        $done = $this->blends->blend(self::PLAN, 1);

        $this->assertSame([8, 8, []], [$done['cells'], $done['generated'], $done['missing']]);
        $now = $this->map();
        $this->assertSame('test_fondu_sable', $now['2,2']);
        // North-west of the patch: only its bottom right corner is sand
        $this->assertSame('trans_test_fondu_herbe_test_fondu_sable_aaba', $now['1,3']);
        $this->assertSame('test_fondu_herbe', $now['0,3']);
        $this->assertSame(0, $this->blends->blend(self::PLAN, 1)['generated'], 'blended again, the same tiles');
        $this->assertEquals($now, $this->map());

        $this->blends->unblend(self::PLAN);
        $this->assertEquals($before, $this->map());
    }

    public function testTheShadesOfABiomeBlendWithoutBeingALimit(): void
    {
        $this->link->executeStatement(
            "UPDATE biome_auto_rules SET biome_type_id = (SELECT id FROM biome_types WHERE name = 'test_fondu_herbe') WHERE plan = ? AND name = 'test_fondu_sable'",
            [self::PLAN]
        );

        $this->assertSame([], $this->blends->corners(self::PLAN, 1));
        $this->assertCount(8, $this->blends->corners(self::PLAN, 1, true));
    }

    public function testAPatchOfOneCellGoesAndComesBack(): void
    {
        $before = $this->map();
        $this->assertSame(1, $this->blends->blend(self::PLAN)['cells']);
        $this->assertSame('test_fondu_herbe', $this->map()['2,2']);

        $this->blends->unblend(self::PLAN);
        $this->assertEquals($before, $this->map());
    }

    public function testAGroundPaintedSinceStays(): void
    {
        $this->blends->blend(self::PLAN, 1);
        $this->link->update('map_tiles', ['name' => 'test_fondu_sable'], ['coords_id' => $this->coordsIdOn(self::PLAN, 1, 2)]);

        $this->assertContains([1, 2, 'test_fondu_sable'], $this->blends->grounds(self::PLAN));
        $this->blends->unblend(self::PLAN);
        $this->assertSame('test_fondu_sable', $this->map()['1,2']);
    }

    private function lay(string $tile, int $x, int $y): void
    {
        $this->link->insert('map_tiles', ['name' => $tile, 'coords_id' => $this->coordsIdOn(self::PLAN, $x, $y)]);
    }

    /** @return array<string, string> "x,y" => tile */
    private function map(): array
    {
        return $this->link->fetchAllKeyValue("SELECT CONCAT(c.x, ',', c.y), t.name FROM map_tiles t JOIN coords c ON c.id = t.coords_id WHERE c.plan = ?", [self::PLAN]);
    }
}
