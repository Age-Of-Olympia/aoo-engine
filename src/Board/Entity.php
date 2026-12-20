<?php

namespace App\Board;

/** A character, building, plant, item… on its anchor cell. */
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
    ) {
    }
}
