<?php

namespace Tests\Player;

use App\Action\Condition\ConditionObject;
use App\Action\OutcomeInstruction\PurgeOutcomeInstruction;
use App\Service\EffectService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** The Purge weakens an effect and names it as plain text: the view escapes it. */
#[Group('database')]
class PurgeMessageTest extends LegacyPlayerFixtureTestCase
{
    private const EFFECT = 'zz_purge';

    protected function tearDown(): void
    {
        $this->link->executeStatement('DELETE FROM players_effects WHERE name = ?', [self::EFFECT]);
        $this->link->executeStatement('DELETE FROM effects WHERE name = ?', [self::EFFECT]);
        EffectService::clearCache();
        parent::tearDown();
    }

    public function testTheEffectIsWeakenedAndNamedAsWritten(): void
    {
        $this->link->insert('effects', [
            'name' => self::EFFECT, 'label' => "Souffle d'eau", 'description' => '', 'icon' => '', 'turn_loss_carac' => 'pm',
        ]);
        EffectService::clearCache();
        $player = $this->createRealPlayer('GmPurge');
        $player->get_data();
        $player->add_effect(self::EFFECT, 5, 3);

        $purge = new PurgeOutcomeInstruction();
        $purge->setParameters(['intensity' => 1]);
        $message = $purge->execute($player, $player, new ConditionObject())->getOutcomeSuccessMessages()[0];

        $this->assertStringContainsString("Souffle d'eau passe de 3 à 2", $message);
        $this->assertSame(2, (int) $this->link->fetchOne(
            'SELECT value FROM players_effects WHERE player_id = ? AND name = ?',
            [(int) $player->id, self::EFFECT]
        ));
    }
}
