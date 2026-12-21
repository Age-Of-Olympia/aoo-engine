<?php

namespace App\Board;

/**
 * What a viewer sees, as data: the client draws it. Sent as JSON, the
 * placed things go by groups of one image (Placed::grouped): the client
 * draws one shape per image anyway, and a board of a thousand tiles weighs
 * a tenth as much.
 */
final readonly class Board implements \JsonSerializable
{
    /**
     * @param ?string $background the image under every cell, null for none
     * @param list<Placed> $placed bottom to top, layer by layer
     * @param list<Entity> $entities
     * @param list<Board> $below the levels under this one, deepest first, each wide enough to fill the view once shrunk
     * @param list<Board> $above for the projection view, the levels over this one, nearest first, one cell wider than the sight
     * @param list<array{int, int}> $blocked the cells in sight a step to would be refused, x and y
     * @param ?array{label: string, image: string, direction: string, seconds: float} $weather laid over the whole view, null for none
     * @param list<array{int, int}> $floorAround the cells with ground just outside the view, when levels below show: they shade the holes at its edge
     * @param list<array{int, int, int}> $landings the empty cells around the viewer and how many levels down a jump from them lands, x, y and depth, when levels below show
     * @param ?array{color: string, cells: list<array{int, int, float}>} $shade the cells darkened by hand (CellShadeService), x, y and opacity, over what stands there
     */
    public function __construct(
        public Sight $sight,
        public ?string $background,
        public array $placed,
        public array $entities,
        public array $below = [],
        public array $blocked = [],
        public array $floorAround = [],
        public ?array $weather = null,
        public array $above = [],
        public array $landings = [],
        public ?array $shade = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return ['placed' => Placed::grouped($this->placed)] + get_object_vars($this);
    }
}
