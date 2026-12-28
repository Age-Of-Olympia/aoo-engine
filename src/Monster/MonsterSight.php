<?php

namespace App\Monster;

use App\Factory\PlayerFactory;
use App\Service\BuildingService;

/** What a monster sees from the cell it stands on. */
final class MonsterSight
{
    public function __construct(private readonly MonsterRules $rules)
    {
    }

    /** Its Perception, never beyond the bound that also limits the search around a player */
    public function range(Monster $monster): int
    {
        $self = PlayerFactory::legacy($monster->id);
        $self->get_caracs();

        return min($this->rules->get(MonsterRules::SIGHT_MAX), max(1, (int) $self->caracs->p));
    }

    /** Within its Perception, with no wall in between */
    public function sees(Monster $monster, int $x, int $y): bool
    {
        if ($monster->distanceTo($x, $y) > $this->range($monster)) {
            return false;
        }

        return $this->isClear($monster, $monster->x, $monster->y, $x, $y);
    }

    /** No wall between two cells of its level */
    public function isClear(Monster $monster, int $x, int $y, int $toX, int $toY): bool
    {
        $cell = static fn (int $x, int $y): object => (object) ['x' => $x, 'y' => $y, 'z' => $monster->z, 'plan' => $monster->plan];

        return (new BuildingService())->lineOfFireReport($cell($x, $y), $cell($toX, $toY))['blocker'] === null;
    }
}
