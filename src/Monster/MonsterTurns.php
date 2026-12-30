<?php

namespace App\Monster;

use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\TurnProcessingService;
use App\Service\TurnScheduleService;
use App\Service\TurnService;
use Classes\Player;

/**
 * Plays the monsters whose turn has come (hourly cron). A turn: recover like
 * anyone, look around, decide, then walk and bite with the turn's movements
 * and actions, through the same engine as the players.
 */
final class MonsterTurns
{
    /** Attacks older than this are of no use to any limit */
    private const ATTACK_MEMORY = 30 * 86400;

    /** @var callable(int, int): int */
    private $random;

    private MonsterSenses $senses;

    private MonsterSight $sight;

    private MonsterWalk $walk;

    private MonsterFight $fight;

    private MonsterMind $mind;

    private MonsterVoice $voice;

    public function __construct(
        private readonly MonsterRepository $monsters = new MonsterRepository(),
        private readonly MonsterRules $rules = new MonsterRules(),
        ?callable $random = null,
    ) {
        $this->random = $random ?? random_int(...);
        $this->senses = new MonsterSenses($this->monsters, $this->random, $this->rules);
        $this->walk = new MonsterWalk($this->monsters, $this->rules);
        $this->sight = new MonsterSight($this->rules);
        $this->fight = new MonsterFight($this->monsters, $this->rules);
        $this->mind = new MonsterMind($this->monsters, $this->rules);
        $this->voice = new MonsterVoice($this->monsters);
    }

    /** @return int how many played */
    public function playDue(?int $time = null): int
    {
        if (!Modules::used(Module::Monsters)) {
            return 0;
        }
        $time ??= time();
        $this->monsters->forgetAttacksBefore($time - self::ATTACK_MEMORY);
        $played = 0;
        foreach ($this->monsters->due($time, $this->rules->get(MonsterRules::SIGHT_MAX)) as $id) {
            try {
                $played += (int) $this->play($id, $time);
            } catch (\Throwable $e) {
                // One stuck monster must not hold the others
                error_log("[monstres] #{$id}: {$e->getMessage()} at {$e->getFile()}:{$e->getLine()}");
            }
        }

        return $played;
    }

    public function play(int $id, int $time): bool
    {
        $monster = $this->monsters->find($id);
        if ($monster === null || !Modules::on(Module::Monsters, null, $monster->plan)) {
            return false;
        }

        return $this->monsters->alone($monster->plan, $monster->z, fn (): bool => $this->playAlone($id, $time)) ?? false;
    }

    private function playAlone(int $id, int $time): bool
    {
        $monster = $this->monsters->find($id);
        if ($monster === null) {
            return false;
        }
        $this->looksForCloser($monster, $time);
        // Its turn would be lost waiting: it is kept for when it may bite
        if ($monster->state === State::Hunting && $time < ($mayBiteAt = $this->mayBiteAt($monster))) {
            (new TurnService())->setNextTurnTime($id, $mayBiteAt);

            return false;
        }
        $self = PlayerFactory::legacy($id);
        // One that waited for someone to come by starts its clock now: its next turn is a full turn away
        (new TurnService())->setNextTurnTime($id, $time);
        if ((new TurnProcessingService())->processDue($self, $time) === null || $self->getRemaining('pv') < 1) {
            return false;
        }

        if ($monster->state === State::Watching) {
            $monster->calm($monster->restState());
        }
        if (!$monster->state->hasTarget()) {
            $this->lookAround($monster, $time);
        }
        if ($monster->state->hasTarget()) {
            $wasFleeing = $monster->state === State::Fleeing;
            $this->decide($monster, $time);
            if ($wasFleeing && !$monster->state->hasTarget()) {
                // Rid of that one; others may be around
                $this->lookAround($monster, $time);
            }
        }
        match ($monster->state) {
            State::Hunting => $this->hunt($monster, $self, $time),
            State::Fleeing => $this->flee($monster, $self, $time),
            State::Returning => $this->returnHome($monster, $self),
            State::Wandering => $this->wander($monster, $self),
            State::Asleep, State::Watching, State::Dead => null,
        };
        $this->monsters->save($monster);

        return true;
    }

