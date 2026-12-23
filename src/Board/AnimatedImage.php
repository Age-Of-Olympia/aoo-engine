<?php

namespace App\Board;

/** What an animated image of the board is made of: its still picture, its texture and how it moves. */
final class AnimatedImage
{
    /** Pieces a sway is cut into: its easing, as straight segments. */
    private const SWAY_SEGMENTS = 8;
    /** Native motion of each composer drift, in texture units. */
    private const DRIFT = ['drift_h' => [50, 0], 'drift_v' => [0, 50], 'drift_d' => [50, 50]];

    /**
     * Settings a composed SVG carries in data-composer, or null. Memoised per file.
     *
     * @return array<string, mixed>|null
     */
    public static function composerParams(string $img): ?array
    {
        static $params = [];

        if (!array_key_exists($img, $params)) {
            $params[$img] = null;
            if (str_ends_with($img, '.svg') && preg_match('/data-composer="([^"]*)"/', (string) @file_get_contents($img, false, null, 0, 4096), $m)) {
                $params[$img] = json_decode(html_entity_decode($m[1]), true) ?: null;
            }
        }

        return $params[$img];
    }

    /** Whether an image file animates: SMIL in an SVG, several frames in a GIF, WebP or PNG. Memoised. */
    public static function animates(string $img): bool
    {
        static $animated = [];

        return $animated[$img] ??= (function () use ($img): bool {
            // No picture (an entity without avatar) animates nothing; PHP refuses to read an empty path
            if ($img === '') {
                return false;
            }
            $data = (string) @file_get_contents($img);

            return match (strtolower(pathinfo($img, PATHINFO_EXTENSION))) {
                'svg'  => str_contains($data, '<animate'),
                'gif'  => substr_count($data, "\x21\xF9\x04") > 1,
                'webp' => str_contains($data, 'ANMF'),
                'png'  => str_contains($data, 'acTL'),
                default => false,
            };
        })();
    }

    /**
     * A still version of an image: the image itself unless it animates,
     * then the file of the same name in PNG or WebP that does not (lave.svg
     * → lave.png, feu.gif → feu.png). The image itself when there is none.
     * Memoised.
     */
    public static function still(string $img): string
    {
        static $stills = [];

        return $stills[$img] ??= (function () use ($img): string {
            if (!self::animates($img)) {
                return $img;
            }
            $base = substr($img, 0, -strlen(pathinfo($img, PATHINFO_EXTENSION)));
            foreach (['png', 'webp'] as $extension) {
                if (is_file($base . $extension) && !self::animates($base . $extension)) {
                    return $base . $extension;
                }
            }

            return $img;
        })();
    }

    /**
     * How an image animates on the board, for a client that draws it: a
     * sliding composed tile gives its frozen texture and its moves, an
     * image that animates itself (GIF, animated WebP) its own file, and
     * its strip of still frames when the server can cut it; null when it
     * does not animate.
     *
     * A sliding tile with a shape of its own (a puddle) gives it as a white
     * image, the mask of each of its cells.
     *
     * @return array{texture: string, shape: ?string, moves: list<array{seconds: float, frames: list<array{float, float}>, segments: int}>}|array{animated: string, strip?: string, frames?: int, seconds?: float}|null
     */
    public static function motion(string $img): ?array
    {
        if (!self::animates($img)) {
            return null;
        }
        $moves = self::moves($img);

        if ($moves !== []) {
            return ['texture' => self::textureUri($img), 'shape' => self::shapeUri($img), 'moves' => $moves];
        }

        // Cut into still frames where the server can (AnimatedStrip): the board plays them without decoding
        return ['animated' => $img, ...(AnimatedStrip::of($img) ?? [])];
    }

    /**
     * How a composed tile slides, in its own axes (the frame carries the
     * turn): one move for a drift, two for a sway (one per axis, out of
     * phase, nested so they add up). A drift is one straight keyframe
     * interval, a sway SWAY_SEGMENTS of them following its easing; the
     * timing function steps each interval. None for any other image: it
     * animates itself.
     *
     * @return list<array{seconds: float, frames: list<array{float, float}>, segments: int}>
     */
    public static function moves(string $img): array
    {
        $p = self::composerParams($img);
        $anim = $p['anim'] ?? '';
        $seconds = (float) ($p['speed'] ?? 0);
        if ($seconds <= 0 || (!isset(self::DRIFT[$anim]) && $anim !== 'sway')) {
            return [];
        }

        $swing = fn(float $f): float => (1 - cos(2 * M_PI * $f)) / 2;
        $sample = function (float $seconds, callable $at, int $n): array {
            $frames = [];
            for ($i = 0; $i <= $n; $i++) {
                [$x, $y] = $at($i / $n);
                $frames[] = [round($x, 2), round($y, 2)];
            }

            return ['seconds' => $seconds, 'frames' => $frames, 'segments' => $n];
        };

        if ($anim === 'sway') {
            return [
                $sample($seconds, fn(float $f): array => [5 * $swing($f), 0], self::SWAY_SEGMENTS),
                $sample(round($seconds * 1.3, 1), fn(float $f): array => [0, -3 * $swing($f)], self::SWAY_SEGMENTS),
            ];
        }
        [$dx, $dy] = self::DRIFT[$anim];

        return [$sample($seconds, fn(float $f): array => [$dx * $f, $dy * $f], 1)];
    }

    /**
     * What the layer repeats. A sliding composed tile is frozen (texture.php,
     * cached by the browser: it embeds a PNG, ~40 KB per layer and per step
     * when inlined). Anything else is the file itself.
     */
    public static function textureUri(string $img): string
    {
        return self::moves($img) === []
            ? $img
            : 'texture.php?img='. rawurlencode($img) .'&v='. filemtime($img);
    }

    /**
     * A sliding composed tile, frozen: its animations out, its own shape
     * mask out (the layer's mask carries it, fixed to the cell). Null for
     * anything that does not slide.
     */
    public static function frozenTexture(string $img): ?string
    {
        if (self::moves($img) === []) {
            return null;
        }
        $svg = preg_replace('#<animate(Transform)?\b[^>]*/>#', '', (string) file_get_contents($img));

        return str_replace(' mask="url(#m)"', '', (string) $svg);
    }

    /** A sliding composed tile's own shape (puddle, splash…) as a white image, or null. */
    public static function shapeUri(string $img): ?string
    {
        static $uris = [];

        if (!array_key_exists($img, $uris)) {
            $uris[$img] = self::moves($img) !== [] && preg_match('#<mask id="m">.*?</mask>#s', (string) file_get_contents($img), $m)
                ? 'data:image/svg+xml,'. rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 50 50" width="50" height="50"><defs>'
                    . $m[0] .'</defs><rect width="50" height="50" fill="#fff" mask="url(#m)"/></svg>')
                : null;
        }

        return $uris[$img];
    }
}
