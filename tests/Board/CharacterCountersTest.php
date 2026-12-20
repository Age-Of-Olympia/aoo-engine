<?php

namespace Tests\Board;

use App\Service\Player\CharacterCounters;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** The counters of the top bar: pools as left/total with the spent part, then faith, energy, malus. */
#[Group('database')]
class CharacterCountersTest extends LegacyPlayerFixtureTestCase
{
    public function testAPoolShowsWhatIsLeftAndHowMuchIsSpent(): void
    {
        $id = (int) $this->createRealPlayer('GmCounters')->id;
        $this->link->executeStatement("INSERT INTO players_bonus (player_id, name, n) VALUES (?, 'mvt', -2) ON DUPLICATE KEY UPDATE n = -2", [$id]);
        $this->link->executeStatement('UPDATE players SET malus = 3 WHERE id = ?', [$id]);
        $character = $this->loadedCharacter($id);
        $character->refresh_caracs();

        $counters = array_column(CharacterCounters::of($this->loadedCharacter($id)), null, 'key');

        $total = (int) $this->loadedCharacter($id)->get_caracsJson()->mvt;
        $this->assertSame(($total - 2) . '/' . $total, $counters['mvt']['value']);
        $this->assertSame((int) round(200 / $total), $counters['mvt']['missingPct']);
        $this->assertArrayHasKey('pf', $counters, 'a person has faith');
        $this->assertSame('warn', $counters['malus']['tone']);
        $this->assertSame(['a', 'mvt', 'pv', 'pm'], array_slice(array_keys($counters), 0, 4), 'the pools first, in the order of the bar');
    }
}
