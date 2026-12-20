<?php

namespace App\Board;

/** What a character learns by looking at a cell in sight, as data: the client draws the panel. */
final readonly class CellObservation
{
    /**
     * @param list<array{name: string, label: string, image: string, rotation: int, effectIcon: ?string}> $elements
     * @param list<array{id: int, name: string, type: string, race: string, image: string}> $entities topmost first: the first one is the one looked at
     * @param list<string> $biomes the top one first
     */
    public function __construct(
        public int $x,
        public int $y,
        public int $z,
        public array $elements,
        public array $entities,
        public bool $forbidden,
        public array $biomes,
        public ?string $wayUp,
        public ?string $lineOfFireBlockedBy,
    ) {
    }
}
