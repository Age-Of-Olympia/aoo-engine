<?php

namespace App\Board;

/** What a viewer sees, as data: the client draws it. */
final readonly class Board
{
    /**
     * @param ?string $background the image under every cell, null for none
     * @param list<Placed> $placed bottom to top, layer by layer
     * @param list<Entity> $entities
     * @param list<Board> $below the levels under this one, deepest first, each wide enough to fill the view once shrunk
     * @param list<array{int, int}> $blocked the cells in sight a step to would be refused, x and y
     */
    public function __construct(
        public Sight $sight,
        public ?string $background,
        public array $placed,
        public array $entities,
        public array $below = [],
        public array $blocked = [],
    ) {
    }
}
