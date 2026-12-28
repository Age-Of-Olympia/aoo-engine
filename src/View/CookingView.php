<?php

namespace App\View;

use App\Cooking\Cookbook;
use App\Cooking\CookingCatalog;
use App\Service\CookingService;
use Classes\Player;

/** The cooking pot of a campfire: the ingredients carried, the pot, the cookbook. */
final class CookingView
{
    private const VERSION = '20261226a';

    public static function render(Player $player, int $fireId): string
    {
        $cooking = new CookingService();
        $catalog = new CookingCatalog();
        $most = $catalog->setting(CookingCatalog::MAX_INGREDIENTS);
        if (!$cooking->mayCookAt($player, $fireId)) {
            return '<p>Il faut être à côté d\'un feu de camp.</p>';
        }

        $ingredients = '';
        foreach ($cooking->carried((int) $player->id) as $one) {
            $ingredients .= '<button type="button" class="cooking-ingredient" data-id="' . $one['id'] . '" data-n="' . $one['n'] . '"'
                . ' data-label="' . self::e($one['label']) . '">'
                . self::image($one['name']) . '<span><b>' . self::e($one['label']) . '</b> × <span class="cooking-left">' . $one['n'] . '</span>'
                . '<br /><small>' . self::e($one['hint']) . '</small></span></button>';
        }

        $dishes = (new Cookbook())->pages($player);
        $found = array_filter($dishes, static fn (array $dish): bool => $dish['known']);
        $left = count($dishes) - count($found);
        $book = '';
        foreach ($found as $dish) {
            $book .= '<li>' . self::image($dish['name']) . '<span><b>' . self::e($dish['label']) . '</b><br /><small>' . self::e($dish['text']) . '<br />' . implode('<br />', array_map(self::e(...), $dish['mixes'])) . '</small></span></li>';
        }

        return '<div id="cooking" data-fire="' . $fireId . '" data-max="' . $most . '">'
            . '<h1>Feu de camp</h1>'
            . '<p>Mettez jusqu\'à ' . $most . ' ingrédients dans la marmite. ' . self::e($catalog->intro()) . '</p>'
            . ($ingredients === '' ? '<p>Vous n\'avez rien à cuisiner. La viande vient des monstres, les goûts viennent des plantes.</p>'
                : '<div class="cooking-ingredients">' . $ingredients . '</div>'
                    . '<div class="cooking-pot"></div><p class="cooking-smell" aria-live="polite"></p>'
                    . '<p><button type="button" id="cooking-cook" disabled>Cuisiner</button> <button type="button" id="cooking-empty" disabled>Vider la marmite</button></p>')
            . '<h2>Livre de cuisine (' . count($found) . '/' . count($dishes) . ')</h2><ul class="cooking-book">' . $book . '</ul>'
            . ($left > 0 ? '<p>Il vous reste ' . $left . ' recette' . ($left > 1 ? 's' : '') . ' à découvrir.</p>' : '') . '</div>'
            . '<link rel="stylesheet" href="css/cooking.css?v=' . self::VERSION . '" />'
            . '<script src="js/cooking.js?v=' . self::VERSION . '"></script>';
    }

    private static function image(string $item): string
    {
        return '<img src="img/items/' . self::e($item) . '_mini.webp" alt="" />';
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
