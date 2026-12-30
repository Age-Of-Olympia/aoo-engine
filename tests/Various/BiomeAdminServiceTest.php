<?php

namespace Tests\Various;

use App\Factory\EntityManagerFactory;
use App\Service\Map\BiomeAdminService;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\PlanFixtureTrait;

class BiomeAdminServiceTest extends TestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_biome_admin';
    private const OTHER_PLAN = 'test_biome_admin_2';

    private Connection $db;
    private BiomeAdminService $service;

    protected function setUp(): void
    {
        $this->db = EntityManagerFactory::getEntityManager()->getConnection();
        $this->tearDown();
        foreach ([self::PLAN, self::OTHER_PLAN] as $plan) {
            $this->db->insert('plans', ['slug' => $plan, 'name' => $plan]);
        }
        $this->service = new BiomeAdminService($this->db);
    }

    protected function tearDown(): void
    {
        $this->purgePlan($this->db, self::PLAN);
        $this->purgePlan($this->db, self::OTHER_PLAN);
        $this->db->executeStatement("DELETE l FROM biome_levels l JOIN biome_types t ON t.id = l.biome_type_id WHERE t.name LIKE 'test_admin_%'");
        $this->db->executeStatement("DELETE FROM biome_types WHERE name LIKE 'test_admin_%'");
        $this->db->executeStatement("DELETE FROM terrain_colors WHERE layer = 'tiles' AND name IN ('test_admin_mousse', 'test_admin_tourbe')");
    }

    public function testParseZoneReadsCornersWhateverTheSeparator(): void
    {
        $this->assertSame([[0, 0], [10, 0], [10, -8]], BiomeAdminService::parseZone(" 0,0  10,0;\n10,-8 "));
    }

    public function testParseZoneRefusesGarbageAndTooFewCorners(): void
    {
        foreach (['0,0 10 10,8', '0,0 1,1'] as $text) {
            try {
                BiomeAdminService::parseZone($text);
                $this->fail('accepted: ' . $text);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSaveComputesTheCellsAndDeleteBringsBackTheBiomeBelow(): void
    {
        $type = $this->service->saveType(0, 'test_admin_foret', 'Forêt', '#336633');
        $forest = $this->service->saveBiome(0, self::PLAN, $type, 'Forêt', '0,0 4,0 4,4 0,4', 0);
        $glade = $this->service->saveBiome(0, self::PLAN, $type, 'Clairière', '1,1 3,1 3,3 1,3', 1);

        $this->assertSame(['id' => $forest['id'], 'cells' => 16], $this->service->saveBiome(
            $forest['id'], self::PLAN, $type, 'Forêt', '0,0 4,0 4,4 0,4', 0
        ), 'the glade on top takes none of its cells');
        $this->assertSame(4, $glade['cells']);

        $this->service->deleteBiome($glade['id']);

        $this->assertSame(16, (int) $this->db->fetchOne('SELECT COUNT(*) FROM biome_cells WHERE biome_id = ?', [$forest['id']]));
    }

    public function testTheDefaultBiomeTakesWhatNoZoneCovers(): void
    {
        foreach ([[0, 0], [4, 3]] as [$x, $y]) {
            $this->db->insert('coords', ['x' => $x, 'y' => $y, 'z' => 0, 'plan' => self::PLAN]);
            $this->db->insert('map_tiles', ['name' => 'herbe', 'coords_id' => (int) $this->db->lastInsertId()]);
        }
        $type = $this->service->saveType(0, 'test_admin_foret', 'Forêt', '#336633');
        // The map spans 5 × 4 cells
        $default = $this->service->saveBiome(0, self::PLAN, $type, 'Prairie', '', 0, isDefault: true);
        $this->assertSame(20, $default['cells']);
        $cellsLeft = fn (): int => (int) $this->db->fetchOne('SELECT COUNT(*) FROM biome_cells WHERE biome_id = ?', [$default['id']]);

        $lake = $this->service->saveBiome(0, self::PLAN, $type, 'Lac', '0,0 2,0 2,2 0,2', 1)['id'];
        $this->assertSame(16, $cellsLeft());
        $this->service->saveBiome($lake, self::PLAN, $type, 'Lac', '0,0 1,0 1,1 0,1', 1);
        $this->assertSame(19, $cellsLeft(), 'the cells the lake leaves');

        // Tiled neither shows it nor deletes it
        $pulled = $this->service->zonesOf(self::PLAN);
        $this->assertSame(['Lac'], array_column($pulled['zones'], 'name'));
        $this->assertSame(['Lac'], $this->service->pushZones(self::PLAN, [], $pulled['version'])['deleted']);
        $this->assertSame(20, $cellsLeft());

        $this->expectException(InvalidArgumentException::class);
        $this->service->saveBiome(0, self::PLAN, $type, 'Autre', '', 0, isDefault: true);
    }

    public function testAnOutlineFromTheEditorKeepsTheBiomeOrStacksANewOneOnTop(): void
    {
        $type = $this->service->saveType(0, 'test_admin_foret', 'Forêt', '#336633');
        $forest = $this->service->saveBiome(0, self::PLAN, $type, 'Forêt', '0,0 4,0 4,4 0,4', 3, null, -1, 0);

        $this->assertSame(['id' => $forest['id'], 'cells' => 4], $this->service->saveOutline(self::PLAN, $forest['id'], '0,0 2,0 2,2 0,2'));
        $this->assertSame(
            ['name' => 'Forêt', 'stack_order' => 3, 'z_min' => -1, 'z_max' => 0],
            $this->db->fetchAssociative('SELECT name, stack_order, z_min, z_max FROM biomes WHERE id = ?', [$forest['id']])
        );

        $glade = $this->service->saveOutline(self::PLAN, 0, '0,0 1,0 1,1 0,1', $type, 'Clairière');
        $this->assertSame(4, (int) $this->db->fetchOne('SELECT stack_order FROM biomes WHERE id = ?', [$glade['id']]));

        $this->expectException(InvalidArgumentException::class);
        $this->service->saveOutline(self::OTHER_PLAN, $forest['id'], '0,0 2,0 2,2 0,2');
    }

    public function testTheExtensionPushReplacesThePlanZonesInItsOrder(): void
    {
        $this->service->saveType(0, 'test_admin_foret', 'Forêt', '#336633');
        $type = $this->service->saveType(0, 'test_admin_lac', 'Lac', '#3366cc');
        $lake = $this->service->saveBiome(0, self::PLAN, $type, 'Lac', '0,0 2,0 2,2 0,2', 0)['id'];
        $this->service->saveBiome(0, self::PLAN, $type, 'Mare', '5,5 6,5 6,6 5,6', 0);
        $pulled = $this->service->zonesOf(self::PLAN);
        $this->assertSame(['Lac', 'Mare'], array_column($pulled['zones'], 'name'));

        // A forest drawn under the lake, the pond erased
        $report = $this->service->pushZones(self::PLAN, [
            ['type' => 'test_admin_foret', 'name' => 'Bois', 'zone' => [[0, 0], [4, 0], [4, 4], [0, 4]]],
            $pulled['zones'][0],
        ], $pulled['version']);

        $this->assertSame(['created' => 1, 'updated' => 1, 'deleted' => ['Mare']], array_diff_key($report, ['version' => true, 'ids' => true]));
        $this->assertSame($lake, $report['ids'][1], 'ids in the order pushed');
        $this->assertSame(4, (int) $this->db->fetchOne('SELECT COUNT(*) FROM biome_cells WHERE biome_id = ?', [$lake]), 'the lake stays on top');
        $this->assertSame($report['version'], $this->service->zonesOf(self::PLAN)['version']);

        $this->expectExceptionCode(409);
        $this->service->pushZones(self::PLAN, [], $pulled['version']);
    }

    public function testAPushFromAnExtensionWithoutLevelsKeepsThem(): void
    {
        $type = $this->service->saveType(0, 'test_admin_lac', 'Lac', '#3366cc');
        $this->service->saveBiome(0, self::PLAN, $type, 'Lac', '0,0 2,0 2,2 0,2', 0, null, 0, 0);
        $levels = fn (): array => array_map(
            static fn (array $zone): array => [$zone['name'], $zone['z_min'], $zone['z_max']],
            $this->service->zonesOf(self::PLAN)['zones']
        );

        $pulled = $this->service->zonesOf(self::PLAN);
        $old = array_diff_key($pulled['zones'][0], ['z_min' => true, 'z_max' => true]);
        $report = $this->service->pushZones(self::PLAN, [['name' => 'Étang'] + $old], $pulled['version']);
        $this->assertSame([['Étang', 0, 0]], $levels());

        $this->service->pushZones(self::PLAN, [['z_min' => -2, 'z_max' => null] + $old], $report['version']);
        $this->assertSame([['Lac', -2, null]], $levels());

        $lake = (int) $pulled['zones'][0]['id'];
        // A player's board on that plan: its weather may have changed
        $watcher = (int) $this->db->fetchOne('SELECT MIN(id) FROM players');
        $this->db->executeStatement('REPLACE INTO board_views (player_id, plan, z, x_min, x_max, y_min, y_max, stale) VALUES (?, ?, 0, 0, 1, 0, 1, 0)', [$watcher, self::PLAN]);
        $this->service->saveBiomeLevels($lake, null, 1);
        $this->assertSame(1, (int) $this->db->fetchOne('SELECT stale FROM board_views WHERE player_id = ?', [$watcher]));
        $this->db->delete('board_views', ['player_id' => $watcher]);
        $this->assertSame(['biome-' . $lake => ['id' => $lake, 'name' => 'Lac', 'z_min' => null, 'z_max' => 1]], $this->service->levelsOnPlan(self::PLAN));
    }

    public function testATypeHasOneOtherTypePerLevelAtMost(): void
    {
        $forest = $this->service->saveType(0, 'test_admin_foret', 'Forêt', '#336633');
        $cavern = $this->service->saveType(0, 'test_admin_caverne', 'Caverne', '#555555');
        $sky = $this->service->saveType(0, 'test_admin_ciel', 'Ciel', '#99ccff');
        $this->service->saveLevels($forest, [
            ['z_min' => null, 'z_max' => -1, 'type_id' => $cavern],
            ['z_min' => 1, 'z_max' => null, 'type_id' => $sky],
        ]);
        $this->assertSame(['Ciel', 'Caverne'], array_column($this->service->levels($forest), 'type'));

        foreach ([
            'itself' => [['z_min' => -1, 'z_max' => -1, 'type_id' => $forest]],
            'twice' => [['z_min' => null, 'z_max' => -1, 'type_id' => $cavern], ['z_min' => -3, 'z_max' => -3, 'type_id' => $sky]],
        ] as $case => $levels) {
            try {
                $this->service->saveLevels($forest, $levels);
                $this->fail($case . ' accepted');
            } catch (InvalidArgumentException) {
                $this->assertCount(2, $this->service->levels($forest), $case);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        $this->service->deleteType($cavern);
    }

    public function testAPushWithAnUnknownTypeWritesNothing(): void
    {
        $type = $this->service->saveType(0, 'test_admin_lac', 'Lac', '#3366cc');
        $this->service->saveBiome(0, self::PLAN, $type, 'Lac', '0,0 2,0 2,2 0,2', 0);
        $pulled = $this->service->zonesOf(self::PLAN);

        try {
            $this->service->pushZones(self::PLAN, [
                ['type' => 'test_admin_lac', 'name' => 'Étang', 'zone' => [[5, 5], [6, 5], [6, 6]]],
                ['type' => 'test_admin_volcan', 'name' => 'Cratère', 'zone' => [[9, 9], [12, 9], [12, 12]]],
            ], $pulled['version']);
            $this->fail('unknown type accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Cratère', $e->getMessage());
        }

        $this->assertSame($pulled, $this->service->zonesOf(self::PLAN));
    }

    public function testMovingABiomeToAnotherPlanClearsItsOldPlan(): void
    {
        $type = $this->service->saveType(0, 'test_admin_lac', 'Lac', '#3366cc');
        $lake = $this->service->saveBiome(0, self::PLAN, $type, 'Lac', '0,0 2,0 2,2 0,2', 0);

        $this->service->saveBiome($lake['id'], self::OTHER_PLAN, $type, 'Lac', '0,0 2,0 2,2 0,2', 0);

        $this->assertSame([self::OTHER_PLAN], $this->db->fetchFirstColumn(
            'SELECT DISTINCT p.slug FROM biome_cells c JOIN plans p ON p.id = c.plan_id WHERE c.biome_id = ?',
            [$lake['id']]
        ));
    }

    public function testAUsedTypeCanBeRenamedButNotToATakenName(): void
    {
        $type = $this->service->saveType(0, 'test_admin_bois', 'Bois', '#336633');
        $this->service->saveType(0, 'test_admin_marais', 'Marais', '#556644');
        $wood = $this->service->saveBiome(0, self::PLAN, $type, 'Bois', '0,0 2,0 2,2 0,2', 0);

        $this->assertSame($type, $this->service->saveType($type, 'test_admin_foret_claire', 'Bois', '#336633'));
        $this->assertSame($type, (int) $this->db->fetchOne('SELECT biome_type_id FROM biomes WHERE id = ?', [$wood['id']]));

        $this->expectException(InvalidArgumentException::class);
        $this->service->saveType($type, 'test_admin_marais', 'Bois', '#336633');
    }

    public function testAPaletteAddsUpToAHundredPercentOfKnownTerrains(): void
    {
        foreach (['test_admin_mousse', 'test_admin_tourbe'] as $terrain) {
            $position = (int) $this->db->fetchOne("SELECT COALESCE(MAX(position), 0) + 1 FROM terrain_colors WHERE layer = 'tiles'");
            $this->db->insert('terrain_colors', ['layer' => 'tiles', 'position' => $position, 'name' => $terrain]);
        }
        $type = $this->service->saveType(0, 'test_admin_tourbiere', 'Tourbière', '#556644');

        $this->service->saveGrounds($type, ['test_admin_mousse' => 60, 'test_admin_tourbe' => 40]);
        $saved = array_column($this->service->types(), 'grounds', 'id');
        $this->assertSame(['test_admin_mousse' => 60, 'test_admin_tourbe' => 40], $saved[$type]);

        foreach ([['test_admin_mousse' => 60, 'test_admin_tourbe' => 30], ['test_admin_inconnu' => 100]] as $refused) {
            try {
                $this->service->saveGrounds($type, $refused);
                $this->fail('accepted: ' . json_encode($refused));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $saved = array_column($this->service->types(), 'grounds', 'id');
        $this->assertSame(['test_admin_mousse' => 60, 'test_admin_tourbe' => 40], $saved[$type], 'a refused palette changes nothing');
    }

    public function testAZoneCoveringNothingAndAUsedTypeAreRefused(): void
    {
        $type = $this->service->saveType(0, 'test_admin_desert', 'Désert', '#ccaa66');

        try {
            $this->service->saveBiome(0, self::PLAN, $type, 'Ligne', '0,0 5,0 10,0', 0);
            $this->fail('a flat zone was accepted');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->service->saveBiome(0, self::PLAN, $type, 'Désert', '0,0 1,0 1,1 0,1', 0);
        $this->expectException(InvalidArgumentException::class);
        $this->service->deleteType($type);
    }

    public function testASelfCrossingOutlineIsRefusedButAClearingIsNot(): void
    {
        $type = $this->service->saveType(0, 'test_admin_foret', 'Forêt', '#336633');

        try {
            $this->service->saveBiome(0, self::PLAN, $type, 'Nœud', '2,0 3,1 3,0 2,1', 0);
            $this->fail('a bowtie outline was accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('2,0 → 3,1 coupe le côté 3,0 → 2,1', $e->getMessage());
        }

        // In along y = 4, around the clearing, back out the same way: sides that run along each other
        $saved = $this->service->saveBiome(0, self::PLAN, $type, 'Forêt', '0,0 10,0 10,10 0,10 0,4 4,4 4,6 6,6 6,4 4,4 0,4', 0);
        $this->assertSame(96, $saved['cells'], '100 cells less the 2 × 2 clearing');
    }
}
