<?php

namespace App\Board;

/** What a character learns by looking at a cell in sight, as data: the client draws the panel. */
final readonly class CellObservation
{
    /**
     * @param list<array{name: string, label: string, image: string, rotation: int, effectIcon: ?string}> $elements
     * @param list<array{id: int, name: string, type: string, race: string, image: string}> $entities topmost first: the first one is the one looked at
     * @param list<string> $biomes the top one first
     * @param ?array{id: int, at: array{x: int, y: int, z: int}, name: string, portrait: string, typeLabel: string, pvPct: ?int, actions: list<array<string, mixed>>, links: list<array{label: string, icon: string, url: ?string, title: ?string}>} $card
     *        the entity looked at: the one asked for, else the topmost; what the viewer can do with it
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
    ) {
    }
}
