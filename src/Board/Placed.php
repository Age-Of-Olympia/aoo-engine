<?php

namespace App\Board;

/** A tile, material or element on a cell, with the image the client draws. */
final readonly class Placed
{
    public function __construct(
        public Layer $layer,
        public int $x,
        public int $y,
        public string $name,
        public string $image,
        public int $rotation = 0,
        public float $opacity = 1.0,
    ) {
    }
}
