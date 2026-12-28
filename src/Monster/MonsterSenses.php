<?php

namespace App\Monster;

use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\BoardChanges;
use App\Service\TurnScheduleService;
use App\Service\TurnService;
use Classes\Log;
use Classes\Player;

/**
 * How a monster notices a player, and what it decides then. Drawn at each
 * step a player takes in its sight and at the start of the monster's turn;
 * attacking it always gets noticed.
 */
final class MonsterSenses
{
    public const LOG_TYPE = 'monster';

    /** No movement left until its next turn: the moment to catch it, or to get away */
    private const SPENT = ' (à bout de souffle)';

    /** @var callable(int, int): int */
    private $random;

    private MonsterSight $sight;

    private MonsterWalk $walk;

    private MonsterFight $fight;

    /** @var array<int, array{0: int, 1: int}>|null */
    private ?array $chances = null;

    /** @var list<Monster> those that reacted, and strike once everything else is told */
    private array $ready = [];

    /** @var array<int, true> each reacts once to the same step or action */
    private array $reacted = [];

    public function __construct(
        private readonly MonsterRepository $monsters = new MonsterRepository(),
        ?callable $random = null,
        private readonly MonsterRules $rules = new MonsterRules(),
    ) {
        $this->random = $random ?? random_int(...);
        $this->walk = new MonsterWalk($this->monsters, $this->rules);
        $this->sight = new MonsterSight($this->rules);
        $this->fight = new MonsterFight($this->monsters, $this->rules);
    }

    /**
     * Percent, sliding between two lines of the table.
     *
     * @param array<int, array{0: int, 1: int}> $chances distance => awake, asleep
     */
    public static function chance(array $chances, int $distance, bool $asleep): int
    {
        $column = $asleep ? 1 : 0;
        $before = 0;
        $chance = 100;
        foreach ($chances as $at => $there) {
            if ($distance <= $at) {
                return (int) round($chance + ($there[$column] - $chance) * ($distance - $before) / max(1, $at - $before));
            }
            [$before, $chance] = [$at, $there[$column]];
        }

        return $chance;
    }

    /**
     * A player took a step: every monster that sees the cell reached may notice.
     *
     * @return list<string> what the player reads, one line per monster
     */
    public function playerStepped(Player $player): array
    {
        return $this->alone($player, false, function () use ($player): array {
            $around = $this->around($player);
            $said = $this->stir($around, $player);

            return $said === [] ? array_filter([$this->signOf($around, $player)]) : $said;
        });
    }

    /**
     * Any other action gets noticed like a step; a monster it attacked
     * answers first.
     *
     * @return list<string> what the player reads
     */
    public function playerActed(Player $player, ?int $attackedId = null): array
    {
        return $this->alone($player, $attackedId !== null, function () use ($player, $attackedId): array {
            $said = $attackedId === null ? [] : $this->attackedBy($attackedId, $player);
            if ($said !== [] && $player->have_option('deathScreenPending')) {
                return $said;
            }

            return [...$said, ...$this->stir($this->around($player), $player)];
        });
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
        $spared = $this->isSpared((int) $player->id);
        foreach ($around as $monster) {
            // Its pack was just called: this copy of it does not know yet
            if (isset($this->reacted[$monster->id]) || ($monster->inPack && !$monster->state->hasTarget() && isset($alerted[$monster->race]))) {
                continue;
            }
            if ($monster->targetId === (int) $player->id) {
                if ($this->sight->sees($monster, $x, $y)) {
                    $wasFleeing = $monster->state === State::Fleeing;
                    $moved = $this->goesOn($monster, $x, $y);
                    if ($wasFleeing && $monster->state === State::Hunting) {
                        BoardChanges::cell($monster->coords());
                        $said[] = $this->tellHeading($monster, $player, ' vous reprend en chasse', ' !');
                    } elseif ($moved) {
                        $moving[$monster->race . $monster->state->value][] = $monster;
                    }
                }
            } elseif ($monster->state === State::Fleeing) {
                // Running from someone else: it runs from this one too, whom it minds most once closer
                if ($monster->distanceTo($x, $y) < $this->rules->get(MonsterRules::SAFE_DISTANCE) && !$this->walk->isSpent($monster) && $this->notices($monster, $x, $y)) {
                    if (!$spared && $monster->distanceTo($x, $y) < $monster->distanceTo((int) $monster->lastX, (int) $monster->lastY)) {
                        $said[] = $this->spot($monster, $player);
                    } elseif ($this->react($monster)) {
                        $moving[$monster->race . $monster->state->value][] = $monster;
                    }
                }
            } elseif ($monster->state === State::Hunting) {
                if ($this->losesHeart($monster, $x, $y)) {
                    $scared[$monster->race][] = $monster;
                }
            } elseif (!$spared && $this->notices($monster, $x, $y)) {
                $line = $this->spot($monster, $player);
                if ($line !== null) {
                    $said[] = $line;
                    $alerted[$monster->race] = true;
                }
            }
        }

        foreach ($moving as $kind) {
            $said[] = $this->tellMoving($kind, $player);
        }
        foreach ($scared as $kind) {
            $this->fight->tell($kind[0], 'renonce à vous chasser.', self::withOthers(count($kind) - 1));
            $said[] = $this->tellHeading($kind[0], $player, self::withOthers(count($kind) - 1) . ' prend peur en vous voyant', '.');
        }

        return [...array_filter($said), ...$this->strike()];
    }

