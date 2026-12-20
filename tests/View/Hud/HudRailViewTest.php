<?php

namespace Tests\View\Hud;

use App\View\Hud\HudRailView;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** The new board's rail comes in the order js/hud.js gives the current one. */
#[Group('database')]
class HudRailViewTest extends LegacyPlayerFixtureTestCase
{
    public function testTheRailComesInTheHudOrderWithTheFactionLast(): void
    {
        $id = (int) $this->createRealPlayer('GmRail')->id;
        $this->link->executeStatement("UPDATE players SET faction = 'test_faction' WHERE id = ?", [$id]);

        $html = HudRailView::render($this->loadedCharacter($id));

        preg_match_all('/<a href="([^"]+)"|<span class="hud-rail-sep">/', $html, $links);
        $this->assertSame(
            ['#', 'upgrades.php?spells', 'inventory.php', 'inventory.php?craft', 'inventory.php?bank', '', 'map.php', 'forum.php?forum=Missives', '', 'faction.php?faction=test_faction'],
            array_slice($links[1], 0, 10),
            'characteristics, spells, possessions | map, missives | faction; no board, events nor profile'
        );
        $this->assertStringContainsString('<span class="hud-rail-sep hud-quick-clone"></span>', $html, 'then the top bar\'s shortcuts, for the phone drawer');
        $this->assertStringContainsString('<a class="hud-quick-clone" href="account.php" title="Profil"><button><span class="ra ra-wrench"></span> Profil</button></a>', $html);
    }
}
