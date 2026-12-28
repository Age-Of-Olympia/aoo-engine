<?php

namespace App\View;

use App\Cooking\Cookbook;
use App\Discovery\Chapter;
use App\Discovery\CreatureBook;
use App\Discovery\Page;
use App\Discovery\PlaceBook;
use App\Module\Module;
use App\Module\Modules;
use Classes\Player;

/** The notebook: an open book of all a player has discovered, a marker per chapter. */
final class NotebookView
{
    private const VERSION = '20261228h';

    private const LEAVES = 2;

    /** A leaf holds that many handwritten lines, and its chapter's heading takes some (css/notebook.css sets their size) */
    private const LINES = 22.6;
    private const HEADING_LINES = 2.3;
    private const TITLE_LINES = 1.9;

    public static function render(Player $player, string $asked, int $spread = 1): string
    {
        $chapters = self::chaptersOf($player);
        $key = isset($chapters[$asked]) ? $asked : array_key_first($chapters);
        if ($key === null) {
            return '<p>Votre carnet est fermé pour l\'instant.</p>';
        }
        ['title' => $title, 'book' => $book, 'howTo' => $howTo, 'lineLength' => $lineLength, 'pictureLines' => $pictureLines] = $chapters[$key];
        $pages = $book->pages($player);
        $size = $book->size($player);
        $spreads = array_chunk(self::fill($pages, $lineLength, $pictureLines), self::LEAVES);
        $last = max(1, count($spreads));
        $spread = min(max(1, $spread), $last);
        $leaves = ($spreads[$spread - 1] ?? []) + [[], []];

        $heading = '<h2>' . $title . ' <small>' . count($pages) . ($size === null ? ' pour l\'instant' : ' sur ' . $size) . '</small></h2>';
        $firstNumber = ($spread - 1) * self::LEAVES + 1;

        return '<link rel="stylesheet" href="css/notebook.css?v=' . self::VERSION . '" />' . self::drawingFilters()
            . '<div id="notebook" class="notebook notebook-' . $key . '"><nav class="notebook-markers">' . self::markers(array_column($chapters, 'title'), array_keys($chapters), $key) . '</nav><div class="notebook-spread">'
            . self::leaf(($spread === 1 ? $heading : '') . ($pages === [] ? '<p class="notebook-hint">' . $howTo . '</p>' : self::entries($leaves[0])), $firstNumber, $spread > 1 ? [self::link($key, $spread - 1), 'page précédente'] : null)
            . self::leaf(self::entries($leaves[1]), $firstNumber + 1, $spread < $last ? [self::link($key, $spread + 1), 'tourner la page'] : null)
            . '</div></div>';
    }

    /**
     * What a picture becomes once drawn in the notebook: its contours in ink,
     * over a wash of grey (a sketch) or of its own colours (a watercolour).
     */
    private static function drawingFilters(): string
    {
        $channels = static fn (string $slope, string $intercept): string => implode('', array_map(
            static fn (string $channel): string => "<feFunc{$channel} type=\"linear\" slope=\"{$slope}\" intercept=\"{$intercept}\"/>",
            ['R', 'G', 'B']
        ));
        $draw = static fn (string $id, string $washOf, string $slope, string $intercept): string => '<filter id="' . $id . '" color-interpolation-filters="sRGB">'
            . '<feColorMatrix type="matrix" values=".4 .5 .3 0 0 .4 .5 .3 0 0 .4 .5 .3 0 0 0 0 0 1 0"/><feGaussianBlur stdDeviation=".7" result="grey"/>'
            . '<feConvolveMatrix order="3" kernelMatrix="1 1 1 1 -8 1 1 1 1" divisor="1" preserveAlpha="true"/>'
            . '<feComponentTransfer result="lines">' . $channels('-5', '1.08') . '</feComponentTransfer>'
            . '<feComponentTransfer in="' . $washOf . '" result="wash">' . $channels($slope, $intercept) . '</feComponentTransfer>'
            . '<feBlend in="lines" in2="wash" mode="multiply"/></filter>';

        return '<svg class="notebook-filter" width="0" height="0" aria-hidden="true">'
            . $draw('notebook-sketch', 'grey', '.9', '.52') . $draw('notebook-watercolour', 'SourceGraphic', '.85', '.46') . '</svg>';
    }

