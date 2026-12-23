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
    /** Each level down is drawn this much smaller, about the board's centre */
    public const LEVEL_SCALE = 0.9;

    /** The cells in sight, on a query's `coords c`, with params() */
    public const SQL = 'c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?';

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

    /** The same sight with one more cell on every side. */
    public function wider(): self
    {
        return new self($this->plan, $this->x, $this->y, $this->z, $this->minX - 1, $this->maxX + 1, $this->minY - 1, $this->maxY + 1);
    }

    /** The same box on another level. */
    public function onLevel(int $z): self
    {
        return new self($this->plan, $this->x, $this->y, $z, $this->minX, $this->maxX, $this->minY, $this->maxY);
    }

    /** Level z seen from above: drawn smaller about the viewer, so a wider box fills the view. */
    public function ofLevelBelow(int $z): self
    {
        $scale = self::LEVEL_SCALE ** ($this->z - $z);
        $grow = (int) ceil(max($this->maxX - $this->minX + 1, $this->maxY - $this->minY + 1) / 2 * (1 / $scale - 1));

        return new self($this->plan, $this->x, $this->y, $z, $this->minX - $grow, $this->maxX + $grow, $this->minY - $grow, $this->maxY + $grow);
    }

    public function has(int $x, int $y): bool
    {
        return $x >= $this->minX && $x <= $this->maxX && $y >= $this->minY && $y <= $this->maxY;
    }

    /** @return list<int|string> what SQL asks for */
    public function params(): array
    {
        return [$this->plan, $this->z, $this->minX, $this->maxX, $this->minY, $this->maxY];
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
