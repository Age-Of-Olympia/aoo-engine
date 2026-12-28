<?php

namespace App\ReadModel;

/**
 * Markup the game wrote and stored (players_logs.text, hiddenText: the
 * messages and action results as they were shown) as a tree, for a client
 * that builds its nodes without parsing HTML. Only the tags and attributes
 * the game's views write come through; anything else keeps its text and
 * loses its markup, a script its whole content.
 */
final class HtmlTree
{
    /** Tag => the attributes it keeps */
    private const ALLOWED = [
        'b' => [], 'i' => ['class'], 'u' => [], 'em' => [], 'del' => [], 'br' => [], 'sup' => [],
        'strong' => ['class', 'title'],
        'div' => ['class', 'style'],
        'span' => ['class', 'style', 'flow', 'tooltip', 'title'],
        'font' => ['color'],
    ];
    /* What a player's post (bbcode) may hold besides: lists, quotes, code,
     * links, pictures and YouTube videos; the addresses are checked again */
    private const POST = [
        'ul' => [], 'li' => [], 'pre' => [], 'code' => [], 'blockquote' => [],
        'ol' => ['style'],
        // A link may open a new tab (the profile's links to the forum)
        'a' => ['href', 'target'],
        'img' => ['src'],
        'iframe' => ['src', 'class', 'width', 'height'],
    ];
    private const LINK_SCHEMES = ['http', 'https', 'ftp', 'mailto'];
    private const VIDEO = 'https://www.youtube.com/embed/';
    private const DROPPED = ['script', 'style'];

    /** @return list<string|array{tag: string, attrs?: array<string, string>, children?: list<mixed>}> */
    public static function of(string $html): array
    {
        return (new self(self::ALLOWED))->build($html);
    }

    /**
     * A forum post as the game's bbcode renders it: what of() lets
     * through, and lists, quotes, code, links, pictures and YouTube
     * videos. A link or a picture keeps a relative address or an allowed
     * scheme, a frame only a YouTube embed: anything else loses it.
     *
     * @return list<string|array{tag: string, attrs?: array<string, string>, children?: list<mixed>}>
     */
    public static function ofPost(string $html): array
    {
        return (new self(self::ALLOWED + self::POST))->build($html);
    }

    /** @param array<string, list<string>> $allowed tag => the attributes it keeps */
    private function __construct(private readonly array $allowed)
    {
    }

    /** @return list<string|array{tag: string, attrs?: array<string, string>, children?: list<mixed>}> */
    private function build(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }
        $document = new \DOMDocument();
        // The XML declaration tells libxml the text is UTF-8; errors on loose markup are expected
        @$document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $document->getElementsByTagName('body')->item(0);

        return $body === null ? [] : $this->children($body);
    }

    /** @return list<string|array{tag: string, attrs?: array<string, string>, children?: list<mixed>}> */
    private function children(\DOMNode $parent): array
    {
        $nodes = [];
        foreach ($parent->childNodes as $child) {
            array_push($nodes, ...$this->node($child));
        }

        return $nodes;
    }

    /** @return list<string|array{tag: string, attrs?: array<string, string>, children?: list<mixed>}> */
    private function node(\DOMNode $node): array
    {
        if ($node instanceof \DOMText) {
            return $node->data === '' ? [] : [$node->data];
        }
        if (!$node instanceof \DOMElement) {
            return [];
        }
        $tag = strtolower($node->tagName);
        if (in_array($tag, self::DROPPED, true)) {
            return [];
        }
        if (!isset($this->allowed[$tag])) {
            return $this->children($node);
        }
        $element = ['tag' => $tag];
        $attrs = [];
        foreach ($this->allowed[$tag] as $name) {
            $value = $node->getAttribute($name);
            if ($value !== '' && self::safe($tag, $name, $value)) {
                $attrs[$name] = $value;
            }
        }
        if ($attrs !== []) {
            $element['attrs'] = $attrs;
        }
        $children = $this->children($node);
        if ($children !== []) {
            $element['children'] = $children;
        }

        return [$element];
    }

    /**
     * A style only ever sets colours, display and the like: nothing that
     * loads or runs. An address is relative or of an allowed scheme; a
     * frame shows a YouTube video, nothing else.
     */
    private static function safe(string $tag, string $name, string $value): bool
    {
        if ($name === 'style') {
            return !preg_match('/url\(|expression|@import/i', $value);
        }
        if ($tag === 'iframe' && $name === 'src') {
            return str_starts_with($value, self::VIDEO);
        }
        if ($name === 'target') {
            return $value === '_blank';
        }
        if ($name === 'href' || $name === 'src') {
            $scheme = preg_match('~^([^/?#]*?):~', $value, $match) ? strtolower(trim($match[1])) : null;

            return $scheme === null || in_array($scheme, self::LINK_SCHEMES, true);
        }

        return true;
    }
}
