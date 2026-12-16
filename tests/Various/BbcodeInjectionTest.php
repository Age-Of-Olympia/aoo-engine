<?php

namespace Tests\Various;

use Classes\bbcode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A post is written by a player and read by everyone: its tags must not run code. */
class BbcodeInjectionTest extends TestCase
{
    /** As TopicView does: the text is escaped, then its tags are rendered. */
    private function render(string $text): string
    {
        return (new bbcode())->render(htmlentities($text));
    }

    /** @return array<string, array{string}> */
    public static function hostilePosts(): array
    {
        return [
            'attribute through an image left open' => ['[img]x[url= onerror=alert(1) ]'],
            'attribute through a closed image' => ['[img]x[url= onerror=alert(1) ]y[/url][/img]'],
            'attribute through a video' => ['[youtube]x[url= onload=alert(1) ]y[/youtube]'],
            'attribute through crossed tags' => ['[img]a[b]b[url]c[/img] onerror=alert(1) [/url]'],
            'script link, mixed case' => ['[url=JavaScript:alert(1)]x[/url]'],
            'script link, leading space' => ['[url= javascript:alert(1)]x[/url]'],
            'script link, split by a tab' => ["[url=java\tscript:alert(1)]x[/url]"],
            'script link as the content' => ['[url]javascript:alert(1)[/url]'],
            'data link' => ['[url=data:text/html,x]x[/url]'],
            'overlay through a colour' => ['[color=red;position:fixed;inset:0]x[/color]'],
        ];
    }

    #[DataProvider('hostilePosts')]
    public function testAPostCannotInject(string $post): void
    {
        $document = new \DOMDocument();
        $document->loadHTML('<div>' . $this->render($post) . '</div>', LIBXML_NOERROR);

        foreach ((new \DOMXPath($document))->query('//@*') as $attribute) {
            $this->assertStringStartsNotWith('on', $attribute->nodeName);
            if ($attribute->nodeName === 'href') {
                $this->assertDoesNotMatchRegularExpression('/^\s*(java\s*script|data):/i', $attribute->nodeValue);
            }
            if ($attribute->nodeName === 'style') {
                $this->assertStringNotContainsString('position', $attribute->nodeValue);
            }
        }
        $this->addToAssertionCount(1);
    }

    /** @return array<string, array{string, string}> */
    public static function ordinaryPosts(): array
    {
        return [
            'image' => ['[img]img/a.png[/img]', '<img src="img/a.png" />'],
            'linked image' => ['[url=http://a.b][img]a.png[/img][/url]', '<a href="http://a.b"><img src="a.png" /></a>'],
            'address with parameters' => ['[url]http://a.b/?c=1&d=2[/url]', '<a href="http://a.b/?c=1&amp;d=2">http://a.b/?c=1&amp;d=2</a>'],
            'named link' => ['[url=https://a.b]x[/url]', '<a href="https://a.b">x</a>'],
            'link inside the game' => ['[url=forum.php?topic=1#2]x[/url]', '<a href="forum.php?topic=1#2">x</a>'],
            'mail' => ['[email]a@b.c[/email]', '<a href="mailto:a@b.c">a@b.c</a>'],
            'colour and size' => ['[color=#f00][size=120]x[/size][/color]', '<span style="color: #f00"><span style="font-size: 120%">x</span></span>'],
        ];
    }

    #[DataProvider('ordinaryPosts')]
    public function testAnOrdinaryPostStillRenders(string $post, string $html): void
    {
        $this->assertSame($html, $this->render($post));
    }
}
