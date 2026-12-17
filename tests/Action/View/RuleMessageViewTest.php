<?php

namespace Tests\Action\View;

use App\Action\MessagePart;
use App\Action\RuleMessage;
use App\Enum\TextStyle;
use App\View\RuleMessageView;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('action')]
class RuleMessageViewTest extends TestCase
{
    public function testAValueCarriesItsDetailOnHover(): void
    {
        $message = new RuleMessage('{cible} perd {degats} PV.', ['cible' => 'Dorna', 'degats' => new MessagePart('9', 'F vs E : 10 - 1', style: TextStyle::Underlined)]);

        $this->assertSame(
            'Dorna perd <span style="text-decoration: underline;" flow="up" tooltip="F vs E : 10 - 1">9</span> PV.',
            (new RuleMessageView())->render($message)
        );
        $this->assertSame('Dorna perd 9 PV.', (string) $message);
    }

    public function testAnAlertIsRed(): void
    {
        $this->assertSame('<font color="red">Critique ! +3</font>', (new RuleMessageView())->render(new RuleMessage('Critique ! +{n}', ['n' => 3], isAlert: true)));
    }

    public function testTheSentenceIsEscapedToo(): void
    {
        $this->assertSame("L'arme &lt;b&gt; 9", (new RuleMessageView())->render(new RuleMessage("L'arme <b> {n}", ['n' => 9])));
    }

    public function testAnIconFollowsItsValue(): void
    {
        $message = new RuleMessage('{objet} cède.', ['objet' => new MessagePart('Épée', icon: 'ra-broken-shield')]);

        $this->assertSame('Épée <span class="ra ra-broken-shield"></span> cède.', (new RuleMessageView())->render($message));
    }

    public function testAValueCanBeBoldOrItalic(): void
    {
        $message = new RuleMessage('{etat} {details}', [
            'etat' => new MessagePart('<brisé>', style: TextStyle::Bold),
            'details' => new MessagePart('+3 PV', style: TextStyle::Italic),
        ]);

        $this->assertSame('<b>&lt;brisé&gt;</b> <i>+3 PV</i>', (new RuleMessageView())->render($message));
    }

    public function testTheHudIsToldToReload(): void
    {
        $this->assertStringContainsString('hud-reload-on-close', (new RuleMessageView())->render(new RuleMessage('Autel', reloadsOnClose: true)));
    }

    public function testValuesAreEscaped(): void
    {
        $message = new RuleMessage('{nom} {detail}', ['nom' => '<b>', 'detail' => new MessagePart('<i>', '"><script>', style: TextStyle::Underlined)]);

        $this->assertSame(
            '&lt;b&gt; <span style="text-decoration: underline;" flow="up" tooltip="&quot;&gt;&lt;script&gt;">&lt;i&gt;</span>',
            (new RuleMessageView())->render($message)
        );
    }

    public function testJoinedMessagesKeepTheirOwnValues(): void
    {
        $end = static fn (string $effect): RuleMessage => new RuleMessage('{effet} prend fin.', ['effet' => new MessagePart($effect)]);

        $this->assertSame(
            'Lac : Brume prend fin. Glu prend fin.',
            (string) RuleMessage::join([$end('Brume'), new RuleMessage(''), $end('Glu')])->under('Lac')
        );
    }
}
