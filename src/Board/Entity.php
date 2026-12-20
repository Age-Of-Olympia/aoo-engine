<?php

namespace App\Board;

/**
 * A character, building, plant, scenery figure… drawn across width x
 * height cells from (x, y), its top-left cell: y grows to the north, so the
 * box runs east and south from there.
 */
final readonly class Entity
{
    public function __construct(
        public int $id,
        public string $type,
        public int $x,
        public int $y,
        public string $name,
        public string $race,
        public string $avatar,
        public int $width = 1,
        public int $height = 1,
    ) {
    }
}
