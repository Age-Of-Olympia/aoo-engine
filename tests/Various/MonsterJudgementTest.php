<?php

namespace Tests\Various;

use App\Monster\Fighter;
use App\Monster\Judgement;
use App\Monster\MonsterSenses;
use App\Monster\Temper;
use PHPUnit\Framework\TestCase;

class MonsterJudgementTest extends TestCase
{
    private const RECOVERY_WEIGHT = 50;
    private const CHANCES = [1 => [100, 100], 2 => [100, 50], 5 => [40, 20], 10 => [10, 5]];

    /** @param array<string, int> $caracs */
    private static function fighter(int $pv, array $caracs = []): Fighter
    {
        return new Fighter($caracs + ['cc' => 10, 'agi' => 8, 'f' => 10, 'e' => 5], $pv, 2, 0);
    }

    public function testAMirrorFightIsEven(): void
    {
        $this->assertEqualsWithDelta(1.0, Judgement::balance([self::fighter(40)], [self::fighter(40)], self::RECOVERY_WEIGHT), 0.001);
        $this->assertEqualsWithDelta(0.5, Judgement::hitChance(10, 10), 0.001);
    }

    public function testWoundsAndNumbersTiltIt(): void
    {
        $this->assertGreaterThan(5, Judgement::balance([self::fighter(40)], [self::fighter(6)], self::RECOVERY_WEIGHT), 'a wounded player is a prey');
        $this->assertLessThan(0.6, Judgement::balance([self::fighter(40)], [self::fighter(40), self::fighter(40)], self::RECOVERY_WEIGHT), 'two players scare it');
        $this->assertGreaterThan(1.8, Judgement::balance([self::fighter(40), self::fighter(40)], [self::fighter(40)], self::RECOVERY_WEIGHT), 'a pack is bold');
    }

    public function testAMageIsJudgedOnItsMagic(): void
    {
        $mage = self::fighter(40, ['cc' => 1, 'f' => 1, 'fm' => 12, 'pui' => 14]);

        $this->assertGreaterThan(5, Judgement::damagePerTurn($mage, self::fighter(40)));
    }

    public function testEachTemperDecidesOnce(): void
    {
        $fearful = new Temper('peureux', 200, 100, 130, 25, false);
        $wary = new Temper('prudent', 35, 15, 130, 25, false);
        $aggressive = new Temper('agressif', 0, 0, 100, 25, true);
        $fearless = new Temper('sans_peur', 0, 0, 100, 0, true);

        $this->assertFalse($fearful->attacks(1.5));
        $this->assertTrue($wary->attacks(1.0));
        $this->assertTrue($wary->flees(0.1, false, 1.0));
        $this->assertTrue($wary->flees(0.18, true, 1.0), 'one that runs does not turn back at the first change');
        $this->assertFalse($aggressive->flees(0.0, false, 1.0), 'an aggressive one in good health never runs');
        $this->assertTrue($aggressive->flees(0.0, false, 0.2));
        $this->assertFalse($fearless->flees(0.0, false, 0.1));
    }

    public function testTheChanceToNoticeSlidesWithTheDistance(): void
    {
        $this->assertSame([100, 100], [MonsterSenses::chance(self::CHANCES, 1, false), MonsterSenses::chance(self::CHANCES, 1, true)]);
        $this->assertSame([100, 50], [MonsterSenses::chance(self::CHANCES, 2, false), MonsterSenses::chance(self::CHANCES, 2, true)]);
        $this->assertSame(80, MonsterSenses::chance(self::CHANCES, 3, false));
        $this->assertSame([40, 20], [MonsterSenses::chance(self::CHANCES, 5, false), MonsterSenses::chance(self::CHANCES, 5, true)]);
        $this->assertSame(10, MonsterSenses::chance(self::CHANCES, 12, false));
    }
}
