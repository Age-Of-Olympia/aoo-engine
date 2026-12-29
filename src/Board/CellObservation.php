<?php

namespace App\Board;

/** What a character learns by looking at a cell in sight, as data: the client draws the panel. */
final readonly class CellObservation
{
    /**
     * @param list<array{name: string, label: string, image: string, rotation: int, effectIcon: ?string}> $elements
     * @param list<array{id: int, name: string, type: string, race: string, image: string, matricule: string}> $entities topmost first: the first one is the one looked at
     * @param list<string> $biomes the top one first
     * @param ?array<string, mixed> $card
     *        the entity looked at: the one asked for, else the topmost; what the viewer can do with it
     * @param ?array<string, mixed> $loot what lies there (CellContents::loot)
     * @param ?string $passage on one's own cell, the passage to take again: its button's label
     * @param list<array{name: string, entries: list<array{image: string, label: string}>}> $containers what the cell's open containers hold
     * @param ?array{withinReach: bool, entries: list<array{image: string, label: string}>} $carcass what is left on a dead monster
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
        public ?array $card = null,
        public ?array $loot = null,
        public ?string $passage = null,
        public array $containers = [],
        public ?array $carcass = null,
        // A plant under the viewer's feet
        public bool $pickable = false,
    ) {
    }
}
