<?php

namespace App\Monster;

use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use Classes\Player;

/**
 * How a monster notices a player, and what it decides then. Drawn at each
 * step a player takes in its sight and at the start of the monster's turn;
 * attacking it always gets noticed.
 */
final class MonsterSenses
{
    /** @var callable(int, int): int */
    private $random;

    /** Respites before a harmless kind that runs is told again */
    private const PREY_IS_TOLD_AGAIN_AFTER = 3;

    private MonsterSight $sight;

    private MonsterWalk $walk;

    private MonsterFight $fight;

    private MonsterMind $mind;

    private MonsterVoice $voice;

    private ?NoticeChances $chances = null;

    /** @var list<Monster> those that reacted, and strike once everything else is told */
    private array $ready = [];

    /** One that was just hit answers before a fire makes it back off */
    private bool $isAnswering = false;

    /** @var array<int, true> each reacts once to the same step or action */
    private array $reacted = [];

    /** @var array<int, true> those that notice the player during that very step or action */
    private array $justNoticed = [];

    public function __construct(
        private readonly MonsterRepository $monsters = new MonsterRepository(),
        ?callable $random = null,
        private readonly MonsterRules $rules = new MonsterRules(),
    ) {
        $this->random = $random ?? random_int(...);
        $this->walk = new MonsterWalk($this->monsters, $this->rules);
        $this->sight = new MonsterSight($this->rules);
        $this->fight = new MonsterFight($this->monsters, $this->rules);
        $this->mind = new MonsterMind($this->monsters, $this->rules);
        $this->voice = new MonsterVoice($this->monsters);
    }

    /**
     * A player took a step: every monster that sees the cell reached may notice.
     *
     * @return list<string> what the player reads, one line per monster
     */
    public function playerStepped(Player $player): array
    {
        $read = $this->alone($player, false, function () use ($player): array {
            $around = $this->around($player);
            $said = $this->stir($around, $player);

            return $said === [] ? array_filter([$this->signOf($around, $player)]) : $said;
        });
        $this->feelsSafe($player);

        return $read;
    }

    /**
     * Any other action gets noticed like a step; a monster it attacked
     * answers first.
     *
     * @return list<string> what the player reads
     */
    public function playerActed(Player $player, ?int $attackedId = null): array
    {
        $read = $this->alone($player, $attackedId !== null, function () use ($player, $attackedId): array {
            $said = $attackedId === null ? [] : [...$this->attackedBy($attackedId, $player), ...$this->rousePack($attackedId, $player)];
            if ($said !== [] && $player->have_option('deathScreenPending')) {
                return $said;
            }

            return [...$said, ...$this->stir($this->around($player), $player)];
        });
        $this->feelsSafe($player);

        return $read;
    }

    /** In the light of a fire: a hint of what it is good for, once a turn and in the events only. Not with one after them that no fire stops. */
    private function feelsSafe(Player $player): void
    {
        $coords = $player->getCoords();
        if ($coords !== null && Modules::on(Module::Monsters, null, (string) $coords->plan)
            && (new MonsterFires())->isLit((string) $coords->plan, (int) $coords->z, (int) $coords->x, (int) $coords->y)
            && !$this->monsters->isHuntedDespiteFire((int) $player->id)) {
            $this->voice->feelsSafe($player);
        }
    }

    /**
     * Waits for its turn only if there is a monster to stir.
     *
     * @param callable(): list<string> $do
     * @return list<string>
     */
    private function alone(Player $player, bool $isAttack, callable $do): array
    {
        $coords = $player->getCoords();
        if ($coords === null || (!$isAttack && $this->around($player) === [])) {
            return [];
        }

        return $this->monsters->alone((string) $coords->plan, (int) $coords->z, $do) ?? [];
    }

    /** @return list<Monster> those that could see the player */
    private function around(Player $player): array
    {
        $coords = $player->getCoords();
        if ($coords === null || !Modules::on(Module::Monsters, null, (string) $coords->plan)) {
            return [];
        }

        return $this->monsters->near((string) $coords->plan, (int) $coords->z, (int) $coords->x, (int) $coords->y, $this->rules->get(MonsterRules::SIGHT_MAX));
    }

