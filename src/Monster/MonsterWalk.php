<?php

namespace App\Monster;

use App\Factory\PlayerFactory;
use Classes\Player;

/**
 * Moves the monsters, through the same move as a player's, with the
 * movements left in their turn. Keeps the paths walked, for the board of
 * the player who caused them.
 */
final class MonsterWalk
{
    /** Cells loaded around it: enough to walk around an obstacle */
    private const TERRAIN_MARGIN = 6;

    /** Each line of fire costs queries: a shooter looks at that many cells */
    private const SPOTS_TRIED = 12;

    /** @var array<int, non-empty-list<array{0: int, 1: int}>> by monster, from the cell it left */
    private array $paths = [];

    private MonsterSight $sight;

    public function __construct(
        private readonly MonsterRepository $monsters = new MonsterRepository(),
        private readonly MonsterRules $rules = new MonsterRules(),
    ) {
        $this->sight = new MonsterSight($this->rules);
    }

    /** @return array<int, non-empty-list<array{0: int, 1: int}>> */
    public function paths(): array
    {
        return $this->paths;
    }

    /** Runs or comes closer at once, with what is left of its turn. */
    public function react(Monster $monster): bool
    {
        $self = PlayerFactory::legacy($monster->id);

        return $monster->state === State::Fleeing ? $this->flee($monster, $self) : $this->approach($monster, $self);
    }

    /** Where it can attack from, as far as its chase range. */
    public function approach(Monster $monster, Player $self, bool $onItsTurn = false): bool
    {
        $steps = $self->getRemaining('mvt');
        $isBarred = $this->barredByFire($monster, $onItsTurn);
        if ($isBarred !== null && $isBarred($monster->x, $monster->y)) {
            return $this->backOff($monster, $self, $isBarred);
        }
        // A shooter only gives ground to whoever comes beside it, and not at all when nothing scares it
        $holds = $monster->attackRange > 1 && $this->isInPlace($monster)
            && ($monster->temper->isFearless() || $monster->distanceTo((int) $monster->lastX, (int) $monster->lastY) > 1);
        if ($steps < 1 || $holds) {
            return false;
        }
        $terrain = Terrain::around($monster, $steps + self::TERRAIN_MARGIN);
        $reach = $terrain->reach($steps + self::TERRAIN_MARGIN, null, $isBarred);
        $spot = $monster->attackRange > 1 ? $this->shootingSpot($monster, $reach, $steps) : null;
        $spot ??= self::closestSpot($monster, $terrain, $reach);

        return $spot !== null
            && $this->along($monster, $self, $terrain, array_slice(Terrain::path($reach, $spot), 0, $steps), $monster->chaseRange);
    }

    /**
     * The cells too close to a fire for it. It keeps far enough for no one to
     * step out, strike it and step back; further still once struck. On its own
     * turn only the light itself stops it from reaching whoever stands outside.
     *
     * @return (\Closure(int, int): bool)|null null when no fire bothers it
     */
    public function barredByFire(Monster $monster, bool $onItsTurn = false): ?\Closure
    {
        $fires = (new MonsterFires())->mindedBy($monster);
        if ($fires === []) {
            return null;
        }
        $isHeld = $monster->state->hasTarget() && MonsterFires::hold($monster, $fires);
        $keeps = match (true) {
            $isHeld && $monster->provoked => $this->rules->get(MonsterRules::FIRE_DISTANCE) + $this->rules->get(MonsterRules::PROWL),
            $isHeld || !$onItsTurn => $this->rules->get(MonsterRules::FIRE_DISTANCE),
            default => 0,
        };

        return static fn (int $x, int $y): bool => array_any($fires, static fn (array $fire): bool => Terrain::gap($fire['x'], $fire['y'], $x, $y) <= $fire['reach'] + $keeps);
    }

    /**
     * The shortest way out of the cells it shuns.
     *
     * @param \Closure(int, int): bool $isBarred
     */
    public function backOff(Monster $monster, Player $self, \Closure $isBarred): bool
    {
        $steps = $self->getRemaining('mvt');
        if ($steps < 1) {
            return false;
        }
        $terrain = Terrain::around($monster, $steps + self::TERRAIN_MARGIN);
        $reach = $terrain->reach($steps + self::TERRAIN_MARGIN);
        // reach() goes from the closest cell to the farthest: failing a way out, the last one is far
        $out = array_find_key($reach, static fn (array $cell): bool => !$isBarred($cell['x'], $cell['y'])) ?? array_key_last($reach);

        return $this->along($monster, $self, $terrain, array_slice(Terrain::path($reach, (string) $out), 0, $steps), null);
    }

