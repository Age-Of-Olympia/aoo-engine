<?php

namespace App\Service\Map;

/**
 * Groups of side-by-side cells of the same kind on a grid, cleaned up and
 * traced as biome outlines.
 *
 * The grid is one list, row after row from the south: the cell (column,
 * row) is at row × width + column, 0 for no kind. Its border is empty, so
 * a cell's neighbours always exist. The same number names a cell and its
 * south-west corner.
 */
final class CellPatches
{
    /** Patches are absorbed from the smallest up, so that specks do not decide for larger ones */
    private const ABSORB_STEPS = [4, 15, 50, 100];

    /** A cell gives way to a kind that holds this many of its 8 neighbours */
    private const SMOOTHING_MAJORITY = 5;

    /** @param list<int> $cells */
    public function __construct(private array $cells, private readonly int $width)
    {
    }

    /** @return list<int> */
    public function cells(): array
    {
        return $this->cells;
    }

    /** @param array<int, true> $fixed kinds never smoothed away: a river is one cell wide */
    public function smooth(array $fixed): void
    {
        $w = $this->width;
        $smoothed = $this->cells;
        foreach ($this->cells as $at => $kind) {
            if ($kind === 0 || isset($fixed[$kind])) {
                continue;
            }
            $around = [];
            foreach ([-$w - 1, -$w, -$w + 1, -1, 1, $w - 1, $w, $w + 1] as $step) {
                $near = $this->cells[$at + $step];
                $around[$near] = ($around[$near] ?? 0) + 1;
            }
            unset($around[0], $around[$kind]);
            foreach ($around as $near => $count) {
                if ($count >= self::SMOOTHING_MAJORITY) {
                    $smoothed[$at] = $near;
                }
            }
        }
        $this->cells = $smoothed;
    }

    /**
     * Patches under the smallest size of their kind join the neighbour they
     * touch most. Those that touch nothing stay.
     *
     * @param array<int, int> $smallest kind => cells
     */
    public function absorb(array $smallest): void
    {
        foreach ([...self::ABSORB_STEPS, max([0, ...$smallest])] as $step) {
            do {
                $changed = false;
                $patches = $this->patches();
                usort($patches, static fn (array $a, array $b): int => count($a) <=> count($b));
                foreach ($patches as $patch) {
                    if (count($patch) >= $step) {
                        break;
                    }
                    // Read now: the neighbour absorbed before may have changed it
                    $kind = $this->cells[$patch[0]];
                    if (count($patch) >= min($step, $smallest[$kind] ?? 0)) {
                        continue;
                    }
                    $border = [];
                    foreach ($patch as $at) {
                        foreach ([1, -1, $this->width, -$this->width] as $side) {
                            $near = $this->cells[$at + $side];
                            if ($near !== 0 && $near !== $kind) {
                                $border[$near] = ($border[$near] ?? 0) + 1;
                            }
                        }
                    }
                    if ($border !== []) {
                        $most = array_search(max($border), $border, true);
                        foreach ($patch as $at) {
                            $this->cells[$at] = $most;
                        }
                        $changed = true;
                    }
                }
            } while ($changed);
        }
    }

    /**
     * Moves the borders one cell away from a line onto it: the cells between
     * give way, then both sides grow back up to the line.
     *
     * @param array<int, true> $line cells of the line
     * @param array<int, true> $fixed kinds that neither move nor grow
     */
    public function snapTo(array $line, array $fixed): void
    {
        $near = $open = [];
        foreach ($line as $at => $_) {
            foreach ($this->square($at) as $cell) {
                $near[$cell] = true;
            }
        }
        foreach ($near as $at => $_) {
            if ($this->isOnBorder($at)) {
                foreach ($this->square($at) as $cell) {
                    if (isset($near[$cell]) && $this->cells[$cell] !== 0 && !isset($fixed[$this->cells[$cell]])) {
                        $open[$cell] = true;
                    }
                }
            }
        }
        // The line itself last: until then it keeps the two sides apart
        foreach ([array_diff_key($open, $line), $open] as $allowed) {
            do {
                $taken = [];
                foreach (array_intersect_key($allowed, $open) as $at => $_) {
                    $sides = [];
                    foreach ([1, -1, $this->width, -$this->width] as $side) {
                        $kind = $this->cells[$at + $side];
                        if (!isset($open[$at + $side]) && $kind !== 0 && !isset($fixed[$kind])) {
                            $sides[$kind] = ($sides[$kind] ?? 0) + 1;
                        }
                    }
                    if ($sides !== []) {
                        $own = $this->cells[$at];
                        $taken[$at] = ($sides[$own] ?? 0) === max($sides) ? $own : (int) array_search(max($sides), $sides, true);
                    }
                }
                $this->cells = array_values(array_replace($this->cells, $taken));
                $open = array_diff_key($open, $taken);
            } while ($taken !== []);
        }
    }

