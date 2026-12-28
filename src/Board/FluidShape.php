<?php

namespace App\Board;

/**
 * How the cells of a fluid (water, lava…) join into one body: the family
 * they share, the runs they form, their bends, and the shift that keeps
 * their texture from repeating.
 */
final class FluidShape
{
    /**
     * Family of an element: its name up to the first underscore. Elements
     * of one family join edge to edge (eau, eau_cascade); any
     * other neighbour is an edge to fade toward.
     */
    public static function elementFamily(string $name): string
    {
        return explode('_', $name, 2)[0];
    }

    /**
     * Sides of a cell joined to a neighbour of its family, by side. A
     * straight run joins two opposite sides, an elbow two sides at a right
     * angle.
     *
     * @param array<string, string> $elementAt element name by "x,y"
     * @return array<string, string> side => "x,y" of the neighbour
     */
    public static function joinedSides(array $elementAt, int $x, int $y, string $family): array
    {
        $joined = [];
        foreach(['N' => [0, 1], 'E' => [1, 0], 'S' => [0, -1], 'W' => [-1, 0]] as $side => [$dx, $dy]){

            $key = ($x + $dx) .','. ($y + $dy);
            if(isset($elementAt[$key]) && self::elementFamily($elementAt[$key]) === $family){

                $joined[$side] = $key;
            }
        }

        return $joined;
    }

    /**
     * Axis rotations of every cell of a family, by "x,y": the rotation
     * its path's straight runs use vertically ('v') and horizontally
     * ('h'). A path is the set of cells joined side to side; a cell
     * joined north and south gives its path the vertical rotation, one
     * joined east and west the horizontal one. A missing axis is the
     * other turned a quarter; a path with no straight run gets 0 and 90.
     *
     * @param array<string, string> $elementAt  element name by "x,y"
     * @param array<string, int>    $rotationAt element rotation by "x,y"
     * @return array<string, array{v: int, h: int}>
     */
    public static function elementAxes(array $elementAt, array $rotationAt, string $family): array
    {
        $axesAt = [];
        foreach(array_keys($elementAt) as $start){

            if (isset($axesAt[$start]) || self::elementFamily($elementAt[$start]) !== $family){
                continue;
            }
            // Walk the path from here, collecting its straight runs
            $path = [$start => true];
            $queue = [$start];
            /** @var array<string, int> $axes */
            $axes = [];
            while($queue !== []){

                $key = array_shift($queue);
                [$x, $y] = explode(',', $key);
                $joined = self::joinedSides($elementAt, (int) $x, (int) $y, $family);
                if(isset($joined['N'], $joined['S'])){
                    $axes['v'] ??= (int) ($rotationAt[$key] ?? 0);
                }
                if(isset($joined['E'], $joined['W'])){
                    $axes['h'] ??= (int) ($rotationAt[$key] ?? 0);
                }
                foreach($joined as $next){
                    if(!isset($path[$next])){
                        $path[$next] = true;
                        $queue[] = $next;
                    }
                }
            }
            $axes['v'] ??= isset($axes['h']) ? ($axes['h'] + 270) % 360 : 0;
            $axes['h'] ??= ($axes['v'] + 90) % 360;
            foreach(array_keys($path) as $key){
                $axesAt[$key] = $axes;
            }
        }

        return $axesAt;
    }

