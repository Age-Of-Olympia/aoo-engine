<?php

namespace App\View;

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
        'b' => [], 'i' => [], 'u' => [], 'em' => [], 'del' => [], 'br' => [], 'sup' => [],
        'strong' => ['class', 'title'],
        'div' => ['class', 'style'],
        'span' => ['class', 'style', 'flow', 'tooltip', 'title'],
        'font' => ['color'],
    ];
    private const DROPPED = ['script', 'style'];

    /** @return list<string|array{tag: string, attrs?: array<string, string>, children?: list<mixed>}> */
    public static function of(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }
        $document = new \DOMDocument();
        // The XML declaration tells libxml the text is UTF-8; errors on loose markup are expected
        @$document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $document->getElementsByTagName('body')->item(0);

        return $body === null ? [] : self::children($body);
    }

    /** @return list<string|array{tag: string, attrs?: array<string, string>, children?: list<mixed>}> */
    private static function children(\DOMNode $parent): array
    {
        $nodes = [];
        foreach ($parent->childNodes as $child) {
            array_push($nodes, ...self::node($child));
        }

        return $nodes;
    }

    /** @return list<string|array{tag: string, attrs?: array<string, string>, children?: list<mixed>}> */
    private static function node(\DOMNode $node): array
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
        if (!isset(self::ALLOWED[$tag])) {
            return self::children($node);
        }
        $element = ['tag' => $tag];
        $attrs = [];
        foreach (self::ALLOWED[$tag] as $name) {
            $value = $node->getAttribute($name);
            // A style only ever sets colours, display and the like: nothing that loads or runs
            if ($value !== '' && !($name === 'style' && preg_match('/url\(|expression|@import/i', $value))) {
                $attrs[$name] = $value;
            }
        }
        if ($attrs !== []) {
            $element['attrs'] = $attrs;
        }
        $children = self::children($node);
        if ($children !== []) {
            $element['children'] = $children;
        }

        return [$element];
    }
}
