<?php

namespace Tests\Action\Condition;

use App\Action\Condition\ConditionObject;
use App\Action\Condition\ForbidIfHasEffectCondition;
use App\Entity\ActionCondition;
use App\Service\EffectService;
use Classes\Player;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('action-condition')]
class ForbidIfHasEffectConditionTest extends TestCase
{
    private const STEAL = ['actorEffect' => 'adrenaline', 'targetEffect' => 'adrenaline', 'actorEffects' => [], 'targetEffects' => []];

    public function testTheRefusalNamesWhoCarriesTheEffect(): void
    {
        $condition = new ForbidIfHasEffectCondition();
        $adrenaline = (new EffectService())->getLabel('adrenaline');

        $this->assertSame(
            ['Vous êtes sous l\'effet ' . $adrenaline, 'Dorna est sous l\'effet ' . $adrenaline],
            $this->refusals($condition, ['adrenaline'], ['adrenaline'], self::STEAL)
        );
        // Same instance: the lines of the previous check do not come back.
        $this->assertSame(
            ['Dorna est sous l\'effet ' . $adrenaline],
            $this->refusals($condition, [], ['adrenaline'], self::STEAL)
        );
    }

    public function testNobodyCarriesTheEffect(): void
    {
        $this->assertSame([], $this->refusals(new ForbidIfHasEffectCondition(), ['feu'], [], self::STEAL));
    }

    public function testEffectListsAndEmptySettings(): void
    {
        $params = ['actorEffect' => null, 'targetEffect' => '', 'targetEffects' => ['feu', 'eau']];

        $this->assertCount(2, $this->refusals(new ForbidIfHasEffectCondition(), ['feu'], ['feu', 'eau'], $params));
    }

    /**
     * @param list<string>         $actorEffects
     * @param list<string>         $targetEffects
     * @param array<string, mixed> $params
     * @return list<string> the refusal lines, without the icon
     */
    private function refusals(ForbidIfHasEffectCondition $condition, array $actorEffects, array $targetEffects, array $params): array
    {
        $result = $condition->check(
            $this->player('Cradek', $actorEffects),
            $this->player('Dorna', $targetEffects),
            (new ActionCondition())->setParameters($params),
            new ConditionObject()
        );
        $lines = array_map(static fn (string $line): string => trim(strip_tags($line)), $result->getConditionFailureMessages());
        $this->assertSame($lines === [], $result->isSuccess());

        return $lines;
    }

    /** @param list<string> $effects */
    private function player(string $name, array $effects): Player
    {
        $player = $this->createMock(Player::class);
        $player->method('get_data')->willReturn((object) ['name' => $name]);
        $player->method('have_effect')->willReturnCallback(static fn (string $effect): int => (int) in_array($effect, $effects, true));

        return $player;
    }
}
