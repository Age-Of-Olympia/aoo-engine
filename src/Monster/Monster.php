<?php

namespace App\Monster;

/** A living monster: its row, its type's behaviour and where it stands. */
final class Monster
{
    /** As its row says */
    public State $savedState;

    /** @var ?array{int, int} the cell it left when it moved during this very step or action, null when it did not */
    public ?array $cameFrom = null;

    public function __construct(
        public readonly int $id,
        public readonly string $race,
        public readonly Temper $temper,
        public readonly int $chaseRange,
        public readonly int $territoryRadius,
        public readonly bool $inPack,
        public readonly bool $sleeper,
        public readonly bool $fearsFire,
        public readonly string $attackAction,
        public readonly int $attackRange,
        public readonly int $strikeBacks,
        public readonly string $attackText,
        public readonly ?string $signText,
        public readonly int $homeX,
        public readonly int $homeY,
        public readonly ?int $biomeId,
        public State $state,
        public ?int $targetId,
        public ?int $lastX,
        public ?int $lastY,
        public ?int $spottedAt,
        public bool $provoked,
        public int $misjudgement,
        public ?int $switchedAt,
        public int $x,
        public int $y,
        public readonly int $z,
        public readonly string $plan,
    ) {
        $this->savedState = $state;
    }

    /** @param array<string, mixed> $row see MonsterRepository::SELECT */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['player_id'],
            (string) $row['race'],
            Temper::fromRow($row),
            (int) $row['chase_range'],
            (int) $row['territory_radius'],
            (int) $row['pack_size'] > 1,
            (bool) $row['starts_asleep'],
            (bool) $row['fears_fire'],
            (string) $row['attack_action'],
            max(1, (int) $row['attack_range']),
            (int) $row['strike_backs'],
            (string) $row['attack_text'],
            $row['sign_text'] === null ? null : (string) $row['sign_text'],
            (int) $row['home_x'],
            (int) $row['home_y'],
            // One that keeps to its lair ignores the biome around it
            $row['biome_id'] === null || $row['keeps_to_lair'] ? null : (int) $row['biome_id'],
            State::from((string) $row['state']),
            $row['target_id'] === null ? null : (int) $row['target_id'],
            $row['last_x'] === null ? null : (int) $row['last_x'],
            $row['last_y'] === null ? null : (int) $row['last_y'],
            $row['spotted_at'] === null ? null : (int) $row['spotted_at'],
            (bool) $row['provoked'],
            (int) $row['misjudgement'],
            $row['switched_at'] === null ? null : (int) $row['switched_at'],
            (int) $row['x'],
            (int) $row['y'],
            (int) $row['z'],
            (string) $row['plan'],
        );
    }

    public function distanceTo(int $x, int $y): int
    {
        return Terrain::gap($x, $y, $this->x, $this->y);
    }

    /** What it does when nothing happens */
    public function restState(): State
    {
        return $this->sleeper ? State::Asleep : State::Wandering;
    }

    /** Forget whoever it had in mind. */
    public function calm(State $state): void
    {
        $this->state = $state;
        $this->targetId = $this->lastX = $this->lastY = $this->spottedAt = null;
        $this->provoked = false;
    }

    /** The same, its target there. */
    public function seeing(int $x, int $y): self
    {
        [$this->lastX, $this->lastY] = [$x, $y];

        return $this;
    }

    /** @return object x, y, z, plan */
    public function coords(): object
    {
        return (object) ['x' => $this->x, 'y' => $this->y, 'z' => $this->z, 'plan' => $this->plan];
    }
}
