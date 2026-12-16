<?php

namespace Tests\Various;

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

    public function testAWeatherInUseIsNotDeleted(): void
    {
        $weathers = new WeatherService();
        $coordsId = $this->conn->fetchOne('SELECT MIN(id) FROM coords');
        $this->conn->insert('map_marks', ['name' => 'meteo_essai', 'coords_id' => $coordsId]);
        $this->assertSame(['plans' => [], 'cells' => 1], $weathers->usage()['essai']);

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
