<?php

namespace Tests\Action\Combat;

use App\Service\ActionExecutorService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** A stance is spent by an attack that leaves, never by one the rules refuse. */
#[Group('action-combat')]
class RefusedAttackKeepsStanceTest extends LegacyPlayerFixtureTestCase
{
    private const STANCE = 'dedoublement';

    public function testAShotStoppedByAWallLeavesTheStance(): void
    {
        $this->assertSame(['blocked' => true, 'stance' => true], $this->shoot(wall: true));
    }

    public function testAShotThatLeavesSpendsTheStance(): void
    {
        $this->assertSame(['blocked' => false, 'stance' => false], $this->shoot(wall: false));
    }

    /** @return array{blocked: bool, stance: bool} */
    private function shoot(bool $wall): array
    {
        $this->requireBuildingsOrSkip();
        [$x, $y] = $this->farTile();
        $shooter = $this->createRealPlayer('GmTireur');
        $target = $this->createRealPlayer('GmCible');
        $this->movePlayerTo($shooter->id, $x, $y);
        $this->movePlayerTo($target->id, $x + 4, $y);
        if ($wall) {
            $this->placeStructure('mur_pierre', $x + 2, $y);
        }
        foreach ([$shooter, $target] as $player) {
            $player->get_data();
            $player->getCoords();
            $player->get_caracs();
        }
        $target->add_effect(self::STANCE);

        $this->sowCatalogAction('tir_de_test', 'distance', [
            'DistanceCompute' => ['actorRollType' => 'ct', 'targetRollType' => 'cc/agi'],
        ]);
        $results = (new ActionExecutorService($this->actionOrSkip('tir_de_test'), $shooter, $target))->executeAction();

        return [
            'blocked' => $results->isBlocked(),
            'stance' => (bool) $this->link->fetchOne(
                'SELECT COUNT(*) FROM players_effects WHERE player_id = ? AND name = ?',
                [$target->id, self::STANCE]
            ),
        ];
    }
}