    /**
     * @param list<Monster> $around
     * @return list<string>
     */
    private function stir(array $around, Player $player): array
    {
        $coords = $player->getCoords();
        [$x, $y] = [(int) $coords?->x, (int) $coords?->y];
        // Whether the player can be hunted is the same answer for every monster: asked once
        if ($around === [] || !isset($this->monsters->preyAround((string) $coords->plan, (int) $coords->z, $x, $y, 0)[(int) $player->id])) {
            return [];
        }
        $said = [];
        $alerted = [];
        $moving = [];
        $scared = [];
        $busy = [];
        foreach ($around as $monster) {
            // Its pack was just called: this copy of it does not know yet
            if (isset($this->reacted[$monster->id]) || ($monster->inPack && !$monster->state->hasTarget() && isset($alerted[$monster->race]))) {
                continue;
            }
            if ($monster->state === State::Watching && $monster->targetId === (int) $player->id) {
                if ($this->sight->sees($monster, $x, $y) && $this->isSpared((int) $player->id)) {
                    // The respite is not for whoever stays under the nose of a fierce one
                    $isTooClose = $monster->temper->isFrightening && $monster->distanceTo($x, $y) <= 1 && !$this->fight->isHeldByFire($monster);
                    if ($isTooClose) {
                        $said[] = $this->voice->growls($monster) ?? $this->spot($monster, $player, attacked: true);
                    }
                    continue;
                }
                $monster->calm($monster->restState());
                $this->monsters->save($monster);
            }
            if ($monster->targetId === (int) $player->id) {
                if ($this->sight->sees($monster, $x, $y)) {
                    if ($monster->state === State::Hunting && $this->mind->isOutOfReach($monster->seeing($x, $y))) {
                        $said[] = $this->voice->turnsBack($monster);
                        $monster->calm(State::Returning);
                        $this->monsters->save($monster);
                        continue;
                    }
                    $gap = $monster->distanceTo($x, $y);
                    $wasAway = $gap > $monster->attackRange;
                    $wasFleeing = $monster->state === State::Fleeing;
                    $moved = $this->goesOn($monster, $x, $y);
                    if ($wasFleeing && $monster->state === State::Hunting) {
                        $this->justNoticed[$monster->id] = true;
                        $said[] = $this->voice->huntsAgain($monster, $player);
                    } elseif (!$wasFleeing && $monster->state === State::Fleeing) {
                        $said[] = $this->voice->moving([$monster], $player, $this->walk->isSpent($monster), false);
                    } elseif ($moved && $monster->state === State::Hunting && $this->fight->isHeldByFire($monster)) {
                        $said[] = $this->fight->heldByFire($monster);
                    } elseif ($moved && $monster->state === State::Hunting && $monster->attackRange === 1 && $monster->distanceTo($x, $y) >= $gap) {
                        $said[] = $this->voice->minds($monster);
                    } elseif ($moved && $wasAway && $monster->state === State::Hunting && $monster->attackRange === 1 && $monster->distanceTo($x, $y) === 1
                        && ($line = $this->voice->arrives($monster, $player)) !== null) {
                        $said[] = $line;
                        $this->justNoticed[$monster->id] = true;
                    } elseif ($moved) {
                        $moving[$monster->race . $monster->state->value][] = $monster;
                    }
                }
            } elseif ($monster->state === State::Fleeing) {
                // Running from someone else: it runs from this one too, whom it minds most once closer
                if ($monster->distanceTo($x, $y) < $this->rules->get(MonsterRules::SAFE_DISTANCE) && !$this->walk->isSpent($monster) && $this->notices($monster, $x, $y)) {
                    if ($monster->distanceTo($x, $y) < $monster->distanceTo((int) $monster->lastX, (int) $monster->lastY)) {
                        $said[] = $this->spot($monster, $player);
                    } elseif ($this->react($monster)) {
                        $moving[$monster->race . $monster->state->value][] = $monster;
                    }
                }
            } elseif ($monster->state === State::Hunting) {
                if ($this->losesHeart($monster, $x, $y)) {
                    $scared[$monster->race][] = $monster;
                } elseif ($this->isCloserThanPrey($monster, $x, $y) && $this->notices($monster, $x, $y) && $this->mayTurnTo($monster, (int) $player->id, $x, $y)) {
                    $said[] = $this->turnTo($monster, $player);
                } else {
                    $busy[$monster->race] ??= $monster;
                }
            } elseif ($monster->state === State::Returning && $this->isSpared((int) $player->id)) {
                // On its way home, done with a player just bitten
                continue;
            } elseif ($this->notices($monster, $x, $y)) {
                $line = $this->spot($monster, $player);
                $said[] = $line;
                if ($monster->state->hasTarget() || $monster->state === State::Watching) {
                    $alerted[$monster->race] = true;
                }
            }
        }

        foreach ($moving as $kind) {
            $said[] = $this->voice->moving($kind, $player, $this->areSpent($kind));
        }
        foreach ($scared as $kind) {
            $said[] = $this->voice->losesHeart($kind, $player);
        }

        $said = array_values(array_filter($said));

        // One that waits speaks when nothing else happens
        return [...$said, ...$this->strike(warns: $said === []), ...array_values(array_filter(array_map(fn (Monster $one): ?string => $this->voice->chases($one, $player), $busy)))];
    }