    /**
     * The sides of the patches of a kind become another kind, on their own
     * cells. A side counts where the patch meets the outside: not along the
     * empty, a fixed kind, that other kind, nor what it encloses (a snowy peak).
     *
     * @param array<int, true> $fixed
     * @return array<int, true> the cells changed
     */
    public function rim(int $kind, int $rim, int $cells, array $fixed): array
    {
        $inner = $this->enclosedBy([$kind => true, $rim => true]);
        $changed = $front = [];
        foreach ($this->cells as $at => $own) {
            if ($own !== $kind) {
                continue;
            }
            foreach ($this->square($at) as $near) {
                $other = $this->cells[$near];
                if ($other !== 0 && $other !== $kind && $other !== $rim && !isset($fixed[$other]) && !isset($inner[$near])) {
                    $front[$at] = true;
                    break;
                }
            }
        }
        for ($depth = 0; $depth < $cells && $front !== []; $depth++) {
            $changed += $front;
            $next = [];
            foreach ($front as $at => $_) {
                foreach ([1, -1, $this->width, -$this->width] as $side) {
                    if ($this->cells[$at + $side] === $kind && !isset($changed[$at + $side])) {
                        $next[$at + $side] = true;
                    }
                }
            }
            $front = $next;
        }
        foreach ($changed as $at => $_) {
            $this->cells[$at] = $rim;
        }

        return $changed;
    }

    /**
     * What those kinds enclose: groups of cells of any other kinds that do
     * not reach the edge of the map and are smaller than the kinds around them.
     *
     * @param array<int, true> $around
     * @return array<int, true>
     */
    private function enclosedBy(array $around): array
    {
        $size = count(array_filter($this->cells, static fn (int $kind): bool => isset($around[$kind])));
        $seen = $enclosed = [];
        foreach ($this->cells as $start => $own) {
            if ($own === 0 || isset($around[$own]) || isset($seen[$start])) {
                continue;
            }
            $seen[$start] = true;
            $group = [$start];
            $onEdge = false;
            for ($i = 0; $i < count($group); $i++) {
                foreach ([1, -1, $this->width, -$this->width] as $side) {
                    $near = $group[$i] + $side;
                    $onEdge = $onEdge || $this->cells[$near] === 0;
                    if ($this->cells[$near] !== 0 && !isset($around[$this->cells[$near]]) && !isset($seen[$near])) {
                        $seen[$near] = true;
                        $group[] = $near;
                    }
                }
            }
            if (!$onEdge && count($group) < $size) {
                $enclosed += array_fill_keys($group, true);
            }
        }

        return $enclosed;
    }

    /** The closest cell of that kind within that many cells, in any direction. */
    public function nearest(int $at, int $kind, int $reach): ?int
    {
        for ($ring = 0; $ring <= $reach; $ring++) {
            for ($row = -$ring; $row <= $ring; $row++) {
                // Only the edge of the square: the inside was the ring before
                $step = abs($row) === $ring ? 1 : max(1, 2 * $ring);
                for ($column = -$ring; $column <= $ring; $column += $step) {
                    $near = $at + $row * $this->width + $column;
                    if (($this->cells[$near] ?? 0) === $kind) {
                        return $near;
                    }
                }
            }
        }

        return null;
    }

    /** @return list<int> the cell and its 8 neighbours, on the grid */
    public function square(int $at): array
    {
        $w = $this->width;

        return array_values(array_filter(
            [$at, $at - $w - 1, $at - $w, $at - $w + 1, $at - 1, $at + 1, $at + $w - 1, $at + $w, $at + $w + 1],
            fn (int $near): bool => isset($this->cells[$near])
        ));
    }

    private function isOnBorder(int $at): bool
    {
        $kind = $this->cells[$at];
        foreach ([1, -1, $this->width, -$this->width] as $side) {
            $near = $this->cells[$at + $side] ?? 0;
            if ($kind !== 0 && $near !== 0 && $near !== $kind) {
                return true;
            }
        }

        return false;
    }

    /**
     * Patches under $smallest cells take the kind most cells around them
     * have. Cells that touch by a corner count as one patch here: a line
     * drawn in diagonal stays whole.
     */
    public function dropSmall(int $smallest): void
    {
        $seen = $taken = [];
        foreach ($this->cells as $start => $kind) {
            if ($kind === 0 || isset($seen[$start])) {
                continue;
            }
            $seen[$start] = true;
            $patch = [$start];
            $around = [];
            for ($i = 0; $i < count($patch); $i++) {
                foreach ($this->square($patch[$i]) as $near) {
                    $other = $this->cells[$near];
                    if ($other === $kind && !isset($seen[$near])) {
                        $seen[$near] = true;
                        $patch[] = $near;
                    } elseif ($other !== $kind && $other !== 0) {
                        $around[$other] = ($around[$other] ?? 0) + 1;
                    }
                }
            }
            if (count($patch) < $smallest && $around !== []) {
                $taken += array_fill_keys($patch, (int) array_search(max($around), $around, true));
            }
        }
        foreach ($taken as $at => $kind) {
            $this->cells[$at] = $kind;
        }
    }

