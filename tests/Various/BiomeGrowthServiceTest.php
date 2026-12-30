<?php

namespace Tests\Various;

use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\BiomeGrowthService;
use App\Service\Map\GroundLayerService;
use App\Service\PlantsService;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

class BiomeGrowthServiceTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'plan_test_biome_growth';

    private string $plant;
    private int $plantId;
    private int $biomeId;
    private int $typeId;

    /** A ground terrain of the test, its plain tile, and a transition between it and an unknown terrain */
    private const MOSS = 'test_growth_mousse';
    private const MOSS_TILE = 'test_growth_mousse_tile';
    private const MOSS_EDGE = 'test_growth_mousse_edge';

    protected function setUp(): void
    {
        parent::setUp();
        $plant = $this->link->fetchAssociative("SELECT id, name FROM races WHERE type_kind = 'plant' ORDER BY name LIMIT 1");
        if ($plant === false) {
            $this->markTestSkipped('Aucun type de plante au catalogue.');
        }
        $this->plant = (string) $plant['name'];
        $this->plantId = (int) $plant['id'];

        $this->purgePlan($this->link, self::PLAN);
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN]);
        // A row of four cells with ground, the last one under a fire
        foreach ([0, 1, 2, 3] as $x) {
            $this->link->insert('map_tiles', ['name' => 'herbe', 'coords_id' => $this->coordsIdOn(self::PLAN, $x, 0)]);
        }
        $this->link->insert('map_elements', ['name' => 'feu', 'coords_id' => $this->coordsIdOn(self::PLAN, 3, 0), 'endTime' => 0]);

        $admin = new BiomeAdminService($this->link);
        $this->typeId = $admin->saveType(0, 'test_growth_prairie', 'Prairie', '#88aa44');
        $this->biomeId = $admin->saveBiome(0, self::PLAN, $this->typeId, 'Prairie', '0,0 5,0 5,1 0,1', 0)['id'];
        Modules::force(Module::Biomes, true);
        Modules::force(Module::BiomesGrowth, true);
    }

    protected function tearDown(): void
    {
        Modules::reset();
        $this->purgePlan($this->link, self::PLAN);
        $this->link->executeStatement("DELETE FROM biome_types WHERE name = 'test_growth_prairie'");
        $this->link->executeStatement("DELETE FROM biome_types WHERE name = 'test_growth_caverne'");
        $this->link->executeStatement("DELETE FROM terrain_colors WHERE layer = 'tiles' AND name = ?", [self::MOSS]);
        $this->link->executeStatement("DELETE FROM terrain_tiles WHERE layer = 'tiles' AND name IN (?, ?)", [self::MOSS_TILE, self::MOSS_EDGE]);
        parent::tearDown();
    }

    public function testTheBackgroundImageIsGroundWhereNoTileIs(): void
    {
        $bare = $this->coordsIdOn(self::PLAN, 4, 0);
        $this->link->update('plans', ['bg' => 'img/tiles/' . self::MOSS_TILE . '.png'], ['slug' => self::PLAN]);
        $this->population(100);

        $this->assertContains($bare, $this->grow());

        // A palette without that image leaves the bare cell out
        $this->link->insert('biome_type_grounds', ['biome_type_id' => $this->typeId, 'terrain' => self::MOSS, 'weight' => 100]);
        $this->link->executeStatement("DELETE FROM players WHERE player_type = 'plant' AND coords_id = ?", [$bare]);
        $this->assertNotContains($bare, $this->grow());
    }

    public function testGrowsOnFreeGroundUpToTheDensity(): void
    {
        // 60 per 100 of the 4 cells with ground: 2 (the bare fifth cell would make it 3)
        $this->population(60);

        $grown = $this->grow();

        $this->assertCount(2, $grown, 'the density stops the third');
        $this->assertSame(2, $this->plantsOnPlan());
        $this->assertNotContains($this->coordsIdOn(self::PLAN, 3, 0), $grown, 'nothing grows under the fire');
    }

    public function testPlantsAlreadyThereCountTowardsTheDensity(): void
    {
        PlantsService::plantAt($this->plant, $this->coordsIdOn(self::PLAN, 0, 0));
        $this->population(60);

        $this->assertCount(1, $this->grow());
        $this->assertSame(2, $this->plantsOnPlan());
    }

    public function testAGroundPaletteKeepsGrowthOnItsTerrains(): void
    {
        $position = (int) $this->link->fetchOne("SELECT COALESCE(MAX(position), 0) + 1 FROM terrain_colors WHERE layer = 'tiles'");
        $this->link->insert('terrain_colors', ['layer' => 'tiles', 'position' => $position, 'name' => self::MOSS]);
        $this->link->insert('terrain_tiles', ['layer' => 'tiles', 'name' => self::MOSS_TILE, 'color' => self::MOSS]);
        // Half moss, half a terrain outside the palette
        $this->link->insert('terrain_tiles', ['layer' => 'tiles', 'name' => self::MOSS_EDGE, 'wang_id' => "0,$position,0,$position,0,999,0,999"]);
        $this->link->update('map_tiles', ['name' => self::MOSS_TILE], ['coords_id' => $this->coordsIdOn(self::PLAN, 0, 0)]);
        $this->link->update('map_tiles', ['name' => self::MOSS_EDGE], ['coords_id' => $this->coordsIdOn(self::PLAN, 1, 0)]);
        (new BiomeAdminService($this->link))->saveGrounds($this->typeId, [self::MOSS => 100]);
        $this->population(100);

        $this->assertSame([$this->coordsIdOn(self::PLAN, 0, 0)], $this->grow(), 'only the moss tile: not the grass, nor the half-moss edge');
    }

    public function testACoveredCellLowersTheDensity(): void
    {
        $this->population(60);
        (new GroundLayerService())->lay('routes', 'route', $this->tile(0, 0, self::PLAN), (int) $this->createRealPlayer('GmPaveur')->id);

        $this->assertCount(1, $this->grow(), '60 per 100 of the 3 uncovered cells');
    }

    public function testTheTopmostBiomeThatSetsTheGrowthDecides(): void
    {
        $this->population(100);
        $admin = new BiomeAdminService($this->link);
        // Over the cells 0 and 1 of the meadow
        $pond = $admin->saveBiome(0, self::PLAN, $this->typeId, 'Mare', '0,0 2,0 2,1 0,1', 1)['id'];
        $cap = fn (int $biomeId): int => (new BiomeGrowthService($this->link))->cap(
            ['biome_id' => $biomeId, 'density' => 100, 'z_min' => 0, 'z_max' => 0]
        );

        $this->assertSame(4, $cap($this->biomeId), 'the pond sets nothing: the meadow grows through it');

        $admin->savePopulation($pond, $this->plantId, 3, 100, 1, 1);
        $this->assertSame(4, $cap($this->biomeId), 'the pond sets another level only');

        $admin->savePopulation($pond, $this->plantId, 3, 50, 0, 0);
        $this->assertSame([2, 2], [$cap($this->biomeId), $cap($pond)]);

        $admin->saveNothingGrows($pond, true);
        $this->assertSame([2, 0], [$cap($this->biomeId), $cap($pond)], 'nothing grows in the pond, the meadow included');
        $this->assertSame([$this->coordsIdOn(self::PLAN, 2, 0)], $this->grow());
    }

    public function testALevelGrowsOnTheGroundsOfItsOwnType(): void
    {
        $position = (int) $this->link->fetchOne("SELECT COALESCE(MAX(position), 0) + 1 FROM terrain_colors WHERE layer = 'tiles'");
        $this->link->insert('terrain_colors', ['layer' => 'tiles', 'position' => $position, 'name' => self::MOSS]);
        $this->link->insert('terrain_tiles', ['layer' => 'tiles', 'name' => self::MOSS_TILE, 'color' => self::MOSS]);
        foreach ([[0, self::MOSS_TILE], [1, 'herbe']] as [$x, $tile]) {
            $this->link->insert('map_tiles', ['name' => $tile, 'coords_id' => $this->coordsIdOn(self::PLAN, $x, 0, -1)]);
        }
        $admin = new BiomeAdminService($this->link);
        $cavern = $admin->saveType(0, 'test_growth_caverne', 'Caverne', '#555555');
        $admin->saveGrounds($cavern, [self::MOSS => 100]);
        $admin->saveLevels($this->typeId, [['z_min' => null, 'z_max' => -1, 'type_id' => $cavern]]);
        $admin->savePopulation($this->biomeId, $this->plantId, 3, 100, -1, 0);

        $grown = $this->grow();

        $this->assertContains($this->coordsIdOn(self::PLAN, 0, 0, -1), $grown, 'the moss of the cavern');
        $this->assertNotContains($this->coordsIdOn(self::PLAN, 1, 0, -1), $grown, 'not its grass');
        $this->assertCount(4, $grown, 'and the three free cells of the meadow, on any ground');
    }

    public function testWhatGrowsInACavernIsSetOnceOnItsType(): void
    {
        $admin = new BiomeAdminService($this->link);
        $cavern = $admin->saveType(0, 'test_growth_caverne', 'Caverne', '#555555');
        $admin->saveLevels($this->typeId, [['z_min' => null, 'z_max' => -1, 'type_id' => $cavern]]);
        $admin->saveTypePopulations($cavern, [$this->plantId => ['chance' => 3, 'density' => 100]]);
        // Two meadows of two cells underground; a plant of the first one's own at every level
        $admin->saveBiome($this->biomeId, self::PLAN, $this->typeId, 'Prairie', '0,0 2,0 2,1 0,1', 0);
        $admin->saveBiome(0, self::PLAN, $this->typeId, 'Autre prairie', '2,0 4,0 4,1 2,1', 0);
        $other = (int) $this->link->fetchOne("SELECT id FROM races WHERE type_kind = 'plant' AND id <> ? ORDER BY name LIMIT 1", [$this->plantId]);
        $admin->savePopulation($this->biomeId, $other, 3, 100, -1, 0);
        $under = array_map(fn (int $x): int => $this->coordsIdOn(self::PLAN, $x, 0, -1), [0, 1, 2, 3]);
        foreach ($under as $coordsId) {
            $this->link->insert('map_tiles', ['name' => 'herbe', 'coords_id' => $coordsId]);
        }

        $grown = $this->grow();

        $this->assertEqualsCanonicalizing($under, array_values(array_intersect($grown, $under)), 'under both meadows');
        $this->assertSame([$this->plant], $this->link->fetchFirstColumn(
            "SELECT DISTINCT p.race FROM players p WHERE p.coords_id IN (" . implode(',', $under) . ") AND p.player_type = 'plant'"
        ), 'the cavern comes before the meadow\'s own plant');
        $this->assertCount(6, $grown, 'the meadow\'s plant on its two surface cells');
        $this->assertSame([], $this->grow(), 'the density is reached');
    }

    public function testNothingGrowsWhileTheModuleIsOff(): void
    {
        $this->population(100);
        Modules::force(Module::BiomesGrowth, false);
        $this->assertSame([], $this->grow());

        Modules::force(Module::BiomesGrowth, true);
        Modules::force(Module::Biomes, false);
        $this->assertSame([], $this->grow(), 'nor while the biomes themselves are off');
    }

    public function testGrowTriggersKeepWorkingInsideABiome(): void
    {
        $inside = $this->coordsIdOn(self::PLAN, 1, 0);
        $outside = $this->coordsIdOn(self::PLAN, 9, 0);
        foreach ([$inside, $outside] as $coordsId) {
            $this->link->insert('map_triggers', ['name' => 'grow', 'params' => $this->plant, 'coords_id' => $coordsId]);
        }

        $cells = [];
        $res = PlantsService::getTriggerGrow();
        while ($row = $res->fetch_object()) {
            if (in_array((int) $row->coords_id, [$inside, $outside], true)) {
                $cells[] = (int) $row->coords_id;
            }
        }

        $this->assertEqualsCanonicalizing([$inside, $outside], $cells, 'the biome adds to the triggers, it does not replace them');
    }

    private function population(float $density): void
    {
        (new BiomeAdminService($this->link))->savePopulation($this->biomeId, $this->plantId, 3, $density, 0, 0);
    }

    /** @return list<int> */
    private function grow(): array
    {
        // A die that always rolls 1: every free cell gets its plant
        return (new BiomeGrowthService($this->link, static fn (int $sides): int => 1))->growNight();
    }

    private function plantsOnPlan(): int
    {
        return (int) $this->link->fetchOne(
            "SELECT COUNT(*) FROM players p JOIN coords c ON c.id = p.coords_id WHERE c.plan = ? AND p.player_type = 'plant'",
            [self::PLAN]
        );
    }
}
