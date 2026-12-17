<?php

namespace Tests\Various;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\BiomeCellService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Tests\Support\PlanFixtureTrait;

class BiomeCellServiceTest extends TestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_biome_cells';
    private const WANG_TILE = 'test_biome_transition';

    private Connection $db;
    private int $planId;
    private int $typeId;

    protected function setUp(): void
    {
        $this->db = EntityManagerFactory::getEntityManager()->getConnection();
        $this->purgePlan($this->db, self::PLAN);
        $this->db->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN]);
        $this->planId = (int) $this->db->lastInsertId();
        $this->db->insert('biome_types', ['name' => 'test_biome_type', 'label' => 'Test']);
        $this->typeId = (int) $this->db->lastInsertId();
    }

    protected function tearDown(): void
    {
        // The plans row takes its biomes and their cells with it
        Modules::reset();
        $this->purgePlan($this->db, self::PLAN);
        $this->db->executeStatement("DELETE FROM biome_types WHERE name = 'test_biome_type'");
        $this->db->executeStatement("DELETE FROM biome_types WHERE name = 'test_biome_level'");
        $this->db->executeStatement('DELETE FROM terrain_tiles WHERE name = ?', [self::WANG_TILE]);
    }

    public function testSquareCoversTheCellsWhoseCentreIsInside(): void
    {
        $this->assertSame(
            [[0, 0], [0, 1], [1, 0], [1, 1]],
            BiomeCellService::cellsInside([[0, 0], [2, 0], [2, 2], [0, 2]])
        );
    }

    public function testDiagonalThroughACentreKeepsThatCell(): void
    {
        // Triangle (0,0) (2,0) (0,2): its long edge passes through the centres of (0,1) and (1,0)
        $this->assertSame([[0, 0], [0, 1], [1, 0]], BiomeCellService::cellsInside([[0, 0], [2, 0], [0, 2]]));
    }

    public function testConcaveOutlineLeavesItsNotchOut(): void
    {
        // An L: 3×3 square without its top-right 2×2 corner
        $cells = BiomeCellService::cellsInside([[0, 0], [3, 0], [3, 1], [1, 1], [1, 3], [0, 3]]);

        $this->assertSame([[0, 0], [0, 1], [0, 2], [1, 0], [2, 0]], $cells);
    }

    public function testSelfCrossingOutlineCountsTheCrossingCellOnce(): void
    {
        // A bowtie whose two diagonals cross on the centre of (2, 0)
        $this->assertSame([[2, 0]], BiomeCellService::cellsInside([[2, 0], [3, 1], [3, 0], [2, 1]]));
    }

    public function testBrokenOutlineCoversNothing(): void
    {
        $this->assertSame([], BiomeCellService::cellsInside([[0, 0], [1, 1]]));
        $this->assertSame([], BiomeCellService::cellsInside(['oops', [0, 0], [2, 2]]));
    }

    public function testACellBelongsToEveryZoneCoveringIt(): void
    {
        $forest = $this->biome('Forêt', [[0, 0], [3, 0], [3, 3], [0, 3]], 0);
        $lake = $this->biome('Lac', [[1, 1], [2, 1], [2, 2], [1, 2]], 1);

        $this->assertSame(10, (new BiomeCellService($this->db))->rebuild($this->planId));
        $this->assertSame([$forest, $lake], $this->biomesAt(1, 1));
        $this->assertSame([$forest], $this->biomesAt(0, 0));
    }

    public function testRebuildReplacesTheOldCells(): void
    {
        $id = $this->biome('Forêt', [[0, 0], [2, 0], [2, 2], [0, 2]], 0);
        (new BiomeCellService($this->db))->rebuild($this->planId);

        $this->db->update('biomes', ['zone' => json_encode([[5, 5], [6, 5], [6, 6], [5, 6]])], ['id' => $id]);

        $this->assertSame(1, (new BiomeCellService($this->db))->rebuild($this->planId));
        $this->assertSame([], $this->biomesAt(0, 0));
        $this->assertSame([$id], $this->biomesAt(5, 5));
    }

    public function testRebuildOfAnAreaMovesOnlyTheMovedZone(): void
    {
        $forest = $this->biome('Forêt', [[0, 0], [10, 0], [10, 10], [0, 10]], 0);
        $old = [[1, 1], [2, 1], [2, 2], [1, 2]];
        $lake = $this->biome('Lac', $old, 1);
        $cells = new BiomeCellService($this->db);
        $cells->rebuild($this->planId);

        $new = [[5, 5], [6, 5], [6, 6], [5, 6]];
        $this->db->update('biomes', ['zone' => json_encode($new)], ['id' => $lake]);

        $this->assertSame(26, $cells->rebuild($this->planId, BiomeCellService::areaOf($new, $old)), 'the forest on x 1..5 × y 1..5, and the lake');
        $this->assertSame([$forest], $this->biomesAt(1, 1));
        $this->assertSame([$forest, $lake], $this->biomesAt(5, 5));
        $this->assertSame([$forest], $this->biomesAt(9, 9));
        $this->assertSame(101, (int) $this->db->fetchOne('SELECT COUNT(*) FROM biome_cells WHERE plan_id = ?', [$this->planId]));
    }

    public function testNamesAtListsTheTopBiomeFirstAndNothingWhileTheModuleIsOff(): void
    {
        $this->biome('Prairie', [[0, 0], [2, 0], [2, 1], [0, 1]], 0);
        $this->biome('Désert', [[1, 0], [3, 0], [3, 1], [1, 1]], 1);
        $cells = new BiomeCellService($this->db);
        $cells->rebuild($this->planId);

        Modules::force(Module::Biomes, true);
        Modules::force(Module::BiomesDisplay, false, [7]);
        $this->assertSame(['Désert', 'Prairie'], $cells->namesAt(self::PLAN, 1, 0, 0, 7));
        $this->assertSame(['Prairie'], $cells->namesAt(self::PLAN, 0, 0, 0, 7));
        $this->assertSame([], $cells->namesAt(self::PLAN, 7, 7, 0, 7));
        $this->assertSame([], $cells->namesAt(self::PLAN, 0, 0, 0, 8), 'not a tester');

        Modules::force(Module::Biomes, false);
        $this->assertSame([], $cells->namesAt(self::PLAN, 0, 0, 0, 7));
    }

    public function testALevelShowsItsDefaultTypeOnceAndTheBiomesLimitedToIt(): void
    {
        $this->db->insert('biome_types', ['name' => 'test_biome_level', 'label' => 'Caverne']);
        $this->db->insert('biome_levels', ['biome_type_id' => $this->typeId, 'z_max' => -1, 'level_type_id' => (int) $this->db->lastInsertId()]);
        $this->biome('Bois du Nord', [[0, 0], [2, 0], [2, 1], [0, 1]], 0);
        $this->biome('Bois du Sud', [[1, 0], [3, 0], [3, 1], [1, 1]], 1);
        $lake = $this->biome('Lac', [[1, 0], [2, 0], [2, 1], [1, 1]], 2);
        $this->db->update('biomes', ['z_min' => 0, 'z_max' => 0], ['id' => $lake]);
        $cells = new BiomeCellService($this->db);
        $cells->rebuild($this->planId);
        Modules::force(Module::Biomes, true);
        Modules::force(Module::BiomesDisplay, true);

        $this->assertSame(['Lac', 'Bois du Sud', 'Bois du Nord'], $cells->namesAt(self::PLAN, 1, 0, 0, 7));
        $this->assertSame(['Caverne', 'Bois du Sud', 'Bois du Nord'], $cells->namesAt(self::PLAN, 1, 0, -2, 7), 'one cavern under both woods, no lake');
        $this->assertSame(['Bois du Nord'], $cells->namesAt(self::PLAN, 0, 0, 1, 7), 'nothing particular in the sky');
    }

    public function testATransitionTileUnderASingleBiomeIsFlagged(): void
    {
        $this->db->insert('terrain_tiles', ['layer' => 'tiles', 'name' => self::WANG_TILE, 'wang_id' => '1,0,1,0,2,0,2,0']);
        foreach ([[1, 0], [4, 0], [6, 0]] as [$x, $y]) {
            $this->db->insert('map_tiles', ['name' => self::WANG_TILE, 'coords_id' => $this->coordsIdOn(self::PLAN, $x, $y)]);
        }
        // (1, 0) is shared by both biomes; (4, 0) touches the desert, whose outline stops a cell
        // short; (6, 0) is inside the meadow, a transition between its own grounds
        $this->biome('Prairie', [[0, 0], [8, 0], [8, 1], [0, 1]], 0);
        $this->biome('Désert', [[1, 0], [4, 0], [4, 1], [1, 1]], 1);
        (new BiomeCellService($this->db))->rebuild($this->planId);

        $this->assertSame([[4, 0]], (new BiomeCellService($this->db))->loneTransitions(self::PLAN));
    }

    public function testCoverageListsEachCellsBiomesTopFirstWithTheirColour(): void
    {
        $grass = $this->biome('Prairie', [[0, 0], [2, 0], [2, 1], [0, 1]], 0);
        $sand = $this->biome('Désert', [[1, 0], [3, 0], [3, 1], [1, 1]], 1);
        $cells = new BiomeCellService($this->db);
        $cells->rebuild($this->planId);
        $area = ['xMin' => 0, 'xMax' => 1, 'yMin' => 0, 'yMax' => 0];

        Modules::force(Module::Biomes, true);
        $coverage = $cells->coverage(self::PLAN, 0, $area);
        ksort($coverage['cells']);
        $this->assertSame(['0,0' => ["biome-$grass"], '1,0' => ["biome-$sand", "biome-$grass"]], $coverage['cells'], 'cell (2, 0) is outside the area');
        $this->assertSame(['name' => 'Désert', 'color' => '#3f6b4f'], $coverage['biomes']["biome-$sand"]);

        Modules::force(Module::Biomes, false);
        $this->assertSame(['biomes' => [], 'cells' => []], $cells->coverage(self::PLAN, 0, $area));
    }

    /** @param list<array{int, int}> $zone */
    private function biome(string $name, array $zone, int $stackOrder): int
    {
        $this->db->insert('biomes', [
            'plan_id' => $this->planId,
            'biome_type_id' => $this->typeId,
            'name' => $name,
            'zone' => json_encode($zone),
            'stack_order' => $stackOrder,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @return list<int> */
    private function biomesAt(int $x, int $y): array
    {
        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT biome_id FROM biome_cells WHERE plan_id = ? AND x = ? AND y = ? ORDER BY biome_id',
            [$this->planId, $x, $y]
        ));
    }
}
