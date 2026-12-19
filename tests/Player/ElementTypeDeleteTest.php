<?php

namespace Tests\Player;

use App\Service\MapElementService;
use Classes\Element;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** An element type is deleted with its image and settings, never while placed, never outside img/elements */
#[Group('database')]
class ElementTypeDeleteTest extends LegacyPlayerFixtureTestCase
{
    private const NAME = 'zz_suppr_test';

    protected function tearDown(): void
    {
        $this->link->executeStatement('DELETE FROM map_elements WHERE name = ?', [self::NAME]);
        $this->link->executeStatement('DELETE FROM element_types WHERE name = ?', [self::NAME]);
        @unlink($this->image());
        MapElementService::clearCache();
        parent::tearDown();
    }

    public function testAnElementPlacedNowhereGoesWithItsImageAndSettings(): void
    {
        $elements = new MapElementService();
        file_put_contents($this->image(), 'png');
        $elements->setLabel(self::NAME, 'Test');

        $this->assertSame(1, $elements->deleteType(self::NAME));
        $this->assertFileDoesNotExist($this->image());
        $this->assertFalse($this->link->fetchOne('SELECT 1 FROM element_types WHERE name = ?', [self::NAME]));
    }

    public function testAPlacedElementIsKept(): void
    {
        $cell = (object) ['x' => 9861, 'y' => 9861, 'z' => 0, 'plan' => 'gaia'];
        Element::put(self::NAME, (int) \Classes\View::get_coords_id($cell), 4);

        $this->expectException(RuntimeException::class);
        (new MapElementService())->deleteType(self::NAME);
    }

    public function testANameLeavingTheFolderIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        (new MapElementService())->deleteType('../tiles/gaia');
    }

    private function image(): string
    {
        return (($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__, 2)) . '/img/elements/' . self::NAME . '.png';
    }
}
