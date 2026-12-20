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
        // The race's colour, for the race hint the player may show (none on plants, roads, scenery)
        public ?string $raceColor = null,
        // A wall, a chest…: the race hint on it is the player's choice (hideStructureBorders)
        public bool $structure = false,
    ) {
    }
}
