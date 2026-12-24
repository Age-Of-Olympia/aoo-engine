<?php

namespace Tests\Board;

use App\Board\BoardChoice;
use App\Service\PlayerOptionsService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyBootstrapTrait;

/** The toggle's choice of board, kept as an option of the logged-in character. */
class BoardChoiceTest extends TestCase
{
    use LegacyBootstrapTrait;

    private int $playerId = 0;

    protected function setUp(): void
    {
        // Keeping an option marks the board to redraw (BoardChanges)
        $this->bootstrapLegacyOrSkip('board_views');
        $this->playerId = $this->firstRealPlayerIdOrSkip();
        $this->link->beginTransaction();
        $_SESSION['playerId'] = $this->playerId;
        (new PlayerOptionsService())->endOption($this->playerId, BoardChoice::OPTION);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['playerId'], $_GET[BoardChoice::PARAMETER]);
        if ($this->link !== null && $this->link->isTransactionActive()) {
            $this->link->rollBack();
        }
        $this->link = null;
    }

    private function chosen(): int
    {
        return (new PlayerOptionsService())->hasOption($this->playerId, BoardChoice::OPTION);
    }

    public function testTheToggleKeepsTheChoiceOnceAndTakesItBack(): void
    {
        $this->assertFalse(BoardChoice::keepAsked(), 'nothing asked');
        $this->assertFalse(BoardChoice::onNewBoard(), 'not chosen: the game\'s page stays');

        $_GET[BoardChoice::PARAMETER] = 'new';
        $this->assertTrue(BoardChoice::keepAsked());
        $this->assertTrue(BoardChoice::keepAsked(), 'asked again');
        $this->assertSame(1, $this->chosen(), 'kept once');

        $_GET[BoardChoice::PARAMETER] = 'old';
        $this->assertTrue(BoardChoice::keepAsked());
        $this->assertSame(0, $this->chosen());
    }

    public function testAnythingElseIsNotAChoice(): void
    {
        $_GET[BoardChoice::PARAMETER] = 'nouveau';
        $this->assertFalse(BoardChoice::keepAsked());
        $this->assertSame(0, $this->chosen());
    }
}
