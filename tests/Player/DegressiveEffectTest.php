<?php

namespace Tests\Player;

use App\Service\PlayerEffectService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** A degressive effect loses one intensity per turn, an ordinary one keeps it. */
#[Group('database')]
class DegressiveEffectTest extends LegacyPlayerFixtureTestCase
{
    public function testOnlyTheDegressiveEffectWeakensEachTurn(): void
    {
        $this->effectOrSkip('reincarne');
        $this->effectOrSkip('poison');
        $player = $this->createRealPlayer('GmDegressif');
        $player->add_effect('reincarne', 5, 3, false, true);
        $player->add_effect('poison', 5, 3);

        (new PlayerEffectService())->consumeOneTurnByPlayerId((int) $player->id);

        $values = $this->link->fetchAllKeyValue(
            'SELECT name, value FROM players_effects WHERE player_id = ?',
            [(int) $player->id]
        );
        ksort($values);
        $this->assertSame(['poison' => 3, 'reincarne' => 2], array_map('intval', $values), 'one intensity less for the degressive effect only');
    }

    private function effectOrSkip(string $name): void
    {
        if (!(new \App\Service\EffectService())->exists($name)) {
            $this->markTestSkipped("effet « {$name} » absent du catalogue de test");
        }
    }
}
