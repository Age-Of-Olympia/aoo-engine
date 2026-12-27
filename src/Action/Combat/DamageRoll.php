<?php

namespace App\Action\Combat;

/**
 * One hit's damage and every term that made it, for the tooltip on the damage
 * figure. A term at zero is left out, except the distance one.
 */
final class DamageRoll
{
    /**
     * @param array{pos: int, neg: int, posLabels: string[], negLabels: string[]} $dealtMods effects on the actor
     * @param array{pos: int, neg: int, posLabels: string[], negLabels: string[]} $takenMods effects on the target
     * @param string[] $absorptionLabels
     * @param int|null $beforeReduction the damage before the reduction, null when nothing reduced it
     */
    public function __construct(
        public readonly string $actorTrait,
        public readonly string $targetTrait,
        public readonly int $attack,
        public readonly int $defense,
        public readonly int $bonusDamages,
        public readonly ?string $bonusDamagesTrait,
        public readonly int $passiveDamages,
        public readonly int $bonusDefense,
        public readonly ?string $bonusDefenseTrait,
        public readonly array $dealtMods,
        public readonly array $takenMods,
        public readonly ?int $cellsLost,
        public readonly ?int $cellsGained,
        public readonly int $crit,
        public readonly ?int $beforeReduction,
        public readonly int $demolition,
        public readonly int $total,
        public readonly bool $minimumApplied = false,
        public readonly int $absorbed = 0,
        public readonly array $absorptionLabels = [],
    ) {
    }

    /** e.g. "F vs E : 10 + 2 (Bonus) - 4 = 9 - 2 (Encaisse)" */
    public function tooltip(): string
    {
        return CARACS[$this->actorTrait] . ' vs ' . CARACS[$this->targetTrait] . ' : '
            . $this->attack
            . self::signed($this->bonusDamages, 'Bonus' . self::traitLabel($this->bonusDamagesTrait))
            . self::effectTerm('+', $this->dealtMods['pos'], $this->dealtMods['posLabels'])
            . self::effectTerm('+', $this->takenMods['pos'], $this->takenMods['posLabels'])
            . ($this->passiveDamages > 0 ? ' + ' . $this->passiveDamages . ' (Bonus compétence)' : '')
            . ' - ' . $this->defense
            . self::signed(-$this->bonusDefense, 'Bonus défense' . self::traitLabel($this->bonusDefenseTrait))
            . self::effectTerm('-', $this->dealtMods['neg'], $this->dealtMods['negLabels'])
            . self::effectTerm('-', $this->takenMods['neg'], $this->takenMods['negLabels'])
            . $this->distanceTerm()
            . ($this->absorbed && $this->minimumApplied ? ' → 1 (minimum)' : '')
            . ($this->absorbed ? self::signed($this->crit, 'Critique') : '')
            . ($this->beforeReduction !== null
                ? ' = ' . $this->beforeReduction . ' - ' . ($this->beforeReduction - $this->total + $this->demolition - $this->absorbed) . ' (Encaisse)'
                : '')
            . self::effectTerm('-', $this->absorbed, $this->absorptionLabels)
            . ($this->demolition > 0 ? ' + ' . $this->demolition . ' (Démolition)' : '');
    }

    private function distanceTerm(): string
    {
        // A jump wins over distance when an action has both.
        if ($this->cellsGained !== null) {
            return ' + ' . $this->cellsGained . ' (Distance)';
        }

        return $this->cellsLost !== null ? ' - ' . $this->cellsLost . ' (Distance)' : '';
    }

    private static function signed(int $value, string $label): string
    {
        if ($value === 0) {
            return '';
        }

        return ($value > 0 ? ' + ' : ' - ') . abs($value) . ' (' . $label . ')';
    }

    /** @param string[] $labels */
    private static function effectTerm(string $sign, int $value, array $labels): string
    {
        return $value > 0 ? ' ' . $sign . ' ' . $value . ' (' . implode(' + ', $labels) . ')' : '';
    }

    private static function traitLabel(?string $trait): string
    {
        return $trait === null ? '' : ' ' . CARACS[$trait];
    }
}
