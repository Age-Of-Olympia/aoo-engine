<?php

namespace Tests\Player;

use App\Service\MapElementService;
use App\View\MainView;
use Classes\View;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/**
 * MainView caches a board only when it looks like one. The check read a
 * markup the grid no longer wrote, so no board was cached and every page
 * load drew the whole board again: the check runs on a real render here.
 */
#[Group('database')]
class BoardCacheTest extends LegacyPlayerFixtureTestCase
{
    public function testARealBoardIsCached(): void
    {
        $player = $this->createRealPlayer('GmCache');

        $svg = (new View($player->getCoords(), 3, playerId: (int) $player->id))->get_view();

        $this->assertTrue(MainView::isRenderable($svg));
    }

    public function testABoardWithFireInSightIsDrawnToItsEnd(): void
    {
        $player = $this->createRealPlayer('GmFire');
        $fire = ['name' => 'feu', 'coords_id' => $this->link->fetchOne('SELECT coords_id FROM players WHERE id = ?', [$player->id])];
        $this->link->insert('map_elements', $fire);
        $known = $this->link->fetchOne("SELECT 1 FROM element_types WHERE name = 'feu'");
        if ($known === false) {
            $this->link->insert('element_types', ['name' => 'feu', 'fluid' => 0]);
        }
        MapElementService::clearCache();

        try {
            $svg = (new View($player->getCoords(), 3, playerId: (int) $player->id))->get_view();
        } finally {
            $this->link->delete('map_elements', $fire);
            if ($known === false) {
                $this->link->delete('element_types', ['name' => 'feu']);
            }
            MapElementService::clearCache();
        }

        $this->assertTrue(MainView::isRenderable($svg));
        $this->assertMatchesRegularExpression('#img/elements/feu\.\w+#', $svg);
    }

    public function testAnEmptyRenderIsNot(): void
    {
        $this->assertFalse(MainView::isRenderable(null));
        $this->assertFalse(MainView::isRenderable('<svg></svg>'));
    }
}
