<?php

namespace Tests\Player;

use App\Service\EffectService;
use App\Service\TurnProcessingService;
use Classes\Player;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** Brûlure and Mouillé take PV and PM when the turn starts, before anything is recovered. */
#[Group('database')]
class TurnLossTest extends LegacyPlayerFixtureTestCase
{
    public function testEachEffectTakesItsValueBeforeTheRecovery(): void
    {
        $player = $this->dueCharacter(['brulure' => 3, 'mouille' => 2]);

        $recap = (new TurnProcessingService())->processDue($player);

        $losses = array_slice($recap->rows, 0, 2);
        sort($losses);
        $this->assertSame([['pm', 'Mouillé', '-2'], ['pv', 'Brûlure', '-3']], $losses);
    }

    public function testALethalBurnKillsAndLeavesTheTurnDue(): void
    {
        $player = $this->dueCharacter(['brulure' => 9999]);
        $due = (int) $player->data->nextTurnTime;

        $recap = (new TurnProcessingService())->processDue($player);

        $this->assertTrue($recap->death);
        $this->assertSame(
            $due,
            (int) $this->link->fetchOne('SELECT next_turn_time FROM turns WHERE player_id = ?', [(int) $player->id]),
            'the turn runs once the death page is closed'
        );
        $this->assertSame(0, (int) $this->link->fetchOne(
            "SELECT COUNT(*) FROM players_effects WHERE player_id = ? AND name = 'brulure'",
            [(int) $player->id]
        ), 'death puts the fire out: it does not kill twice');
    }

    /** @param array<string, int> $effects name => intensity */
    private function dueCharacter(array $effects): Player
    {
        $player = $this->createRealPlayer('GmBrulure');
        foreach ($effects as $name => $intensity) {
            if ((new EffectService())->getEffectByName($name)?->getTurnLossCarac() === '') {
                $this->markTestSkipped("effet « {$name} » sans perte par tour dans le catalogue de test");
            }
            $player->add_effect($name, 5, $intensity);
        }
        $this->link->executeStatement('UPDATE turns SET next_turn_time = ? WHERE player_id = ?', [time() - 60, (int) $player->id]);
        $player->refresh_data();

        return $player;
    }
}