    /**
     * Written one after the other: what no longer fits goes on the next leaf.
     *
     * @param list<Page> $pages
     * @param int $lineLength letters beside a picture
     * @param float $pictureLines lines a picture is high
     * @return list<list<Page>> by leaf
     */
    private static function fill(array $pages, int $lineLength, float $pictureLines): array
    {
        $leaves = [];
        $left = self::LINES - self::HEADING_LINES;
        foreach ($pages as $page) {
            $written = array_sum(array_map(static fn (string $text): float => ceil(mb_strlen($text) / $lineLength), [$page->text, ...$page->lines]));
            $height = max($pictureLines, self::TITLE_LINES + $written);
            if ($leaves === [] || $height > $left) {
                $left = $leaves === [] ? $left : self::LINES;
                $leaves[] = [];
            }
            $leaves[count($leaves) - 1][] = $page;
            $left -= $height;
        }

        return $leaves;
    }

    /**
     * A strip glued to the first page of each chapter.
     *
     * @param list<string> $titles
     * @param list<string> $keys
     */
    private static function markers(array $titles, array $keys, string $current): string
    {
        $markers = '';
        foreach ($keys as $rank => $key) {
            $markers .= '<a class="notebook-marker" style="--rank:' . $rank . '" href="' . self::link($key) . '"'
                . ($key === $current ? ' aria-current="page"' : '') . '>' . $titles[$rank] . '</a>';
        }

        return $markers;
    }

    /** @param ?array{0: string, 1: string} $turn address and words of the corner that turns the page */
    private static function leaf(string $content, int $number, ?array $turn): string
    {
        return '<section class="notebook-leaf"><span class="notebook-seam"></span><div class="notebook-writing">' . $content . '</div>'
            . '<span class="notebook-number">' . $number . '</span>'
            . ($turn === null ? '' : '<a class="notebook-turn" href="' . $turn[0] . '">' . $turn[1] . '</a>') . '</section>';
    }

    /** @param list<Page> $pages */
    private static function entries(array $pages): string
    {
        return implode('', array_map(static function (Page $page): string {
            $pinned = '';
            foreach ($page->pinned as $label => $image) {
                $pinned .= '<img src="' . self::e($image) . '" alt="' . self::e($label) . '" title="' . self::e($label) . '" />';
            }

            return '<article class="notebook-entry' . ($page->isSketch ? ' is-sketch' : '') . '"><img class="notebook-picture" src="' . self::e($page->image) . '" alt="" /><div>'
                . '<h3>' . self::e($page->title) . ($pinned === '' ? '' : ' <span class="notebook-pinned">' . $pinned . '</span>') . '</h3>'
                . ($page->text === '' ? '' : '<p>' . self::e($page->text) . '</p>')
                . implode('', array_map(static fn (string $line): string => '<p class="notebook-note">' . self::e($line) . '</p>', $page->lines)) . '</div></article>';
        }, $pages));
    }

    private static function link(string $chapter, int $spread = 1): string
    {
        return 'notebook.php?chapter=' . $chapter . ($spread > 1 ? '&amp;page=' . $spread : '');
    }

    /** @return array<string, array{title: string, book: Chapter, howTo: string, lineLength: int, pictureLines: float|int}> howTo: how to find its first page; then {@see fill()} */
    private static function chaptersOf(Player $player): array
    {
        $isOn = static fn (Module $module): bool => Modules::on($module, (int) $player->id, (string) $player->getCoords()?->plan);

        return !Modules::on(Module::Notebook, (int) $player->id) ? [] : array_filter([
            'creatures' => Modules::used(Module::Monsters)
                ? ['title' => 'Créatures', 'book' => new CreatureBook(), 'howTo' => 'Observez une créature pour en faire le croquis.', 'lineLength' => 34, 'pictureLines' => 4.8] : null,
            'places' => Modules::used(Module::BiomesCrossing)
                ? ['title' => 'Lieux', 'book' => new PlaceBook(), 'howTo' => 'Entrez dans un lieu pour le noter ici.', 'lineLength' => 38, 'pictureLines' => 3] : null,
            'dishes' => $isOn(Module::Cooking)
                ? ['title' => 'Cuisine', 'book' => new Cookbook(), 'howTo' => 'Cuisinez à côté d\'un feu de camp pour noter votre première recette.', 'lineLength' => 36, 'pictureLines' => 3.4] : null,
        ]);
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
