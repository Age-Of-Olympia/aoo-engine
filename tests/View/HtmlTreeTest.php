<?php

namespace Tests\View;

use App\ReadModel\HtmlTree;
use PHPUnit\Framework\TestCase;

/** Stored game markup as a tree: what the views write comes through, nothing else. */
class HtmlTreeTest extends TestCase
{
    public function testWhatTheViewsWriteComesThrough(): void
    {
        $this->assertSame([
            ['tag' => 'strong', 'attrs' => ['class' => 'biome-in', 'title' => 'Entrée'], 'children' => [['tag' => 'span', 'attrs' => ['class' => 'ra ra-footprint']], ' Mare']],
            ' : Effet ',
            ['tag' => 'span', 'attrs' => ['flow' => 'up', 'tooltip' => "Diminue l'Agilité de 1."], 'children' => ['Brume']],
            ['tag' => 'br'],
            ['tag' => 'font', 'attrs' => ['color' => 'red'], 'children' => ['Échec']],
        ], HtmlTree::of('<strong class="biome-in" title="Entrée"><span class="ra ra-footprint"></span> Mare</strong> : Effet <span flow="up" tooltip="Diminue l&#039;Agilité de 1.">Brume</span><br><font color="red">Échec</font>'));
    }

    public function testAnythingElseLosesItsMarkupAndAScriptItsContent(): void
    {
        $this->assertSame(
            ['Voir ', 'ici', ' ', ['tag' => 'div', 'attrs' => ['class' => 'x'], 'children' => ['ok']]],
            HtmlTree::of('Voir <a href="javascript:alert(1)" onclick="x()">ici</a> <script>alert(2)</script><div class="x" onmouseover="y()" style="background:url(evil)">ok</div>')
        );
        $this->assertSame([], HtmlTree::of(''));
    }

    public function testAPostKeepsItsLinksPicturesAndVideos(): void
    {
        $this->assertSame([
            ['tag' => 'a', 'attrs' => ['href' => 'https://example.org/'], 'children' => ['lien']],
            ['tag' => 'img', 'attrs' => ['src' => 'img/ui/forum/gift.webp']],
            ['tag' => 'iframe', 'attrs' => ['src' => 'https://www.youtube.com/embed/abc', 'class' => 'youtube-player']],
            ['tag' => 'ul', 'children' => [['tag' => 'li', 'children' => ['un']]]],
        ], HtmlTree::ofPost('<a href="https://example.org/">lien</a><img src="img/ui/forum/gift.webp" onerror="x()" />'
            . '<iframe class="youtube-player" src="https://www.youtube.com/embed/abc"></iframe><ul><li>un</li></ul>'));
    }

    public function testAPostLosesWhatCouldRunOrLoadElsewhere(): void
    {
        $this->assertSame([
            ['tag' => 'a', 'children' => ['clic']],
            ['tag' => 'img'],
            ['tag' => 'iframe'],
            'texte',
        ], HtmlTree::ofPost('<a href="javascript:alert(1)">clic</a><img src="data:image/png;base64,AA" />'
            . '<iframe src="https://evil.example/"></iframe><script>alert(1)</script>texte'));
    }

    /** A spell's cost shows the effect it rests on (ActionCostView). */
    public function testAnIconKeepsItsClassAndNothingElse(): void
    {
        $this->assertSame(
            ['4x(', ['tag' => 'i', 'attrs' => ['class' => 'ra ra-player-teleport']], '+1) PM'],
            HtmlTree::of('4x(<i class="ra ra-player-teleport" onclick="x()"></i>+1) PM')
        );
    }

    public function testTheGamesMarkupGetsNoLinkNorPicture(): void
    {
        $this->assertSame(['clic'], HtmlTree::of('<a href="https://example.org/">clic</a><img src="x.png" />'));
    }
}