    /** Beside it, unless its prey is too; else closer by as many cells as the rule says. */
    private function isCloserThanPrey(Monster $monster, int $x, int $y): bool
    {
        $gap = $monster->distanceTo($x, $y);
        $preyGap = $monster->distanceTo((int) $monster->lastX, (int) $monster->lastY);

        return ($gap <= 1 && $preyGap > 1) || $preyGap - $gap >= $this->rules->get(MonsterRules::SWITCH_GAP);
    }

    /**
     * Whether it would leave its prey for that player: not one that struck it,
     * once a turn at most, or two players would keep it from ever biting.
     */
    public function mayTurnTo(Monster $monster, int $playerId, int $x, int $y): bool
    {
        if ($monster->provoked || $this->isSpared($playerId) || ($monster->switchedAt !== null && $monster->switchedAt >= $this->monsters->turnBegan($monster->id))) {
            return false;
        }
        $after = clone $monster;
        $after->targetId = $playerId;
        $after->seeing($x, $y);

        return !$this->mind->isOutOfReach($after) && !$this->fight->isHeldByFire($after) && $monster->temper->attacks($this->mind->balance($after));
    }

    /** @return ?string what its new prey reads */
    public function turnTo(Monster $monster, Player $player, bool $onItsTurn = false): ?string
    {
        $this->voice->turnsAway($monster);
        $monster->switchedAt = time();

        return $this->spot($monster, $player, onItsTurn: $onItsTurn);
    }

    /** Already after that player, or running from them: it goes on with the movements left in its turn. */
    private function goesOn(Monster $monster, int $x, int $y): bool
    {
        [$monster->lastX, $monster->lastY] = [$x, $y];
        $monster->state = $this->mind->judge($monster);
        $this->monsters->save($monster);
        // Far enough: it saves its strength
        $isSafe = $monster->state === State::Fleeing && $monster->distanceTo($x, $y) >= $this->rules->get(MonsterRules::SAFE_DISTANCE);

        return !$isSafe && $this->react($monster);
    }

    /** After someone else: one more against it may change its mind, never its target. */
    private function losesHeart(Monster $monster, int $x, int $y): bool
    {
        if (!$this->mind->isInTheFight($monster, $x, $y) || !$this->notices($monster, $x, $y) || $this->mind->judge($monster) !== State::Fleeing) {
            return false;
        }
        $monster->state = State::Fleeing;
        $this->monsters->save($monster);
        $this->react($monster);

        return true;
    }

