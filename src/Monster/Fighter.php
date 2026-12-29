<?php

namespace App\Monster;

use App\Factory\PlayerFactory;
use App\Service\TurnScheduleService;
use Classes\Player;

/** One side of a fight as {@see Judgement} reads it. */
final class Fighter
{
    /** @param array<string, int> $caracs */
    public function __construct(
        private readonly array $caracs,
        public readonly int $pvLeft,
        public readonly int $actions,
        public readonly int $recovery,
        private readonly int $speed = TurnScheduleService::REFERENCE_SPD,
    ) {
    }

    public static function ofId(int $id): self
    {
        return self::of(PlayerFactory::legacy($id));
    }

    public static function of(Player $character): self
    {
        $character->get_caracs();
        $caracs = array_map('intval', array_filter((array) $character->caracs, 'is_numeric'));

        return new self($caracs, $character->getRemaining('pv'), $caracs['a'] ?? 0, $caracs['r'] ?? 0, $caracs['spd'] ?? TurnScheduleService::REFERENCE_SPD);
    }

    /** The same with all its PV. */
    public function rested(): self
    {
        return new self($this->caracs, $this->carac('pv'), $this->actions, $this->recovery, $this->speed);
    }

    /** Share of its PV left, 0 to 1 */
    public function health(): float
    {
        return $this->pvLeft / max(1, $this->carac('pv'));
    }

    public function carac(string $name): int
    {
        return $this->caracs[$name] ?? 0;
    }

    public function turnsPerPlayerTurn(): float
    {
        return TurnScheduleService::referenceTurnSeconds() / max(1, TurnScheduleService::turnDurationSeconds($this->speed));
    }
}