    /**
     * The two halves of a bend, or null when the cell is not one.
     *
     * A thin bend is a cell with exactly two neighbours of its family at a
     * right angle and nothing in the corner between them. A two-wide flow
     * bends on two cells: the outer corner, whose corner is filled but
     * whose both runs continue one cell further (the top of a wide fall
     * has one run that stops, and stays straight), and the inner corner,
     * a cell joined on all four sides with exactly one empty diagonal.
     *
     * Each half faces one side: a straight run there gives the half its
     * own rotation, so the flow enters and leaves the bend exactly as
     * painted; anything else gives it the path's rotation on that axis
     * (elementAxes). The bend cell's own rotation does not count.
     *
     * @param array<string, string>                $elementAt  element name by "x,y"
     * @param array<string, int>                   $rotationAt element rotation by "x,y"
     * @param array<string, array{v: int, h: int}> $axesAt     from elementAxes()
     * @return list<array{side: string, rotation: int, clip: string}>|null
     */
    public static function elementElbow(array $elementAt, array $rotationAt, array $axesAt, int $x, int $y, string $name): ?array
    {
        $family = self::elementFamily($name);
        $delta = ['N' => [0, 1], 'E' => [1, 0], 'S' => [0, -1], 'W' => [-1, 0]];
        $has = fn(int $dx, int $dy): bool => isset($elementAt[($x + $dx) .','. ($y + $dy)])
            && self::elementFamily($elementAt[($x + $dx) .','. ($y + $dy)]) === $family;
        $continues = fn(string $side): bool => $has(2 * $delta[$side][0], 2 * $delta[$side][1]);
        $joined = self::joinedSides($elementAt, $x, $y, $family);

        if(count($joined) === 2 && !isset($joined['N'], $joined['S']) && !isset($joined['E'], $joined['W'])){

            // Thin bend, or the outer corner of a wide one: the corner between the two sides
            [$cornerV, $cornerH] = [isset($joined['N']) ? 'N' : 'S', isset($joined['E']) ? 'E' : 'W'];
            $sides = [$cornerV, $cornerH];
            if($has($delta[$cornerH][0], $delta[$cornerV][1]) && !($continues($cornerV) && $continues($cornerH))){

                return null;
            }
        }
        elseif(count($joined) === 4){

            // Inner corner of a wide bend: one empty diagonal, one run leaving per axis
            $empty = [];
            foreach(['N', 'S'] as $v){
                foreach(['E', 'W'] as $h){
                    if(!$has($delta[$h][0], $delta[$v][1])){
                        $empty[] = [$v, $h];
                    }
                }
            }
            if(count($empty) !== 1 || $continues('N') === $continues('S') || $continues('E') === $continues('W')){

                return null;
            }
            [$cornerV, $cornerH] = $empty[0];
            $sides = [$continues('N') ? 'N' : 'S', $continues('E') ? 'E' : 'W'];
        }
        else{

            return null;
        }

        // The mitre runs through that corner; the outer corner is the opposite one
        $outer = ($cornerV === 'N' ? 'S' : 'N') . ($cornerH === 'E' ? 'W' : 'E');
        /* The vertical half is drawn whole, the horizontal one over it through a
         * soft ramp: nothing is ever half-transparent, so the joint shows
         * neither a light band nor a line. */
        usort($sides, fn(string $a, string $b): int => (int) ($a === 'E' || $a === 'W') <=> (int) ($b === 'E' || $b === 'W'));
        $halves = [];
        foreach($sides as $side){

            $key = ($x + $delta[$side][0]) .','. ($y + $delta[$side][1]);
            $there = self::joinedSides($elementAt, $x + $delta[$side][0], $y + $delta[$side][1], $family);
            $straight = isset($there['N'], $there['S']) || isset($there['E'], $there['W']);
            $axis = $side === 'N' || $side === 'S' ? 'v' : 'h';
            $halves[] = [
                'side'     => $side,
                'rotation' => $straight ? (int) ($rotationAt[$key] ?? 0) : ($axesAt[$x .','. $y][$axis] ?? ($axis === 'v' ? 0 : 90)),
                'clip'     => $axis === 'h' ? 'elem-half-'. $side . $outer : '',
            ];
        }

        return $halves;
    }

    /**
     * The axis a texture flows along: 'x' for a horizontal drift, else 'y'.
     * Read once per file from the composer settings an SVG carries; a
     * raster does not flow and counts as 'y'.
     */
    public static function textureFlowAxis(string $img): string
    {
        return (AnimatedImage::composerParams($img)['anim'] ?? '') === 'drift_h' ? 'x' : 'y';
    }

    /**
     * Phase of one cell along its texture's flow, in tile units: 0, or
     * half a period. Half the cells of a band are shifted so the same
     * texture does not repeat stamp-like. The choice hangs on the
     * coordinate perpendicular to the flow, so cells that follow each
     * other along it share the shift and the seams stay continuous; a
     * shifted cell is drawn twice, the period wrapping inside it. What does
     * not flow (fire: no axis) is never shifted.
     */
    public static function cellPhase(?string $flowAxis, int $rotation, int $x, int $y): float
    {
        if ($flowAxis === null) {
            return 0;
        }

        // The native flow lands on screen y when the cell is not turned a quarter
        $key = (($flowAxis === 'y') xor ($rotation % 180 !== 0)) ? $x : $y;

        return ((abs($key * 2654435761) >> 12) & 1) ? 0.5 : 0;
    }
}
