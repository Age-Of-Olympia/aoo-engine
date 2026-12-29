<?php

namespace App\Monster;

/**
 * A monster's guess at a fight, from the caracs and the PV left of each side.
 * Pure arithmetic on averages: the real rolls stay the action engine's.
 */
final class Judgement
{
    /** Mean and variance of one three-sided die */
    private const DIE_MEAN = 2.0;
    private const DIE_VARIANCE = 2 / 3;

    /** Slope that brings the logistic curve onto the normal one */
    private const LOGISTIC_SLOPE = 1.7;

    /** Healing never stops the damage altogether: the balance divides by it */
    private const LEAST_DAMAGE = 0.1;

    /** The attack traits a fighter chooses from: the roll, then the damage */
    private const OFFENCES = [['cc', 'f', 'e'], ['ct', 'f', 'e'], ['fm', 'pui', 'res']];

    /**
     * How the fight looks to the monsters: the turns the enemies need to kill
     * this one, over the turns the pack needs to kill the target.
     *
     * @param list<Fighter> $pack the monsters in the fight, the one judging first
     * @param list<Fighter> $enemies the players in the fight, the target first
     * @param int $recoveryWeight percent of the recovery that counts against the damage
     */
    public static function balance(array $pack, array $enemies, int $recoveryWeight): float
    {
        $dealt = array_sum(array_map(static fn (Fighter $one): float => self::damagePerTurn($one, $enemies[0]), $pack));
        $taken = array_sum(array_map(static fn (Fighter $one): float => self::damagePerTurn($one, $pack[0]), $enemies));
        // Healing each turn slows the kill down
        $dealt = max(self::LEAST_DAMAGE, $dealt - $enemies[0]->recovery * $recoveryWeight / 100);
        $taken = max(self::LEAST_DAMAGE, $taken - $pack[0]->recovery * $recoveryWeight / 100);

        return ($pack[0]->pvLeft / $taken) / (max(1, $enemies[0]->pvLeft) / $dealt);
    }

    /** Average damage of one turn, with the attacker's best way to attack. */
    public static function damagePerTurn(Fighter $attacker, Fighter $defender): float
    {
        $best = 0.0;
        foreach (self::OFFENCES as [$roll, $damage, $guard]) {
            $defence = $roll === 'fm' ? $defender->carac('fm') : max($defender->carac('cc'), $defender->carac('agi'));
            $best = max($best, self::hitChance($attacker->carac($roll), $defence)
                * max(1, $attacker->carac($damage) - $defender->carac($guard)));
        }

        // A fast fighter plays more turns in the time a player plays one
        return $best * $attacker->actions * $attacker->turnsPerPlayerTurn();
    }

    /** Average damage of its best blow, when it lands. */
    public static function blow(Fighter $attacker, Fighter $defender): int
    {
        return max(1, ...array_map(static fn (array $offence): int => $attacker->carac($offence[0]) > 0
            ? $attacker->carac($offence[1]) - $defender->carac($offence[2]) : 0, self::OFFENCES));
    }

    /** Chance that $attack dice total at least as much as $defence dice. */
    public static function hitChance(int $attack, int $defence): float
    {
        if ($attack <= 0) {
            return 0.0;
        }
        $spread = sqrt(($attack + max(0, $defence)) * self::DIE_VARIANCE);

        return 1 / (1 + exp(-self::LOGISTIC_SLOPE * self::DIE_MEAN * ($attack - $defence) / $spread));
    }
}
