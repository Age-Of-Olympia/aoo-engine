<?php

namespace Tests\Action;

use App\Action\DeathReport;
use App\Action\MessagePart;
use App\Action\RuleMessage;
use App\Enum\TextStyle;
use PHPUnit\Framework\TestCase;

/** What the server tells the player, as data for a client that draws it without HTML. */
class RuleMessageDataTest extends TestCase
{
    public function testASentenceComesInPiecesWithItsStyledValues(): void
    {
        $message = new RuleMessage('{lieu} : vous perdez {pv} PV. {inconnu}', [
            'lieu' => new MessagePart('Lave', tooltip: 'Brûlante', icon: 'ra-fire', style: TextStyle::Bold),
            'pv' => 30,
        ]);

        $this->assertSame([
            ['text' => 'Lave', 'style' => 'Bold', 'tooltip' => 'Brûlante', 'icon' => 'ra-fire'],
            ' : vous perdez ',
            '30',
            ' PV. ',
            '{inconnu}',
        ], $message->parts(), 'a placeholder without value stays as written, as fill() leaves it');
        $this->assertSame((string) $message, implode('', array_map(static fn ($part): string => is_array($part) ? $part['text'] : $part, $message->parts())));
    }

    public function testADeathTellsItsHeadlineWithIt(): void
    {
        $report = new DeathReport(DeathReport::KILLED, 12, false, [['name' => 'Cradek', 'xp' => 12, 'bonus' => false]]);

        $this->assertSame('Vous tuez votre adversaire.', $report->jsonSerialize()['headline']);
        $this->assertSame(12, $report->jsonSerialize()['xpShared']);
    }
}
