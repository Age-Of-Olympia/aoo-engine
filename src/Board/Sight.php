<?php

namespace App\Board;

use App\Service\Map\EntityTypeFootprintService;
use Classes\Player;

/**
 * The box of cells a viewer sees, in world coordinates: p cells around
 * the anchor cell (x, y), grown rightward and downward by the viewer's
 * footprint, as Classes\View draws it.
 */
final readonly class Sight
{
    public function __construct(
        public string $plan,
        public int $x,
        public int $y,
        public int $z,
        public int $minX,
        public int $maxX,
        public int $minY,
        public int $maxY,
    ) {
    }

    public static function around(string $plan, int $x, int $y, int $z, int $p, int $width = 1, int $height = 1): self
    {
        return new self($plan, $x, $y, $z, $x - $p, $x + $p + $width - 1, $y - $p - $height + 1, $y + $p);
    }

    /** What a character sees from its cell: its Perception, around the cells its type covers. */
    public static function of(Player $player): self
    {
        $at = $player->getCoords();
        $footprint = (new EntityTypeFootprintService())->catalogue()[(string) $player->data->race] ?? null;

        return self::around(
            (string) $at->plan,
            (int) $at->x,
            (int) $at->y,
            (int) $at->z,
            (int) $player->get_caracsJson()->p,
            $footprint?->width() ?? 1,
            $footprint?->height() ?? 1,
        );
    }

    /**
     * The box as BoardChanges records a drawn board, to be told when
     * something changes in it.
     *
     * @return array{plan: string, z: int, x_min: int, x_max: int, y_min: int, y_max: int}
     */
    public function area(): array
    {
        return ['plan' => $this->plan, 'z' => $this->z, 'x_min' => $this->minX, 'x_max' => $this->maxX, 'y_min' => $this->minY, 'y_max' => $this->maxY];
    }
}
