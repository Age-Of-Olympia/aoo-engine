<?php

namespace App\View;

use App\Discovery\Page;

/** The pages of a book of discoveries. */
final class DiscoveryPagesView
{
    private const VERSION = '20261228b';

    /** @param list<Page> $pages */
    public static function render(array $pages): string
    {
        return '<link rel="stylesheet" href="css/discoveries.css?v=' . self::VERSION . '" />'
            . '<ul class="discovery-pages">' . implode('', array_map(self::page(...), $pages)) . '</ul>';
    }

    private static function page(Page $page): string
    {
        $details = array_map(self::e(...), array_filter([$page->text, ...$page->lines], static fn (string $line): bool => $line !== ''));

        return '<li><img src="' . self::e($page->image) . '" alt="" /><span><b>' . self::e($page->title) . '</b>'
            . ($details === [] ? '' : '<br /><small>' . implode('<br />', $details) . '</small>') . '</span></li>';
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
