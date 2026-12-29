<?php

namespace Tests\Various;

use App\Service\Decay\DecayCurve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The shape of decay: slow to 50 %, faster to 10 %, blocked, then gone. */
class DecayCurveTest extends TestCase
{
    private const TURN = 64800;

    private function curve(): DecayCurve
    {
        return new DecayCurve(perfect: 40, slow: 100, steady: 40, blocked: 40);
    }

    /** @return iterable<string, array{int, int, int}> max life, turns elapsed, life left */
    public static function milestones(): iterable
    {
        foreach ([10, 100, 150, 180] as $max) {
            yield "{$max} PV, start" => [$max, 0, $max];
            yield "{$max} PV, end of the slow phase" => [$max, 100, intdiv($max, 2)];
            yield "{$max} PV, down to a tenth" => [$max, 140, intdiv($max, 10)];
            yield "{$max} PV, still blocked" => [$max, 179, intdiv($max, 10)];
            yield "{$max} PV, collapsed" => [$max, 180, 0];
        }
        yield 'a 5 PV table keeps its last PV while blocked' => [5, 179, 1];
        yield 'and falls with the others' => [5, 180, 0];
    }

    #[DataProvider('milestones')]
    public function testEveryTypeReachesTheMilestonesTogether(int $max, int $turns, int $expected): void
    {
        $this->assertSame($expected, $this->curve()->wear($max, $max, $turns * self::TURN, self::TURN)['life']);
    }

    public function testTimeTooShortForAPointIsKeptForLater(): void
    {
        // 10 PV over a 100-turn slow phase: one point every 20 turns.
        $this->assertSame(['life' => 10, 'spent' => 0], $this->curve()->wear(10, 10, 19 * self::TURN, self::TURN));
        $this->assertSame(['life' => 9, 'spent' => 20 * self::TURN], $this->curve()->wear(10, 10, 25 * self::TURN, self::TURN));
    }

    /** Knocked below a tenth by an attack, it still gets the whole blocked phase. */
    public function testAFightLeavesItOnTheSameCurve(): void
    {
        $this->assertSame(5, $this->curve()->wear(5, 100, 39 * self::TURN, self::TURN)['life']);
        $this->assertSame(0, $this->curve()->wear(5, 100, 40 * self::TURN, self::TURN)['life']);
    }
}
