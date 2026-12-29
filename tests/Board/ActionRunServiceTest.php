<?php

namespace Tests\Board;

use App\Service\Action\ActionRunResult;
use App\Service\Action\ActionRunService;
use App\Service\Map\EntityCellService;
use Classes\Player;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlanFixtureTrait;

/** The checks action.php made before running an action, now in ActionRunService. */
#[Group('database')]
class ActionRunServiceTest extends LegacyPlayerFixtureTestCase
{
    use PlanFixtureTrait;

    private const PLAN = 'test_action_run';

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgePlan($this->link, self::PLAN);
        $this->link->insert('plans', ['slug' => self::PLAN, 'name' => self::PLAN]);
    }

    protected function tearDown(): void
    {
        // Kept: the parent lets go of its own
        $link = $this->link;
        // The characters first: purgePlan removes entities, not real players
        parent::tearDown();
        $this->purgePlan($link, self::PLAN);
    }

    private function placed(string $name, int $x, int $y): Player
    {
        $id = (int) $this->createRealPlayer($name)->id;
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$this->coordsIdOn(self::PLAN, $x, $y), $id]);
        (new EntityCellService($this->link))->syncCells($id);

        return $this->loadedCharacter($id);
    }

    private function seenAt(int $x, int $y): object
    {
        return (object) ['x' => $x, 'y' => $y, 'z' => 0, 'plan' => self::PLAN];
    }

    private function runAs(Player $actor, string $action, ?Player $target, ?object $seenAt): ActionRunResult
    {
        return (new ActionRunService())->run($this->loadedCharacter((int) $actor->id), $action, $target === null ? null : (int) $target->id, $seenAt);
    }

    public function testAnUnknownActionIsRefusedNeverGuessed(): void
    {
        $actor = $this->placed('GmRunActor', 0, 0);
        $target = $this->placed('GmRunTarget', 1, 0);

        $result = $this->runAs($actor, 'attaquerr', $target, $this->seenAt(1, 0));

        $this->assertSame(ActionRunResult::REFUSED, $result->status);
        $this->assertSame('Action inconnue.', $result->message);
    }

    public function testATargetSeenElsewhereOrNotSeenIsRefused(): void
    {
        $actor = $this->placed('GmRunActor', 0, 0);
        $target = $this->placed('GmRunTarget', 1, 0);

        $this->assertSame('Votre cible s\'est déplacée.', $this->runAs($actor, 'fouiller', $target, $this->seenAt(2, 0))->message);
        $this->assertSame(ActionRunResult::INVALID, $this->runAs($actor, 'fouiller', $target, null)->status, 'a real target needs the cell it was seen on');
    }

    public function testATargetGoneSinceItWasSeenIsRefused(): void
    {
        $actor = $this->placed('GmRunActor', 0, 0);

        $run = (new ActionRunService())->run($actor, 'attaquer', 999999999, $this->seenAt(1, 0));

        $this->assertSame([ActionRunResult::REFUSED, 'Votre cible a disparu.'], [$run->status, $run->message]);
    }

    /** What the item says goes with the result, not printed before it. */
    public function testACursedItemSaysSoInTheResult(): void
    {
        $actor = $this->placed('GmRunCursed', 0, 0);
        $item = (int) $this->link->fetchOne("SELECT id FROM items WHERE name = 'baton_marche' AND cursed = 1");
        $this->link->insert('players_items', ['player_id' => $actor->id, 'item_id' => $item, 'n' => 1, 'equiped' => 'main1', 'slot' => '']);

        $this->expectOutputString('');
        $run = (new ActionRunService())->run($this->loadedCharacter((int) $actor->id), 'equiper', null, null, ['itemId' => $item]);

        $this->assertStringContainsString('Objet maudit', $run->message . $run->resultsText);
    }

    public function testARefusedActionIsNotToldAsDone(): void
    {
        $actor = $this->placed('GmRunFar', 0, 0);
        $target = $this->placed('GmRunAway', 3, 0);

        $result = $this->runAs($actor, 'melee', $target, $this->seenAt(3, 0));

        $this->assertTrue($result->results?->isBlocked());
        $told = $this->link->fetchFirstColumn('SELECT text FROM players_logs WHERE player_id IN (?, ?)', [$actor->id, $target->id]);
        $this->assertCount(1, $told, 'the target reads nothing: nothing happened to it');
        $this->assertStringContainsString(' n\'a pas pu utiliser ', $told[0]);
        $this->assertStringNotContainsString(' a attaqué ', $told[0]);
    }

    public function testTheSameActionIsOfferedAgainWhileTheActorCanPay(): void
    {
        $actor = $this->placed('GmRunAgain', 0, 0);
        $target = $this->placed('GmRunStruck', 1, 0);
        $actor->putBonus(['a' => 2 - $actor->getRemaining('a')]);

        $this->assertTrue($this->runAs($actor, 'melee', $target, $this->seenAt(1, 0))->repeatable, 'one action left');
        $this->assertFalse($this->runAs($actor, 'melee', $target, $this->seenAt(1, 0))->repeatable, 'none left');
    }

    public function testHealingSomeoneUnhurtIsRefused(): void
    {
        $this->actionOrSkip('soins/barbier');
        $actor = $this->placed('GmRunHealer', 0, 0);
        $target = $this->placed('GmRunUnhurt', 1, 0);

        $result = $this->runAs($actor, 'soins/barbier', $target, $this->seenAt(1, 0));

        $this->assertSame(ActionRunResult::REFUSED, $result->status);
        $this->assertSame('Ce personnage n\'a pas besoin de soins.', $result->message);
    }

    public function testAnActionOnOneselfRunsAndReportsWhatItDid(): void
    {
        $this->actionOrSkip('repos');
        $actor = $this->placed('GmRunResting', 0, 0);

        $result = $this->runAs($actor, 'repos', null, null);

        $this->assertSame(ActionRunResult::RAN, $result->status);
        $this->assertNotNull($result->results);
        $this->assertSame((int) $actor->id, (int) $result->target->id, 'no target: oneself');
    }
}
