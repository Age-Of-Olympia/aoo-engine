<?php

namespace Tests\Player;

use App\Module\Module;
use App\Module\Modules;
use App\Service\EffectService;
use App\Service\Map\FallService;
use App\Service\Map\MaterialService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** Off an edge, down to the first ground below; the height hurts, and so does landing on someone. */
#[Group('database')]
class FallTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_falls';
    private const EFFECT = 'test_falls_plume';

    private FallService $falls;

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeFixtures();
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN]);
        foreach ([Module::LevelFalls, Module::Materials] as $module) {
            Modules::force($module, true);
        }
        $this->falls = new FallService($this->link);
        // A ledge at z 2 over (0,0); (1,0) at z 1 has a floor
        $this->floor(0, 0, 2);
        $this->floor(1, 0, 1);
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
        foreach (['players_logs', 'map_materials', 'map_tiles'] as $table) {
            $this->link->executeStatement("DELETE t FROM {$table} t JOIN coords c ON c.id = t.coords_id WHERE c.plan = ?", [self::PLAN]);
        }
        $this->purgePlan($this->link, self::PLAN);
        $this->link->executeStatement("DELETE FROM materials WHERE code LIKE 'test_%'");
        $this->link->executeStatement('DELETE FROM effects WHERE name = ?', [self::EFFECT]);
        EffectService::clearCache();
    }

    public function testAnEmptyCellIsOneWithNeitherFloorNorMaterialAboveTheSurface(): void
    {
        $this->assertTrue($this->falls->isEmpty($this->at(2, 0, 1)));
        $this->assertFalse($this->falls->isEmpty($this->at(1, 0, 1)), 'a floor');
        $this->assertFalse($this->falls->isEmpty($this->at(2, 0, 0)), 'the surface is never empty');

        Modules::force(Module::LevelFalls, false);
        $this->assertFalse($this->falls->isEmpty($this->at(2, 0, 1)), 'module off: no fall');
    }

    public function testTheFallEndsOnTheFirstGroundBelowOrNowhereOnRock(): void
    {
        $this->assertSame(1, $this->falls->landing($this->at(1, 0, 2))->z, 'the floor at z 1');
        $this->assertSame(0, $this->falls->landing($this->at(2, 0, 2))->z, 'down to the surface');

        (new MaterialService($this->link))->save('test_roche', 'La roche', true, null, '', null);
        (new MaterialService($this->link))->paint('test_roche', $this->coordsIdOn(self::PLAN, 3, 0, 1));
        $this->assertNull($this->falls->landing($this->at(3, 0, 2)), 'rock with no floor on top: nowhere to land');
    }

    public function testTheHeightHurtsAndLandingOnSomeoneHurtsItToo(): void
    {
        $faller = $this->standOn('GmChute', 2, 0, 2);
        $below = $this->standOn('GmDessous', 2, 0, 0);
        $faller->get_caracs();
        $max = (int) $faller->caracs->pv;
        $damage = (int) ceil($max * 30 / 100);
        $belowLeft = $below->getRemaining('pv');

        $told = $this->falls->fall($faller);

        $this->assertSame('Vous tombez de 2 niveaux : vous perdez ' . $damage . ' PV.', $told[0]);
        $this->assertStringStartsWith('Vous tombez sur GmDessous', $told[1]);
        $this->assertSame($max - $damage, $this->fresh($faller)->getRemaining('pv'));
        $this->assertSame($belowLeft - (int) ceil($damage / 2), $this->fresh($below)->getRemaining('pv'), 'half the damage');
        $where = $this->link->fetchAssociative('SELECT c.z, c.x, c.y FROM players p JOIN coords c ON c.id = p.coords_id WHERE p.id = ?', [(int) $faller->id]);
        $this->assertSame(0, (int) $where['z']);
        $this->assertNotSame([2, 0], [(int) $where['x'], (int) $where['y']], 'on the nearest free cell');
    }

    public function testAnEffectSoftensTheFall(): void
    {
        $this->link->executeStatement("INSERT INTO effects (name, label, fall_damage_pct) VALUES (?, 'Plume', 50)", [self::EFFECT]);
        EffectService::clearCache();
        $faller = $this->standOn('GmPlume', 2, 0, 2);
        $faller->add_effect(self::EFFECT, 3);
        $faller->get_caracs();
        $max = (int) $faller->caracs->pv;

        $this->falls->fall($faller);

        $this->assertSame($max - (int) ceil($max * 30 / 100 * 0.5), $this->fresh($faller)->getRemaining('pv'));
    }

    private function floor(int $x, int $y, int $z): void
    {
        $this->link->insert('map_tiles', ['name' => 'caverne', 'coords_id' => $this->coordsIdOn(self::PLAN, $x, $y, $z)]);
    }

    private function at(int $x, int $y, int $z): object
    {
        return (object) ['x' => $x, 'y' => $y, 'z' => $z, 'plan' => self::PLAN];
    }

    private function standOn(string $name, int $x, int $y, int $z): \Classes\Player
    {
        $player = $this->createRealPlayer($name);
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, $x, $y, $z), (int) $player->id]);
        // A fresh copy: getCoords() keeps the cell it read first
        $player = $this->fresh($player);
        $player->get_data();
        $player->getCoords();

        return $player;
    }

    private function fresh(\Classes\Player $player): \Classes\Player
    {
        return \App\Factory\PlayerFactory::legacy((int) $player->id);
    }
}
