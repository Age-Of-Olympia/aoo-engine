<?php

namespace App\Board;

use App\Service\MapElementService;

/** A tile, material or element on a cell, with the image the client draws. */
final readonly class Placed
{
    /**
     * @param array{0: float, 1: float} $shift
     * @param ?array<string, mixed> $motion
     */
    public function __construct(
        public Layer $layer,
        public int $x,
        public int $y,
        public string $name,
        public string $image,
        public int $rotation = 0,
        public float $opacity = 1.0,
        // lava, fire: on a level below it passes the mist by, with a halo
        public bool $glows = false,
        // water, lava: fades on its sides open to another family (Classes\View::elementEdgeBits)
        public bool $fluid = false,
        // a fluid texture shifted by half a period on half the cells, so it does not repeat like a stamp: x, y in units
        public array $shift = [0.0, 0.0],
        // how it moves on the viewer's level (\App\Board\AnimatedImage::motion), null when still
        public ?array $motion = null,
        // the second half of a fluid's bend, faded across the mitre (Classes\View::elementHalfDefs): its mask id
        public string $clip = '',
        // how far what stands on an element sinks into it, in percent
        public int $sinks = MapElementService::SINKS_FULLY,
    ) {
    }

    /**
     * Placed things grouped by what they show (layer, name, image and how
     * it is drawn), in the order each group first comes, with their cells:
     * [x, y], or [x, y, rotation, shift x, shift y] for a turned or shifted
     * one.
     *
     * @param list<self> $placed
     * @return list<array{layer: string, name: string, image: string, opacity: float, glows: bool, fluid: bool, motion?: array<string, mixed>, clip?: string, sinks?: int, cells: list<list<int|float>>}>
     */
    public static function grouped(array $placed): array
    {
        $groups = [];
        foreach ($placed as $thing) {
            $key = implode('|', [$thing->layer->value, $thing->name, $thing->image, $thing->opacity, (int) $thing->glows, (int) $thing->fluid, (int) ($thing->motion !== null), $thing->clip]);
            $groups[$key] ??= [
                'layer' => $thing->layer->value, 'name' => $thing->name, 'image' => $thing->image,
                'opacity' => $thing->opacity, 'glows' => $thing->glows, 'fluid' => $thing->fluid,
                ...($thing->motion === null ? [] : ['motion' => $thing->motion]),
                ...($thing->clip === '' ? [] : ['clip' => $thing->clip]),
                ...($thing->sinks === MapElementService::SINKS_FULLY ? [] : ['sinks' => $thing->sinks]),
                'cells' => [],
            ];
            $plain = $thing->rotation === 0 && $thing->shift === [0.0, 0.0];
            $groups[$key]['cells'][] = $plain ? [$thing->x, $thing->y] : [$thing->x, $thing->y, $thing->rotation, ...$thing->shift];
        }

        return array_values($groups);
    }
}
