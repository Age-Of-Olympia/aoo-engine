<?php

namespace Tests\Various;

use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\BiomeCellService;
use App\Service\Map\WeatherService;
use App\View\WeatherView;
use Tests\Tutorial\Mock\SuiteDbTransactionTestCase;

class WeatherMarkTest extends SuiteDbTransactionTestCase
{
    /** Any image of the repository will do, game images are not in git. */
    private const IMAGE = 'css/shikashi-icons/sun.png';

    protected function setUp(): void
    {
        parent::setUp();
        $this->conn->insert('weathers', ['code' => 'essai', 'label' => 'Essai', 'image' => self::IMAGE, 'direction' => 'down', 'seconds' => 0.5]);
        WeatherService::clearCache();
    }

    protected function tearDown(): void
    {
        Modules::reset();
        parent::tearDown();
        WeatherService::clearCache();
    }

    public function testAMarkNamesItsWeather(): void
    {
        $weathers = new WeatherService();

        $this->assertSame('Essai', $weathers->byMark('meteo_essai')['label'] ?? null);
        $this->assertNull($weathers->byMark('meteo_inconnue'));
        $this->assertNull($weathers->byMark('flag_red'));
        $this->assertNull($weathers->byCode(null));
    }

    public function testEachDirectionSlidesByOneImage(): void
    {
        [$width, $height] = getimagesize(dirname(__DIR__, 2) . '/' . self::IMAGE) ?: [0, 0];
        $weather = ['code' => 'essai', 'label' => 'Essai', 'image' => self::IMAGE, 'direction' => 'down', 'seconds' => 0.5];

        foreach ([
            'down'  => ["top:-{$height}px", "translate(0px,{$height}px)"],
            'up'    => ["bottom:-{$height}px", "translate(0px,-{$height}px)"],
            'left'  => ["right:-{$width}px", "translate(-{$width}px,0px)"],
            'right' => ["left:-{$width}px", "translate({$width}px,0px)"],
        ] as $direction => [$overflow, $motion]) {
            $html = WeatherView::render(['direction' => $direction] + $weather);
            $this->assertStringContainsString($overflow, $html, $direction);
            $this->assertStringContainsString($motion, $html, $direction);
        }

        $this->assertStringNotContainsString('animation', WeatherView::render(['direction' => 'still'] + $weather));
        $this->assertSame('', WeatherView::render(['image' => 'img/tiles/absente.webp'] + $weather));
    }

    public function testTheTopmostBiomeThatSetsAWeatherWinsOverThePlan(): void
    {
        $this->conn->insert('plans', ['slug' => 'test_weather', 'name' => 'test_weather']);
        $planId = (int) $this->conn->lastInsertId();
        $types = [];
        foreach (['bois' => 'essai', 'lac' => null, 'caverne' => ''] as $name => $weather) {
            $this->conn->insert('biome_types', ['name' => 'test_weather_' . $name, 'label' => $name, 'weather' => $weather]);
            $types[$name] = (int) $this->conn->lastInsertId();
        }
        $this->conn->insert('biome_levels', ['biome_type_id' => $types['bois'], 'z_min' => 2, 'level_type_id' => $types['caverne']]);
        $biomes = [];
        foreach (['bois' => '[[0,0],[3,0],[3,1],[0,1]]', 'lac' => '[[1,0],[2,0],[2,1],[1,1]]'] as $name => $zone) {
            $this->conn->insert('biomes', [
                'plan_id' => $planId, 'biome_type_id' => $types[$name], 'name' => $name, 'zone' => $zone, 'stack_order' => count($biomes),
            ]);
            $biomes[$name] = (int) $this->conn->lastInsertId();
        }
        (new BiomeCellService($this->conn))->rebuild($planId);
        $weathers = new WeatherService();
        $over = static fn (int $x, int $z = 0): ?string => $weathers->over(
            (object) ['plan' => 'test_weather', 'x' => $x, 'y' => 0, 'z' => $z],
            'essai_plan',
            7
        )['code'] ?? null;
        $this->conn->insert('weathers', ['code' => 'essai_plan', 'label' => 'Plan', 'image' => self::IMAGE, 'direction' => 'still', 'seconds' => 0]);
        WeatherService::clearCache();

        Modules::force(Module::Biomes, true);
        Modules::force(Module::BiomesWeather, false);
        $this->assertSame('essai_plan', $over(0), 'the module is off');

        Modules::force(Module::BiomesWeather, false, [7]);
        $this->assertSame('essai', $over(0), 'the wood');
        $this->assertSame('essai', $over(1), 'the lake sets none: the wood around it');
        $this->assertSame('essai_plan', $over(9), 'outside');
        $this->assertNull($over(0, 2), 'the type found on that level: no weather at all');

        $this->conn->update('biomes', ['weather' => ''], ['id' => $biomes['lac']]);
        $this->assertNull($over(1), 'none on this lake');
        $this->conn->update('biomes', ['weather' => 'inconnue'], ['id' => $biomes['lac']]);
        $this->assertSame('essai', $over(1), 'an unknown code is not set');
        $this->assertSame(['bois'], $weathers->usage()['essai']['biomes']);
    }

    public function testAWeatherInUseIsNotDeleted(): void
    {
        $weathers = new WeatherService();
        $coordsId = $this->conn->fetchOne('SELECT MIN(id) FROM coords');
        $this->conn->insert('map_marks', ['name' => 'meteo_essai', 'coords_id' => $coordsId]);
        $this->assertEquals(['cells' => 1] + WeatherService::UNUSED, $weathers->usage()['essai']);

        try {
            $weathers->delete('essai');
            $this->fail('a painted weather must stay');
        } catch (\RuntimeException) {
            $this->assertNotNull($weathers->byCode('essai'));
        }

        $this->conn->delete('map_marks', ['name' => 'meteo_essai']);
        $weathers->delete('essai');
        $this->assertNull($weathers->byCode('essai'));
    }
}
