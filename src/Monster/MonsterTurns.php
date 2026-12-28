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

    /** Players away from the game do not interest it. */
    private function lookAround(Monster $monster, int $time): void
    {
        foreach ($this->monsters->preyAround($monster->plan, $monster->z, $monster->x, $monster->y, $this->sight->range($monster)) as $playerId => $cell) {
            if (!$this->isAway($playerId, $time) && !$this->senses->isSpared($playerId) && $this->senses->notices($monster, $cell['x'], $cell['y'])
                && $this->senses->spot($monster, PlayerFactory::legacy($playerId), onItsTurn: true) !== null) {
                return;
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
        // Attacked, it follows the scent: no need to see whoever struck it
        $range = $monster->provoked ? $this->rules->get(MonsterRules::SCENT) : $this->sight->range($monster);
        $seen = $this->monsters->preyAround($monster->plan, $monster->z, $monster->x, $monster->y, $range)[$monster->targetId] ?? null;
        if ($seen !== null && ($monster->provoked || $this->sight->sees($monster, $seen['x'], $seen['y']))) {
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
        $this->walk->approach($monster, $self);
        if ($this->monsters->distanceToTerritory($monster, $monster->x, $monster->y, $monster->chaseRange) === null) {
            $monster->calm(State::Returning);

            return;
        }
        if ($this->fight->attack($monster, $self, $time) === null) {
            $this->fight->lurk($monster);
        }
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
        if ($this->monsters->distanceToTerritory($monster, $monster->x, $monster->y, 0) === 0) {
            $monster->calm($monster->restState());
        }
    }

    private function wander(Monster $monster, Player $self): void
    {
        $steps = min($this->rules->get(MonsterRules::STROLL), $self->getRemaining('mvt'));
        $terrain = Terrain::around($monster, $steps);
        $reach = $terrain->reach($steps);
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
