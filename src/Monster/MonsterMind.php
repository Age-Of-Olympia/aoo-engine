<?php

namespace App\Monster;

/** How a monster weighs a fight: who is in it, on both sides, and whether it is worth it. */
final class MonsterMind
{
    public function __construct(
        private readonly MonsterRepository $monsters = new MonsterRepository(),
        private readonly MonsterRules $rules = new MonsterRules(),
    ) {
    }

    /** Once it has someone in mind: go on hunting them, or run. */
    public function judge(Monster $monster): State
    {
        $flees = $this->isOutOfReach($monster)
            || $monster->temper->flees($this->balance($monster), $monster->state === State::Fleeing, self::health($monster));

        return $flees ? State::Fleeing : State::Hunting;
    }

    /** Someone who strikes from beyond its reach is not worth the wounds. */
    public function isOutOfReach(Monster $monster): bool
    {
        return $this->monsters->distanceToTerritory($monster, (int) $monster->lastX, (int) $monster->lastY, $monster->chaseRange + 1) === null;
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

        return $this->against($monster, $enemies) * $monster->misjudgement / 100;
    }

    /** Would that player alone find it daunting? The pack fights with it. */
    public function isDaunting(Monster $monster, Fighter $player): bool
    {
        // Not that of the moment: the sign would come and go with the player's wounds
        return $this->against($monster, [$player->rested()]) * 100 >= $this->rules->get(MonsterRules::DAUNTING);
    }

    /** One of its blows takes a good part of that player's PV. */
    public function hitsHard(Monster $monster, Fighter $player): bool
    {
        return Judgement::blow(Fighter::ofId($monster->id), $player) * 100 >= $this->rules->get(MonsterRules::HARD_HIT) * $player->carac('pv');
    }

    public function isInTheFight(Monster $monster, int $x, int $y): bool
    {
        return min($monster->distanceTo($x, $y), Terrain::gap($x, $y, (int) $monster->lastX, (int) $monster->lastY)) <= $this->rules->get(MonsterRules::COMPANIONS_RANGE);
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

    /** Share of its PV left, 0 to 1 */
    public static function health(Monster $monster): float
    {
        return Fighter::ofId($monster->id)->health();
    }

    /** @param non-empty-list<Fighter> $enemies */
    private function against(Monster $monster, array $enemies): float
    {
        $pack = array_map(static fn (Monster $one): Fighter => Fighter::ofId($one->id), [$monster, ...$this->alliesOf($monster)]);

        return Judgement::balance($pack, $enemies, $this->rules->get(MonsterRules::RECOVERY_WEIGHT));
    }
}
