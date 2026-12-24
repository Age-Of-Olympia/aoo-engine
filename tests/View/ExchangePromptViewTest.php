<?php

namespace Tests\View;

use App\View\ExchangePromptView;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;

/** An offered exchange is told once, to whom it is offered, on either board's page. */
#[Group('database')]
class ExchangePromptViewTest extends LegacyPlayerFixtureTestCase
{
    /** @var array<string, mixed> */
    private array $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        foreach ($this->createdPlayerIds as $id) {
            $this->link->executeStatement('DELETE FROM items_exchanges WHERE player_id = ? OR target_id = ?', [$id, $id]);
        }
        $_SESSION = $this->session;
        parent::tearDown();
    }

    private function shownTo(int $id): string
    {
        ob_start();
        ExchangePromptView::render($this->loadedCharacter($id));

        return (string) ob_get_clean();
    }

    public function testTheOneOfferedAnExchangeIsToldOnce(): void
    {
        $giver = (int) $this->createRealPlayer('GmPromptGiver')->id;
        $receiver = (int) $this->createRealPlayer('GmPromptReceiver')->id;
        $_SESSION = ['playerId' => $receiver, 'originalPlayerId' => $receiver];
        $this->link->insert('items_exchanges', ['player_id' => $giver, 'target_id' => $receiver, 'player_ok' => 1, 'target_ok' => 0, 'exchange_type' => 'player', 'update_time' => time()]);

        $this->assertSame('', $this->shownTo($giver), 'not to who offers it');
        $told = $this->shownTo($receiver);
        $this->assertStringContainsString('vous a proposé un échange', $told);
        $this->assertStringContainsString('targetId=' . $giver, $told);
        $this->assertSame('', $this->shownTo($receiver), 'told already');
    }
}
