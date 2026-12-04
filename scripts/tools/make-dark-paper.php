<?php

declare(strict_types=1);

/**
 * Builds the dark paper textures: "parchemin nocturne" (paper-dark*.jpg,
 * warm brown) and "gris" (paper-grey*.jpg, cool blue-grey slate).
 *
 *   php scripts/tools/make-dark-paper.php [dir]
 *
 * Reads <dir>/paper.jpg (and paper_test.jpg when present, the non-prod
 * watermarked twin) and writes paper-{dark,grey}.jpg / paper-{dark,grey}_test.jpg
 * next to them. <dir> defaults to img_standalone/ui/paper (local); on a server, where
 * images live outside git, pass img/ui/paper. Needs PHP GD.
 */

// Per variant: base colour the grain is spread around, target mean luminance
// (0..1) and the per-channel share of the grain (tints it warm or cool).
const VARIANTS = [
    'dark' => ['base' => [0x24, 0x1b, 0x13], 'mean' => 0.135, 'tint' => [1.0, 0.9, 0.75]],
    'grey' => ['base' => [0x1b, 0x20, 0x27], 'mean' => 0.125, 'tint' => [0.8, 0.9, 1.0]],
];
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

/** @param array{base: int[], mean: float, tint: float[]} $variant */
function makeVariant(string $source, string $target, array $variant): void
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
    $base = $variant['base'];
    $tint = $variant['tint'];
    $baseLum = luminance(...$base);
    $scale = $variant['mean'] / $baseLum;
    $out = imagecreatetruecolor($w, $h);
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorat($img, $x, $y);
            $dev = (luminance(($c >> 16) & 255, ($c >> 8) & 255, $c & 255) - $mean) * GRAIN_GAIN * 255;
            $col = imagecolorallocate(
                $out,
                clamp255($base[0] * $scale + $dev * $tint[0]),
                clamp255($base[1] * $scale + $dev * $tint[1]),
                clamp255($base[2] * $scale + $dev * $tint[2])
            );
            imagesetpixel($out, $x, $y, $col);
        }
    }

    imagejpeg($out, $target, JPEG_QUALITY);
    printf("%s -> %s (source mean %.3f)\n", $source, $target, $mean);
}

$root = dirname(__DIR__, 2);
$dir = $argv[1] ?? 'img_standalone/ui/paper';
if ($dir[0] !== '/') {
    $dir = $root . '/' . $dir;
}
if (!is_file("$dir/paper.jpg")) {
    fwrite(STDERR, "No paper.jpg in $dir\n");
    exit(1);
}
$sources = ['paper.jpg' => '', 'paper_test.jpg' => '_test'];

foreach (VARIANTS as $name => $variant) {
    foreach ($sources as $in => $suffix) {
        if (is_file("$dir/$in")) {
            makeVariant("$dir/$in", "$dir/paper-$name$suffix.jpg", $variant);
        }
    }
}
