<?php

namespace App\Board;

/** A tile, material or element on a cell. Its image follows from its layer and name. */
final readonly class Placed
{
    public function __construct(
        public Layer $layer,
        public int $x,
        public int $y,
        public string $name,
        public int $rotation = 0,
    ) {
    }
}
