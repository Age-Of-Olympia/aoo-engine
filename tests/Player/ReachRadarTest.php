<?php

namespace Tests\Player;

use App\Action\OutcomeInstruction\LifeLossOutcomeInstruction;
use App\Entity\Action;
use App\Entity\ActionCondition;
use App\Entity\ActionOutcome;
use App\Enum\ReachOutlook;
use App\Service\Action\ReachRadarService;
use Classes\Player;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** The colours a player sees before confirming, against the thresholds the roll will meet. */
#[Group('action')]
class ReachRadarTest extends LegacyPlayerFixtureTestCase
{
    private const NEVER = ReachOutlook::Impossible->value;
    private const ALWAYS = ReachOutlook::Certain->value;
    private const MAYBE = ReachOutlook::Possible->value;

    public function testAJumpGoesFromSafeToRiskyToHopeless(): void
    {
        // 6 dice: 6 to 18, against 6, 10, 15, 21 and 28 from two cells on.
        $actor = $this->actor(['cc' => 8, 'agi' => 4]);

        $radar = $this->radar($this->jump(), $actor, $this->targetAt($actor, 6));

        $this->assertSame([self::NEVER, self::NEVER, self::ALWAYS, self::MAYBE, self::MAYBE, self::NEVER, self::NEVER], self::outlooks($radar));
        $this->assertSame('chute assurée', $radar['label'] ?? null);
    }

    public function testTheLineGoesFromTheActorToTheTarget(): void
    {
        $actor = $this->actor();
        [$x, $y] = [(int) $actor->coords->x, (int) $actor->coords->y];

        $cells = $this->radar($this->jump(), $actor, $this->targetAt($actor, 3))['cells'] ?? [];

        $this->assertSame(
            [[$x, $y], [$x + 1, $y], [$x + 2, $y], [$x + 3, $y]],
            array_map(static fn (array $cell): array => [$cell['x'], $cell['y']], $cells)
        );
    }

    public function testASpellMeetsItsLevelEvenAtContact(): void
    {
        // 4 dice: 4 to 12. Level 2 asks 6 at contact, 12 at four cells, 16 at five.
        $spell = $this->action([$this->condition('SpellCompute', ['actorRollType' => 'fm', 'targetRollType' => 'fm'])]);
        $spell->setLevel(2);
        $actor = $this->actor(['fm' => 4]);

        $outlooks = self::outlooks($this->radar($spell, $actor, $this->targetAt($actor, 5)));

        $this->assertSame(self::MAYBE, $outlooks[1]);
        $this->assertSame([self::MAYBE, self::NEVER], array_slice($outlooks, 4));
    }

    public function testAWeaponThatForbidsMagicSaysSoBeforeTheClick(): void
    {
        $spell = $this->action([$this->condition('SpellCompute', ['actorRollType' => 'fm', 'targetRollType' => 'fm'])]);
        $actor = $this->actor(['fm' => 40]);
        $target = $this->targetAt($actor, 2);
        $actor->emplacements->main1->data->spellMalus = 1;
        $actor->emplacements->main1->data->name = 'Gladius';

        $radar = $this->radar($spell, $actor, $target);

        $this->assertSame('Gladius empêche la magie', $radar['label'] ?? null);
        $this->assertSame([self::NEVER], array_values(array_unique(self::outlooks($radar))));
    }

    public function testABlowWithoutThresholdHasNoRadar(): void
    {
        $blow = $this->action([$this->condition('MeleeCompute', ['actorRollType' => 'cc', 'targetRollType' => 'cc'])]);
        $actor = $this->actor();

        $this->assertNull($this->radar($blow, $actor, $this->targetAt($actor, 2)));
    }

    public function testACharacterWeighsOnTheCellsBehindIt(): void
    {
        // 10 dice against 6 at two cells and 10 at three.
        $actor = $this->actor(['cc' => 10, 'agi' => 10]);
        $target = $this->targetAt($actor, 3);
        $this->assertSame([self::ALWAYS, self::ALWAYS], array_slice(self::outlooks($this->radar($this->jump(), $actor, $target)), 2));

        $this->characterAt('GmTraverse', (int) $actor->coords->x + 2, (int) $actor->coords->y);

        $this->assertSame([self::ALWAYS, self::MAYBE], array_slice(self::outlooks($this->radar($this->jump(), $actor, $target)), 2));
    }

    public function testAWallStopsAShotAndNotAJump(): void
    {
        $this->requireBuildingsOrSkip();
        $actor = $this->actor(['cc' => 20, 'agi' => 20, 'ct' => 40]);
        $target = $this->targetAt($actor, 4);
        $this->placeStructure('mur_pierre', (int) $actor->coords->x + 2, (int) $actor->coords->y);
        $shot = $this->action([$this->condition('DistanceCompute', ['actorRollType' => 'ct', 'targetRollType' => 'cc'])]);

        $radar = $this->radar($shot, $actor, $target);
        $this->assertSame([self::ALWAYS, self::ALWAYS, self::NEVER, self::NEVER, self::NEVER], self::outlooks($radar));
        $this->assertSame('un obstacle bloque la ligne de tir', $radar['label'] ?? null);

        // 20 dice, 5 off for the wall, against 15
        $this->assertSame('réception sans risque', $this->radar($this->jump(), $actor, $target)['label'] ?? null);
    }

    /** @param array<string, int> $caracs */
    private function actor(array $caracs = []): Player
    {
        $actor = $this->characterAt('GmRadar', ...$this->farTile());
        foreach ($caracs as $name => $value) {
            $actor->caracs->{$name} = $value;
        }

        return $actor;
    }

    private function targetAt(Player $actor, int $distance): Player
    {
        return $this->characterAt('GmCibleRadar', (int) $actor->coords->x + $distance, (int) $actor->coords->y);
    }

    /** @return array{cells: list<array{x: int, y: int, outlook: string}>, label: string}|null */
    private function radar(Action $action, Player $actor, Player $target): ?array
    {
        return (new ReachRadarService())->scan($actor, $action, $target);
    }

    /**
     * @param array{cells: list<array{x: int, y: int, outlook: string}>, label: string}|null $radar
     * @return list<string>
     */
    private static function outlooks(?array $radar): array
    {
        return array_column($radar['cells'] ?? [], 'outlook');
    }

    private function jump(): Action
    {
        $blow = new LifeLossOutcomeInstruction();
        $blow->setParameters(['saut' => true]);
        $outcome = new ActionOutcome();
        $outcome->addInstruction($blow);
        $action = $this->action([
            $this->condition('RequiresDistance', ['min' => 2]),
            $this->condition('MeleeCompute', ['actorRollType' => 'cc', 'targetRollType' => 'cc'])->setPassWall(true),
        ]);
        $action->addOutcome($outcome);

        return $action;
    }

    /** @param list<ActionCondition> $conditions */
    private function action(array $conditions): Action
    {
        $action = new Action('technique');
        foreach ($conditions as $condition) {
            $action->addCondition($condition);
        }

        return $action;
    }

    /** @param array<string, mixed> $parameters */
    private function condition(string $type, array $parameters): ActionCondition
    {
        return (new ActionCondition())->setConditionType($type)->setParameters($parameters);
    }
}
