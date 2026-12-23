<?php

namespace App\View\Hud;

use App\Board\Sight;

/**
 * What the new board's page (board.php) shows until its data arrives: the
 * board, the card, the actions and the feed as empty shapes, each where and
 * as large as what replaces it (css/board-skeleton.css).
 */
final class BoardSkeletonView
{
    /** A cell and the coordinates' band, in the board's units (js/board/svg.js TILE, js/board/overlays.js RULER_BAND). */
    private const TILE = 50;
    private const BAND = 16;
    private const ACTIONS = 5;
    private const FEED_LINES = 4;

    /** The board's <svg>, drawn empty at the size of what the character sees. */
    public static function board(Sight $sight, bool $withCoordinates): string
    {
        $width = ($sight->maxX - $sight->minX + 1) * self::TILE;
        $height = ($sight->maxY - $sight->minY + 1) * self::TILE;
        $band = $withCoordinates ? self::BAND : 0;
        $box = [-$band, -$band, $width + 2 * $band, $height + 2 * $band];
        $lines = '';
        for ($x = self::TILE; $x < $width; $x += self::TILE) {
            $lines .= "M{$x} 0v{$height}";
        }
        for ($y = self::TILE; $y < $height; $y += self::TILE) {
            $lines .= "M0 {$y}h{$width}";
        }

        return '<svg id="svg-view" class="box-shadow" xmlns="http://www.w3.org/2000/svg" width="100%" height="100%" viewBox="' . implode(' ', $box) . '"'
            . ' style="overflow: hidden; background: ' . \Classes\View::BOARD_BACKGROUND . '"><g class="board-skeleton">'
            . vsprintf('<rect class="hud-svg-coord-band" x="%d" y="%d" width="%d" height="%d"/>', $box)
            . "<rect class=\"board-skeleton-ground\" width=\"{$width}\" height=\"{$height}\"/><path d=\"{$lines}\"/>"
            . '</g></svg>';
    }

    public static function card(): string
    {
        return '<div class="skeleton-card" aria-hidden="true"><div class="skeleton skeleton-portrait"></div>'
            . '<div class="skeleton-lines"><div class="skeleton skeleton-title"></div>' . self::lines(2) . '</div></div>';
    }

    public static function actions(): string
    {
        return '<div class="card-actions" aria-hidden="true">' . str_repeat('<div class="skeleton skeleton-action"></div>', self::ACTIONS) . '</div>';
    }

    public static function feed(): string
    {
        return '<div class="skeleton-lines" role="status" aria-label="Chargement…">' . self::lines(self::FEED_LINES) . '</div>';
    }

    private static function lines(int $count): string
    {
        return str_repeat('<div class="skeleton skeleton-line"></div>', $count);
    }
}