    /**
     * The paths walked because of that step, for the player's board: only
     * those that start or end within their Perception.
     *
     * @return array<int, non-empty-list<array{0: int, 1: int}>> by monster id, from the cell it left
     */
    public function pathsSeenBy(Player $player): array
    {
        if ($this->walk->paths() === []) {
            return [];
        }
        $coords = $player->getCoords();
        $player->get_caracs();
        $sight = (int) $player->caracs->p;
        $isSeen = static fn (array $cell): bool => Terrain::gap($cell[0], $cell[1], (int) $coords->x, (int) $coords->y) <= $sight;

        return array_filter($this->walk->paths(), static fn (array $path): bool => $isSeen($path[0]) || $isSeen($path[count($path) - 1]));
    }

    /**
     * Before one is in sight, a walker may read the signs of the closest
     * monster: what it leaves around, and which way.
     *
     * @param list<Monster> $around
     */
    private function signOf(array $around, Player $player): ?string
    {
        if ($around === [] || ($this->random)(1, $this->rules->get(MonsterRules::SIGN_ONE_IN)) !== 1) {
            return null;
        }
        $coords = $player->getCoords();
        [$x, $y] = [(int) $coords->x, (int) $coords->y];
        $player->get_caracs();
        $hidden = array_filter($around, static fn (Monster $m): bool => $m->signText !== null
            // A sign tells of a monster at rest: no snoring from one that is awake
            && $m->state === $m->restState() && $m->distanceTo($x, $y) > (int) $player->caracs->p);
        usort($hidden, static fn (Monster $a, Monster $b): int => $a->distanceTo($x, $y) <=> $b->distanceTo($x, $y));
        if ($hidden === []) {
            return null;
        }

        return $this->voice->sign($hidden[0], $player, time() - $this->rules->seconds(MonsterRules::RESPITE));
    }

    /**
     * Whoever attacks a monster has its whole attention, at once and with no
     * waiting time; another player only takes it over when closer.
     *
     * @return list<string> what the attacker reads of its answer
     */
    public function attackedBy(int $monsterId, Player $attacker): array
    {
        $monster = $this->monsters->find($monsterId);
        $coords = $attacker->getCoords();
        if ($monster === null || $coords === null || $attacker->id < 0 || $coords->plan !== $monster->plan) {
            return [];
        }
        if ($monster->state === State::Hunting && $monster->targetId !== (int) $attacker->id) {
            $target = PlayerFactory::legacy($monster->targetId)->getCoords();
            if ($target !== null && $monster->distanceTo((int) $target->x, (int) $target->y) <= $monster->distanceTo((int) $coords->x, (int) $coords->y)) {
                return [];
            }
        }
        $said = [];
        $this->isAnswering = true;
        $wasAsleep = $monster->state === State::Asleep;
        if ($monster->targetId !== (int) $attacker->id || !$monster->state->hasTarget()) {
            $line = $this->spot($monster, $attacker, attacked: true);
            if ($monster->state === State::Fleeing) {
                $said[] = $line;
            }
        } else {
            // Each blow starts the hunt afresh: it does not tire in the middle of a fight, and owes another answer
            [$monster->lastX, $monster->lastY, $monster->spottedAt] = [(int) $coords->x, (int) $coords->y, time()];
            $wasFleeing = $monster->state === State::Fleeing;
            $monster->state = $this->mind->judge($monster);
            $moved = $this->react($monster);
            if ($monster->state === State::Fleeing && ($moved || !$wasFleeing)) {
                $said[] = $moved
                    ? $this->voice->moving([$monster], $attacker, $this->walk->isSpent($monster), $wasFleeing)
                    : $this->voice->cannotFlee($monster, $attacker);
            }
        }
        $monster->provoked = true;
        $this->monsters->save($monster);
        if ($wasAsleep) {
            // The reward of a quiet approach: that first blow goes unanswered
            $this->ready = [];

            return array_values(array_filter([...$said, $this->voice->wakesUp($monster), $this->backsOff($monster)]));
        }
        $answers = $this->strike(answers: true);
        // Its silence would look like a fault
        if ($answers === [] && $this->fight->isWithinReach($monster) && !$this->fight->canStrikeBack($monster)) {
            $answers = [$this->voice->cannotAnswer($monster)];
        }

        return array_values(array_filter([...$said, ...$answers, $this->backsOff($monster)]));
    }

