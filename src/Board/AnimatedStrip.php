<?php

namespace App\Board;

/**
 * An image that animates itself (GIF, animated WebP) cut into a strip of
 * still frames, one under the other, for the new board: the browser shows
 * them in turn without decoding the animation, and plays them at the
 * player's rate. Made once per file version with imagick and kept under
 * datas/private/strips, with how many frames and how long a loop lasts;
 * strip.php serves it. Where imagick is missing there is no strip, and the
 * board plays the image as it is.
 */
final class AnimatedStrip
{
    public const DIR = 'datas/private/strips';

    /* Browsers play a frame of a hundredth of a second or less (an
     * "as fast as possible" GIF) at a tenth: the strip keeps their pace */
    private const SLOWEST_FAST_CS = 1;
    private const PLAYED_CS = 10;
    private const QUALITY = 90;

    /**
     * The strip of `$img` (a path under the site root): where to fetch it,
     * how many frames, how long a loop; null without imagick, for a still
     * image, or when the file cannot be cut.
     *
     * @return array{strip: string, frames: int, seconds: float}|null
     */
    public static function of(string $img): ?array
    {
        $meta = self::meta($img);

        return $meta === null ? null : [
            'strip' => 'strip.php?img=' . rawurlencode($img) . '&v=' . filemtime($img),
            'frames' => $meta['frames'],
            'seconds' => $meta['seconds'],
        ];
    }

    /** The strip's file for `$img`, made if needed; null when there is none. */
    public static function file(string $img): ?string
    {
        return self::meta($img) === null ? null : self::path($img) . '.webp';
    }

    /** @return array{frames: int, seconds: float}|null */
    private static function meta(string $img): ?array
    {
        if (!extension_loaded('imagick') || !is_file($img)) {
            return null;
        }
        $path = self::path($img);
        if (!is_file($path . '.json')) {
            self::make($img, $path);
        }
        $meta = json_decode((string) @file_get_contents($path . '.json'), true);

        return is_array($meta) && ($meta['frames'] ?? 0) > 1 ? ['frames' => (int) $meta['frames'], 'seconds' => (float) $meta['seconds']] : null;
    }

    // One file per image and version: a new upload makes a new strip
    private static function path(string $img): string
    {
        return self::DIR . '/' . preg_replace('#[^\w-]+#', '_', $img) . '-' . filemtime($img);
    }

    /**
     * The frames laid out from top to bottom, each its whole size (an
     * animation stores some as changes to the previous one), and the loop's
     * duration. A still image, or a file imagick cannot read, records it, so
     * it is not tried again.
     */
    private static function make(string $img, string $path): void
    {
        try {
            $frames = (new \Imagick($img))->coalesceImages();
            $centiseconds = 0;
            $strip = new \Imagick();
            foreach ($frames as $frame) {
                $delay = $frame->getImageDelay();
                $centiseconds += $delay <= self::SLOWEST_FAST_CS ? self::PLAYED_CS : $delay;
                $strip->addImage($frame->getImage());
            }
            $count = $strip->getNumberImages();
            @mkdir(self::DIR, 0775, true);
            if ($count > 1) {
                $strip->resetIterator();
                $sheet = $strip->appendImages(true);
                // As sharp as the sources, lighter than them; the outlines' transparency stays exact
                $sheet->setImageFormat('webp');
                $sheet->setImageCompressionQuality(self::QUALITY);
                $sheet->setOption('webp:alpha-quality', '100');
                $sheet->writeImage($path . '.webp');
            }
            file_put_contents($path . '.json', json_encode(['frames' => $count, 'seconds' => $centiseconds / 100]));
        } catch (\ImagickException $e) {
            error_log('Bande animée impossible pour ' . $img . ' : ' . $e->getMessage());
            // Not tried again for this version of the file
            @mkdir(self::DIR, 0775, true);
            file_put_contents($path . '.json', json_encode(['frames' => 0, 'seconds' => 0]));
        }
    }
}
