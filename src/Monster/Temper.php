<?php

namespace App\Monster;

/**
 * When a monster attacks and when it flees: one line of `monster_tempers`.
 * The balance it reads is how many turns its enemies need to kill it, over how
 * many it needs to kill its target: 1 is an even fight, more is in its favour
 * ({@see Judgement}). Every figure is a percentage.
 */
final readonly class Temper
{
    /**
     * @param int $attacksFrom the balance from which it attacks
     * @param int $fleesUnder the balance under which it flees; 0: never for that
     * @param int $hesitation already fleeing, its threshold is multiplied by this: it does not turn back at the first change
     * @param int $dyingUnder the share of its PV under which it always flees; 0: never
     * @param bool $isFrightening other beasts keep away from it
     */
    public function __construct(
        public string $code,
        public int $attacksFrom,
        public int $fleesUnder,
        public int $hesitation,
        public int $dyingUnder,
        public bool $isFrightening,
    ) {
    }

    /** @param array<string, mixed> $row a line of `monster_tempers` */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['code'],
            (int) $row['attacks_from'],
            (int) $row['flees_under'],
            (int) $row['hesitation'],
            (int) $row['dying_under'],
            (bool) $row['frightening'],
        );
    }

    /** Nothing makes it run. */
    public function isFearless(): bool
    {
        return $this->fleesUnder === 0 && $this->dyingUnder === 0;
    }

    public function attacks(float $balance): bool
    {
        return $balance * 100 >= $this->attacksFrom;
    }

    /** @param float $health share of its PV left, 0 to 1 */
    public function flees(float $balance, bool $alreadyFleeing, float $health): bool
    {
        if ($this->dyingUnder > 0 && $health * 100 <= $this->dyingUnder) {
            return true;
        }

        return $balance * 100 < $this->fleesUnder * ($alreadyFleeing ? $this->hesitation / 100 : 1);
    }
}