    /** After the anti-berserk rest of its last attack and, unless attacked, the delay after spotting */
    private function mayBiteAt(Monster $monster): int
    {
        $self = PlayerFactory::legacy($monster->id);
        $self->get_data();
        $self->get_caracs();
        $rested = (int) $self->data->lastActionTime + TurnScheduleService::restAfterAttackSeconds((int) $self->caracs->spd);

        return $monster->provoked ? $rested : max($rested, (int) $monster->spottedAt + $this->rules->seconds(MonsterRules::ATTACK_DELAY));
    }

    /** A hunt goes on with the closest player it sees. */
    private function looksForCloser(Monster $monster, int $time): void
    {
        if ($monster->state !== State::Hunting) {
            return;
        }
        $around = $this->monsters->preyAround($monster->plan, $monster->z, $monster->x, $monster->y, $this->sight->range($monster));
        $prey = $around[$monster->targetId] ?? null;
        foreach ($around as $playerId => $cell) {
            if ($prey !== null && $monster->distanceTo($cell['x'], $cell['y']) >= $monster->distanceTo($prey['x'], $prey['y'])) {
                return;
            }
            if ($playerId !== $monster->targetId && !$this->isAway($playerId, $time) && $this->sight->sees($monster, $cell['x'], $cell['y'])
                && $this->senses->mayTurnTo($monster, $playerId, $cell['x'], $cell['y'])) {
                $this->senses->turnTo($monster, PlayerFactory::legacy($playerId), onItsTurn: true);

                return;
            }
        }
    }

    /** Players away from the game do not interest it. */
    private function lookAround(Monster $monster, int $time): void
    {
        foreach ($this->monsters->preyAround($monster->plan, $monster->z, $monster->x, $monster->y, $this->sight->range($monster)) as $playerId => $cell) {
            // The respite is not for whoever sleeps under the nose of a fierce one
            $isTooClose = $monster->temper->isFrightening && $monster->state !== State::Returning && $monster->distanceTo($cell['x'], $cell['y']) <= 1;
            if (!$this->isAway($playerId, $time) && ($isTooClose || !$this->senses->isSpared($playerId)) && $this->senses->notices($monster, $cell['x'], $cell['y'])) {
                $this->senses->spot($monster, PlayerFactory::legacy($playerId), attacked: $isTooClose, onItsTurn: true);
                if ($monster->state->hasTarget()) {
                    return;
                }
            }
        }
    }

    /** Track the target, give up if it is gone, else hunt or flee. */
    private function decide(Monster $monster, int $time): void
    {
        // It tires of a long hunt, and does not feed on someone who never came back for their turn; but it always answers an attack once
        $isOver = $time - (int) $monster->spottedAt > $this->rules->seconds(MonsterRules::HUNT_LENGTH) || $this->isAway((int) $monster->targetId, $time);
        if ($monster->state === State::Hunting && $isOver && !$this->owesAnAnswer($monster)) {
            // Worth a line only to someone it has bitten
            if ($this->hasAttacked($monster)) {
                $this->voice->tellTarget($monster, 'se lasse de vous poursuivre.');
            }
            $monster->calm(State::Returning);

            return;
        }
        // Attacked, or waiting beyond the light of a fire, it follows the scent: no need to see its prey
        $bySmell = $monster->provoked || ($monster->state === State::Hunting && $this->fight->isHeldByFire($monster));
        $range = $bySmell ? $this->rules->get(MonsterRules::SCENT) : $this->sight->range($monster);
        $seen = $this->monsters->preyAround($monster->plan, $monster->z, $monster->x, $monster->y, $range)[$monster->targetId] ?? null;
        if ($seen !== null && ($bySmell || $this->sight->sees($monster, $seen['x'], $seen['y']))) {
            [$monster->lastX, $monster->lastY] = [$seen['x'], $seen['y']];
        } elseif ($monster->state === State::Fleeing || $this->walk->isInPlace($monster)) {
            // Nobody left to run from, or nobody where it was last seen
            if ($monster->state === State::Hunting && $this->hasAttacked($monster)) {
                $this->voice->tellTarget($monster, 'a perdu votre trace.');
            }
            $monster->calm(State::Returning);

            return;
        }

        $wasHunting = $monster->state === State::Hunting;
        $monster->state = $this->mind->judge($monster);
        if ($wasHunting && $monster->provoked && $this->mind->isOutOfReach($monster)) {
            $this->voice->tellTarget($monster, 'renonce à vous atteindre.');
        }
    }

