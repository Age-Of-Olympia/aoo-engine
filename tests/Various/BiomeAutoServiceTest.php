<?php

namespace Tests\Various;

use App\Service\Map\BiomeAdminService;
use App\Service\Map\BiomeAutoRulesService;
use App\Service\Map\BiomeAutoService;
use InvalidArgumentException;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

class BiomeAutoServiceTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'plan_test_biome_auto';
    private const SETTINGS = ['smallest' => 1, 'smoothing' => 0];

    private BiomeAdminService $admin;
    private BiomeAutoService $auto;
    private int $sandId;
    private int $grassId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgePlan($this->link, self::PLAN);
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN, 'bg' => 'img/tiles/test_auto_herbe.png']);
        $this->admin = new BiomeAdminService($this->link);
        $this->auto = new BiomeAutoService($this->link);
        $this->sandId = $this->admin->saveType(0, 'test_auto_sable', 'Sable', '#ddcc88');
        $this->grassId = $this->admin->saveType(0, 'test_auto_herbe', 'Herbe', '#88aa44');
        (new BiomeAutoRulesService($this->link))->save(self::PLAN, [
            'ground' => ['test_auto_sable' => ['type' => $this->sandId, 'trees' => false]],
            'background' => ['test_auto_herbe' => ['type' => $this->grassId, 'trees' => false]],
        ]);
        // Six cells wide: sand on x 0..1, a ground without a rule at the other end
        foreach ([[0, 0, 'test_auto_sable'], [1, 0, 'test_auto_sable'], [5, 0, 'test_auto_inconnu']] as [$x, $y, $tile]) {
            $this->link->insert('map_tiles', ['name' => $tile, 'coords_id' => $this->coordsIdOn(self::PLAN, $x, $y)]);
        }
    }

    protected function tearDown(): void
    {
        $this->purgePlan($this->link, self::PLAN);
        $this->link->executeStatement('DELETE FROM biome_auto_rules WHERE plan = ?', [self::PLAN]);
        $this->link->executeStatement("DELETE FROM biome_types WHERE name LIKE 'test\\_auto\\_%'");
        parent::tearDown();
    }

    public function testItReadsTheGroundsAndTellsWhatHasNoRule(): void
    {
        $proposal = $this->auto->propose(self::PLAN, self::SETTINGS);

        $this->assertSame(['type' => 'test_auto_herbe', 'name' => 'Herbe'], $proposal['default']);
        $this->assertSame(
            [['type' => 'test_auto_sable', 'name' => 'Sable (ouest)', 'zone' => [[0, 0], [2, 0], [2, 1], [0, 1]], 'cells' => 2, 'transition' => false]],
            $proposal['zones']
        );
        $this->assertSame(['ground' => ['test_auto_inconnu' => 1]], $proposal['unknown']);
        $this->assertSame([], $this->admin->biomes(self::PLAN), 'nothing is saved');
    }

    public function testApplyingKeepsTheUndergroundAndTheZonesThatDoNotMove(): void
    {
        $cave = $this->admin->saveBiome(0, self::PLAN, $this->sandId, 'Grotte', '0,0 2,0 2,1 0,1', 0, null, -3, -1)['id'];
        $beach = $this->admin->saveBiome(0, self::PLAN, $this->sandId, 'Plage', '0,0 2,0 2,1 0,1', 1)['id'];
        $this->admin->saveBiome(0, self::PLAN, $this->sandId, 'Dune', '3,0 4,0 4,1 3,1', 2);

        $this->assertSame(['zones' => 1, 'deleted' => 1], $this->auto->apply(self::PLAN, self::SETTINGS));

        $biomes = array_column($this->admin->biomes(self::PLAN), null, 'name');
        $this->assertSame($cave, $biomes['Grotte']['id']);
        $this->assertSame($beach, $biomes['Sable (ouest)']['id'], 'its growth and messages stay');
        // Six cells, two under the beach and the cave
        $this->assertSame([true, 4], [$biomes['Herbe']['is_default'], $biomes['Herbe']['cells']]);
        $this->assertSame(['zones' => 1, 'deleted' => 0], $this->auto->apply(self::PLAN, self::SETTINGS), 'applied again, nothing moves');
    }

    public function testPatchesPaintedIntoTheNextBiomeMakeATransitionWhereNothingGrows(): void
    {
        // A 5 × 4 beach, and one sand tile two cells further in the grass
        foreach ([...array_merge(...array_map(static fn (int $x): array => [[$x, 1], [$x, 2], [$x, 3]], range(0, 4))), [2, 0], [3, 0], [4, 0], [7, 2]] as [$x, $y]) {
            $this->link->insert('map_tiles', ['name' => 'test_auto_sable', 'coords_id' => $this->coordsIdOn(self::PLAN, $x, $y)]);
        }
        $this->auto->apply(self::PLAN, ['smallest' => 5, 'smoothing' => 0]);

        $biomes = array_column($this->admin->biomes(self::PLAN), null, 'name');
        $patch = $biomes['Sable (transition)'];
        $this->assertSame([true, true, 1], [$patch['is_transition'], $patch['nothing_grows'], $patch['cells']]);
        $under = $this->link->fetchFirstColumn('SELECT b.name FROM biome_cells c JOIN biomes b ON b.id = c.biome_id JOIN plans p ON p.id = b.plan_id WHERE p.slug = ? AND c.x = 7 AND c.y = 2 ORDER BY b.stack_order DESC, b.id DESC', [self::PLAN]);
        $this->assertEqualsCanonicalizing(['Sable (transition)', 'Herbe'], $under, 'both biomes apply');
        $this->assertSame(['zones' => 3, 'deleted' => 0], $this->auto->apply(self::PLAN, ['smallest' => 5, 'smoothing' => 0]), 'applied again, nothing moves');

        // Mountain and high mountain: patches between a type and its sides are only shading
        $this->admin->saveAutoSettings([$this->sandId => ['rim_type' => $this->grassId, 'rim_cells' => 1]]);
        $this->assertNotContains(true, array_column($this->auto->propose(self::PLAN, ['smallest' => 5, 'smoothing' => 0])['zones'], 'transition'));
    }

    public function testAnEmptyPlanIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->auto->propose('plan_test_biome_auto_vide');
    }
}