    /** Struck from beside a fire: once it has answered, it does not stay to be struck again. */
    private function backsOff(Monster $monster): ?string
    {
        $this->isAnswering = false;
        if ($monster->state !== State::Hunting || !$this->fight->isHeldByFire($monster) || !$this->walk->react($monster)) {
            return null;
        }
        $this->monsters->save($monster);

        return $this->fight->heldByFire($monster);
    }

    /**
     * Whoever strikes one of a pack has the others to deal with, respite or
     * not, even when it did not survive the blow.
     *
     * @return list<string>
     */
    private function rousePack(int $victimId, Player $attacker): array
    {
        $victim = PlayerFactory::legacy($victimId);
        $victim->get_data();
        $coords = $attacker->getCoords();
        [$x, $y] = [(int) $coords?->x, (int) $coords?->y];
        $range = $this->rules->get(MonsterRules::ALLIES_RANGE);
        foreach ($this->around($attacker) as $one) {
            if ($one->inPack && !$one->state->hasTarget() && $one->id !== $victimId && $one->race === $victim->data->race && $one->distanceTo($x, $y) <= $range) {
                return array_values(array_filter([$this->spot($one, $attacker, attacked: true), ...$this->strike()]));
            }
        }

        return [];
    }

    /** Runs or comes closer; one that hunts, or that has nowhere to run, is then ready to strike. */
    private function react(Monster $monster): bool
    {
        $this->reacted[$monster->id] = true;
        $moved = !($this->isAnswering && $monster->state === State::Hunting && $this->fight->isHeldByFire($monster)) && $this->walk->react($monster);
        if ($monster->state === State::Hunting || (!$moved && !$this->walk->isSpent($monster))) {
            $this->ready[] = $monster;
        }

        return $moved;
    }

    /**
     * Those within range of the player use one of the actions left in their turn.
     *
     * @param bool $warns whether one that cannot strike yet says it is there
     * @param bool $answers the player just hit it
     * @return list<string>
     */
    private function strike(bool $warns = false, bool $answers = false): array
    {
        $said = [];
        foreach ($this->ready as $monster) {
            if ($monster->distanceTo((int) $monster->lastX, (int) $monster->lastY) > $monster->attackRange) {
                continue;
            }
            // It shows itself before it bites, and bites once a turn whoever only walks by or away: the rest is for blows
            if (!$answers && (isset($this->justNoticed[$monster->id]) || $this->monsters->hasStruckThisTurn($monster))) {
                $said[] = $warns ? $this->fight->lurk($monster) : null;
                continue;
            }
            $self = PlayerFactory::legacy($monster->id);
            $self->get_data();
            $now = time();
            $text = $this->fight->attack($monster, $self, $now, atContact: true, answers: $answers);
            if ($text === null) {
                $said[] = $warns ? $this->fight->lurk($monster) : null;
                continue;
            }
            $said[] = $text;
            $this->monsters->save($monster);
        }
        $this->ready = [];

        return array_values(array_filter($said));
    }

    /** Bitten lately: until the respite ends, no other monster hunts them. One they walk up to only watches. */
    public function isSpared(int $playerId): bool
    {
        return $this->monsters->attacksOn($playerId, time() - $this->rules->seconds(MonsterRules::RESPITE))['attacks'] > 0;
    }

    /** Does it notice someone on that cell? The die first: it is free, the line of sight is not. */
    public function notices(Monster $monster, int $x, int $y): bool
    {
        $this->chances ??= $this->monsters->noticeChances();

        return ($this->random)(1, 100) <= $this->chances->at($monster->distanceTo($x, $y), $monster->state === State::Asleep)
            && $this->sight->sees($monster, $x, $y);
    }

