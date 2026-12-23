<?php

namespace Tests\View;

use App\Board\Sight;
use App\View\Hud\BoardSkeletonView;
use PHPUnit\Framework\TestCase;

/** The board's skeleton takes the place of the board to come, to the pixel. */
class BoardSkeletonViewTest extends TestCase
{
    public function testItIsAsLargeAsWhatTheCharacterSees(): void
    {
        $sight = Sight::around('gaia', 10, -3, 0, 2);

        // Five cells of 50, and the coordinates' band of 16 around them
        $this->assertStringContainsString('viewBox="-16 -16 282 282"', BoardSkeletonView::board($sight, true));
        $this->assertStringContainsString('viewBox="0 0 250 250"', BoardSkeletonView::board($sight, false));
    }

    public function testAWideCharacterSeesFarther(): void
    {
        $this->assertStringContainsString('viewBox="0 0 300 250"', BoardSkeletonView::board(Sight::around('gaia', 0, 0, 0, 2, 2), false));
    }
}
