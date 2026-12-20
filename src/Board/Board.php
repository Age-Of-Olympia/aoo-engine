<?php

namespace App\Board;

/** What a viewer sees, as data: the client draws it. */
final readonly class Board
{
    /**
     * @param list<Placed> $placed bottom to top, layer by layer
     * @param list<Entity> $entities
     */
    public function __construct(
        public Sight $sight,
        public array $placed,
        public array $entities,
    ) {
    }
}
