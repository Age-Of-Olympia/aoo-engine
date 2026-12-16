<?php

namespace App\View;

use App\Service\Map\WeatherService;

/**
 * A weather's image, filling its positioned parent.
 *
 * It slides by a transform, not by its background-position: the texture is
 * painted once on a block one image longer than the parent, the compositor
 * moves it, nothing is repainted. Stepped like the element layers.
 *
 * @phpstan-import-type Weather from WeatherService
 */
final class WeatherView
{
    /** direction => [side that overflows by one image, motion in images (x, y)] */
    private const MOTIONS = [
        'down'  => ['top', 0, 1],
        'up'    => ['bottom', 0, -1],
        'left'  => ['right', -1, 0],
        'right' => ['left', 1, 0],
    ];

    /** @param Weather $weather */
    public static function render(array $weather): string
    {
        $size = @getimagesize(dirname(__DIR__, 2) . '/' . $weather['image']);
        if ($size === false) {
            return '';
        }

        $background = 'position:absolute;background:url(\'/' . htmlspecialchars($weather['image'], ENT_QUOTES) . '\');';
        if ($weather['direction'] === WeatherService::STILL || $weather['seconds'] <= 0) {
            return '<div style="' . $background . 'inset:0;"></div>';
        }

        [$side, $x, $y] = self::MOTIONS[$weather['direction']];
        [$width, $height] = $size;
        // Named after the motion: two weathers on one page each keep theirs
        $motion = 'weather-' . $weather['direction'] . '-' . $width . '-' . $height;

        return '<style>@keyframes ' . $motion . '{to{transform:translate(' . $x * $width . 'px,' . $y * $height . 'px)}}</style>'
            . '<div class="view-mask-scroll" data-segments="1" style="' . $background . 'inset:0;' . $side . ':-' . ($x !== 0 ? $width : $height) . 'px;'
            . 'max-width:none;max-height:none;will-change:transform;'
            . 'animation:' . $motion . ' ' . $weather['seconds'] . 's ' . AnimatedLayersView::steps($weather['seconds']) . ' infinite"></div>';
    }
}
