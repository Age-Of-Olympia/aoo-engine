<?php

namespace Tests\Various;

use App\Module\Module;
use App\Module\Modules;
use App\Service\ActionExecutorService;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\DigLimitService;
use App\Service\Map\MaterialService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** The most players may dig: around a cell, by its material; in a biome on a level, by its type. */
#[Group('database')]
class DigLimitTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_dig_limits';

    private MaterialService $materials;
    private DigLimitService $limits;

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeFixtures();
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN]);
        foreach ([Module::Biomes, Module::Materials, Module::SolidGround, Module::DigLimits] as $module) {
            Modules::force($module, true);
        }
        $this->materials = new MaterialService($this->link);
        $this->materials->save('test_limite', 'La marne', true, null, '', null, 2, 'La marne s\'éboule.');
        $this->limits = new DigLimitService($this->link);

        // A mountain on the cells 0..9 of the row y 0: at most 20 % of them dug, so 2
        $admin = new BiomeAdminService($this->link);
        $type = $admin->saveType(0, 'test_limits_mont', 'Mont', '#777777');
        $admin->saveRules($type, ['material' => null, 'can_build' => null, 'build_refusal' => null, 'dig_share_max' => 20]);
        $admin->saveBiome(0, self::PLAN, $type, 'Mont', '0,0 10,0 10,1 0,1', 0);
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
        foreach (['players_logs', 'map_materials', 'map_tiles', 'dug_cells', 'entity_cells'] as $table) {
            $this->link->executeStatement("DELETE t FROM {$table} t JOIN coords c ON c.id = t.coords_id WHERE c.plan = ?", [self::PLAN]);
        }
        $this->purgePlan($this->link, self::PLAN);
        $this->link->executeStatement("DELETE FROM biome_types WHERE name LIKE 'test_limits_%'");
        $this->link->executeStatement("DELETE FROM materials WHERE code LIKE 'test_%'");
    }

    public function testTheLocalLimitCountsTheOpenDugCellsOfTheSquare(): void
    {
        foreach (range(20, 30) as $x) {
            $this->materials->paint('test_limite', $this->coordsIdOn(self::PLAN, $x, 0, 0));
        }
        $this->dug(20, 0);
        $this->assertNull($this->limits->refusal($this->at(22, 0)), 'one dug: the marl holds two');
        $this->dug(21, 0);

        $this->assertSame('La marne s\'éboule.', $this->limits->refusal($this->at(22, 0)));
        $this->assertNull($this->limits->refusal($this->at(24, 0)), 'the square around 24 starts at 22');

        $this->materials->paint('test_limite', $this->coordsIdOn(self::PLAN, 21, 0, 0));
        $this->assertNull($this->limits->refusal($this->at(22, 0)), 'filled again by an admin: counts no more');
    }

    public function testBuiltWallsRaiseTheLocalLimitAndTheSquareIsAMaterialSetting(): void
    {
        foreach (range(20, 30) as $x) {
            $this->materials->paint('test_limite', $this->coordsIdOn(self::PLAN, $x, 0, 0));
        }
        $this->dug(20, 0);
        $this->dug(21, 0);
        $this->wall(23, 0, built: false);
        $this->assertNotNull($this->limits->refusal($this->at(22, 0)), 'a wall from Tiled or an admin shores up nothing');

        $this->wall(24, 0, built: true);
        $this->assertNull($this->limits->refusal($this->at(22, 0)), 'one built wall: two more cells');
        $this->dug(23, 0);
        $this->dug(24, 0);
        $this->assertNotNull($this->limits->refusal($this->at(22, 0)), 'four dug around: the limit and the bonus are reached');

        $this->materials->save('test_limite', 'La marne', true, null, '', null, 2, null, 3, 0);
        $this->dug(27, 0);
        $this->dug(29, 0);
        $this->assertNotNull($this->limits->refusal($this->at(28, 0)), 'square 3, no bonus: 27 and 29 count');
        $this->assertNull($this->limits->refusal($this->at(26, 0)), 'square 3 around 26: only 27 is dug, 24 is out');
    }

    public function testTheShareLimitCountsTheBiomeOnTheLevelOfTheCell(): void
    {
        $this->dug(0, -1);
        $this->assertNull($this->limits->refusal($this->at(8, -1)), 'one dug of the two allowed');
        $this->dug(1, -1);

        $this->assertSame('Le sol est trop instable pour creuser ici.', $this->limits->refusal($this->at(8, -1)));
        $this->assertNull($this->limits->refusal($this->at(8, -2)), 'another level');
        $this->assertNull($this->limits->refusal($this->at(15, -1)), 'outside the mountain');
        $this->assertSame([-1 => 2], $this->limits->countedByLevel((int) $this->link->fetchOne("SELECT id FROM biomes WHERE name = 'Mont' AND plan_id = (SELECT id FROM plans WHERE slug = ?)", [self::PLAN]), self::PLAN));

        Modules::force(Module::DigLimits, false);
        $this->assertNull($this->limits->refusal($this->at(8, -1)), 'module off: no limit');
    }

    public function testAPlayerPastALimitIsRefusedForFreeAndADigIsRemembered(): void
    {
        $digger = $this->createRealPlayer('GmTaupe');
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, 5, 0, -1), $digger->id]);
        $this->link->insert('map_tiles', ['name' => 'caverne', 'coords_id' => $this->coordsIdOn(self::PLAN, 5, 0, -1)]);
        $digger->getCoords();
        $digger->get_caracs();
        $dig = fn (int $x) => (new ActionExecutorService($this->actionOrSkip('creuser'), $digger, $digger, input: ['digX' => (string) $x, 'digY' => '0']))->executeAction();

        // The drawn cell under the digger is a gallery in the rock: it counts
        $this->assertTrue($dig(4)->isSuccess(), 'the drawn cell and this one: two of the two allowed');
        $this->assertSame((int) $digger->id, (int) $this->link->fetchOne('SELECT player_id FROM dug_cells WHERE coords_id = ?', [$this->coordsIdOn(self::PLAN, 4, 0, -1)]));
        $maxA = \App\Factory\PlayerFactory::legacy((int) $digger->id)->getRemaining('a');
        $refused = $dig(6);

        $this->assertTrue($refused->isBlocked());
        $this->assertSame($maxA, \App\Factory\PlayerFactory::legacy((int) $digger->id)->getRemaining('a'));
        $this->assertNull($this->link->fetchOne('SELECT 1 FROM dug_cells WHERE coords_id = ?', [$this->coordsIdOn(self::PLAN, 6, 0, -1)]) ?: null);
    }

    public function testADrawnGalleryCountsLikeADugCellAndAWideCaveOnlyAtItsCorners(): void
    {
        $this->marlBand();
        $this->drawn(21, 0, 0);
        $this->dug(20, 0);
        $this->assertSame('La marne s\'éboule.', $this->limits->refusal($this->at(22, 0)), 'a gallery drawn in the marl and a dug cell: the two allowed');

        // A 5 × 5 cave under the mountain's row: open around its middle, walled at its corners
        foreach (range(40, 44) as $x) {
            foreach (range(0, 4) as $y) {
                $this->drawn($x, $y, -1);
            }
        }
        $this->assertEqualsCanonicalizing(['40,0', '44,0', '40,4', '44,4'],
            array_keys($this->limits->counted(self::PLAN, -1, array_merge(...array_map(static fn (int $x): array => array_map(static fn (int $y): array => [$x, $y], range(0, 4)), range(40, 44))))));
    }

    public function testTheMapMakerIsWarnedWhereAMapPassesALimit(): void
    {
        $this->marlBand();
        $this->assertSame([], $this->limits->breaches(self::PLAN, 0));
        foreach ([21, 23, 25] as $x) {
            $this->drawn($x, 0, 0);
        }
        $this->assertSame(['z 0 : trop de galeries dans la marne autour de 1 case, par exemple en 23,0 (au plus 2 par carré de 5 × 5).'], $this->limits->breaches(self::PLAN, 0));

        // The mountain allows 2 of its 10 cells on a level: 3 drawn galleries
        foreach ([1, 4, 7] as $x) {
            $this->drawn($x, 0, -1);
        }
        $this->assertSame(['z -1 : le biome Mont a 3 galeries, pour 2 permises (20 % de ses cases).'], $this->limits->breaches(self::PLAN, -1));

        Modules::force(Module::DigLimits, false);
        $this->assertSame([], $this->limits->breaches(self::PLAN, -1), 'module off: no warning');
    }

    /** Marl on the rows y -1 to 1, x 20 to 30: a cell opened in the middle row is a gallery */
    private function marlBand(): void
    {
        foreach (range(20, 30) as $x) {
            foreach ([-1, 0, 1] as $y) {
                $this->materials->paint('test_limite', $this->coordsIdOn(self::PLAN, $x, $y, 0));
            }
        }
    }

    /** A cell opened in Tiled: a floor, no material, never dug */
    private function drawn(int $x, int $y, int $z): void
    {
        $coordsId = $this->coordsIdOn(self::PLAN, $x, $y, $z);
        $this->link->delete('map_materials', ['coords_id' => $coordsId]);
        $this->link->insert('map_tiles', ['name' => 'caverne', 'coords_id' => $coordsId]);
    }

    /** A cell dug by a player: open on a floor, remembered */
    private function dug(int $x, int $z): void
    {
        $coordsId = $this->coordsIdOn(self::PLAN, $x, 0, $z);
        $this->link->delete('map_materials', ['coords_id' => $coordsId]);
        $this->link->insert('map_tiles', ['name' => 'caverne', 'coords_id' => $coordsId]);
        $this->limits->record($coordsId, null);
    }

    /** A one-cell wall on the row y 1; a built one carries the decay row of what players build */
    private function wall(int $x, int $z, bool $built): void
    {
        $wall = $this->createRealPlayer($built ? 'GmMurBati' : 'GmMurDecor');
        $this->link->insert('entity_cells', ['player_id' => $wall->id, 'coords_id' => $this->coordsIdOn(self::PLAN, $x, 1, $z),
            'plan' => self::PLAN, 'z' => $z, 'x' => $x, 'y' => 1, 'role' => 'block']);
        if ($built) {
            $this->link->insert('entity_decay', ['player_id' => $wall->id, 'decay_from' => time()]);
        }
    }

    private function at(int $x, int $z): object
    {
        return $this->tile($x, 0, self::PLAN, $z);
    }
}
