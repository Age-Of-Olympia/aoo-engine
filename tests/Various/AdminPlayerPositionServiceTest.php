<?php

namespace Tests\Various;

use App\Service\AdminPlayerPositionService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** The admin sheet moves a character only with the teleport right. */
#[Group('action')]
class AdminPlayerPositionServiceTest extends LegacyPlayerFixtureTestCase
{
    private int $playerId;
    private object $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->playerId = (int) $this->createRealPlayer('PositionSheet')->id;
        $this->start = $this->tile(0, 0);
        $this->placePlayer($this->coordsIdOn('gaia', 0, 0));
    }

    public function testWithoutTheRightThePostedPositionIsIgnored(): void
    {
        // A disabled field posts nothing: the page reads it as zeros and an empty plan.
        foreach ([$this->tile(0, 0, ''), $this->tile(3, 4), $this->tile(0, 5)] as $posted) {
            $this->assertFalse((new AdminPlayerPositionService())->moveIfAllowed($this->playerId, $this->start, $posted, false));
        }
        $this->assertSame($this->coordsIdOn('gaia', 0, 0), $this->storedCoordsId());
    }

    public function testWithTheRightAChangedPositionMovesTheCharacter(): void
    {
        $this->assertTrue((new AdminPlayerPositionService())->moveIfAllowed($this->playerId, $this->start, $this->tile(3, 4), true));
        $this->assertSame($this->coordsIdOn('gaia', 3, 4), $this->storedCoordsId());
    }

    public function testWithTheRightAnUnchangedPositionDoesNothing(): void
    {
        $this->assertFalse((new AdminPlayerPositionService())->moveIfAllowed($this->playerId, $this->start, $this->tile(0, 0), true));
        $this->assertSame($this->coordsIdOn('gaia', 0, 0), $this->storedCoordsId());
    }

    public function testWithTheRightAnUnknownPlanIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        (new AdminPlayerPositionService())->moveIfAllowed($this->playerId, $this->start, $this->tile(0, 0, 'plan_inexistant'), true);
    }

    private function placePlayer(int $coordsId): void
    {
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$coordsId, $this->playerId]);
    }

    private function storedCoordsId(): int
    {
        return (int) $this->link->fetchOne('SELECT coords_id FROM players WHERE id = ?', [$this->playerId]);
    }
}