    /** Already after that player, or running from them: it goes on with the movements left in its turn. */
    private function goesOn(Monster $monster, int $x, int $y): bool
    {
        [$monster->lastX, $monster->lastY] = [$x, $y];
        $monster->state = $this->judge($monster);
        $this->monsters->save($monster);
        // Far enough: it saves its strength
        $isSafe = $monster->state === State::Fleeing && $monster->distanceTo($x, $y) >= $this->rules->get(MonsterRules::SAFE_DISTANCE);

        return !$isSafe && $this->react($monster);
    }

    /** After someone else: one more against it may change its mind, never its target. */
    private function losesHeart(Monster $monster, int $x, int $y): bool
    {
        if (!$this->isInTheFight($monster, $x, $y) || !$this->notices($monster, $x, $y) || $this->judge($monster) !== State::Fleeing) {
            return false;
        }
        $monster->state = State::Fleeing;
        $this->monsters->save($monster);
        BoardChanges::cell($monster->coords());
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

        return $hidden[0]->signText . ', ' . self::heading($hidden[0]->x - $x, $hidden[0]->y - $y) . '.';
    }

    /** "au nord-est", "à l'ouest" */
    private static function heading(int $dx, int $dy): string
    {
        // A small sideways gap does not change the direction
        $heading = implode('-', array_filter([
            2 * abs($dy) >= abs($dx) ? ($dy > 0 ? 'nord' : 'sud') : '',
            2 * abs($dx) >= abs($dy) ? ($dx > 0 ? 'est' : 'ouest') : '',
        ]));

        return (in_array($heading[0], ['e', 'o'], true) ? 'à l\'' : 'au ') . $heading;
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
        if ($monster->targetId !== (int) $attacker->id) {
            $line = $this->spot($monster, $attacker, attacked: true);
            if ($line !== null && $monster->state === State::Fleeing) {
                $said[] = $line;
            }
        } else {
            // Each blow starts the hunt afresh: it does not tire in the middle of a fight, and owes another answer
            [$monster->lastX, $monster->lastY, $monster->spottedAt] = [(int) $coords->x, (int) $coords->y, time()];
            $monster->state = $this->judge($monster);
            if ($this->react($monster) && $monster->state === State::Fleeing) {
                $said[] = $this->tellMoving([$monster], $attacker);
            }
        }
        $monster->provoked = true;
        $this->monsters->save($monster);
        $answers = $this->strike();
        // Its silence would look like a fault
        if ($answers === [] && $monster->state === State::Hunting && PlayerFactory::legacy($monster->id)->getRemaining('a') < 1) {
            $answers[] = $this->fight->tell($monster, 'n\'a plus la force de riposter avant son prochain tour.');
        }

        return [...$said, ...$answers];
    }

    /** Runs or comes closer; one that hunts, or that has nowhere to run, is then ready to strike. */
    private function react(Monster $monster): bool
    {
        $this->reacted[$monster->id] = true;
        $moved = $this->walk->react($monster);
        if ($monster->state === State::Hunting || (!$moved && !$this->walk->isSpent($monster))) {
            $this->ready[] = $monster;
        }

        return $moved;
    }

