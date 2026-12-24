<?php

namespace Tests\Board;

use App\Board\BoardChoice;
use App\Module\Module;
use App\Module\Modules;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** Who plays on the new board: both pages ask the same rule, so neither sends a player back to the other. */
#[Group('database')]
class BoardChoiceTest extends LegacyPlayerFixtureTestCase
{
    /** @var array<string, mixed> */
    private array $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = $_SESSION ?? [];
        Modules::force(Module::BoardV2, true);
        Modules::force(Module::Tutorial, false);
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session;
        Modules::reset();
        parent::tearDown();
    }

    /** @param array<string, mixed> $session */
    private function playsOnIt(array $session = []): bool
    {
        $id = (int) $this->createRealPlayer('GmBoardChoice')->id;
        $_SESSION = ['playerId' => $id, 'originalPlayerId' => $id] + $session;

        return BoardChoice::allows($this->loadedCharacter($id));
    }

    public function testAPlayerDoesWhereTheModuleIsOn(): void
    {
        $this->assertTrue($this->playsOnIt());

        Modules::force(Module::BoardV2, false);
        $this->assertFalse($this->playsOnIt());
    }

    public function testABannedPlayerDoesNot(): void
    {
        $this->assertFalse($this->playsOnIt(['banned' => 'Triche']));
    }

    public function testATutorialToStartComesFirst(): void
    {
        $this->assertFalse($this->playsOnIt(['auto_start_tutorial' => true]));
    }
}
