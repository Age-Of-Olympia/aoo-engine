<?php

namespace Tests\Player;

use App\Entity\PlayerEffect;
use App\Factory\EntityManagerFactory;
use App\Service\PlayerEffectService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/**
 * Death and the purge of expired effects delete effects by SQL. An effect
 * the entity manager still held then came back in the same request (the
 * death effect on a character who already carried it): Doctrine refused a
 * second object for the same key.
 */
#[Group('database')]
class EffectReaddedAfterRawDeleteTest extends LegacyPlayerFixtureTestCase
{
    public function testAnEffectDeletedBySqlCanBeAddedAgainInTheSameRequest(): void
    {
        $player = $this->createRealPlayer('GmFantome');
        $effects = new PlayerEffectService();
        $effects->addEffectByPlayerId((int) $player->id, 'stabilite', 3, 1, false);
        $em = EntityManagerFactory::getEntityManager();
        $this->assertNotNull($em->find(PlayerEffect::class, ['player_id' => (int) $player->id, 'name' => 'stabilite']), 'held by the entity manager');

        $this->link->executeStatement('DELETE FROM players_effects WHERE player_id = ?', [(int) $player->id]);
        $effects->addEffectByPlayerId((int) $player->id, 'stabilite', 5, 2, false);

        $this->assertSame(
            ['endTime' => 5, 'value' => 2],
            array_map('intval', $this->link->fetchAssociative("SELECT endTime, value FROM players_effects WHERE player_id = ? AND name = 'stabilite'", [(int) $player->id]))
        );
    }
}
