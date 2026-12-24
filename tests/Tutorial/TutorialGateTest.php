<?php

namespace Tests\Tutorial;

use App\Module\Module;
use App\Module\Modules;
use App\Tutorial\TutorialGate;
use App\Tutorial\TutorialSessionManager;
use Classes\Db;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** The current page is the tutorial's front door; the new board takes along one that runs or waits. */
#[Group('database')]
class TutorialGateTest extends LegacyPlayerFixtureTestCase
{
    /** @var array<string, mixed> */
    private array $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = $_SESSION ?? [];
        Modules::force(Module::Tutorial, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->createdPlayerIds as $id) {
            $this->link->executeStatement('DELETE FROM tutorial_progress WHERE player_id = ?', [$id]);
        }
        $_SESSION = $this->session;
        Modules::reset();
        parent::tearDown();
    }

    /** @param array<string, mixed> $session */
    private function gate(int $id, array $session = [], bool $running = false): TutorialGate
    {
        $_SESSION = ['playerId' => $id, 'originalPlayerId' => $id] + $session;

        return new TutorialGate($this->loadedCharacter($id), $running);
    }

    private function finished(int $id): void
    {
        $sessions = new TutorialSessionManager(new Db());
        $sessions->completeSession($sessions->createSession($id, 'first_time', '1.0.0', 1, 'first')['session_id'], 0);
    }

    public function testAReplayLeftUnfinishedIsOfferedOnTheBoardItself(): void
    {
        $id = (int) $this->createRealPlayer('GmGateReplay')->id;
        $this->finished($id);
        (new TutorialSessionManager(new Db()))->createSession($id, 'replay', '1.0.0', 1, 'first');

        $gate = $this->gate($id);

        $this->assertFalse($gate->mustPassFrontDoor());
        $this->assertTrue($gate->concerns(), 'after a new login too: the session of the browser says nothing of it');
        $this->assertStringContainsString('"TUTORIAL_NO_SESSION":false', $gate->values());
    }

    public function testWhoFinishedItPlaysWithoutIt(): void
    {
        $id = (int) $this->createRealPlayer('GmGateDone')->id;
        $this->finished($id);

        $this->assertFalse($this->gate($id)->mustPassFrontDoor());
        $this->assertFalse($this->gate($id)->concerns(), 'none of its scripts');
        $this->assertTrue($this->gate($id, ['auto_start_tutorial' => true])->mustPassFrontDoor(), 'a replay starts at the front door');
    }

    public function testOneThatRunsGoesOnWithTheBoard(): void
    {
        $id = (int) $this->createRealPlayer('GmGateRunning')->id;

        $gate = $this->gate($id, running: true);

        $this->assertFalse($gate->mustPassFrontDoor());
        $this->assertTrue($gate->concerns());
        $this->assertStringContainsString('"TUTORIAL_IN_PROGRESS":true', $gate->values());
    }

    public function testWhoNeitherFinishedNorSkippedItIsHeldBack(): void
    {
        $id = (int) $this->createRealPlayer('GmGateHidden')->id;
        $this->finished($id);
        $this->link->insert('players_options', ['player_id' => $id, 'name' => 'invisibleMode']);

        $this->assertTrue($this->gate($id)->mustPassFrontDoor());
    }
}