    /**
     * A few hours late is not away: a monster whose clock runs just behind
     * the player's would otherwise never strike.
     */
    private function isAway(int $playerId, int $time): bool
    {
        $due = (new TurnService())->nextTurnTime($playerId);

        return $due !== null && $due <= $time - $this->rules->seconds(MonsterRules::LATE);
    }

    private function owesAnAnswer(Monster $monster): bool
    {
        return $monster->provoked && !$this->hasAttacked($monster);
    }

    /** Its target, since it noticed them */
    private function hasAttacked(Monster $monster): bool
    {
        return in_array($monster->id, $this->monsters->attacksOn((int) $monster->targetId, (int) $monster->spottedAt - 1)['attackers'], true);
    }

    private function hunt(Monster $monster, Player $self, int $time): void
    {
        $this->walk->approach($monster, $self, onItsTurn: true);
        // A fire may drive it off its ground: it waits there for its prey to leave the fire
        if (!$this->fight->isHeldByFire($monster) && $this->monsters->distanceToTerritory($monster, $monster->x, $monster->y, $monster->chaseRange) === null) {
            $monster->calm(State::Returning);

            return;
        }
        [$x, $y] = [(int) $monster->lastX, (int) $monster->lastY];
        if ($this->fight->attack($monster, $self, $time) === null) {
            $this->fight->lurk($monster);
        }
        if ($monster->state === State::Returning) {
            // Done with that player: it does not stay beside them
            $this->walkAway($monster, $self, $x, $y);

            return;
        }
        // Come close to a fire to bite, it does not wait there for the answer
        $isBarred = $this->walk->barredByFire($monster);
        if ($isBarred !== null && $isBarred($monster->x, $monster->y)) {
            $this->walk->backOff($monster, $self, $isBarred);
        }
    }

    private function walkAway(Monster $monster, Player $self, int $x, int $y): void
    {
        $monster->state = State::Fleeing;
        $this->walk->flee($monster->seeing($x, $y), $self);
        $monster->calm(State::Returning);
    }

    /** Cornered, it bites. */
    private function flee(Monster $monster, Player $self, int $time): void
    {
        if (!$this->walk->flee($monster, $self)) {
            $this->fight->attack($monster, $self, $time);
        }
    }

    private function returnHome(Monster $monster, Player $self): void
    {
        $this->walk->home($monster, $self);
        $isBarred = $this->walk->barredByFire($monster);
        if ($this->monsters->distanceToTerritory($monster, $monster->x, $monster->y, 0) === 0 || ($isBarred !== null && $isBarred($monster->homeX, $monster->homeY))) {
            $monster->calm($monster->restState());
        }
    }

    private function wander(Monster $monster, Player $self): void
    {
        $isBarred = $this->walk->barredByFire($monster);
        if ($isBarred !== null && $isBarred($monster->x, $monster->y)) {
            $this->walk->backOff($monster, $self, $isBarred);

            return;
        }
        // It keeps some breath: one met on a stroll can still run
        $steps = min($this->rules->get(MonsterRules::STROLL), (int) ceil($self->getRemaining('mvt') * $this->rules->get(MonsterRules::STROLL_SHARE) / 100));
        $terrain = Terrain::around($monster, $steps);
        $reach = $terrain->reach($steps, null, $isBarred);
        $keys = array_keys($reach);
        // A pack strolls together: only the cells close to another of its own
        $pack = $this->mind->packOf($monster);
        if ($pack !== []) {
            $distance = static fn (string $key): int => min(array_map(
                static fn (Monster $ally): int => $ally->distanceTo($reach[$key]['x'], $reach[$key]['y']),
                $pack
            ));
            $closest = max($this->rules->get(MonsterRules::PACK_SPREAD), min(array_map($distance, $keys)));
            $keys = array_values(array_filter($keys, static fn (string $key): bool => $distance($key) <= $closest));
        }
        $this->walk->along($monster, $self, $terrain, Terrain::path($reach, $keys[($this->random)(0, count($keys) - 1)]), 0);
    }
}