    /**
     * It noticed: hunt or flee, and the player is told. One that neither
     * fears the player nor likes its chances minds its own business. It runs
     * or comes closer at once, unless its own turn is about to do it.
     */
    public function spot(Monster $monster, Player $player, bool $attacked = false, bool $onItsTurn = false): ?string
    {
        $coords = $player->getCoords();
        $monster->targetId = (int) $player->id;
        [$monster->lastX, $monster->lastY] = [(int) $coords->x, (int) $coords->y];
        $monster->spottedAt = time();
        $monster->provoked = false;
        $error = $this->rules->get(MonsterRules::MISJUDGEMENT);
        $monster->misjudgement = 100 + ($this->random)(-$error, $error);
        $balance = $this->mind->balance($monster);
        // One already on the run does not stop to weigh its chances against a newcomer
        $flees = ($monster->state === State::Fleeing && !$attacked) || $monster->temper->flees($balance, false, MonsterMind::health($monster));
        if (!$flees && !$attacked && !$monster->temper->attacks($balance)) {
            $monster->calm($monster->state);

            return null;
        }
        if (!$flees && !$attacked && $this->isSpared((int) $player->id)) {
            return $this->watch($monster);
        }
        $monster->state = $flees ? State::Fleeing : State::Hunting;
        $this->justNoticed[$monster->id] = true;
        $this->monsters->save($monster);
        $others = $this->callPack($monster, $onItsTurn);
        $gap = $monster->distanceTo((int) $monster->lastX, (int) $monster->lastY);
        $moved = !$onItsTurn && $this->react($monster);
        $isHeld = $monster->state === State::Hunting && ($this->fight->isHeldByFire($monster)
            || ($moved && $monster->attackRange === 1 && $monster->distanceTo((int) $monster->lastX, (int) $monster->lastY) >= $gap));

        return $this->voice->spotted($monster, $player, $others, $moved, $onItsTurn ? null : $this->walk->isSpent($monster), $isHeld, time() - self::PREY_IS_TOLD_AGAIN_AFTER * $this->rules->seconds(MonsterRules::RESPITE));
    }

    /** Awake, it and its pack keep their eyes on the player; asleep, it goes back to sleep. */
    private function watch(Monster $monster): ?string
    {
        $line = $this->voice->watches($monster, time() - $this->rules->seconds(MonsterRules::RESPITE));
        if ($monster->state === State::Asleep) {
            $monster->calm(State::Asleep);

            return $line;
        }
        foreach ([$monster, ...$this->mind->alliesOf($monster)] as $one) {
            if (!$one->state->hasTarget()) {
                [$one->state, $one->targetId, $one->lastX, $one->lastY] = [State::Watching, $monster->targetId, $monster->lastX, $monster->lastY];
                $this->monsters->save($one);
            }
        }

        return $line;
    }

    /** @param non-empty-list<Monster> $kind */
    private function areSpent(array $kind): bool
    {
        return array_filter($kind, fn (Monster $one): bool => !$this->walk->isSpent($one)) === [];
    }

    /**
     * What one of a pack has seen, those around it know too.
     *
     * @return int how many join in
     */
    private function callPack(Monster $monster, bool $onItsTurn): int
    {
        $called = 0;
        foreach ($this->mind->alliesOf($monster) as $ally) {
            if (!$ally->state->hasTarget()) {
                $called++;
                [$ally->targetId, $ally->lastX, $ally->lastY, $ally->spottedAt] = [$monster->targetId, $monster->lastX, $monster->lastY, $monster->spottedAt];
                [$ally->state, $ally->misjudgement] = [$monster->state, $monster->misjudgement];
                $this->monsters->save($ally);
                if (!$onItsTurn) {
                    $this->react($ally);
                }
            }
        }

        return $called;
    }
}
