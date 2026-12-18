<?php

namespace Tests\Action\Compute;

use App\Enum\RollDefense;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('action-combat')]
class RollDefenseWeightedValueTest extends TestCase
{
    /** The catalogue weight 6, read back from DECIMAL(6,4), gives the 6/7 and 1/7 the dodge passives always used. */
    public function testWeightSixMatchesTheSixSeventhsFormula(): void
    {
        $weight = (float) '6.0000';
        for ($main = -5; $main <= 120; $main++) {
            for ($other = -5; $other <= 120; $other++) {
                $this->assertSame(
                    (int) floor(6 / 7 * $main + 1 / 7 * $other),
                    RollDefense::weightedValue($weight, $main, $other),
                    "main $main, other $other"
                );
            }
        }
    }
}
