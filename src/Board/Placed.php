<?php

namespace App\Board;

/** A tile, material or element on a cell, with the image the client draws. */
final readonly class Placed
{
    /** @param array{0: float, 1: float} $shift */
    public function __construct(
        public Layer $layer,
        public int $x,
        public int $y,
        public string $name,
        public string $image,
        public int $rotation = 0,
        public float $opacity = 1.0,
        // lava, fire: on a level below it passes the mist by, with a halo
        public bool $glows = false,
        // water, lava: fades on its sides open to another family (Classes\View::elementEdgeBits)
        public bool $fluid = false,
        // a fluid texture shifted by half a period on half the cells, so it does not repeat like a stamp: x, y in units
        public array $shift = [0.0, 0.0],
    ) {
    }
}