    /**
     * Those beside the player use one of the actions left in their turn.
     *
     * @return list<string>
     */
    private function strike(): array
    {
        $said = [];
        foreach ($this->ready as $monster) {
            if ($monster->distanceTo((int) $monster->lastX, (int) $monster->lastY) > 1) {
                continue;
            }
            $self = PlayerFactory::legacy($monster->id);
            $self->get_data();
            $text = $this->fight->attack($monster, $self, time(), atContact: true);
            if ($text === null) {
                continue;
            }
            $said[] = $text;
            if (!$monster->provoked) {
                // It played its turn now: the next one is a full turn away
                (new TurnService())->setNextTurnTime($monster->id, time() + TurnScheduleService::turnDurationSeconds((int) $self->caracs->spd));
            }
            $this->monsters->save($monster);
        }
        $this->ready = [];

        return $said;
    }

    /** Once it has someone in mind: go on hunting them, or run. */
    public function judge(Monster $monster): State
    {
        $flees = $this->isOutOfReach($monster)
            || $monster->temper->flees($this->balance($monster), $monster->state === State::Fleeing, $this->health($monster));

        return $flees ? State::Fleeing : State::Hunting;
    }

    /** Someone who strikes from beyond its reach is not worth the wounds. */
    public function isOutOfReach(Monster $monster): bool
    {
        return $this->monsters->distanceToTerritory($monster, (int) $monster->lastX, (int) $monster->lastY, $monster->chaseRange + 1) === null;
    }

    /** Bitten lately: until the respite ends, no other monster takes an interest. */
    public function isSpared(int $playerId): bool
    {
        return $this->monsters->attacksOn($playerId, time() - $this->rules->seconds(MonsterRules::RESPITE))['attacks'] > 0;
    }

    /** Does it notice someone on that cell? The die first: it is free, the line of sight is not. */
    public function notices(Monster $monster, int $x, int $y): bool
    {
        $this->chances ??= $this->monsters->noticeChances();

        return ($this->random)(1, 100) <= self::chance($this->chances, $monster->distanceTo($x, $y), $monster->state === State::Asleep)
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
        $balance = $this->balance($monster);
        // One already on the run does not stop to weigh its chances against a newcomer
        $flees = ($monster->state === State::Fleeing && !$attacked) || $monster->temper->flees($balance, false, $this->health($monster));
        if (!$flees && !$attacked && !$monster->temper->attacks($balance)) {
            $monster->calm($monster->state);

            return null;
        }
        $monster->state = $flees ? State::Fleeing : State::Hunting;
        $this->monsters->save($monster);
        BoardChanges::cell($monster->coords());
        $others = $this->callPack($monster, $onItsTurn);
        $moved = !$onItsTurn && $this->react($monster);

        $self = PlayerFactory::legacy($monster->id);
        $self->get_data();
        $where = self::heading($monster->x - (int) $coords->x, $monster->y - (int) $coords->y);
        $spent = !$onItsTurn && $this->walk->isSpent($monster);
        $text = $self->data->name . self::withOthers($others) . match (true) {
            $monster->state === State::Fleeing && $moved => ' vous a vu et s\'enfuit, ' . $where . ($spent ? self::SPENT : '') . '.',
            $monster->state === State::Fleeing => ' vous a vu, ' . $where . ', et prend peur'
                . ($onItsTurn ? '' : ($spent ? ', mais n\'a plus la force de courir' : ', mais ne trouve pas d\'issue')) . '.',
            $moved => ' vous a repéré et se rapproche, ' . $where . ($spent ? self::SPENT : '') . ' !',
            default => ' vous a repéré, ' . $where . ' !',
        };
        Log::put($player, $self, $text, self::LOG_TYPE);

        return $text;
    }

