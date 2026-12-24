<?php

namespace Tests\Board;

use App\Board\BoardChoice;
use App\Board\BoardRequest;
use App\Module\Module;
use App\Module\Modules;
use Classes\Ui;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** Who plays on the new board: both pages ask the same rule, so neither sends a player back to the other. */
#[Group('database')]
class BoardAccessTest extends LegacyPlayerFixtureTestCase
{
    /** @var array<string, mixed> */
    private array $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = $_SESSION ?? [];
        Modules::force(Module::BoardV2, true);
        Modules::force(Module::Tutorial, false);
        self::forgetTheme();
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session;
        self::forgetTheme();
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

    public function testTheOldSchoolLayoutStaysOnTheCurrentPage(): void
    {
        $id = (int) $this->createRealPlayer('GmBoardOldSchool')->id;
        $_SESSION = ['playerId' => $id, 'originalPlayerId' => $id];
        $this->link->insert('players_options', ['player_id' => $id, 'name' => 'oldSchoolTheme']);
        self::forgetTheme();

        $this->assertFalse(BoardChoice::allows($this->loadedCharacter($id)));
    }

    public function testTheApiRefusesABannedPlayerToo(): void
    {
        $id = (int) $this->createRealPlayer('GmBoardBanned')->id;
        $_SESSION = ['playerId' => $id, 'originalPlayerId' => $id, 'banned' => 'Triche'];
        $server = $_SERVER;
        $_SERVER = ['DOCUMENT_ROOT' => (string) getcwd(), 'REQUEST_METHOD' => 'GET', 'HTTP_ACCEPT_ENCODING' => ''] + $_SERVER;
        ob_start();
        BoardRequest::answer(fn (): array => $this->fail('answered a banned player'), $this->loadedCharacter($id));
        $said = (string) ob_get_clean();
        $_SERVER = $server;

        $this->assertSame(403, http_response_code());
        $this->assertSame(['error' => 'Accès refusé'], json_decode($said, true));
        http_response_code(200);
    }

    /** The theme is read once per request; here each test is one. */
    private static function forgetTheme(): void
    {
        (new \ReflectionProperty(Ui::class, 'themeCache'))->setValue(null, null);
    }
}
