<?php

declare(strict_types=1);

/**
 * Builds the dark paper textures used by the "parchemin nocturne" theme.
 *
 *   php scripts/tools/make-dark-paper.php
 *
 * Reads img_standalone/ui/paper/paper.jpg (and paper_test.jpg when present,
 * the non-prod watermarked twin) and writes paper-dark.jpg / paper-dark_test.jpg
 * next to them. Needs PHP GD (available in the dev container).
 */

const BASE_RGB = [0x24, 0x1b, 0x13]; // warm dark brown the grain is spread around
const TARGET_MEAN = 0.135;           // target mean luminance (0..1)
const GRAIN_GAIN = 1.0;              // scales the luminance deviation (grain contrast)
const JPEG_QUALITY = 85;

function luminance(int $r, int $g, int $b): float
{
    return (0.2126 * $r + 0.7152 * $g + 0.0722 * $b) / 255.0;
}

function clamp255(float $v): int
{
    return (int) max(0, min(255, round($v)));
}

function makeDark(string $source, string $target): void
{
    $img = imagecreatefromjpeg($source);
    if ($img === false) {
        throw new RuntimeException("Cannot read $source");
    }
    $w = imagesx($img);
    $h = imagesy($img);

    // Pass 1: mean luminance of the source.
    $sum = 0.0;
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorat($img, $x, $y);
            $sum += luminance(($c >> 16) & 255, ($c >> 8) & 255, $c & 255);
        }
    }
    $mean = $sum / ($w * $h);

    // Pass 2: each pixel keeps its deviation from the mean (the grain and the
    // watermark) added to the dark base, tinted by the base colour ratios.
    $baseLum = luminance(...BASE_RGB);
    $scale = TARGET_MEAN / $baseLum;
    $out = imagecreatetruecolor($w, $h);
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorat($img, $x, $y);
            $dev = (luminance(($c >> 16) & 255, ($c >> 8) & 255, $c & 255) - $mean) * GRAIN_GAIN * 255;
            $col = imagecolorallocate(
                $out,
                clamp255(BASE_RGB[0] * $scale + $dev),
                clamp255(BASE_RGB[1] * $scale + $dev * 0.9),
                clamp255(BASE_RGB[2] * $scale + $dev * 0.75)
            );
            imagesetpixel($out, $x, $y, $col);
        }
    }

    imagejpeg($out, $target, JPEG_QUALITY);
    printf("%s -> %s (source mean %.3f)\n", $source, $target, $mean);
}

$dir = dirname(__DIR__, 2) . '/img_standalone/ui/paper';
$pairs = ['paper.jpg' => 'paper-dark.jpg', 'paper_test.jpg' => 'paper-dark_test.jpg'];

foreach ($pairs as $in => $out) {
    if (is_file("$dir/$in")) {
        makeDark("$dir/$in", "$dir/$out");
    }
}