    /** @return list<non-empty-list<int>> */
    public function patches(): array
    {
        $seen = $patches = [];
        foreach ($this->cells as $start => $kind) {
            if ($kind === 0 || isset($seen[$start])) {
                continue;
            }
            $seen[$start] = true;
            $patch = [$start];
            for ($i = 0; $i < count($patch); $i++) {
                foreach ([1, -1, $this->width, -$this->width] as $side) {
                    $near = $patch[$i] + $side;
                    if ($this->cells[$near] === $kind && !isset($seen[$near])) {
                        $seen[$near] = true;
                        $patch[] = $near;
                    }
                }
            }
            $patches[] = $patch;
        }

        return $patches;
    }

    /**
     * The cells as one closed path of corners. Holes, and groups of cells
     * apart from each other, are linked by a seam walked both ways, the only
     * form an outline has for them.
     *
     * @param non-empty-list<int> $patch
     * @return list<int>
     */
    public function outline(array $patch): array
    {
        $loops = $this->loops($patch);
        $leftmost = [];
        foreach ($loops as $i => $loop) {
            $leftmost[$i] = array_reduce($loop, fn (int $best, int $at): int => $this->isLefter($at, $best) ? $at : $best, $loop[0]);
        }
        uasort($leftmost, fn (int $a, int $b): int => $this->isLefter($a, $b) ? -1 : 1);

        $path = $onPath = [];
        $first = 0;
        foreach ($leftmost as $i => $corner) {
            if ($path === []) {
                $path = $loops[$i];
                $onPath = array_fill_keys($path, true);
                $first = $corner;
                continue;
            }
            // From the loop's leftmost corner straight left, to the path or a loop already joined;
            // past them all, along the first column to the corner the path has there
            $to = $corner;
            while (!isset($onPath[$to]) && $to % $this->width > $first % $this->width) {
                $to--;
            }
            $bend = $to;
            while (!isset($onPath[$to])) {
                $to += $to > $first ? -$this->width : $this->width;
            }
            $seam = $bend === $to || $bend === $corner ? [] : [$bend];
            $turn = (int) array_search($corner, $loops[$i], true);
            $around = [...$seam, ...array_slice($loops[$i], $turn), ...array_slice($loops[$i], 0, $turn + 1), ...$seam, $to];
            array_splice($path, (int) array_search($to, $path, true) + 1, 0, $around);
            $onPath += array_fill_keys($loops[$i], true);
        }

        return self::withoutStraights($path);
    }

    private function isLefter(int $corner, int $than): bool
    {
        return [$corner % $this->width, $corner] < [$than % $this->width, $than];
    }

    /**
     * The borders of the patch, walked with the patch on the left.
     *
     * @param non-empty-list<int> $patch
     * @return non-empty-list<non-empty-list<int>>
     */
    private function loops(array $patch): array
    {
        $w = $this->width;
        $inside = array_fill_keys($patch, true);
        $ways = [];
        foreach ($patch as $at) {
            // Neighbour on that side => the side's first and last corners
            foreach ([-$w => [$at, $at + 1], 1 => [$at + 1, $at + 1 + $w], $w => [$at + 1 + $w, $at + $w], -1 => [$at + $w, $at]] as $side => [$from, $to]) {
                if (!isset($inside[$at + $side])) {
                    $ways[$from][$to] = true;
                }
            }
        }
        $left = [1 => $w, $w => -1, -1 => -$w, -$w => 1];
        $loops = [];
        foreach ($ways as $start => $firsts) {
            foreach (array_keys($firsts) as $to) {
                $from = $start;
                $loop = [];
                while ($ways[$from][$to]) {
                    $ways[$from][$to] = false;
                    $loop[] = $from;
                    // Two ways where cells meet by a corner: turning left stays on the same cell
                    $next = count($ways[$to]) > 1 ? $to + $left[$to - $from] : (int) array_key_first($ways[$to]);
                    [$from, $to] = [$to, $next];
                }
                if ($loop !== []) {
                    $loops[] = $loop;
                }
            }
        }

        return $loops;
    }

    /**
     * @param list<int> $path
     * @return list<int> without the corners a straight side goes through
     */
    private static function withoutStraights(array $path): array
    {
        $kept = [];
        $count = count($path);
        foreach ($path as $i => $at) {
            if ($at - $path[($i + $count - 1) % $count] !== $path[($i + 1) % $count] - $at) {
                $kept[] = $at;
            }
        }

        return $kept;
    }
}
