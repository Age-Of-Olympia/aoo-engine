<?php

namespace App\Simulation;

/**
 * DB-free stand-in for PlayerEffectService used by SimulatedPlayer. Effect
 * values come from an injected map; writes only update that in-memory map.
 */
final class SimulatedEffectService
{
    /** @var array<string,int> */
    private array $sources = [];

    /**
     * @param array<string, int> $effects effect name => value
     */
    public function __construct(private array $effects = [])
    {
    }

    /**
     * @return list<\App\Entity\PlayerEffect> same shape as the real service —
     *         the effect-modifier aggregation reads name AND value
     */
    public function getEffectsByPlayerId(int $playerId): array
    {
        $entries = [];
        foreach ($this->effects as $name => $value) {
            $entry = new \App\Entity\PlayerEffect();
            $entry->setPlayer_Id(0);
            $entry->setName((string) $name);
            $entry->setEndTime(\App\Service\PlayerEffectService::DURATION_INFINITE);
            $entry->setSourcePlayerId($this->sources[$name] ?? null);
            $entry->setValue((int) $value);
            $entries[] = $entry;
        }

        return $entries;
    }

    public function getEffectValueByPlayerIdByEffectName(int $playerId, string $name): int
    {
        return $this->effects[$name] ?? 0;
    }

    public function hasEffectByPlayerIdByEffectName(int $playerId, string $name): bool
    {
        return isset($this->effects[$name]);
    }

    public function addEffectByPlayerId(int $playerId, string $name, int $endTime, int $value, bool $stackable, bool $degressive = false, ?int $sourcePlayerId = null): void
    {
        if ($sourcePlayerId !== null) {
            $this->sources[$name] = $sourcePlayerId;
            $this->effects[$name] = $value;
        }
    }

    public function removeEffectByPlayerId(int $playerId, string $name): void
    {
        unset($this->effects[$name], $this->sources[$name]);
    }

    public function updateEffectByPlayerId(int $playerId, string $name, ?int $endTime, int $value): bool
    {
        if (!array_key_exists($name, $this->effects)) {
            return false;
        }

        $this->effects[$name] = $value;

        return true;
    }
}
