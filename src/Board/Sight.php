<?php

namespace App\Board;

/**
 * The box of cells a viewer sees, in world coordinates: p cells around
 * the anchor cell (x, y), grown rightward and downward by the viewer's
 * footprint, as Classes\View draws it.
 */
final readonly class Sight
{
    public function __construct(
        public string $plan,
        public int $x,
        public int $y,
        public int $z,
        public int $minX,
        public int $maxX,
        public int $minY,
        public int $maxY,
    ) {
    }

    public static function around(string $plan, int $x, int $y, int $z, int $p, int $width = 1, int $height = 1): self
    {
        return new self($plan, $x, $y, $z, $x - $p, $x + $p + $width - 1, $y - $p - $height + 1, $y + $p);
    }
}