    /**
     * Said each time they go on following or fleeing; in the journal once a
     * turn, when they can move no more.
     *
     * @param non-empty-list<Monster> $moving of one kind, all hunting or all fleeing
     */
    private function tellMoving(array $moving, Player $player): string
    {
        $coords = $player->getCoords();
        $first = $moving[0];
        $self = PlayerFactory::legacy($first->id);
        $self->get_data();
        $text = $self->data->name . self::withOthers(count($moving) - 1)
            . ($first->state === State::Fleeing ? ' s\'enfuit encore, ' : ' vous suit, ')
            . self::heading($first->x - (int) $coords->x, $first->y - (int) $coords->y);
        foreach ($moving as $monster) {
            if (!$this->walk->isSpent($monster)) {
                return $text . '.';
            }
        }
        $text .= self::SPENT . '.';
        Log::put($player, $self, $text, self::LOG_TYPE);

        return $text;
    }

    private function tellHeading(Monster $monster, Player $player, string $what, string $end): string
    {
        $coords = $player->getCoords();
        $self = PlayerFactory::legacy($monster->id);
        $self->get_data();
        $text = $self->data->name . $what . ', ' . self::heading($monster->x - (int) $coords->x, $monster->y - (int) $coords->y) . $end;
        Log::put($player, $self, $text, self::LOG_TYPE);

        return $text;
    }

    private static function withOthers(int $others): string
    {
        return $others < 1 ? '' : ' (avec ' . $others . ' autre' . ($others > 1 ? 's' : '') . ')';
    }

    public function health(Monster $monster): float
    {
        return Fighter::ofId($monster->id)->health();
    }

    /**
     * What one of a pack has seen, those around it know too.
     *
     * @return int how many join in
     */
    private function callPack(Monster $monster, bool $onItsTurn): int
    {
        $called = 0;
        foreach ($this->alliesOf($monster) as $ally) {
            if (!$ally->state->hasTarget()) {
                $called++;
                [$ally->targetId, $ally->lastX, $ally->lastY, $ally->spottedAt] = [$monster->targetId, $monster->lastX, $monster->lastY, $monster->spottedAt];
                [$ally->state, $ally->misjudgement] = [$monster->state, $monster->misjudgement];
                $this->monsters->save($ally);
                BoardChanges::cell($ally->coords());
                if (!$onItsTurn) {
                    $this->react($ally);
                }
            }
        }

        return $called;
    }

    /** @return list<Monster> those close enough to fight beside it */
    public function alliesOf(Monster $monster): array
    {
        return $this->packOf($monster, $this->rules->get(MonsterRules::ALLIES_RANGE));
    }

    /** @return list<Monster> those of its kind around, when its kind lives in packs */
    public function packOf(Monster $monster, ?int $range = null): array
    {
        return !$monster->inPack ? [] : array_values(array_filter(
            $this->monsters->near($monster->plan, $monster->z, $monster->x, $monster->y, $range ?? $this->rules->get(MonsterRules::SIGHT_MAX)),
            static fn (Monster $ally): bool => $ally->id !== $monster->id && $ally->race === $monster->race
        ));
    }

    private function isInTheFight(Monster $monster, int $x, int $y): bool
    {
        return min($monster->distanceTo($x, $y), Terrain::gap($x, $y, (int) $monster->lastX, (int) $monster->lastY)) <= $this->rules->get(MonsterRules::COMPANIONS_RANGE);
    }

    /**
     * How the fight looks: the players near its target or near itself, the
     * pack around it. Its misjudgement bends the result.
     */
    public function balance(Monster $monster): float
    {
        $enemies = [Fighter::ofId((int) $monster->targetId)];
        $range = $monster->distanceTo((int) $monster->lastX, (int) $monster->lastY) + $this->rules->get(MonsterRules::COMPANIONS_RANGE);
        foreach ($this->monsters->preyAround($monster->plan, $monster->z, $monster->x, $monster->y, $range) as $id => $cell) {
            if ($id !== $monster->targetId && $this->isInTheFight($monster, $cell['x'], $cell['y'])) {
                $enemies[] = Fighter::ofId($id);
            }
        }
        $pack = [Fighter::ofId($monster->id)];
        foreach ($this->alliesOf($monster) as $ally) {
            $pack[] = Fighter::ofId($ally->id);
        }

        return Judgement::balance($pack, $enemies, $this->rules->get(MonsterRules::RECOVERY_WEIGHT)) * $monster->misjudgement / 100;
    }
}