    /** Near enough to strike whoever stands where it last saw them, with nothing in between */
    public function isInPlace(Monster $monster): bool
    {
        [$x, $y] = [(int) $monster->lastX, (int) $monster->lastY];

        return $monster->distanceTo($x, $y) <= $monster->attackRange && $this->sight->isClear($monster, $monster->x, $monster->y, $x, $y);
    }

    /**
     * Beside the target if it can.
     *
     * @param array<string, array{x: int, y: int, steps: int, from: ?string}> $reach
     */
    private static function closestSpot(Monster $monster, Terrain $terrain, array $reach): ?string
    {
        $best = null;
        foreach ($reach as $key => $cell) {
            $gap = Terrain::gap($cell['x'], $cell['y'], (int) $monster->lastX, (int) $monster->lastY);
            // Beside the player only if a way out remains once it stands there
            if ($gap === 1 && $cell['steps'] > 0 && $terrain->exitsOf((int) $monster->lastX, (int) $monster->lastY) <= 1) {
                continue;
            }
            $score = [max(1, $gap), $cell['steps']];
            if ($gap > 0 && ($best === null || $score < $best['score'])) {
                $best = ['key' => $key, 'score' => $score];
            }
        }

        return $best === null ? null : (string) $best['key'];
    }

    /**
     * As far from the target as its range allows, with a clear shot; the
     * cells it can reach at once come first.
     *
     * @param array<string, array{x: int, y: int, steps: int, from: ?string}> $reach
     * @return ?string null when there is none among the best: it comes closer
     */
    private function shootingSpot(Monster $monster, array $reach, int $steps): ?string
    {
        [$toX, $toY] = [(int) $monster->lastX, (int) $monster->lastY];
        $scores = [];
        foreach ($reach as $key => $cell) {
            $gap = Terrain::gap($cell['x'], $cell['y'], $toX, $toY);
            if ($gap > 0 && $gap <= $monster->attackRange) {
                $scores[$key] = [(int) ($cell['steps'] > $steps), $monster->attackRange - $gap, $cell['steps']];
            }
        }
        asort($scores);
        foreach (array_slice(array_keys($scores), 0, self::SPOTS_TRIED) as $key) {
            if ($this->sight->isClear($monster, $reach[$key]['x'], $reach[$key]['y'], $toX, $toY)) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * Away from the target, one cell at a time: at each it looks around
     * again, and also keeps away from any other player or fiercer beast that
     * comes in sight. It stops once safe, and keeps strength to run again.
     *
     * @return bool false when no cell in reach is farther: it is cornered
     */
    public function flee(Monster $monster, Player $self): bool
    {
        $left = $this->stepsLeft($monster, $self);
        if ($left < 1) {
            return false;
        }
        $terrain = Terrain::around($monster, $left);
        $threats = [[(int) $monster->lastX, (int) $monster->lastY]];
        $unseen = $this->frighteningAround($monster, $left);
        $here = clone $monster;
        $path = [];
        for ($i = 0; $i < (int) ceil($left / $this->rules->get(MonsterRules::RUNS_ONE_IN)); $i++) {
            foreach ($unseen as $key => $cell) {
                if ($this->sight->sees($here, ...$cell)) {
                    $threats[] = $cell;
                    unset($unseen[$key]);
                }
            }
            if ($path !== [] && self::closest($threats, $here->x, $here->y) >= $this->rules->get(MonsterRules::SAFE_DISTANCE)) {
                break;
            }
            $next = self::stepAway($terrain, [$here->x, $here->y], $left - $i, $threats);
            if ($next === null) {
                break;
            }
            $path[] = $next;
            [$here->x, $here->y] = $next;
        }

        return $this->along($monster, $self, $terrain, $path, null);
    }

    /** @return list<array{0: int, 1: int}> the cells it would rather not come near, seen or not yet */
    private function frighteningAround(Monster $monster, int $steps): array
    {
        $range = $steps + $this->sight->range($monster);
        $cells = [];
        foreach ($this->monsters->preyAround($monster->plan, $monster->z, $monster->x, $monster->y, $range) as $id => $cell) {
            if ($id !== $monster->targetId) {
                $cells[] = [$cell['x'], $cell['y']];
            }
        }
        foreach ($this->monsters->near($monster->plan, $monster->z, $monster->x, $monster->y, $range) as $other) {
            if ($other->race !== $monster->race && $other->temper->isFrightening) {
                $cells[] = [$other->x, $other->y];
            }
        }

        return $cells;
    }

    /**
     * The first step towards the cell in reach farthest from every threat,
     * passing beside none of them if it can.
     *
     * @param array{0: int, 1: int} $from
     * @param non-empty-list<array{0: int, 1: int}> $threats
     * @return array{0: int, 1: int}|null
     */
    private static function stepAway(Terrain $terrain, array $from, int $steps, array $threats): ?array
    {
        foreach ([static fn (int $x, int $y): bool => self::closest($threats, $x, $y) <= 1, null] as $avoids) {
            $reach = $terrain->reach($steps, $from, $avoids);
            $best = null;
            $farthest = self::closest($threats, ...$from);
            foreach ($reach as $key => $cell) {
                $gap = self::closest($threats, $cell['x'], $cell['y']);
                if ($gap > $farthest) {
                    [$best, $farthest] = [$key, $gap];
                }
            }
            if ($best !== null) {
                return Terrain::path($reach, $best)[0];
            }
        }

        return null;
    }

    /** @param non-empty-list<array{0: int, 1: int}> $threats */
    private static function closest(array $threats, int $x, int $y): int
    {
        return min(array_map(static fn (array $cell): int => Terrain::gap($x, $y, ...$cell), $threats));
    }

    /** Nothing left to run or to follow with until its next turn */
    public function isSpent(Monster $monster): bool
    {
        return $this->stepsLeft($monster, PlayerFactory::legacy($monster->id)) < 1;
    }

    private function stepsLeft(Monster $monster, Player $self): int
    {
        $steps = $self->getRemaining('mvt');
        // Fleeing wounded, it limps: the hunter can catch up
        if ($monster->state === State::Fleeing && Fighter::of($self)->health() * 100 < $this->rules->get(MonsterRules::LIMPS_UNDER)) {
            $full = (int) $self->caracs->mvt;
            $steps -= $full - intdiv($full, $this->rules->get(MonsterRules::LIMP));
        }

        return $steps;
    }

    /** As close to home as the fires around let it. */
    public function home(Monster $monster, Player $self): void
    {
        $isBarred = $this->barredByFire($monster);
        if ($isBarred !== null && $isBarred($monster->x, $monster->y)) {
            $this->backOff($monster, $self, $isBarred);

            return;
        }
        $steps = $self->getRemaining('mvt');
        $terrain = Terrain::around($monster, $steps + self::TERRAIN_MARGIN);
        $reach = $terrain->reach($steps + self::TERRAIN_MARGIN, null, $isBarred);
        $best = null;
        foreach ($reach as $key => $cell) {
            $score = [Terrain::gap($cell['x'], $cell['y'], $monster->homeX, $monster->homeY), $cell['steps']];
            if ($best === null || $score < $best['score']) {
                $best = ['key' => $key, 'score' => $score];
            }
        }
        $this->along($monster, $self, $terrain, array_slice(Terrain::path($reach, $best['key']), 0, $steps), null);
    }

    /**
     * The whole path is one move: a move saves and recomputes the character,
     * too dear for each cell. Ground effects apply where it stops.
     *
     * @param list<array{0: int, 1: int}> $path
     * @param int|null $leash stops at the cell more than this far from its territory; null: no limit
     * @return bool whether it moved
     */
    public function along(Monster $monster, Player $self, Terrain $terrain, array $path, ?int $leash): bool
    {
        $walked = [];
        foreach ($path as $cell) {
            if ($leash !== null && $this->monsters->distanceToTerritory($monster, $cell[0], $cell[1], $leash) === null) {
                if ($walked !== [] || $this->monsters->distanceToTerritory($monster, $monster->x, $monster->y, $leash) !== null) {
                    break;
                }
                // A fire drove it off its ground: nothing holds it on the way back
                $leash = null;
            }
            $walked[] = $cell;
        }
        while ($walked !== [] && $this->sealsIn($monster, $terrain, ...$walked[count($walked) - 1])) {
            array_pop($walked);
        }
        if ($walked === []) {
            return false;
        }
        [$x, $y] = $walked[count($walked) - 1];
        $this->paths[$monster->id] = [...($this->paths[$monster->id] ?? [[$monster->x, $monster->y]]), ...$walked];
        $monster->cameFrom ??= [$monster->x, $monster->y];
        $self->go((object) ['x' => $x, 'y' => $y, 'z' => $monster->z, 'plan' => $monster->plan, 'coordsId' => $terrain->idOf($x, $y)]);
        $self->putBonus(['mvt' => -count($walked)]);
        [$monster->x, $monster->y] = [$x, $y];

        return true;
    }

    /** Would standing there take a player's last way out, wherever it believes them to be? */
    private function sealsIn(Monster $monster, Terrain $terrain, int $x, int $y): bool
    {
        foreach ($this->monsters->preyAround($monster->plan, $monster->z, $x, $y, 1) as $cell) {
            if ($terrain->exitsOf($cell['x'], $cell['y']) <= 1) {
                return true;
            }
        }

        return false;
    }
}
