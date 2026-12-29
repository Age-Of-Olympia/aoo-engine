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
        /** @var ?array{glyph: string, color: string, isIcon: bool} what a monster is doing (MonsterSigns) */
        public ?array $mark = null,
    ) {
    }

    /** What is walked on lies under who walks, who stands under what is built: js/board/draw.js draws the viewer's level so. */
    public function depth(): int
    {
        return match (true) {
            in_array($this->type, ['plant', 'route'], true) => 0,
            in_array($this->type, ['real', 'tutorial', 'npc', ''], true) => 1,
            default => 2,
        };
    }

    /** As seen from another level: its picture, not who or what it is. */
    public function seenFromAfar(): self
    {
        return new self(0, $this->type, $this->x, $this->y, '', '', $this->avatar, $this->width, $this->height);
    }
}
